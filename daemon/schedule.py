"""Pure helpers for plug on/off schedules (no I/O, easy to test).

A schedule is a recurring window ``on_time`` -> ``off_time`` (``"HH:MM"``, in
the daemon's local time) on a set of weekdays. ``days`` is a bitmask with
bit 0 = Monday ... bit 6 = Sunday and refers to the day the window *starts*.
If ``off_time`` is earlier than ``on_time`` the window spans midnight, e.g.
``22:00 -> 06:00`` on Friday runs from Friday 22:00 to Saturday 06:00.

The scheduler is edge-triggered: it only sends a command when the desired
state of a plug changes between two ticks (a window starts or ends). Manual
switching in between is therefore respected until the next edge.
"""

from __future__ import annotations

import re
from datetime import datetime, timedelta
from typing import Any, Iterable

ALL_DAYS = 0b1111111
_TIME_RE = re.compile(r"^([01]\d|2[0-3]):([0-5]\d)$")


def parse_hhmm(value: str) -> int:
    """Parse ``"HH:MM"`` to minutes since midnight; raises ValueError."""
    m = _TIME_RE.match(str(value or ""))
    if not m:
        raise ValueError(f"invalid time {value!r} (expected HH:MM)")
    return int(m.group(1)) * 60 + int(m.group(2))


def validate(on_time: str, off_time: str, days: Any) -> int:
    """Validate a schedule's fields; returns ``days`` as int. Raises ValueError."""
    on_m = parse_hhmm(on_time)
    off_m = parse_hhmm(off_time)
    if on_m == off_m:
        raise ValueError("on and off time must differ")
    try:
        days_i = int(days)
    except (TypeError, ValueError):
        raise ValueError(f"invalid days {days!r}") from None
    if not 1 <= days_i <= ALL_DAYS:
        raise ValueError("select at least one weekday")
    return days_i


def in_window(schedule: dict[str, Any], now: datetime) -> bool:
    """True if ``now`` (naive local time) falls inside the schedule's window."""
    if not schedule.get("enabled", 1):
        return False
    on_m = parse_hhmm(schedule["on_time"])
    off_m = parse_hhmm(schedule["off_time"])
    duration = (off_m - on_m) % (24 * 60)
    days = int(schedule.get("days", ALL_DAYS))
    # A window that started yesterday may still be running (spans midnight).
    for back in (0, 1):
        day = (now - timedelta(days=back)).replace(hour=0, minute=0, second=0, microsecond=0)
        if not days & (1 << day.weekday()):
            continue
        start = day + timedelta(minutes=on_m)
        end = start + timedelta(minutes=duration)
        if start <= now < end:
            return True
    return False


def desired_state(schedules: Iterable[dict[str, Any]], now: datetime) -> bool | None:
    """Desired on/off state from a plug's schedules.

    Returns None if the plug has no enabled schedule (the scheduler then
    leaves it alone), otherwise True if any window is active.
    """
    active = [s for s in schedules if s.get("enabled", 1)]
    if not active:
        return None
    return any(in_window(s, now) for s in active)
