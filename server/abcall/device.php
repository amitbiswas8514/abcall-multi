<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'ping') {
    $device = call_require_device();
    $pdo = call_db();
    $now = time();

    $battery = null;
    if (isset($_POST['battery']) && $_POST['battery'] !== '') {
        $b = filter_var($_POST['battery'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        if ($b !== false) {
            $battery = $b;
        }
    }
    $appVersion = trim((string) ($_POST['app_version'] ?? ''));
    $appVersion = $appVersion !== '' ? substr(preg_replace('/[^A-Za-z0-9._+-]/', '', $appVersion) ?? '', 0, 32) : null;

    $callState = strtolower(trim((string) ($_POST['call_state'] ?? 'idle')));
    if (! in_array($callState, ['idle', 'dialing', 'ringing', 'active'], true)) {
        $callState = 'idle';
    }
    $callPhone = trim((string) ($_POST['call_phone'] ?? ''));
    $callPhone = ($callState !== 'idle' && $callPhone !== '') ? substr($callPhone, 0, 32) : null;

    $pdo->prepare(
        'UPDATE devices
         SET last_seen = ?,
             battery_level = COALESCE(?, battery_level),
             app_version = COALESCE(?, app_version),
             current_call_state = ?,
             current_call_phone = ?
         WHERE id = ? AND active = 1'
    )->execute([$now, $battery, $appVersion, $callState, $callPhone, $device['id']]);

    call_json(['online' => true, 'server_time' => $now]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    call_json(['error' => 'Method not allowed.'], 405);
}

call_require_admin();
$now = time();
$devices = call_db()->query(
    "SELECT d.id, d.label, d.device_id, d.active, d.last_seen, d.battery_level, d.app_version,
            d.current_call_state, d.current_call_phone,
            SUM(CASE WHEN c.status = 'queued' THEN 1 ELSE 0 END) AS queued_count,
            SUM(CASE WHEN c.status = 'ended' THEN 1 ELSE 0 END) AS ended_count,
            SUM(CASE WHEN c.status = 'failed' THEN 1 ELSE 0 END) AS failed_count
     FROM devices d
     LEFT JOIN calls c ON c.target_device_id = d.id
     GROUP BY d.id
     ORDER BY d.created_at DESC"
)->fetchAll();

foreach ($devices as &$d) {
    $d['online'] = (bool) ($d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 25);
}
call_json($devices);
