<?php
declare(strict_types=1);

/**
 * Audio Clip Library & Live Call Audio Stream Receiver
 *
 * Admin endpoints (session cookie + CSRF):
 *   GET  audio.php?action=list            List uploaded pre-recorded audio clips
 *   POST audio.php?action=upload          Upload MP3 / WAV / M4A / OGG clip (max 15 MB)
 *   POST audio.php?action=delete          Delete a clip
 *   GET  audio.php?action=stream&call_id= Listen to latest streamed WAV audio for a call
 *
 * Device endpoints (Bearer device token + X-Device-ID):
 *   GET  audio.php?action=download&file=  Download a pre-recorded clip to play during a call
 *   POST audio.php?action=upload_chunk    Upload live PCM/WAV audio chunk for a call
 */

require_once __DIR__.'/common.php';

$audioDir = __DIR__.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'audio';
$streamDir = __DIR__.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'streams';
foreach ([$audioDir, $streamDir] as $dir) {
    if (! is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $ht = $dir.DIRECTORY_SEPARATOR.'.htaccess';
    if (! file_exists($ht)) {
        @file_put_contents($ht, "Options -Indexes\nRequire all denied\n");
    }
}

$action = strtolower(trim((string) ($_GET['action'] ?? 'list')));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Device downloads pre-recorded audio clip
if ($action === 'download') {
    call_require_device();
    $file = basename((string) ($_GET['file'] ?? ''));
    if (! preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
        call_json(['error' => 'Invalid filename.'], 400);
    }
    $path = $audioDir.DIRECTORY_SEPARATOR.$file;
    if (! is_file($path)) {
        call_json(['error' => 'Audio file not found.'], 404);
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        default => 'application/octet-stream',
    };
    header('Content-Type: '.$mime);
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
}

// Device uploads live audio chunk (WAV/PCM)
if ($action === 'upload_chunk' && $method === 'POST') {
    $device = call_require_device();
    $callId = filter_var($_GET['call_id'] ?? ($_POST['call_id'] ?? null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($callId === false) {
        call_json(['error' => 'Valid call_id required.'], 400);
    }
    $chk = call_db()->prepare('SELECT id FROM calls WHERE id = ? AND target_device_id = ?');
    $chk->execute([$callId, $device['id']]);
    if (! $chk->fetch()) {
        call_json(['error' => 'Call not found for this device.'], 404);
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) === 0) {
        call_json(['error' => 'Empty audio payload.'], 400);
    }
    if (strlen($raw) > 5 * 1024 * 1024) {
        call_json(['error' => 'Chunk too large.'], 413);
    }
    $target = $streamDir.DIRECTORY_SEPARATOR.'call_'.$callId.'.wav';
    // Atomic write so readers never get a partially written WAV file
    $tmp = $target.'.tmp';
    if (file_put_contents($tmp, $raw, LOCK_EX) === false || ! @rename($tmp, $target)) {
        @unlink($tmp);
        call_json(['error' => 'Failed to store audio chunk.'], 500);
    }
    call_json(['ok' => true, 'call_id' => $callId, 'bytes' => strlen($raw)]);
}

// Admin listens to latest streamed audio
if ($action === 'stream') {
    call_require_admin();
    $callId = filter_var($_GET['call_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($callId === false) {
        http_response_code(400);
        exit('Invalid call_id');
    }
    $path = $streamDir.DIRECTORY_SEPARATOR.'call_'.$callId.'.wav';
    if (! is_file($path)) {
        http_response_code(404);
        exit('No audio streamed yet for this call.');
    }
    $size = filesize($path);
    header('Content-Type: audio/wav');
    header('Content-Length: '.$size);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($path);
    exit;
}

// Admin previews/plays a pre-recorded clip in the dashboard browser (local JS playback)
if ($action === 'preview') {
    call_require_admin();
    $file = basename((string) ($_GET['file'] ?? ''));
    if (! preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
        http_response_code(400);
        exit('Invalid filename');
    }
    $path = $audioDir.DIRECTORY_SEPARATOR.$file;
    if (! is_file($path)) {
        http_response_code(404);
        exit('Audio file not found.');
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        default => 'application/octet-stream',
    };
    header('Content-Type: '.$mime);
    header('Content-Length: '.filesize($path));
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

// Admin library endpoints
call_require_admin();
$pdo = call_db();

if ($action === 'list') {
    $rows = $pdo->query('SELECT id, filename, original_name, size_bytes, created_at FROM audio_clips ORDER BY id DESC')->fetchAll();
    call_json(['ok' => true, 'clips' => $rows]);
}

if ($action === 'upload' && $method === 'POST') {
    call_verify_csrf();
    if (! isset($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
        call_json(['ok' => false, 'error' => 'Select a valid audio file.'], 400);
    }
    $f = $_FILES['audio'];
    if ($f['size'] > 15 * 1024 * 1024) {
        call_json(['ok' => false, 'error' => 'Max file size is 15 MB.'], 400);
    }
    $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
    if (! in_array($ext, ['mp3', 'wav', 'm4a', 'ogg'], true)) {
        call_json(['ok' => false, 'error' => 'Allowed formats: MP3, WAV, M4A, OGG.'], 400);
    }
    $safeName = 'clip_'.bin2hex(random_bytes(6)).'.'.$ext;
    $dest = $audioDir.DIRECTORY_SEPARATOR.$safeName;
    if (! move_uploaded_file($f['tmp_name'], $dest)) {
        call_json(['ok' => false, 'error' => 'Failed to save uploaded file.'], 500);
    }
    $orig = substr(basename((string) $f['name']), 0, 120);
    $pdo->prepare('INSERT INTO audio_clips (filename, original_name, size_bytes, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$safeName, $orig, (int) $f['size'], time()]);
    call_log('info', 'audio', "Uploaded audio clip: {$orig}");
    call_json(['ok' => true, 'filename' => $safeName, 'original_name' => $orig], 201);
}

if ($action === 'delete' && $method === 'POST') {
    $input = call_read_json() ?: $_POST;
    $csrf = (string) ($input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($csrf === '' || ! hash_equals(call_csrf_token(), $csrf)) {
        call_json(['ok' => false, 'error' => 'Invalid CSRF token.'], 419);
    }
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        call_json(['ok' => false, 'error' => 'Invalid clip ID.'], 400);
    }
    $stmt = $pdo->prepare('SELECT filename FROM audio_clips WHERE id = ?');
    $stmt->execute([$id]);
    $file = $stmt->fetchColumn();
    if ($file) {
        @unlink($audioDir.DIRECTORY_SEPARATOR.basename((string) $file));
        $pdo->prepare('DELETE FROM audio_clips WHERE id = ?')->execute([$id]);
        call_log('info', 'audio', "Deleted audio clip #{$id} ({$file})");
    }
    call_json(['ok' => true]);
}

call_json(['error' => 'Unknown audio action.'], 400);
