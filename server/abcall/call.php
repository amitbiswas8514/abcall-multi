<?php
declare(strict_types=1);

/**
 * Device Worker API (called by the Android ABCall Multi app)
 *
 * Auth: Authorization: Bearer <64-hex-device-token> + X-Device-ID: <id>
 *
 *   GET  call.php?action=poll  Claim next queued call OR receive hangup command
 *   POST call.php              Update call state (dialing/ringing/active/ended/failed)
 */

require_once __DIR__.'/common.php';

$device = call_require_device();
$pdo = call_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? ($_POST['action'] ?? ''))));

if ($method === 'GET' && ($action === 'poll' || $action === '')) {
    $now = time();
    try {
        $pdo->exec('BEGIN IMMEDIATE TRANSACTION');

        // 1. Check if any active/dialing/ringing call on this device needs hangup
        $hangupStmt = $pdo->prepare(
            "SELECT id, phone FROM calls
             WHERE target_device_id = ?
               AND status IN ('dialing','ringing','active','ending')
               AND hangup_requested = 1
             ORDER BY id ASC LIMIT 1"
        );
        $hangupStmt->execute([$device['id']]);
        $hangup = $hangupStmt->fetch();
        if ($hangup) {
            $pdo->exec('COMMIT');
            call_json([
                'command' => 'hangup',
                'call' => [
                    'id' => (int) $hangup['id'],
                    'phone' => $hangup['phone'],
                ],
            ]);
        }

        // 2. Claim the next queued call (supports conference_group, audio_file, stream_audio)
        $select = $pdo->prepare(
            "SELECT id, phone, speaker, conference_group, audio_file, stream_audio FROM calls
             WHERE target_device_id = ? AND status = 'queued'
             ORDER BY id ASC LIMIT 1"
        );
        $select->execute([$device['id']]);
        $row = $select->fetch();
        $aaStmt = $pdo->prepare('SELECT auto_answer FROM devices WHERE id = ?');
        $aaStmt->execute([$device['id']]);
        $autoAnswer = (bool) $aaStmt->fetchColumn();

        if (! $row) {
            $pdo->exec('COMMIT');
            call_json(['command' => 'none', 'call' => null, 'auto_answer' => $autoAnswer]);
        }

        $pdo->prepare(
            "UPDATE calls
             SET status = 'dialing',
                 locked_by = ?,
                 locked_at = ?,
                 updated_at = ?
             WHERE id = ?"
        )->execute([$device['device_id'], $now, $now, $row['id']]);

        $pdo->prepare(
            "UPDATE devices SET current_call_state = 'dialing', current_call_phone = ?, last_seen = ? WHERE id = ?"
        )->execute([$row['phone'], $now, $device['id']]);

        $pdo->exec('COMMIT');
        $cmd = ! empty($row['conference_group']) ? 'conference_call' : 'call';
        call_log('info', 'call', "Dispatched {$cmd} #{$row['id']} to {$device['label']} → {$row['phone']}");
        call_json([
            'command' => $cmd,
            'auto_answer' => $autoAnswer,
            'call' => [
                'id' => (int) $row['id'],
                'phone' => $row['phone'],
                'speaker' => (bool) $row['speaker'],
                'conference_group' => $row['conference_group'] ?: null,
                'audio_file' => $row['audio_file'] ?: null,
                'stream_audio' => (bool) $row['stream_audio'],
            ],
        ]);
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
        call_log('error', 'call', 'Call queue poll error: '.$e->getMessage());
        call_json(['error' => 'Call queue temporarily unavailable.'], 503);
    }
}

if ($method === 'POST' && $action === 'incoming') {
    $rawPhone = trim((string) ($_POST['phone'] ?? 'unknown'));
    $phone = substr(preg_replace('/[^0-9+]/', '', $rawPhone) ?? '', 0, 24);
    if ($phone === '') {
        $phone = 'unknown';
    }
    $now = time();
    $pdo->prepare(
        "INSERT INTO calls (target_device_id, phone, direction, speaker, status, created_at, updated_at)
         VALUES (?, ?, 'incoming', 0, 'ringing', ?, ?)"
    )->execute([$device['id'], $phone, $now, $now]);
    $newId = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE devices SET current_call_state = 'ringing', current_call_phone = ?, last_seen = ? WHERE id = ?")
        ->execute([$phone, $now, $device['id']]);
    call_log('info', 'call', "Incoming call #{$newId} on {$device['label']} from {$phone}");
    call_json(['ok' => true, 'id' => $newId, 'phone' => $phone, 'direction' => 'incoming', 'status' => 'ringing'], 201);
}

if ($method === 'POST' && $action === 'update') {
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = strtolower(trim((string) ($_POST['status'] ?? '')));
    $allowed = ['dialing', 'ringing', 'active', 'ended', 'failed'];
    if ($id === false || ! in_array($status, $allowed, true)) {
        call_json(['error' => 'Invalid call status update.'], 400);
    }

    $now = time();
    $duration = filter_var($_POST['duration_sec'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($duration === false) {
        $duration = 0;
    }
    $errorMsg = $status === 'failed' ? substr(trim((string) ($_POST['error'] ?? '')), 0, 500) : null;

    $startedAt = $status === 'active' ? $now : null;
    $endedAt = in_array($status, ['ended', 'failed'], true) ? $now : null;

    $stmt = $pdo->prepare(
        "UPDATE calls
         SET status = ?,
             duration_sec = CASE WHEN ? > 0 THEN ? ELSE duration_sec END,
             error_message = COALESCE(?, error_message),
             started_at = COALESCE(started_at, ?),
             ended_at = COALESCE(?, ended_at),
             hangup_requested = CASE WHEN ? IN ('ended','failed') THEN 0 ELSE hangup_requested END,
             updated_at = ?
         WHERE id = ? AND target_device_id = ?"
    );
    $stmt->execute([
        $status,
        $duration,
        $duration,
        $errorMsg !== '' ? $errorMsg : null,
        $startedAt,
        $endedAt,
        $status,
        $now,
        $id,
        $device['id'],
    ]);

    $devState = in_array($status, ['ended', 'failed'], true) ? 'idle' : $status;
    $phoneRow = null;
    if ($devState !== 'idle') {
        $p = $pdo->prepare('SELECT phone FROM calls WHERE id = ?');
        $p->execute([$id]);
        $phoneRow = $p->fetchColumn() ?: null;
    }
    $pdo->prepare('UPDATE devices SET current_call_state = ?, current_call_phone = ?, last_seen = ? WHERE id = ?')
        ->execute([$devState, $phoneRow, $now, $device['id']]);

    if ($status === 'failed') {
        call_log('error', 'call', "Call #{$id} failed on {$device['label']}: ".($errorMsg !== '' ? $errorMsg : 'Unknown error'));
    } elseif ($status === 'ended') {
        call_log('info', 'call', "Call #{$id} ended on {$device['label']} ({$duration}s)");
    } elseif ($status === 'active') {
        call_log('info', 'call', "Call #{$id} active on {$device['label']}");
    }

    call_json(['ok' => true, 'id' => (int) $id, 'status' => $status]);
}

call_json(['error' => 'Method not allowed or unknown action.'], 405);
