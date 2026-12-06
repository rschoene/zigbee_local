"""The daemon service: wires sources to the database and runs the loop.

Responsibilities
----------------
- Build every configured :class:`Source`.
- Register handlers so that:
    * device info  -> upserted into the ``devices`` table, and
    * readings     -> written to ``readings`` **only if** the
      ``(source, device, metric)`` is in the ``monitored`` registry.
- Start all sources and block until a stop signal (SIGINT/SIGTERM).
- Run a Unix socket command server for runtime control (e.g. permit join,
  switching plugs, editing plug schedules -- used by the CLI and the website).
- Run the plug scheduler (on/off windows) and poll plug on/off state.

The monitored set is re-read from the DB on a short interval so that changes
made by the CLI (``add``/``remove``) take effect without restarting the daemon.
"""

from __future__ import annotations

import asyncio
import json
import logging
import os
import signal
from datetime import datetime
from pathlib import Path
from typing import Any

from .config import Config, SourceConfig
from .db import Database
from . import schedule as sched
from .mock_source import MockSource
from .source import DeviceInfo, Reading, Source
from .zigpy_source import ZigpySource

log = logging.getLogger("zigbee_daemon")

# Scheduler tick and plug-state poll intervals (seconds).
SCHEDULER_TICK_S = 15.0
SWITCH_POLL_S = 60.0
# Delay after startup before the scheduler enforces the current schedule
# (gives devices time to come back after the coordinator starts).
SCHEDULER_STARTUP_DELAY_S = 20.0
# A switch command is retried this many times (mains devices may miss one).
SWITCH_ATTEMPTS = 3
SWITCH_RETRY_DELAY_S = 5.0

_MISSING = object()


def build_source(cfg: SourceConfig) -> Source:
    """Instantiate a source from its config entry."""
    if cfg.type == "mock":
        return MockSource(
            cfg.id,
            devices=cfg.options.get("devices", []),
            interval=float(cfg.options.get("interval", 2.0)),
        )
    if cfg.type == "zigpy":
        return ZigpySource(cfg.id, cfg.options)
    raise ValueError(f"Unknown source type: {cfg.type!r}")


class Service:
    def __init__(self, config: Config):
        self.config = config
        self.db = Database(config.database)
        self.sources: list[Source] = [build_source(s) for s in config.sources]
        self._monitored: set[tuple[str, str, str]] = set()
        self._stop = asyncio.Event()
        self._connection_lost = False
        # Unix socket path for the command server (next to the DB file).
        db_dir = Path(config.database).parent
        self._socket_path = db_dir / "daemon.sock"
        # plug_id -> desired state at the last scheduler tick (None = no schedule)
        self._sched_prev: dict[int, bool | None] = {}
        # plug_id -> in-flight scheduled switch (at most one per plug; a newer
        # command for the plug cancels it so a retry can't undo the newer one)
        self._switch_tasks: dict[int, asyncio.Task] = {}
        # strong refs to fire-and-forget tasks (cancelled on shutdown)
        self._bg_tasks: set[asyncio.Task] = set()

        for src in self.sources:
            src.set_device_handler(self._on_device)
            src.set_reading_handler(self._on_reading)
            src.set_device_left_handler(self._on_device_left)
            src.set_connection_lost_handler(self._on_connection_lost)
            src.set_switch_state_handler(self._on_switch_state)

    # ------------------------------------------------------------------ #
    # handlers
    # ------------------------------------------------------------------ #
    def _on_device(self, info: DeviceInfo) -> None:
        # Detect re-attachment: device was previously marked as left.
        was_left = self.db.device_was_left(info.source_id, info.device_id)
        self.db.upsert_device(
            info.source_id, info.device_id, info.name, info.metrics,
            metric_map=info.metric_map, switchable=info.switchable,
        )
        if was_left:
            log.info(
                "[%s] device re-attached: %s — re-applying reporting configs",
                info.source_id, info.device_id,
            )
            self._spawn(
                self._reapply_device_reporting(info.source_id, info.device_id)
            )

    def _on_device_left(self, source_id: str, device_id: str) -> None:
        # Mark the device as left but keep its monitored entries.
        # This way, when the device re-joins (e.g. after a coordinator
        # reboot), monitoring resumes automatically without user action.
        # To stop monitoring a device permanently, use `zigbee unmonitor`.
        self.db.mark_device_left(source_id, device_id)
        log.info("[%s] device left: %s", source_id, device_id)

    def _on_reading(self, r: Reading) -> None:
        if (r.source_id, r.device_id, r.metric) in self._monitored:
            self.db.insert_reading(r)

    def _on_switch_state(self, source_id: str, device_id: str, is_on: bool) -> None:
        self.db.set_switch_state(source_id, device_id, is_on)

    def _on_connection_lost(self, source_id: str, exc: Exception | None) -> None:
        # A source lost its hardware connection (e.g. dongle unplugged).
        # Flag it so the main loop exits non-zero; systemd will then
        # restart (rate-limited) and the fail-fast start check re-runs.
        log.error("[%s] connection lost; daemon will exit", source_id)
        self._connection_lost = True
        self._stop.set()

    async def _refresh_monitored(self) -> None:
        """Periodically reload the monitored set from the DB."""
        while not self._stop.is_set():
            self._monitored = self.db.monitored_set()
            try:
                await asyncio.wait_for(self._stop.wait(), timeout=2.0)
            except asyncio.TimeoutError:
                pass

    async def _reapply_reporting_configs(self) -> None:
        """Re-apply stored reporting configs to devices after startup.

        This handles the case where a sensor was reset (e.g. battery swap)
        and lost its reporting configuration. We wait a short delay for
        devices to join, then re-send Configure Reporting for each stored
        entry. For sleepy devices this may take up to ~10 min per device
        (the retry loop in configure_reporting), so we run them
        sequentially in the background.
        """
        # Give devices time to join after the coordinator starts.
        await asyncio.sleep(10)

        configs = self.db.get_reporting_config()
        if not configs:
            return

        log.info("Re-applying %d reporting config(s) on startup", len(configs))
        tasks = []
        for (source_id, device_id, cluster_id, attr_id), cfg in configs.items():
            if self._stop.is_set():
                return
            src = next((s for s in self.sources if s.source_id == source_id), None)
            if src is None:
                continue
            tasks.append(asyncio.create_task(
                self._apply_single_reporting_config(
                    src, source_id, device_id, cluster_id, attr_id, cfg,
                )
            ))
        if tasks:
            await asyncio.gather(*tasks, return_exceptions=True)

    async def _apply_single_reporting_config(
        self,
        src: Source,
        source_id: str,
        device_id: str,
        cluster_id: int,
        attr_id: int,
        cfg: dict[str, Any],
    ) -> None:
        """Apply a single reporting config, logging success or failure."""
        try:
            await src.configure_reporting(
                device_id,
                cluster_id,
                attr_id,
                cfg["min_interval"],
                cfg["max_interval"],
                cfg.get("reportable_change"),
            )
            log.info(
                "Re-applied reporting config: %s/%s cluster=0x%04X attr=0x%04X",
                source_id, device_id, cluster_id, attr_id,
            )
        except Exception as e:
            log.warning(
                "Failed to re-apply reporting config for %s/%s "
                "cluster=0x%04X attr=0x%04X: %s",
                source_id, device_id, cluster_id, attr_id, e,
            )

    async def _reapply_device_reporting(self, source_id: str, device_id: str) -> None:
        """Re-apply stored reporting configs for a specific device after re-attachment.

        When a device re-joins the network (e.g. after low signal), its
        reporting configuration is lost and it falls back to the default
        interval. This method re-sends the previously configured reporting
        intervals so the device resumes its expected reporting rate.
        """
        # Give the device a moment to fully initialize.
        await asyncio.sleep(5)

        configs = self.db.get_reporting_config(source_id)
        device_configs = {
            key: cfg for key, cfg in configs.items()
            if key[1] == device_id  # key = (source_id, device_id, cluster_id, attr_id)
        }
        if not device_configs:
            return

        src = next((s for s in self.sources if s.source_id == source_id), None)
        if src is None:
            return

        log.info(
            "Re-applying %d reporting config(s) for re-attached device %s/%s",
            len(device_configs), source_id, device_id,
        )
        tasks = []
        for (src_id, dev_id, cluster_id, attr_id), cfg in device_configs.items():
            if self._stop.is_set():
                return
            tasks.append(asyncio.create_task(
                self._apply_single_reporting_config(
                    src, source_id, dev_id, cluster_id, attr_id, cfg,
                )
            ))
        if tasks:
            await asyncio.gather(*tasks, return_exceptions=True)

    # ------------------------------------------------------------------ #
    # plugs: switching, scheduler, state polling
    # ------------------------------------------------------------------ #
    def _source(self, source_id: str) -> Source | None:
        return next((s for s in self.sources if s.source_id == source_id), None)

    async def _sleep_or_stop(self, seconds: float) -> bool:
        """Sleep; return True if the daemon is stopping."""
        try:
            await asyncio.wait_for(self._stop.wait(), timeout=seconds)
            return True
        except asyncio.TimeoutError:
            return False

    async def _switch_plug(self, plug: dict[str, Any], on: bool, attempts: int = 1) -> None:
        """Switch a plug, retrying up to `attempts` times. Raises on failure."""
        src = self._source(plug["source_id"])
        if src is None:
            raise RuntimeError(f"unknown source: {plug['source_id']}")
        last: Exception | None = None
        for attempt in range(1, attempts + 1):
            try:
                await src.set_switch(plug["device_id"], on)
                return
            except Exception as e:
                last = e
                if attempt < attempts:
                    await asyncio.sleep(SWITCH_RETRY_DELAY_S)
        raise RuntimeError(f"switching failed: {last!r}")

    def _spawn(self, coro) -> asyncio.Task:
        """Start a background task and keep a reference until it finishes."""
        task = asyncio.create_task(coro)
        self._bg_tasks.add(task)
        task.add_done_callback(self._bg_tasks.discard)
        return task

    def _cancel_pending_switch(self, plug_id: int) -> None:
        task = self._switch_tasks.pop(plug_id, None)
        if task is not None and not task.done():
            task.cancel()

    def _start_scheduled_switch(self, plug: dict[str, Any], on: bool, reason: str) -> None:
        """Switch a plug in the background, replacing any pending switch for it."""
        pid = plug["id"]
        self._cancel_pending_switch(pid)
        task = self._spawn(self._scheduled_switch(plug, on, reason))
        self._switch_tasks[pid] = task

        def _done(t: asyncio.Task) -> None:
            if self._switch_tasks.get(pid) is t:
                del self._switch_tasks[pid]

        task.add_done_callback(_done)

    async def _scheduled_switch(self, plug: dict[str, Any], on: bool, reason: str) -> None:
        log.info("[schedule] %s plug %r (%s)", "ON" if on else "OFF", plug["name"], reason)
        try:
            await self._switch_plug(plug, on, attempts=SWITCH_ATTEMPTS)
        except asyncio.CancelledError:
            log.info("[schedule] switch of plug %r superseded by a newer command", plug["name"])
            raise
        except Exception as e:
            log.warning("[schedule] could not switch plug %r: %s", plug["name"], e)

    def _enforce_plug_schedule(self, plug_id: int) -> None:
        """Apply a plug's schedule right now (after the user changed it)."""
        plug = self.db.get_plug(plug_id)
        if plug is None:
            self._sched_prev.pop(plug_id, None)
            return
        want = sched.desired_state(self.db.list_schedules(plug_id), datetime.now())
        self._sched_prev[plug_id] = want
        if want is not None:
            self._start_scheduled_switch(plug, want, "schedule changed")

    async def _scheduler(self) -> None:
        """Switch plugs when one of their schedule windows starts or ends.

        Edge-triggered: a command is only sent when the desired state changes
        between two ticks, so manual switching is kept until the next edge.
        On startup the current desired state is enforced once.
        """
        if await self._sleep_or_stop(SCHEDULER_STARTUP_DELAY_S):
            return
        first = True
        while not self._stop.is_set():
            now = datetime.now()
            by_plug: dict[int, list[dict[str, Any]]] = {}
            for s in self.db.list_schedules():
                by_plug.setdefault(s["plug_id"], []).append(s)
            plugs = self.db.list_plugs()
            for plug in plugs:
                pid = plug["id"]
                try:
                    want = sched.desired_state(by_plug.get(pid, []), now)
                except ValueError as e:  # corrupt row; don't kill the loop
                    log.warning("[schedule] bad schedule for plug %r: %s", plug["name"], e)
                    continue
                old = self._sched_prev.get(pid, _MISSING)
                self._sched_prev[pid] = want
                if want is None:
                    continue
                if first:
                    self._start_scheduled_switch(plug, want, "startup")
                elif old is not _MISSING and old != want:
                    reason = "window started" if want else "window ended"
                    self._start_scheduled_switch(plug, want, reason)
            known = {p["id"] for p in plugs}
            for pid in list(self._sched_prev):
                if pid not in known:
                    del self._sched_prev[pid]
            first = False
            if await self._sleep_or_stop(SCHEDULER_TICK_S):
                return

    async def _poll_switch_state(self) -> None:
        """Periodically read the on/off state of managed plugs.

        Catches changes made with the plug's own button when the device does
        not report them by itself.
        """
        while not await self._sleep_or_stop(SWITCH_POLL_S):
            for plug in self.db.list_plugs():
                src = self._source(plug["source_id"])
                if src is None:
                    continue
                try:
                    await src.read_switch(plug["device_id"])  # emits -> DB
                except Exception as e:
                    log.debug("could not read state of plug %r: %r", plug["name"], e)

    async def _handle_plug_command(self, cmd: str, msg: dict[str, Any]) -> dict[str, Any]:
        """Commands used by the website's Control view."""
        if cmd == "switch":
            plug = self.db.get_plug(int(msg.get("plug_id", 0)))
            if plug is None:
                return {"error": "unknown plug"}
            on = bool(msg.get("on"))
            # A manual switch wins over a scheduled switch still retrying.
            self._cancel_pending_switch(plug["id"])
            await self._switch_plug(plug, on)
            return {"ok": True, "message": f"{plug['name']} {'on' if on else 'off'}"}

        if cmd == "plug_add":
            source_id = str(msg.get("source_id", ""))
            device_id = str(msg.get("device_id", ""))
            name = str(msg.get("name", "")).strip()[:64]
            if self._source(source_id) is None:
                return {"error": f"unknown source: {source_id}"}
            known = {d["device_id"]: d for d in self.db.list_devices(source_id)}
            dev = known.get(device_id)
            if dev is None or not dev["switchable"]:
                return {"error": "device is not a switchable device"}
            plug_id = self.db.add_plug(source_id, device_id, name or dev["name"] or "Plug")
            return {"ok": True, "plug_id": plug_id}

        if cmd == "plug_remove":
            plug_id = int(msg.get("plug_id", 0))
            self.db.remove_plug(plug_id)
            self._sched_prev.pop(plug_id, None)
            self._cancel_pending_switch(plug_id)
            return {"ok": True}

        if cmd == "plug_rename":
            name = str(msg.get("name", "")).strip()[:64]
            if not name:
                return {"error": "name must not be empty"}
            self.db.rename_plug(int(msg.get("plug_id", 0)), name)
            return {"ok": True}

        if cmd in ("schedule_add", "schedule_update"):
            on_time = str(msg.get("on_time", ""))
            off_time = str(msg.get("off_time", ""))
            enabled = bool(msg.get("enabled", True))
            try:
                days = sched.validate(on_time, off_time, msg.get("days", sched.ALL_DAYS))
            except ValueError as e:
                return {"error": str(e)}
            if cmd == "schedule_add":
                plug_id = int(msg.get("plug_id", 0))
                if self.db.get_plug(plug_id) is None:
                    return {"error": "unknown plug"}
                sid = self.db.add_schedule(plug_id, on_time, off_time, days, enabled)
            else:
                sid = int(msg.get("schedule_id", 0))
                existing = self.db.get_schedule(sid)
                if existing is None:
                    return {"error": "unknown schedule"}
                plug_id = existing["plug_id"]
                self.db.update_schedule(sid, on_time, off_time, days, enabled)
            self._enforce_plug_schedule(plug_id)
            return {"ok": True, "schedule_id": sid}

        if cmd == "schedule_delete":
            sid = int(msg.get("schedule_id", 0))
            existing = self.db.get_schedule(sid)
            if existing is None:
                return {"error": "unknown schedule"}
            self.db.delete_schedule(sid)
            self._enforce_plug_schedule(existing["plug_id"])
            return {"ok": True}

        return {"error": f"unknown command: {cmd}"}

    _PLUG_COMMANDS = frozenset({
        "switch", "plug_add", "plug_remove", "plug_rename",
        "schedule_add", "schedule_update", "schedule_delete",
    })

    # ------------------------------------------------------------------ #
    # command server (Unix socket)
    # ------------------------------------------------------------------ #
    async def _command_server(self) -> None:
        """Handle JSON commands over a Unix socket.

        Protocol: one JSON object per line.
        Commands:
          {"cmd": "permit_join", "source_id": "dongle1", "time_s": 60}
              (omit source_id to open the join window on every source)
          {"cmd": "status"}
          {"cmd": "switch", "plug_id": 1, "on": true}
          {"cmd": "plug_add", "source_id": ..., "device_id": ..., "name": ...}
          {"cmd": "plug_remove" | "plug_rename", "plug_id": 1, ["name": ...]}
          {"cmd": "schedule_add", "plug_id": 1, "on_time": "08:00",
           "off_time": "20:00", "days": 127, "enabled": true}
          {"cmd": "schedule_update", "schedule_id": 1, ...same fields...}
          {"cmd": "schedule_delete", "schedule_id": 1}
        Response: one JSON object per line.
        """
        # Remove stale socket file
        try:
            self._socket_path.unlink()
        except FileNotFoundError:
            pass

        server = await asyncio.start_unix_server(self._handle_command, path=str(self._socket_path))
        # Let members of the daemon's group (CLI users, the web server) connect.
        try:
            os.chmod(self._socket_path, 0o660)
        except OSError:  # pragma: no cover - best effort
            log.warning("Could not chmod %s", self._socket_path)
        log.info("Command server listening on %s", self._socket_path)
        async with server:
            await server.serve_forever()

    async def _handle_command(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
        try:
            while True:
                line = await reader.readline()
                if not line:
                    break
                try:
                    msg = json.loads(line)
                except json.JSONDecodeError:
                    writer.write(json.dumps({"error": "invalid JSON"}).encode() + b"\n")
                    continue

                cmd = msg.get("cmd")
                if cmd == "permit_join" and not msg.get("source_id"):
                    time_s = int(msg.get("time_s", 60))
                    errors = []
                    for src in self.sources:
                        try:
                            await src.permit_join(time_s)
                        except Exception as e:
                            errors.append(f"{src.source_id}: {e}")
                    if errors:
                        writer.write(json.dumps({"error": "; ".join(errors)}).encode() + b"\n")
                    else:
                        writer.write(json.dumps({"ok": True, "message": f"permit join {time_s}s on all sources"}).encode() + b"\n")
                elif cmd == "permit_join":
                    source_id = msg.get("source_id")
                    time_s = int(msg.get("time_s", 60))
                    src = next((s for s in self.sources if s.source_id == source_id), None)
                    if src is None:
                        writer.write(json.dumps({"error": f"unknown source: {source_id}"}).encode() + b"\n")
                    else:
                        try:
                            await src.permit_join(time_s)
                            writer.write(json.dumps({"ok": True, "message": f"permit join {time_s}s on {source_id}"}).encode() + b"\n")
                        except Exception as e:
                            writer.write(json.dumps({"error": str(e)}).encode() + b"\n")
                elif cmd == "remove_device":
                    source_id = msg.get("source_id")
                    device_id = msg.get("device_id")
                    src = next((s for s in self.sources if s.source_id == source_id), None)
                    if src is None:
                        writer.write(json.dumps({"error": f"unknown source: {source_id}"}).encode() + b"\n")
                    else:
                        try:
                            await src.remove_device(device_id)
                            writer.write(json.dumps({"ok": True, "message": f"removing {device_id} from {source_id}"}).encode() + b"\n")
                        except Exception as e:
                            writer.write(json.dumps({"error": str(e)}).encode() + b"\n")
                elif cmd == "configure_reporting":
                    source_id = msg.get("source_id")
                    device_id = msg.get("device_id")
                    cluster_id = int(msg.get("cluster_id", 0))
                    attr_id = int(msg.get("attr_id", 0))
                    min_interval = int(msg.get("min_interval", 30))
                    max_interval = int(msg.get("max_interval", 60))
                    reportable_change = msg.get("reportable_change")
                    reportable_change = int(reportable_change) if reportable_change is not None else None
                    src = next((s for s in self.sources if s.source_id == source_id), None)
                    if src is None:
                        writer.write(json.dumps({"error": f"unknown source: {source_id}"}).encode() + b"\n")
                    else:
                        try:
                            message = await src.configure_reporting(
                                device_id, cluster_id, attr_id,
                                min_interval, max_interval, reportable_change,
                            )
                            self.db.set_reporting_config(
                                source_id, device_id, cluster_id, attr_id,
                                min_interval, max_interval, reportable_change,
                            )
                            writer.write(json.dumps({"ok": True, "message": message}).encode() + b"\n")
                        except Exception as e:
                            log.exception("configure_reporting failed")
                            writer.write(json.dumps({"error": repr(e)}).encode() + b"\n")
                elif cmd in self._PLUG_COMMANDS:
                    try:
                        resp = await self._handle_plug_command(cmd, msg)
                    except Exception as e:
                        log.warning("%s failed: %r", cmd, e)
                        resp = {"error": str(e)}
                    writer.write(json.dumps(resp).encode() + b"\n")
                elif cmd == "status":
                    statuses = self.db.get_source_status()
                    writer.write(json.dumps({"ok": True, "sources": statuses}).encode() + b"\n")
                else:
                    writer.write(json.dumps({"error": f"unknown command: {cmd}"}).encode() + b"\n")
                await writer.drain()
        except (asyncio.IncompleteReadError, ConnectionResetError):
            pass
        finally:
            writer.close()

    # ------------------------------------------------------------------ #
    # lifecycle
    # ------------------------------------------------------------------ #
    async def run(self) -> None:
        loop = asyncio.get_running_loop()
        for sig in (signal.SIGINT, signal.SIGTERM):
            try:
                loop.add_signal_handler(sig, self._stop.set)
            except NotImplementedError:  # pragma: no cover - non-POSIX
                pass

        log.info("Starting %d source(s): %s", len(self.sources), [s.source_id for s in self.sources])
        started: list[Source] = []
        start_failed = False
        for src in self.sources:
            try:
                await src.start()
                self.db.set_source_status(src.source_id, "ok")
                started.append(src)
            except Exception as e:
                log.exception("Failed to start source %s", src.source_id)
                self.db.set_source_status(src.source_id, "error", str(e))
                start_failed = True

        # Fail fast: if any source could not start (e.g. dongle missing or
        # unreadable), stop the ones that did start and exit non-zero so
        # systemd marks the service as failed instead of running broken.
        if start_failed:
            log.error("One or more sources failed to start; exiting.")
            for src in started:
                try:
                    await src.stop()
                except Exception:  # pragma: no cover - best effort
                    log.exception("Error stopping source %s", src.source_id)
            self.db.close()
            raise SystemExit(1)

        refresh = asyncio.create_task(self._refresh_monitored())
        cmd_server = asyncio.create_task(self._command_server())
        reapply = asyncio.create_task(self._reapply_reporting_configs())
        scheduler = asyncio.create_task(self._scheduler())
        poll = asyncio.create_task(self._poll_switch_state())
        try:
            await self._stop.wait()
        finally:
            refresh.cancel()
            cmd_server.cancel()
            reapply.cancel()
            scheduler.cancel()
            poll.cancel()
            for task in list(self._bg_tasks):
                task.cancel()
            if self._bg_tasks:
                await asyncio.gather(*self._bg_tasks, return_exceptions=True)
            for src in self.sources:
                try:
                    await src.stop()
                except Exception:  # pragma: no cover - best effort
                    log.exception("Error stopping source %s", src.source_id)
            self.db.close()
            # Clean up socket file
            try:
                self._socket_path.unlink()
            except FileNotFoundError:
                pass
            log.info("Daemon stopped.")

        # Exit non-zero if a source lost its hardware connection (e.g. dongle
        # unplugged) so systemd restarts (rate-limited) and the fail-fast
        # start check re-runs.
        if self._connection_lost:
            raise SystemExit(1)


def main() -> None:
    import argparse

    parser = argparse.ArgumentParser(description="Zigbee daemon service")
    parser.add_argument("-c", "--config", default="config.yaml", help="Path to config file")
    parser.add_argument("-v", "--verbose", action="store_true", help="Enable debug logging")
    args = parser.parse_args()

    logging.basicConfig(
        level=logging.DEBUG if args.verbose else logging.INFO,
        format="%(asctime)s %(levelname)-7s %(name)s: %(message)s",
    )

    from .config import load_config

    config = load_config(args.config)
    service = Service(config)
    try:
        asyncio.run(service.run())
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
