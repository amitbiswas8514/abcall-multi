<?php
declare(strict_types=1);

/**
 * Programmatic REST API for ABCall Multi
 *
 * Auth: Authorization: Bearer <64-char-hex-api-key>
 *
 *   POST api.php?action=call     Queue a live call on a device
 *   POST api.php?action=hangup   Request hangup / cancel a call
 *   GET  api.php?action=status   Get live call status (?id=123)
 *   GET  api.php?action=calls    List recent calls (?device_id=1&status=active&limit=50)
 *   GET  api.php?action=devices  List devices with live call state & battery
 */

require_once __DIR__.'/common.php';

call_require_api_key();
$pdo = call_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));

if ($action === 'call') {
    if ($method !== 'POST') {
        call_json(['error' => 'Use POST.'], 405);
    }
    $body = call_read_json() ?: $_POST;
    $deviceId = filter_var($body['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $phone = trim((string) ($body['phone'] ?? ''));
    $speaker = ! empty($body['speaker']) ? 1 : 0;

    if ($deviceId === false) {
        call_json(['error' => 'Valid integer device_id is required.'], 400);
    }
    $chk = $pdo->prepare('SELECT id FROM devices WHERE id = ? AND active = 1');
    $chk->execute([$deviceId]);
    if (! $chk->fetch()) {
        call_json(['error' => 'Device not found or revoked.'], 404);
    }
    if (! call_valid_phone($phone)) {
        call_json(['error' => 'Invalid phone number format.'], 400);
    }

    $now = time();
    $pdo->prepare(
        "INSERT INTO calls (target_device_id, phone, speaker, status, created_at, updated_at)
         VALUES (?, ?, ?, 'queued', ?, ?)"
    )->execute([$deviceId, $phone, $speaker, $now, $now]);

    call_json([
        'ok' => true,
        'call' => [
            'id' => (int) $pdo->lastInsertId(),
            'device_id' => (int) $deviceId,
            'phone' => $phone,
            'speaker' => (bool) $speaker,
            'status' => 'queued',
            'created_at' => $now,
        ],
    ], 201);
}

if ($action === 'hangup') {
    if ($method !== 'POST') {
        call_json(['error' => 'Use POST.'], 405);
    }
    $body = call_read_json() ?: $_POST;
    $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        call_json(['error' => 'Valid integer id is required.'], 400);
    }
    $now = time();
    $cancel = $pdo->prepare("UPDATE calls SET status = 'cancelled', ended_at = ?, updated_at = ? WHERE id = ? AND status = 'queued'");
    $cancel->execute([$now, $now, $id]);
    if ($cancel->rowCount() === 1) {
        call_json(['ok' => true, 'id' => (int) $id, 'status' => 'cancelled']);
    }
    $req = $pdo->prepare(
        "UPDATE calls SET hangup_requested = 1, status = 'ending', updated_at = ?
         WHERE id = ? AND status IN ('dialing','ringing','active','ending')"
    );
    $req->execute([$now, $id]);
    if ($req->rowCount() === 1) {
        call_json(['ok' => true, 'id' => (int) $id, 'status' => 'ending']);
    }
    call_json(['error' => 'Call not found or already finished.'], 409);
}

if ($action === 'status') {
    if ($method !== 'GET') {
        call_json(['error' => 'Use GET.'], 405);
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        call_json(['error' => 'Valid integer id query parameter is required.'], 400);
    }
    $stmt = $pdo->prepare(
        'SELECT id, target_device_id AS device_id, phone, speaker, status, duration_sec, error_message, started_at, ended_at, created_at, updated_at
         FROM calls WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (! $row) {
        call_json(['error' => 'Call not found.'], 404);
    }
    $row['id'] = (int) $row['id'];
    $row['device_id'] = (int) $row['device_id'];
    $row['speaker'] = (bool) $row['speaker'];
    $row['duration_sec'] = (int) $row['duration_sec'];
    call_json(['ok' => true, 'call' => $row]);
}

if ($action === 'calls') {
    if ($method !== 'GET') {
        call_json(['error' => 'Use GET.'], 405);
    }
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]) ?: 50;
    $where = [];
    $params = [];
    if (! empty($_GET['device_id'])) {
        $did = filter_var($_GET['device_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($did === false) {
            call_json(['error' => 'Invalid device_id.'], 400);
        }
        $where[] = 'target_device_id = ?';
        $params[] = $did;
    }
    if (! empty($_GET['status'])) {
        $st = (string) $_GET['status'];
        if (! in_array($st, ['queued', 'dialing', 'ringing', 'active', 'ending', 'ended', 'failed', 'cancelled'], true)) {
            call_json(['error' => 'Invalid status.'], 400);
        }
        $where[] = 'status = ?';
        $params[] = $st;
    }
    $sql = 'SELECT id, target_device_id AS device_id, phone, speaker, status, duration_sec, error_message, started_at, ended_at, created_at FROM calls';
    if ($where) {
        $sql .= ' WHERE '.implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id DESC LIMIT ?';
    $params[] = $limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['device_id'] = (int) $r['device_id'];
        $r['speaker'] = (bool) $r['speaker'];
        $r['duration_sec'] = (int) $r['duration_sec'];
    }
    call_json(['ok' => true, 'count' => count($rows), 'calls' => $rows]);
}

if ($action === 'devices') {
    if ($method !== 'GET') {
        call_json(['error' => 'Use GET.'], 405);
    }
    $now = time();
    $rows = $pdo->query(
        'SELECT id, label, active, last_seen, battery_level, app_version, current_call_state, current_call_phone, created_at
         FROM devices ORDER BY created_at DESC'
    )->fetchAll();
    foreach ($rows as &$d) {
        $d['id'] = (int) $d['id'];
        $d['active'] = (bool) $d['active'];
        $d['online'] = $d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 25;
    }
    call_json(['ok' => true, 'server_time' => $now, 'devices' => $rows]);
}

call_json(['error' => 'Unknown action.', 'available_actions' => ['call', 'hangup', 'status', 'calls', 'devices']], 400);
