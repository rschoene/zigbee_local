<?php
/**
 * JSON API for the Control view (smart plugs + schedules).
 *
 * GET  ?action=state
 *   -> { daemon: bool, plugs: [...], candidates: [{idx, name, seen}] }
 *
 * POST (JSON body, must carry the session's CSRF token as "csrf"):
 *   {action: "switch",          plug, on}
 *   {action: "add_plug",        candidate, name}
 *   {action: "rename_plug",     plug, name}
 *   {action: "remove_plug",     plug}
 *   {action: "add_schedule",    plug, on_time, off_time, days, enabled}
 *   {action: "update_schedule", schedule, on_time, off_time, days, enabled}
 *   {action: "delete_schedule", schedule}
 *   {action: "permit_join",     seconds}
 *
 * Reads come straight from the SQLite DB (read-only); every change goes
 * through the daemon's Unix socket, so the daemon stays the only writer.
 * Device UIDs / source ids never reach the browser: plugs are referred to by
 * their plug id, not-yet-added devices by an index kept in the session.
 */

session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/lib.php';

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if (!isset($_SESSION['user'])) {
    respond(['error' => 'unauthorized'], 401);
}
$config = load_config();
$user = $_SESSION['user'];
if (!user_can_control($config, $user)) {
    respond(['error' => 'forbidden'], 403);
}
$debug = $config['debug'] ?? false;

// Metrics that hold a plug's current power draw (first match wins).
const POWER_METRICS = ['active_power', 'power', 'total_active_power'];
// Only show a power reading if it is at most this old.
const POWER_MAX_AGE_S = 900;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['action'] ?? '') !== 'state') {
        respond(['error' => 'unknown action'], 400);
    }
    try {
        $db = open_db($config);

        $plugs = $db->query(
            "SELECT p.id, p.name, p.source_id, p.device_id,
                    s.is_on, s.updated_at AS state_at, d.left_at
             FROM plugs p
             LEFT JOIN switch_state s ON s.source_id = p.source_id AND s.device_id = p.device_id
             LEFT JOIN devices d      ON d.source_id = p.source_id AND d.device_id = p.device_id
             ORDER BY p.name COLLATE NOCASE, p.id"
        )->fetchAll();

        $schedules = [];
        foreach ($db->query(
            "SELECT id, plug_id, on_time, off_time, days, enabled FROM schedules ORDER BY on_time, id"
        ) as $s) {
            $schedules[(int)$s['plug_id']][] = [
                'id'       => (int)$s['id'],
                'on_time'  => $s['on_time'],
                'off_time' => $s['off_time'],
                'days'     => (int)$s['days'],
                'enabled'  => (bool)$s['enabled'],
            ];
        }

        $in = implode(',', array_fill(0, count(POWER_METRICS), '?'));
        $powerStmt = $db->prepare(
            "SELECT m.metric, m.unit, r.value, r.ts
             FROM metrics m JOIN readings r ON r.metric_id = m.id
             WHERE m.source_id = ? AND m.device_id = ? AND m.metric IN ($in)
             ORDER BY r.id DESC LIMIT 1"
        );

        $outPlugs = [];
        foreach ($plugs as $p) {
            $power = null;
            $powerStmt->execute(array_merge([$p['source_id'], $p['device_id']], POWER_METRICS));
            $row = $powerStmt->fetch();
            if ($row && $row['value'] !== null && time() - strtotime($row['ts']) <= POWER_MAX_AGE_S) {
                $power = ['value' => (float)$row['value'], 'unit' => $row['unit'] ?? 'W'];
            }
            $outPlugs[] = [
                'id'        => (int)$p['id'],
                'name'      => $p['name'],
                'is_on'     => $p['is_on'] === null ? null : (bool)$p['is_on'],
                'state_at'  => $p['state_at'],
                'online'    => $p['left_at'] === null,
                'power'     => $power,
                'schedules' => $schedules[(int)$p['id']] ?? [],
            ];
        }

        // Switchable devices on the network that are not managed yet.
        $cands = $db->query(
            "SELECT d.source_id, d.device_id, d.name, d.first_seen
             FROM devices d
             WHERE d.switchable = 1 AND d.left_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM plugs p
                               WHERE p.source_id = d.source_id AND p.device_id = d.device_id)
             ORDER BY d.first_seen DESC"
        )->fetchAll();
    } catch (Throwable $e) {
        $msg = 'Database error';
        if (str_contains($e->getMessage(), 'no such')) {
            $msg = 'Database has no plug tables yet: please update and restart the daemon';
        }
        respond(['error' => $debug ? "$msg: " . $e->getMessage() : $msg], 500);
    }

    $_SESSION['plug_candidates'] = array_map(fn($c) => [$c['source_id'], $c['device_id']], $cands);
    session_write_close();

    $outCands = [];
    foreach ($cands as $i => $c) {
        $outCands[] = ['idx' => $i, 'name' => $c['name'] ?: 'Unknown device', 'seen' => $c['first_seen']];
    }

    respond([
        'daemon'     => file_exists(daemon_socket_path($config)),
        'plugs'      => $outPlugs,
        'candidates' => $outCands,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'method not allowed'], 405);
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in) || !hash_equals(csrf_token(), (string)($in['csrf'] ?? ''))) {
    respond(['error' => 'invalid request'], 403);
}
$candidates = $_SESSION['plug_candidates'] ?? [];
// Release the session lock: switching can take a few seconds.
session_write_close();

$scheduleFields = fn(array $in) => [
    'on_time'  => (string)($in['on_time'] ?? ''),
    'off_time' => (string)($in['off_time'] ?? ''),
    'days'     => (int)($in['days'] ?? 0),
    'enabled'  => (bool)($in['enabled'] ?? true),
];

switch ($in['action'] ?? '') {
    case 'switch':
        $msg = ['cmd' => 'switch', 'plug_id' => (int)($in['plug'] ?? 0), 'on' => (bool)($in['on'] ?? false)];
        break;
    case 'add_plug':
        $idx = (int)($in['candidate'] ?? -1);
        if (!isset($candidates[$idx])) {
            respond(['error' => 'Device list is outdated, please reload'], 400);
        }
        [$sourceId, $deviceId] = $candidates[$idx];
        $msg = ['cmd' => 'plug_add', 'source_id' => $sourceId, 'device_id' => $deviceId,
                'name' => trim((string)($in['name'] ?? ''))];
        break;
    case 'rename_plug':
        $msg = ['cmd' => 'plug_rename', 'plug_id' => (int)($in['plug'] ?? 0), 'name' => trim((string)($in['name'] ?? ''))];
        break;
    case 'remove_plug':
        $msg = ['cmd' => 'plug_remove', 'plug_id' => (int)($in['plug'] ?? 0)];
        break;
    case 'add_schedule':
        $msg = ['cmd' => 'schedule_add', 'plug_id' => (int)($in['plug'] ?? 0)] + $scheduleFields($in);
        break;
    case 'update_schedule':
        $msg = ['cmd' => 'schedule_update', 'schedule_id' => (int)($in['schedule'] ?? 0)] + $scheduleFields($in);
        break;
    case 'delete_schedule':
        $msg = ['cmd' => 'schedule_delete', 'schedule_id' => (int)($in['schedule'] ?? 0)];
        break;
    case 'permit_join':
        $msg = ['cmd' => 'permit_join', 'time_s' => max(10, min(254, (int)($in['seconds'] ?? 60)))];
        break;
    default:
        respond(['error' => 'unknown action'], 400);
}

$resp = daemon_command($config, $msg);
if (isset($resp['error'])) {
    // Errors may quote an IEEE address; keep device UIDs out of the browser.
    $err = preg_replace('/\b([0-9a-f]{2}:){7}[0-9a-f]{2}\b/i', 'device', (string)$resp['error']);
    respond(['error' => $err], 502);
}
// Don't pass anything else from the daemon through (it may name devices).
respond(['ok' => true]);
