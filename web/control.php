<?php
session_start();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/lib.php';
$config = load_config();
$user = $_SESSION['user'];
if (!user_can_control($config, $user)) {
    header('Location: chart.php');
    exit;
}
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Control – Zigbee Monitor</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<?php render_header($config, $user, 'control'); ?>

<main>
    <div id="banner" class="banner" hidden></div>

    <section>
        <div class="section-head">
            <h2>Plugs</h2>
        </div>
        <div id="plugs" class="plug-grid"></div>
        <p id="no-plugs" class="muted" hidden>No plugs yet. Add one below.</p>
    </section>

    <section class="add-section">
        <div class="section-head">
            <h2>Add a plug</h2>
            <button id="btn-pair" class="btn btn-sm">Start pairing (60 s)</button>
        </div>
        <p class="muted">
            New plugs: click <em>Start pairing</em>, then put the plug into pairing mode
            (usually: hold its button for ~5 s until the LED blinks). After a few seconds
            it shows up in this list.
        </p>
        <div id="candidates"></div>
    </section>
</main>

<script>
const CSRF = <?= json_encode($csrf) ?>;
const DAY_LABELS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];  // bit 0 = Monday
const REFRESH_MS = 10000;

let state = { plugs: [], candidates: [] };
let structureKey = '';

// ------------------------------------------------------------------ helpers
const esc = s => String(s ?? '').replace(/[&<>"']/g,
    c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

function showBanner(msg, kind = 'error') {
    const b = document.getElementById('banner');
    if (!msg) { b.hidden = true; return; }
    b.textContent = msg;
    b.className = 'banner banner-' + kind;
    b.hidden = false;
}

async function api(action, data = {}) {
    const res = await fetch('control_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action, csrf: CSRF, ...data }),
    });
    let json = {};
    try { json = await res.json(); } catch (e) { /* ignore */ }
    if (!res.ok || json.error) throw new Error(json.error || `HTTP ${res.status}`);
    return json;
}

function minutes(hhmm) {
    const [h, m] = hhmm.split(':').map(Number);
    return h * 60 + m;
}

function daysText(mask) {
    if (mask === 127) return 'daily';
    if (mask === 31) return 'Mon–Fri';
    if (mask === 96) return 'Sat–Sun';
    return DAY_LABELS.filter((_, i) => mask & (1 << i)).join(' ');
}

// Next on/off event across a plug's enabled schedules (browser local time,
// which is normally the same as the Raspberry Pi's).
function nextEvent(schedules) {
    const now = new Date();
    let best = null;
    for (const s of schedules) {
        if (!s.enabled) continue;
        const onM = minutes(s.on_time);
        const dur = (minutes(s.off_time) - onM + 1440) % 1440;
        for (let d = -1; d <= 7; d++) {
            const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + d);
            const wd = (day.getDay() + 6) % 7;  // JS: 0 = Sunday -> 6
            if (!(s.days & (1 << wd))) continue;
            // Wall-clock arithmetic (like the daemon), so DST days are right.
            const y = day.getFullYear(), mo = day.getMonth(), dd = day.getDate();
            const start = new Date(y, mo, dd, 0, onM);
            const end = new Date(y, mo, dd, 0, onM + dur);
            for (const [t, on] of [[start, true], [end, false]]) {
                if (t > now && (!best || t < best.t)) best = { t, on };
            }
        }
    }
    return best;
}

function fmtEvent(ev) {
    const now = new Date();
    const sameDay = ev.t.toDateString() === now.toDateString();
    const tomorrow = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1).toDateString() === ev.t.toDateString();
    const time = ev.t.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const day = sameDay ? 'today' : tomorrow ? 'tomorrow' : ev.t.toLocaleDateString([], { weekday: 'long' });
    return `Next: ${ev.on ? 'on' : 'off'} ${day} at ${time}`;
}

// ------------------------------------------------------------------ rendering
function scheduleRow(plugId, s) {
    const id = s ? s.id : '';
    const on = s ? s.on_time : '08:00';
    const off = s ? s.off_time : '20:00';
    const days = s ? s.days : 127;
    const enabled = s ? s.enabled : true;
    const chips = DAY_LABELS.map((l, i) => `
        <label class="day-chip"><input type="checkbox" data-day="${i}" ${days & (1 << i) ? 'checked' : ''}><span>${l}</span></label>`).join('');
    return `
    <div class="schedule-row ${s ? '' : 'dirty is-new'}" data-plug="${plugId}" data-schedule="${id}">
        <label class="sched-enabled" title="Timer active"><input type="checkbox" class="f-enabled" ${enabled ? 'checked' : ''}></label>
        <input type="time" class="f-on" value="${esc(on)}" required>
        <span class="arrow">→</span>
        <input type="time" class="f-off" value="${esc(off)}" required>
        <div class="days">${chips}</div>
        <div class="row-actions">
            <button class="btn btn-sm btn-save">Save</button>
            <button class="btn btn-sm btn-ghost btn-del" title="Delete timer">✕</button>
        </div>
    </div>`;
}

function plugCard(p) {
    const stateCls = p.is_on === null ? 'unknown' : p.is_on ? 'on' : 'off';
    const stateTxt = p.is_on === null ? 'unknown' : p.is_on ? 'On' : 'Off';
    return `
    <div class="plug-card ${p.online ? '' : 'offline'}" data-plug="${p.id}">
        <div class="plug-head">
            <div class="plug-title">
                <h3 class="plug-name">${esc(p.name)}</h3>
                <div class="plug-meta">
                    <span class="badge badge-${stateCls} f-state">${stateTxt}</span>
                    <span class="f-power muted"></span>
                    ${p.online ? '' : '<span class="badge badge-warn">offline</span>'}
                </div>
            </div>
            <div class="plug-switch">
                <button class="btn btn-on">On</button>
                <button class="btn btn-off">Off</button>
            </div>
        </div>
        <div class="schedules">
            <div class="schedules-head">
                <span>Timers</span>
                <span class="muted f-next"></span>
            </div>
            <div class="schedule-list">${p.schedules.map(s => scheduleRow(p.id, s)).join('')}</div>
            <button class="btn btn-sm btn-ghost btn-add-sched">+ Add timer</button>
        </div>
        <div class="plug-footer">
            <button class="btn btn-sm btn-ghost btn-rename">Rename</button>
            <button class="btn btn-sm btn-ghost btn-remove">Remove</button>
        </div>
    </div>`;
}

// Update the parts of a card that change without user input.
function updateLive(p) {
    const card = document.querySelector(`.plug-card[data-plug="${p.id}"]`);
    if (!card) return;
    const badge = card.querySelector('.f-state');
    const cls = p.is_on === null ? 'unknown' : p.is_on ? 'on' : 'off';
    badge.className = `badge badge-${cls} f-state`;
    badge.textContent = p.is_on === null ? 'unknown' : p.is_on ? 'On' : 'Off';
    card.querySelector('.btn-on').classList.toggle('active', p.is_on === true);
    card.querySelector('.btn-off').classList.toggle('active', p.is_on === false);
    card.querySelector('.f-power').textContent = p.power
        ? `${Math.round(p.power.value * 10) / 10} ${p.power.unit || 'W'}` : '';
    const ev = nextEvent(p.schedules);
    card.querySelector('.f-next').textContent = ev ? fmtEvent(ev) : '';
}

function hasPendingEdits() {
    return document.querySelector('.schedule-row.dirty, .plug-card .rename-form, .candidate input:focus, .candidate input.touched') !== null;
}

// Unsaved input on the page: dirty timer rows, open rename forms, typed
// candidate names. Captured before and restored after a full re-render.
function captureEdits() {
    const rows = [...document.querySelectorAll('.schedule-row.dirty')].map(row => ({
        plug: row.dataset.plug, schedule: row.dataset.schedule, data: rowData(row),
    }));
    const renames = [...document.querySelectorAll('.rename-form')].map(f => ({
        plug: f.closest('.plug-card').dataset.plug, value: f.querySelector('.f-rename').value,
    }));
    const names = [...document.querySelectorAll('.candidate .f-name.touched')].map(i => ({
        token: i.closest('.candidate').dataset.token, value: i.value,
    }));
    return { rows, renames, names };
}

function setRowData(row, d) {
    row.querySelector('.f-on').value = d.on_time;
    row.querySelector('.f-off').value = d.off_time;
    row.querySelector('.f-enabled').checked = d.enabled;
    row.querySelectorAll('[data-day]').forEach(cb => { cb.checked = !!(d.days & (1 << Number(cb.dataset.day))); });
    row.classList.add('dirty');
}

function restoreEdits(edits) {
    for (const r of edits.rows) {
        const card = document.querySelector(`.plug-card[data-plug="${r.plug}"]`);
        if (!card) continue;  // plug was removed
        let row = null;
        if (r.schedule) {
            row = card.querySelector(`.schedule-row[data-schedule="${r.schedule}"]`);
            if (!row) continue;  // timer was deleted
        } else {
            card.querySelector('.schedule-list').insertAdjacentHTML('beforeend', scheduleRow(Number(r.plug), null));
            row = card.querySelector('.schedule-list').lastElementChild;
        }
        setRowData(row, r.data);
    }
    for (const r of edits.renames) {
        const card = document.querySelector(`.plug-card[data-plug="${r.plug}"]`);
        if (!card) continue;
        openRename(card);
        card.querySelector('.f-rename').value = r.value;
    }
    for (const n of edits.names) {
        const row = [...document.querySelectorAll('.candidate')].find(c => c.dataset.token === n.token);
        if (!row) continue;
        const input = row.querySelector('.f-name');
        input.value = n.value;
        input.classList.add('touched');
    }
}

function render(force = false) {
    const key = JSON.stringify([
        state.plugs.map(p => [p.id, p.name, p.online, p.schedules]),
        state.candidates.map(c => [c.token, c.name]),
    ]);
    if (force || (key !== structureKey && !hasPendingEdits())) {
        structureKey = key;
        const edits = captureEdits();
        const plugsEl = document.getElementById('plugs');
        plugsEl.innerHTML = state.plugs.map(plugCard).join('');
        document.getElementById('no-plugs').hidden = state.plugs.length > 0;

        const candEl = document.getElementById('candidates');
        candEl.innerHTML = state.candidates.length
            ? state.candidates.map(c => `
                <div class="candidate" data-token="${esc(c.token)}">
                    <div>
                        <div>${esc(c.name)}</div>
                        <div class="muted small">first seen ${esc(new Date(c.seen).toLocaleString())}</div>
                    </div>
                    <input type="text" class="f-name" placeholder="Name, e.g. Garden lights" maxlength="64">
                    <button class="btn btn-sm btn-add-plug">Add</button>
                </div>`).join('')
            : '<p class="muted">No new switchable devices found.</p>';
        restoreEdits(edits);
    }
    state.plugs.forEach(updateLive);
}

async function refresh(force = false) {
    try {
        const res = await fetch('control_api.php?action=state');
        const json = await res.json();
        if (!res.ok || json.error) throw new Error(json.error || `HTTP ${res.status}`);
        state = json;
        showBanner(json.daemon ? '' : 'The Zigbee daemon is not running: switching and timers are unavailable.');
        render(force);
    } catch (e) {
        showBanner('Could not load plugs: ' + e.message);
    }
}

// ------------------------------------------------------------------ actions
function openRename(card) {
    const h = card.querySelector('.plug-name');
    h.insertAdjacentHTML('afterend', `
        <form class="rename-form">
            <input type="text" class="f-rename" maxlength="64" value="${esc(h.textContent)}" required>
            <button class="btn btn-sm" type="submit">Save</button>
            <button class="btn btn-sm btn-ghost btn-cancel" type="button">Cancel</button>
        </form>`);
    h.hidden = true;
}

function rowData(row) {
    let days = 0;
    row.querySelectorAll('[data-day]').forEach(cb => { if (cb.checked) days |= 1 << Number(cb.dataset.day); });
    return {
        on_time: row.querySelector('.f-on').value,
        off_time: row.querySelector('.f-off').value,
        enabled: row.querySelector('.f-enabled').checked,
        days,
    };
}

async function withBusy(btn, fn) {
    btn.disabled = true;
    try {
        await fn();
        showBanner('');
    } catch (e) {
        showBanner(e.message);
    } finally {
        btn.disabled = false;
    }
}

document.addEventListener('click', async ev => {
    const btn = ev.target.closest('button');
    if (!btn) return;
    const card = btn.closest('.plug-card');
    const plugId = card ? Number(card.dataset.plug) : null;

    if (btn.matches('.btn-on, .btn-off')) {
        const on = btn.matches('.btn-on');
        await withBusy(btn, async () => {
            await api('switch', { plug: plugId, on });
            const p = state.plugs.find(x => x.id === plugId);
            if (p) { p.is_on = on; updateLive(p); }
        });
    } else if (btn.matches('.btn-add-sched')) {
        card.querySelector('.schedule-list').insertAdjacentHTML('beforeend', scheduleRow(plugId, null));
    } else if (btn.matches('.btn-save')) {
        const row = btn.closest('.schedule-row');
        const d = rowData(row);
        if (!d.on_time || !d.off_time) return showBanner('Please enter an on and an off time.');
        if (d.on_time === d.off_time) return showBanner('On and off time must differ.');
        if (!d.days) return showBanner('Select at least one weekday.');
        await withBusy(btn, async () => {
            if (row.dataset.schedule) await api('update_schedule', { schedule: Number(row.dataset.schedule), ...d });
            else await api('add_schedule', { plug: plugId, ...d });
            row.classList.remove('dirty');
            await refresh(true);
        });
    } else if (btn.matches('.btn-del')) {
        const row = btn.closest('.schedule-row');
        if (!row.dataset.schedule) { row.remove(); return; }
        await withBusy(btn, async () => {
            await api('delete_schedule', { schedule: Number(row.dataset.schedule) });
            row.classList.remove('dirty');
            await refresh(true);
        });
    } else if (btn.matches('.btn-rename')) {
        if (card.querySelector('.rename-form')) return;
        openRename(card);
        card.querySelector('.f-rename').select();
    } else if (btn.matches('.btn-cancel')) {
        card.querySelector('.rename-form').remove();
        card.querySelector('.plug-name').hidden = false;
    } else if (btn.matches('.btn-remove')) {
        // Two-step confirm without a browser dialog.
        if (!btn.classList.contains('confirm')) {
            btn.classList.add('confirm');
            btn.textContent = 'Really remove? (timers are deleted)';
            setTimeout(() => { btn.classList.remove('confirm'); btn.textContent = 'Remove'; }, 4000);
            return;
        }
        await withBusy(btn, async () => {
            await api('remove_plug', { plug: plugId });
            await refresh(true);
        });
    } else if (btn.matches('.btn-add-plug')) {
        const row = btn.closest('.candidate');
        const input = row.querySelector('.f-name');
        const name = input.value.trim();
        await withBusy(btn, async () => {
            await api('add_plug', { candidate: row.dataset.token, name });
            input.classList.remove('touched');
            await refresh(true);
        });
    } else if (btn.id === 'btn-pair') {
        btn.disabled = true;
        try {
            await api('permit_join', { seconds: 60 });
            showBanner('');
            startPairCountdown(btn, 60);
        } catch (e) {
            showBanner(e.message);
            btn.disabled = false;
        }
    }
});

document.addEventListener('submit', async ev => {
    const form = ev.target.closest('.rename-form');
    if (!form) return;
    ev.preventDefault();
    const card = form.closest('.plug-card');
    const name = form.querySelector('.f-rename').value.trim();
    if (!name) return;
    await withBusy(form.querySelector('button[type=submit]'), async () => {
        await api('rename_plug', { plug: Number(card.dataset.plug), name });
        form.remove();
        await refresh(true);
    });
});

// Mark schedule rows with unsaved changes (shows the Save button and
// keeps the periodic refresh from overwriting the inputs).
document.addEventListener('input', ev => {
    const row = ev.target.closest('.schedule-row');
    if (row) row.classList.add('dirty');
    if (ev.target.matches('.candidate .f-name')) ev.target.classList.toggle('touched', ev.target.value !== '');
});

let pairTimer = null;
function startPairCountdown(btn, seconds) {
    clearInterval(pairTimer);
    let left = seconds;
    btn.disabled = true;
    const tick = () => {
        btn.textContent = `Pairing… ${left} s`;
        if (left % 5 === 0) refresh();  // new devices show up while pairing
        if (left-- <= 0) {
            clearInterval(pairTimer);
            btn.disabled = false;
            btn.textContent = 'Start pairing (60 s)';
        }
    };
    tick();
    pairTimer = setInterval(tick, 1000);
}

refresh(true);
setInterval(refresh, REFRESH_MS);
</script>
</body>
</html>
