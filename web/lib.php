<?php
/**
 * Shared helpers for the Control view (control.php / control_api.php).
 */

function load_config(): array
{
    return require __DIR__ . '/config.php';
}

/** True if the user may use the Control view (switch plugs, edit schedules). */
function user_can_control(array $config, string $user): bool
{
    return !empty($config['users'][$user]['control']);
}

/** Open the SQLite DB read-only. Throws on failure. */
function open_db(array $config): PDO
{
    $dbPath = $config['database'];
    if (!file_exists($dbPath)) {
        throw new RuntimeException("database not found: $dbPath");
    }
    // Truly read-only (PHP 8.1+): the daemon is the only writer, even though
    // the web server user is in the daemon's group and could write the file.
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $db;
}

/** Path of the daemon's Unix command socket. */
function daemon_socket_path(array $config): string
{
    return $config['socket'] ?? (dirname($config['database']) . '/daemon.sock');
}

/**
 * Send one JSON command to the daemon and return its JSON reply.
 * Never throws: connection problems come back as ['error' => ...].
 */
function daemon_command(array $config, array $msg, int $timeout = 20): array
{
    $path = daemon_socket_path($config);
    $fp = @stream_socket_client('unix://' . $path, $errno, $errstr, 3);
    if (!$fp) {
        $detail = ($config['debug'] ?? false) ? " ($path: $errstr)" : '';
        return ['error' => 'Daemon not reachable' . $detail];
    }
    stream_set_timeout($fp, $timeout);
    fwrite($fp, json_encode($msg) . "\n");
    $line = fgets($fp);
    $meta = stream_get_meta_data($fp);
    fclose($fp);
    if ($line === false) {
        return ['error' => $meta['timed_out'] ? 'Daemon did not answer in time' : 'No answer from daemon'];
    }
    $resp = json_decode($line, true);
    return is_array($resp) ? $resp : ['error' => 'Invalid answer from daemon'];
}

/** Per-session CSRF token for state-changing requests. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

/** Header navigation shared by chart.php and control.php. */
function render_header(array $config, string $user, string $active): void
{
    $tabs = ['chart' => ['chart.php', 'Charts']];
    if (user_can_control($config, $user)) {
        $tabs['control'] = ['control.php', 'Control'];
    }
    echo '<header><div class="header-left"><h1>Zigbee Monitor</h1>';
    if (count($tabs) > 1) {
        echo '<nav class="tabs">';
        foreach ($tabs as $key => [$href, $label]) {
            $cls = $key === $active ? ' class="active"' : '';
            echo '<a href="' . $href . '"' . $cls . '>' . $label . '</a>';
        }
        echo '</nav>';
    }
    echo '</div><div class="header-right">';
    echo '<span class="user-label">' . htmlspecialchars($user) . '</span>';
    echo '<a href="logout.php" class="btn btn-sm">Log out</a>';
    echo '</div></header>';
}
