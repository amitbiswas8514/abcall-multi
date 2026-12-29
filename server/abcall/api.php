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

$apiKey = call_require_api_key();
$pdo = call_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$apiSource = stripos((string) ($apiKey['label'] ?? ''), 'gemini') !== false ? 'gemini' : 'api';

if ($action === 'call') {
    if ($method !== 'POST') {
        call_json(['error' => 'Use POST.'], 405);
    }
    $body = call_read_json() ?: $_POST;
    $deviceId = filter_var($body['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $phone = trim((string) ($body['phone'] ?? ''));
    $speaker = ! empty($body['speaker']) ? 1 : 0;
    $streamAudio = ! empty($body['stream_audio']) ? 1 : 0;
    $audioFile = basename(trim((string) ($body['audio_file'] ?? '')));
    if ($audioFile !== '' && ! preg_match('/^[a-zA-Z0-9._-]+$/', $audioFile)) {
        $audioFile = '';
    }
    if (! empty($body['source']) && is_string($body['source'])) {
        $apiSource = $body['source'];
    }

    if ($deviceId === false) {
        call_log('warn', $apiSource, 'API call rejected: invalid device_id', ['key' => $apiKey['label']]);
        call_json(['error' => 'Valid integer device_id is required.'], 400);
    }
    $chk = $pdo->prepare('SELECT id, label FROM devices WHERE id = ? AND active = 1');
    $chk->execute([$deviceId]);
    $devRow = $chk->fetch();
    if (! $devRow) {
        call_log('warn', $apiSource, "API call rejected: device #{$deviceId} not found or revoked", ['key' => $apiKey['label']]);
        call_json(['error' => 'Device not found or revoked.'], 404);
    }
    if (! call_valid_phone($phone)) {
        call_log('warn', $apiSource, "API call rejected: invalid phone '{$phone}'", ['key' => $apiKey['label']]);
        call_json(['error' => 'Invalid phone number format.'], 400);
    }

    $now = time();
    $pdo->prepare(
        "INSERT INTO calls (target_device_id, phone, speaker, audio_file, stream_audio, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 'queued', ?, ?)"
    )->execute([$deviceId, $phone, $speaker, $audioFile !== '' ? $audioFile : null, $streamAudio, $now, $now]);
    $callId = (int) $pdo->lastInsertId();

    call_log('info', $apiSource, "Queued call #{$callId} on {$devRow['label']} → {$phone}", ['key' => $apiKey['label'], 'speaker' => (bool) $speaker]);

    call_json([
        'ok' => true,
        'call' => [
            'id' => $callId,
            'device_id' => (int) $deviceId,
            'phone' => $phone,
            'speaker' => (bool) $speaker,
            'audio_file' => $audioFile !== '' ? $audioFile : null,
            'stream_audio' => (bool) $streamAudio,
            'status' => 'queued',
            'created_at' => $now,
        ],
    ], 201);
}

if ($action === 'redial') {
    if ($method !== 'POST') {
        call_json(['error' => 'Use POST.'], 405);
    }
    $body = call_read_json() ?: $_POST;
    $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        call_json(['error' => 'Valid integer id is required.'], 400);
    }
    $origStmt = $pdo->prepare('SELECT target_device_id, phone, speaker, audio_file, stream_audio FROM calls WHERE id = ?');
    $origStmt->execute([$id]);
    $orig = $origStmt->fetch();
    if (! $orig) {
        call_json(['error' => 'Original call not found.'], 404);
    }
    $now = time();
    $pdo->prepare(
        "INSERT INTO calls (target_device_id, phone, speaker, audio_file, stream_audio, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 'queued', ?, ?)"
    )->execute([$orig['target_device_id'], $orig['phone'], $orig['speaker'], $orig['audio_file'], $orig['stream_audio'], $now, $now]);
    $newId = (int) $pdo->lastInsertId();
    call_log('info', $apiSource, "Redialed call #{$id} as #{$newId} → {$orig['phone']}", ['key' => $apiKey['label']]);
    call_json(['ok' => true, 'call' => ['id' => $newId, 'device_id' => (int) $orig['target_device_id'], 'phone' => $orig['phone'], 'status' => 'queued']], 201);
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
        call_log('info', $apiSource, "Cancelled queued call #{$id}", ['key' => $apiKey['label']]);
        call_json(['ok' => true, 'id' => (int) $id, 'status' => 'cancelled']);
    }
    $req = $pdo->prepare(
        "UPDATE calls SET hangup_requested = 1, status = 'ending', updated_at = ?
         WHERE id = ? AND status IN ('dialing','ringing','active','ending')"
    );
    $req->execute([$now, $id]);
    if ($req->rowCount() === 1) {
        call_log('info', $apiSource, "Hangup requested for call #{$id}", ['key' => $apiKey['label']]);
        call_json(['ok' => true, 'id' => (int) $id, 'status' => 'ending']);
    }
    call_log('warn', $apiSource, "Hangup ignored: call #{$id} not found or finished", ['key' => $apiKey['label']]);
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

if ($action === 'log') {
    if ($method !== 'POST') {
        call_json(['error' => 'Use POST.'], 405);
    }
    $body = call_read_json() ?: $_POST;
    $level = (string) ($body['level'] ?? 'info');
    $source = (string) ($body['source'] ?? $apiSource);
    $message = trim((string) ($body['message'] ?? ''));
    $context = isset($body['context']) && is_array($body['context']) ? $body['context'] : null;
    if ($message === '') {
        call_json(['error' => 'message is required.'], 400);
    }
    call_log($level, $source, $message, $context);
    call_json(['ok' => true], 201);
}

if ($action === 'logs') {
    if ($method !== 'GET') {
        call_json(['error' => 'Use GET.'], 405);
    }
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]) ?: 50;
    $where = [];
    $params = [];
    if (! empty($_GET['level']) && in_array($_GET['level'], ['info', 'warn', 'error'], true)) {
        $where[] = 'level = ?';
        $params[] = (string) $_GET['level'];
    }
    $sql = 'SELECT id, level, source, message, context, created_at FROM logs';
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
        $r['created_at'] = (int) $r['created_at'];
    }
    call_json(['ok' => true, 'count' => count($rows), 'logs' => $rows]);
}

if ($action === 'contacts') {
    if ($method === 'GET') {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $stmt = $pdo->prepare('SELECT id, name, phone, notes, created_at, updated_at FROM contacts WHERE name LIKE ? OR phone LIKE ? OR COALESCE(notes,\'\') LIKE ? ORDER BY name ASC');
            $stmt->execute([$like, $like, $like]);
        } else {
            $stmt = $pdo->query('SELECT id, name, phone, notes, created_at, updated_at FROM contacts ORDER BY name ASC');
        }
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
        }
        call_json(['ok' => true, 'count' => count($rows), 'contacts' => $rows]);
    }
    if ($method === 'POST') {
        $body = call_read_json() ?: $_POST;
        $name = substr(trim((string) ($body['name'] ?? '')), 0, 80);
        $phone = trim((string) ($body['phone'] ?? ''));
        $notes = substr(trim((string) ($body['notes'] ?? '')), 0, 200);
        if ($name === '' || ! call_valid_phone($phone)) {
            call_json(['error' => 'Valid name and phone number are required.'], 400);
        }
        $now = time();
        $pdo->prepare('INSERT INTO contacts (name, phone, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $phone, $notes !== '' ? $notes : null, $now, $now]);
        $cid = (int) $pdo->lastInsertId();
        call_log('info', $apiSource, "Contact added: {$name} ({$phone})");
        call_json(['ok' => true, 'contact' => ['id' => $cid, 'name' => $name, 'phone' => $phone, 'notes' => $notes]], 201);
    }
    call_json(['error' => 'Use GET or POST.'], 405);
}

call_json(['error' => 'Unknown action.', 'available_actions' => ['call', 'redial', 'hangup', 'status', 'calls', 'devices', 'contacts', 'log', 'logs']], 400);
