<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
call_require_admin();

$pdo = call_db();
$now = time();

function build_dashboard_snapshot(PDO $pdo, int $now): array
{
    $devices = $pdo->query(
        'SELECT d.id, d.label, d.device_id, d.active, d.auto_answer, d.last_seen, d.battery_level, d.app_version,
                d.current_call_state, d.current_call_phone
         FROM devices d
         ORDER BY d.created_at DESC'
    )->fetchAll();

    $onlineCount = 0;
    foreach ($devices as &$d) {
        $d['id'] = (int) $d['id'];
        $d['active'] = (bool) $d['active'];
        $d['auto_answer'] = (bool) ($d['auto_answer'] ?? false);
        $d['online'] = $d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 25;
        $d['seconds_ago'] = $d['last_seen'] !== null ? max(0, $now - (int) $d['last_seen']) : null;
        if ($d['online']) {
            $onlineCount++;
        }
    }

    $stats = $pdo->query(
        "SELECT
            SUM(CASE WHEN status IN ('dialing','ringing','active','ending') THEN 1 ELSE 0 END) AS live_calls,
            SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) AS queued_calls,
            SUM(CASE WHEN status = 'ended' THEN 1 ELSE 0 END) AS ended_calls,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_calls
         FROM calls"
    )->fetch() ?: [];

    $streamDir = __DIR__.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'streams';
    $calls = $pdo->query(
        'SELECT c.id, c.target_device_id, d.label AS device_label, c.phone, c.direction, c.speaker,
                c.conference_group, c.audio_file, c.stream_audio,
                c.status, c.duration_sec, c.error_message, c.created_at, c.started_at, c.ended_at
         FROM calls c
         JOIN devices d ON d.id = c.target_device_id
         ORDER BY c.id DESC
         LIMIT 30'
    )->fetchAll();

    foreach ($calls as &$c) {
        $c['id'] = (int) $c['id'];
        $c['speaker'] = (bool) $c['speaker'];
        $c['stream_audio'] = (bool) $c['stream_audio'];
        $c['duration_sec'] = (int) $c['duration_sec'];
        if ($c['status'] === 'active' && $c['started_at'] !== null) {
            $c['duration_sec'] = max($c['duration_sec'], $now - (int) $c['started_at']);
        }
        $c['can_hangup'] = in_array($c['status'], ['queued', 'dialing', 'ringing', 'active'], true);
        $c['has_stream'] = is_file($streamDir.DIRECTORY_SEPARATOR.'call_'.$c['id'].'.wav');
        $c['time_label'] = date('H:i:s', (int) $c['created_at']);
    }

    $clips = $pdo->query('SELECT id, filename, original_name, size_bytes FROM audio_clips ORDER BY id DESC')->fetchAll();

    $contacts = $pdo->query(
        'SELECT id, name, phone, notes, created_at, updated_at FROM contacts ORDER BY name ASC, id DESC'
    )->fetchAll();
    foreach ($contacts as &$ct) {
        $ct['id'] = (int) $ct['id'];
    }

    $logs = $pdo->query(
        'SELECT id, level, source, message, context, created_at FROM logs ORDER BY id DESC LIMIT 100'
    )->fetchAll();
    $errorLogCount = 0;
    foreach ($logs as &$lg) {
        $lg['id'] = (int) $lg['id'];
        $lg['time_label'] = date('H:i:s', (int) $lg['created_at']);
        if ($lg['level'] === 'error') {
            $errorLogCount++;
        }
    }

    return [
        'ok' => true,
        'server_time' => $now,
        'csrf' => call_csrf_token(),
        'kpis' => [
            'online_lines' => $onlineCount,
            'total_lines' => count($devices),
            'live_calls' => (int) ($stats['live_calls'] ?? 0),
            'queued_calls' => (int) ($stats['queued_calls'] ?? 0),
            'ended_calls' => (int) ($stats['ended_calls'] ?? 0),
            'failed_calls' => (int) ($stats['failed_calls'] ?? 0),
            'error_logs' => $errorLogCount,
        ],
        'devices' => $devices,
        'calls' => $calls,
        'clips' => $clips,
        'contacts' => $contacts,
        'logs' => $logs,
    ];
}

// AJAX GET
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['ajax'])) {
    call_json(build_dashboard_snapshot($pdo, $now));
}

// AJAX POST
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_GET['ajax'])) {
    $input = call_read_json() ?: $_POST;
    $csrf = (string) ($input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($csrf === '' || ! hash_equals(call_csrf_token(), $csrf)) {
        call_json(['ok' => false, 'error' => 'Session expired. Reload the page.'], 419);
    }

    $action = (string) ($input['action'] ?? '');
    if ($action === 'dial' || $action === 'conference') {
        $deviceId = filter_var($input['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $speaker = ! empty($input['speaker']) ? 1 : 0;
        $streamAudio = ! empty($input['stream_audio']) ? 1 : 0;
        $audioFile = basename(trim((string) ($input['audio_file'] ?? '')));
        if ($audioFile !== '' && ! preg_match('/^[a-zA-Z0-9._-]+$/', $audioFile)) {
            $audioFile = '';
        }

        $chk = $pdo->prepare('SELECT id, label FROM devices WHERE id = ? AND active = 1');
        $chk->execute([$deviceId]);
        $dev = $chk->fetch();
        if ($deviceId === false || ! $dev) {
            call_json(['ok' => false, 'error' => 'Select an active calling line.'], 400);
        }

        $rawPhones = trim((string) ($input['phone'] ?? ''));
        $phones = array_values(array_filter(array_map('trim', preg_split('/[,\s;]+/', $rawPhones) ?: [])));
        if ($phones === []) {
            call_json(['ok' => false, 'error' => 'Enter at least one phone number.'], 400);
        }
        foreach ($phones as $ph) {
            if (! call_valid_phone($ph)) {
                call_json(['ok' => false, 'error' => 'Invalid phone number: '.$ph], 400);
            }
        }

        $isConf = ($action === 'conference' || count($phones) > 1);
        $confGroup = $isConf ? ('conf_'.bin2hex(random_bytes(4))) : null;
        if ($isConf) {
            $speaker = 1; // conference calls default to speaker for clarity
        }

        $insert = $pdo->prepare(
            "INSERT INTO calls (target_device_id, phone, speaker, conference_group, audio_file, stream_audio, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'queued', ?, ?)"
        );
        $ids = [];
        foreach ($phones as $ph) {
            $insert->execute([$deviceId, $ph, $speaker, $confGroup, $audioFile !== '' ? $audioFile : null, $streamAudio, $now, $now]);
            $ids[] = (int) $pdo->lastInsertId();
        }

        $msg = $isConf
            ? 'Conference ('.count($phones).' lines) queued on '.$dev['label']
            : "Call #{$ids[0]} queued on {$dev['label']} → {$phones[0]}";
        call_log('info', 'dashboard', $msg, ['call_ids' => $ids, 'speaker' => (bool) $speaker, 'stream_audio' => (bool) $streamAudio]);
        call_json(['ok' => true, 'message' => $msg, 'call_ids' => $ids, 'snapshot' => build_dashboard_snapshot($pdo, $now)], 201);
    }

    if ($action === 'redial') {
        $id = filter_var($input['call_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            call_json(['ok' => false, 'error' => 'Invalid call ID.'], 400);
        }
        $origStmt = $pdo->prepare(
            'SELECT c.target_device_id, d.label AS device_label, d.active AS device_active,
                    c.phone, c.speaker, c.audio_file, c.stream_audio
             FROM calls c
             JOIN devices d ON d.id = c.target_device_id
             WHERE c.id = ?'
        );
        $origStmt->execute([$id]);
        $orig = $origStmt->fetch();
        if (! $orig) {
            call_json(['ok' => false, 'error' => 'Original call not found.'], 404);
        }
        if (! $orig['device_active']) {
            call_log('warn', 'dashboard', "Redial failed for call #{$id}: device {$orig['device_label']} is revoked");
            call_json(['ok' => false, 'error' => 'Device is revoked. Dial from an active line instead.'], 409);
        }
        $pdo->prepare(
            "INSERT INTO calls (target_device_id, phone, speaker, audio_file, stream_audio, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'queued', ?, ?)"
        )->execute([
            $orig['target_device_id'],
            $orig['phone'],
            $orig['speaker'],
            $orig['audio_file'],
            $orig['stream_audio'],
            $now,
            $now,
        ]);
        $newId = (int) $pdo->lastInsertId();
        $msg = "Calling again: #{$newId} queued on {$orig['device_label']} → {$orig['phone']}";
        call_log('info', 'dashboard', $msg, ['from_call_id' => $id]);
        call_json(['ok' => true, 'message' => $msg, 'call_id' => $newId, 'snapshot' => build_dashboard_snapshot($pdo, $now)], 201);
    }

    if ($action === 'add_contact') {
        $name = substr(trim((string) ($input['name'] ?? '')), 0, 80);
        $phone = trim((string) ($input['phone'] ?? ''));
        $notes = substr(trim((string) ($input['notes'] ?? '')), 0, 200);
        if ($name === '') {
            call_json(['ok' => false, 'error' => 'Enter a contact name.'], 400);
        }
        if (! call_valid_phone($phone)) {
            call_json(['ok' => false, 'error' => 'Invalid phone number format (use e.g. +919876543210).'], 400);
        }
        $pdo->prepare('INSERT INTO contacts (name, phone, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $phone, $notes !== '' ? $notes : null, $now, $now]);
        call_log('info', 'dashboard', "Contact saved: {$name} ({$phone})");
        call_json(['ok' => true, 'message' => "Saved contact: {$name}", 'snapshot' => build_dashboard_snapshot($pdo, $now)], 201);
    }

    if ($action === 'delete_contact') {
        $cid = filter_var($input['contact_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($cid === false) {
            call_json(['ok' => false, 'error' => 'Invalid contact ID.'], 400);
        }
        $pdo->prepare('DELETE FROM contacts WHERE id = ?')->execute([$cid]);
        call_log('info', 'dashboard', "Deleted contact #{$cid}");
        call_json(['ok' => true, 'message' => 'Contact deleted.', 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'client_log') {
        $level = (string) ($input['level'] ?? 'info');
        $source = (string) ($input['source'] ?? 'browser');
        $message = trim((string) ($input['message'] ?? ''));
        $context = isset($input['context']) && is_array($input['context']) ? $input['context'] : null;
        if ($message !== '') {
            call_log($level, $source, $message, $context);
        }
        call_json(['ok' => true, 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'hangup') {
        $id = filter_var($input['call_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            call_json(['ok' => false, 'error' => 'Invalid call ID.'], 400);
        }
        $c = $pdo->prepare("UPDATE calls SET status = 'cancelled', ended_at = ?, updated_at = ? WHERE id = ? AND status = 'queued'");
        $c->execute([$now, $now, $id]);
        if ($c->rowCount() === 0) {
            $pdo->prepare("UPDATE calls SET hangup_requested = 1, status = 'ending', updated_at = ? WHERE id = ? AND status IN ('dialing','ringing','active','ending')")
                ->execute([$now, $id]);
        }
        call_log('info', 'dashboard', "Hangup sent for call #{$id}");
        call_json(['ok' => true, 'message' => "Hangup sent for call #{$id}.", 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'toggle_auto_answer') {
        $deviceId = filter_var($input['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $enabled = ! empty($input['enabled']) ? 1 : 0;
        if ($deviceId === false) {
            call_json(['ok' => false, 'error' => 'Invalid device ID.'], 400);
        }
        $pdo->prepare('UPDATE devices SET auto_answer = ? WHERE id = ?')->execute([$enabled, $deviceId]);
        $msg = $enabled ? 'Auto-answer enabled (incoming calls answer after 1s).' : 'Auto-answer disabled.';
        call_log('info', 'device', "Device #{$deviceId}: {$msg}");
        call_json(['ok' => true, 'message' => $msg, 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'clear_history') {
        $pdo->exec("DELETE FROM calls WHERE status IN ('ended','failed','cancelled')");
        call_log('info', 'dashboard', 'Finished call history cleared');
        call_json(['ok' => true, 'message' => 'Finished call history cleared.', 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'clear_logs') {
        $pdo->exec('DELETE FROM logs');
        call_log('info', 'dashboard', 'Logs cleared by admin');
        call_json(['ok' => true, 'message' => 'Logs cleared.', 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    call_json(['ok' => false, 'error' => 'Unknown action.'], 400);
}

$csrf = call_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ABCall Multi · by Amit Biswas</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, sans-serif; background: #0B1120; color: #F8FAFC; margin: 0; padding: 24px; }
  .wrap { max-width: 1120px; margin: 0 auto; }
  header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 22px; }
  h1 { margin: 0; font-size: 22px; }
  .brand-tag { display: inline-block; margin-left: 8px; background: rgba(59,130,246,.2); color: #60A5FA; border: 1px solid rgba(59,130,246,.4); padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; vertical-align: middle; }
  .sub { color: #94A3B8; font-size: 13px; margin-top: 3px; display: flex; align-items: center; gap: 8px; }
  .live-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; display: inline-block; }
  nav { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  nav a, nav button { background: #131C31; border: 1px solid #23304D; color: #F8FAFC; text-decoration: none; padding: 9px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer; }
  .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 18px; }
  .kpi { background: #131C31; border: 1px solid #23304D; border-radius: 14px; padding: 16px; }
  .kpi .val { font-size: 26px; font-weight: 800; }
  .kpi .lbl { color: #64748B; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; margin-top: 3px; }
  .green { color: #10B981; } .amber { color: #F59E0B; } .red { color: #EF4444; } .blue { color: #3B82F6; }
  .card { background: #131C31; border: 1px solid #23304D; border-radius: 16px; padding: 18px 20px; margin-bottom: 18px; }
  .card-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; gap: 10px; flex-wrap: wrap; }
  .card h2 { margin: 0; font-size: 15px; color: #CBD5E1; }
  .grid2 { display: grid; grid-template-columns: 1.4fr 1fr; gap: 16px; }
  @media (max-width: 820px) { .grid2 { grid-template-columns: 1fr; } }
  .dial-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 10px; }
  select, input[type="text"], input[type="file"] { background: #0F172A; border: 1px solid #23304D; border-radius: 10px; padding: 10px 12px; color: #F8FAFC; font-size: 13px; flex: 1; min-width: 160px; outline: none; }
  button.dial { background: #10B981; color: #fff; border: none; border-radius: 10px; padding: 10px 18px; font-weight: 700; cursor: pointer; font-size: 13px; }
  button.conf { background: #3B82F6; color: #fff; border: none; border-radius: 10px; padding: 10px 18px; font-weight: 700; cursor: pointer; font-size: 13px; }
  button.hangup { background: rgba(239,68,68,.2); color: #FCA5A5; border: 1px solid rgba(239,68,68,.4); border-radius: 8px; padding: 5px 11px; font-size: 12px; font-weight: 700; cursor: pointer; }
  button.redial { background: rgba(16,185,129,.18); color: #6EE7B7; border: 1px solid rgba(16,185,129,.4); border-radius: 8px; padding: 5px 11px; font-size: 12px; font-weight: 700; cursor: pointer; }
  button.sec { background: #0F172A; color: #94A3B8; border: 1px solid #23304D; border-radius: 8px; padding: 5px 11px; font-size: 12px; cursor: pointer; }
  button.sec.active { background: #1E293B; color: #F8FAFC; border-color: #3B82F6; }
  .actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
  .log-box { background: #090E1A; border: 1px solid #1E293B; border-radius: 12px; max-height: 290px; overflow-y: auto; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
  .log-row { display: grid; grid-template-columns: 72px 58px 82px 1fr; gap: 8px; padding: 7px 10px; border-bottom: 1px solid #151E31; align-items: start; }
  .log-row:last-child { border-bottom: none; }
  .log-row.lvl-error { background: rgba(239,68,68,.08); }
  .log-row.lvl-warn { background: rgba(245,158,11,.06); }
  .log-ctx { color: #64748B; font-size: 11px; margin-top: 2px; word-break: break-all; }
  @media (max-width: 640px) { .log-row { grid-template-columns: 64px 52px 1fr; } .log-src { display: none; } }
  .opts { display: flex; gap: 16px; flex-wrap: wrap; font-size: 12px; color: #94A3B8; align-items: center; }
  .devices { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; }
  .dev { background: #0F172A; border: 1px solid #23304D; border-radius: 12px; padding: 14px; }
  .pill { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
  .pill-on { background: rgba(16,185,129,.2); color: #10B981; }
  .pill-warn { background: rgba(245,158,11,.2); color: #F59E0B; }
  .pill-err { background: rgba(239,68,68,.2); color: #EF4444; }
  .pill-off { background: rgba(100,116,139,.25); color: #94A3B8; }
  .pill-blue { background: rgba(59,130,246,.2); color: #60A5FA; }
  .clip { display: flex; justify-content: space-between; align-items: center; background: #0F172A; border: 1px solid #23304D; border-radius: 10px; padding: 8px 10px; margin-top: 8px; font-size: 12px; }
  #toast { position: fixed; right: 20px; bottom: 20px; padding: 12px 18px; border-radius: 12px; font-size: 13px; font-weight: 600; display: none; z-index: 99; }
  #toast.ok { display: block; background: #065F46; border: 1px solid #10B981; color: #D1FAE5; }
  #toast.err { display: block; background: #7F1D1D; border: 1px solid #EF4444; color: #FEE2E2; }
  .table-wrap { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid #1E293B; }
  th { color: #64748B; font-size: 11px; text-transform: uppercase; }
  .muted { color: #64748B; font-size: 12px; }
  footer { text-align: center; color: #64748B; font-size: 12px; margin-top: 20px; }
  footer strong { color: #CBD5E1; }
  audio { height: 28px; max-width: 190px; }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <div>
      <h1>ABCall Multi <span class="brand-tag">by Amit Biswas</span></h1>
      <div class="sub"><span class="live-dot" id="liveDot"></span><span id="syncText">AJAX live sync (every 2s)</span></div>
    </div>
    <nav>
      <a href="devices.php">Devices &amp; API Keys</a>
      <form method="post" action="logout.php" style="margin:0"><input type="hidden" name="_csrf" value="<?= call_escape($csrf) ?>"><button type="submit">Sign out</button></form>
    </nav>
  </header>

  <section class="kpis">
    <div class="kpi"><div class="val green" id="kpiLines">0 / 0</div><div class="lbl">Lines Online</div></div>
    <div class="kpi"><div class="val blue" id="kpiLive">0</div><div class="lbl">Live Calls</div></div>
    <div class="kpi"><div class="val amber" id="kpiQueued">0</div><div class="lbl">Queued</div></div>
    <div class="kpi"><div class="val green" id="kpiEnded">0</div><div class="lbl">Completed</div></div>
    <div class="kpi"><div class="val red" id="kpiFailed">0</div><div class="lbl">Failed</div></div>
  </section>

  <div class="grid2">
    <section class="card">
      <div class="card-head"><h2>Dial / Conference Call</h2></div>
      <div class="dial-row">
        <select id="deviceSelect"><option value="">Loading lines…</option></select>
        <select id="audioSelect"><option value="">No pre-recorded audio</option></select>
      </div>
      <div class="dial-row">
        <input id="phoneInput" type="text" placeholder="+919876543210  (comma-separate for conference)">
      </div>
      <div class="opts" style="margin-bottom:12px;">
        <label><input id="speakerCheck" type="checkbox"> Speakerphone</label>
        <label><input id="streamCheck" type="checkbox"> Stream audio to server</label>
        <label><input id="playLocalCheck" type="checkbox"> Play clip on this PC (local JS)</label>
      </div>
      <div class="dial-row" style="margin-bottom:0;">
        <button class="dial" type="button" onclick="placeCall('dial')">Call Now</button>
        <button class="conf" type="button" onclick="placeCall('conference')">Start Conference</button>
        <button class="sec" type="button" id="stopLocalBtn" style="display:none;padding:10px 14px;" onclick="stopLocalAudio()">Stop PC Audio</button>
      </div>
      <div class="muted" id="localAudioStatus" style="margin-top:8px;">Tip: Check "Play clip on this PC (local JS)" to play audio through your computer speaker / TRRS cable instead of the phone speaker (avoids Android echo cancellation).</div>
    </section>

    <section class="card">
      <div class="card-head"><h2>Pre-Recorded Audio Clips</h2></div>
      <form id="uploadForm" class="dial-row" style="margin-bottom:6px;">
        <input id="audioFileInput" type="file" accept=".mp3,.wav,.m4a,.ogg" required>
        <button class="dial" type="submit">Upload</button>
      </form>
      <div class="muted">MP3, WAV, M4A, OGG (max 15 MB)</div>
      <div id="clipsList"></div>
    </section>
  </div>

  <section class="card">
    <div class="card-head">
      <h2>Gemini Live Voice AI <span class="pill pill-blue" id="geminiBadge">OFFLINE</span></h2>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <label class="muted" style="display:flex;align-items:center;gap:5px;cursor:pointer;"><input id="geminiAutoCheck" type="checkbox"> Auto-talk 1s after call answered</label>
        <button class="sec" type="button" onclick="toggleGeminiSettings()">Settings</button>
      </div>
    </div>
    <div id="geminiSettings" style="display:none;margin-bottom:12px;padding:12px;background:#0F172A;border:1px solid #23304D;border-radius:12px;">
      <div class="dial-row">
        <input id="geminiKeyInput" type="password" placeholder="Gemini API Key (saved on server, blank keeps current)">
        <input id="geminiVoiceInput" type="text" placeholder="Voice (default: Fola)" value="Fola" style="max-width:160px;">
        <input id="geminiLangInput" type="text" placeholder="Language (en-US)" value="en-US" style="max-width:140px;">
      </div>
      <div class="dial-row">
        <input id="geminiPersonaInput" type="text" placeholder="System instruction (persona for live call)">
        <button class="dial" type="button" onclick="saveGeminiConfig()">Save Settings</button>
      </div>
      <div class="muted" id="geminiKeyStatus">Checking Gemini API key…</div>
    </div>
    <div class="dial-row" style="margin-bottom:8px;">
      <button class="conf" type="button" id="btnGeminiStart" onclick="startGeminiLive(null)">Start Gemini Live (PC Mic)</button>
      <button class="sec" type="button" id="btnGeminiMute" style="display:none;padding:10px 14px;" onclick="toggleGeminiMute()">Mute Mic</button>
      <button class="hangup" type="button" id="btnGeminiStop" style="display:none;padding:10px 14px;" onclick="stopGeminiLive()">Stop Gemini Live</button>
      <span class="muted" id="geminiStatus">Listens via PC mic and speaks through PC speaker / TRRS cable (gemini-live-1 WebRTC).</span>
    </div>
    <div class="dial-row" style="margin-bottom:8px;">
      <input id="geminiGreetingInput" type="text" placeholder="Optional opening greeting prompt (Gemini speaks first when connected)" value="Hello! Introduce yourself briefly and ask how you can help.">
      <button class="sec" type="button" id="btnGeminiSend" style="display:none;padding:10px 14px;" onclick="sendGeminiTestText()">Send Text</button>
    </div>
    <div class="dial-row" style="margin-bottom:8px;align-items:center;">
      <div style="display:flex;align-items:center;gap:8px;flex:1;min-width:200px;">
        <span class="muted" style="white-space:nowrap;">Mic level:</span>
        <div style="flex:1;height:8px;background:#0F172A;border:1px solid #23304D;border-radius:999px;overflow:hidden;">
          <div id="geminiMicBar" style="height:100%;width:0%;background:#10B981;transition:width .08s linear;"></div>
        </div>
      </div>
      <audio id="geminiRemoteAudio" controls autoplay playsinline style="height:32px;min-width:220px;max-width:300px;"></audio>
      <button class="sec" type="button" id="btnGeminiUnmute" style="display:none;" onclick="unmuteGeminiAudio()">Enable Audio</button>
    </div>
    <div id="geminiTranscript" style="display:none;background:#0F172A;border:1px solid #23304D;border-radius:10px;padding:10px;max-height:140px;overflow-y:auto;font-size:12px;line-height:1.5;"></div>
  </section>

  <section class="card">
    <div class="card-head"><h2>Calling Lines</h2></div>
    <div id="devicesGrid" class="devices"><div class="muted">Loading devices…</div></div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Contact Number Directory</h2>
      <input id="contactSearch" type="text" placeholder="Search name, phone, notes…" oninput="renderContacts()" style="max-width:240px;flex:0 1 240px;padding:7px 10px;">
    </div>
    <form id="contactForm" class="dial-row" style="margin-bottom:12px;">
      <input id="contactName" type="text" placeholder="Name (e.g. Amit Biswas)" maxlength="80" required>
      <input id="contactPhone" type="text" placeholder="+919876543210" required>
      <input id="contactNotes" type="text" placeholder="Notes (optional)" maxlength="200">
      <button class="dial" type="submit">Add Contact</button>
    </form>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Name</th><th>Phone</th><th>Notes</th><th>Actions</th></tr></thead>
        <tbody id="contactsBody"><tr><td colspan="4" class="muted">No contacts saved yet.</td></tr></tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Live &amp; Recent Calls</h2>
      <button class="sec" type="button" onclick="clearHistory()">Clear Finished</button>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>ID</th><th>Line</th><th>Phone / Tags</th><th>Status</th><th>Audio Stream</th><th>Dur</th><th>Action</th></tr></thead>
        <tbody id="callsBody"><tr><td colspan="7" class="muted">Loading calls…</td></tr></tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Visible Live Log <span id="logErrorBadge" class="pill pill-err" style="display:none;margin-left:6px;">0 errors</span></h2>
      <div class="actions">
        <button class="sec active" id="logFilter-all" type="button" onclick="setLogFilter('all')">All</button>
        <button class="sec" id="logFilter-error" type="button" onclick="setLogFilter('error')">Errors</button>
        <button class="sec" id="logFilter-warn" type="button" onclick="setLogFilter('warn')">Warn</button>
        <button class="sec" id="logFilter-info" type="button" onclick="setLogFilter('info')">Info</button>
        <button class="sec" type="button" onclick="clearLogs()">Clear Logs</button>
      </div>
    </div>
    <div id="logsBox" class="log-box"><div class="muted" style="padding:12px;">Waiting for activity logs…</div></div>
    <div class="muted" style="margin-top:8px;">Shows Gemini Live API / WebRTC / mic errors, call failures, device auth issues &amp; dashboard actions in real time. External scripts can also push logs via <code>POST api.php?action=log</code>.</div>
  </section>

  <footer>Built by <strong>Amit Biswas</strong> (<code>@amitbiswas8514</code>) · ABCall Multi Live Call Server</footer>
</div>
<div id="toast"></div>

<script>
let CSRF = <?= json_encode($csrf) ?>;
let toastTimer = null;
let localPlayer = null;
let localAudioCallId = null;
let lastContacts = [];
let lastLogs = [];
let logFilter = 'all';
const pendingLocalAudio = new Map(); // call_id -> filename
const pendingLocalTimers = new Map(); // call_id -> timeoutId
const playedLocalAudio = new Set();

function escJs(v) {
  return String(v ?? '').replace(/\\/g,'\\\\').replace(/'/g,"\\'");
}

async function reportClientLog(level, source, message, context = null) {
  try {
    const r = await fetch('index.php?ajax=1', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify({ action: 'client_log', level, source, message, context, _csrf: CSRF }),
    });
    const res = await r.json();
    if (res && res.snapshot) render(res.snapshot);
  } catch (e) {}
}

function playLocalClip(filename, label = '', callId = null) {
  if (!filename) return;
  stopLocalAudio();
  localAudioCallId = callId !== null ? String(callId) : null;
  const url = `audio.php?action=preview&file=${encodeURIComponent(filename)}`;
  localPlayer = new Audio(url);
  const st = document.getElementById('localAudioStatus');
  const stopBtn = document.getElementById('stopLocalBtn');
  if (stopBtn) stopBtn.style.display = 'inline-block';
  if (st) st.textContent = 'Playing on this PC: ' + (label || filename);
  localPlayer.addEventListener('ended', () => stopLocalAudio());
  localPlayer.addEventListener('error', () => {
    showToast('Failed to play clip in browser.', false);
    stopLocalAudio();
  });
  localPlayer.play().catch(() => {
    showToast('Browser blocked autoplay — click Play on the clip manually.', false);
  });
}

function stopLocalAudio() {
  if (localPlayer) {
    try { localPlayer.pause(); localPlayer.currentTime = 0; } catch (e) {}
    localPlayer = null;
  }
  localAudioCallId = null;
  const stopBtn = document.getElementById('stopLocalBtn');
  const st = document.getElementById('localAudioStatus');
  if (stopBtn) stopBtn.style.display = 'none';
  if (st) st.textContent = 'Tip: Check "Play clip on this PC (local JS)" to play audio through your computer speaker / TRRS cable instead of the phone speaker (avoids Android echo cancellation).';
}

function esc(v) {
  return String(v ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function showToast(msg, ok = true) {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = ok ? 'ok' : 'err';
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.className = ''; }, 3500);
}
function pillClass(st) {
  if (st === 'active' || st === 'ended') return 'pill-on';
  if (st === 'dialing' || st === 'ringing' || st === 'queued' || st === 'ending') return 'pill-warn';
  if (st === 'failed') return 'pill-err';
  return 'pill-off';
}

function render(data) {
  if (!data || !data.ok) return;
  if (data.csrf) CSRF = data.csrf;

  const k = data.kpis;
  document.getElementById('kpiLines').textContent = `${k.online_lines} / ${k.total_lines}`;
  document.getElementById('kpiLive').textContent = k.live_calls;
  document.getElementById('kpiQueued').textContent = k.queued_calls;
  document.getElementById('kpiEnded').textContent = k.ended_calls;
  document.getElementById('kpiFailed').textContent = k.failed_calls;

  const sel = document.getElementById('deviceSelect');
  const prevDev = sel.value;
  const activeDevs = data.devices.filter(d => d.active);
  sel.innerHTML = activeDevs.length
    ? activeDevs.map(d => `<option value="${d.id}">${esc(d.label)} (${d.online ? esc(d.current_call_state) : 'offline'})</option>`).join('')
    : '<option value="">No active devices</option>';
  if (prevDev && activeDevs.some(d => String(d.id) === String(prevDev))) sel.value = prevDev;

  const asel = document.getElementById('audioSelect');
  const prevClip = asel.value;
  asel.innerHTML = '<option value="">No pre-recorded audio</option>' +
    (data.clips || []).map(c => `<option value="${esc(c.filename)}">${esc(c.original_name)}</option>`).join('');
  if (prevClip && (data.clips || []).some(c => c.filename === prevClip)) asel.value = prevClip;

  const clipsList = document.getElementById('clipsList');
  clipsList.innerHTML = (data.clips || []).map(c =>
    `<div class="clip"><span>${esc(c.original_name)} <span class="muted">(${Math.round(c.size_bytes/1024)} KB)</span></span><span style="display:flex;gap:6px;"><button class="sec" type="button" data-play-file="${esc(c.filename)}" data-play-label="${esc(c.original_name)}" onclick="playLocalClip(this.dataset.playFile, this.dataset.playLabel)">Play (PC)</button><button class="sec" type="button" onclick="deleteClip(${c.id})">Delete</button></span></div>`
  ).join('');

  const grid = document.getElementById('devicesGrid');
  grid.innerHTML = data.devices.length ? data.devices.map(d => {
    const pCls = !d.online ? 'pill-off' : (d.current_call_state === 'idle' ? 'pill-on' : 'pill-warn');
    const pTxt = !d.online ? (d.active ? 'OFFLINE' : 'REVOKED') : d.current_call_state.toUpperCase();
    const parts = [];
    if (d.current_call_phone) parts.push('Live: ' + esc(d.current_call_phone));
    if (d.battery_level !== null && d.battery_level !== undefined) parts.push('Battery: ' + d.battery_level + '%');
    if (d.app_version) parts.push('v' + esc(d.app_version));
    if (d.seconds_ago !== null) parts.push(d.seconds_ago + 's ago');
    const aaBtn = `<button class="sec" type="button" style="margin-top:8px;${d.auto_answer ? 'color:#10B981;border-color:#10B981;' : ''}" onclick="toggleAutoAnswer(${d.id}, ${!d.auto_answer})">${d.auto_answer ? '✓ Auto-Answer ON' : 'Auto-Answer OFF'}</button>`;
    return `<div class="dev"><div style="display:flex;justify-content:space-between;align-items:center;"><strong>${esc(d.label)} (#${d.id})</strong><span class="pill ${pCls}">${pTxt}</span></div><div class="muted" style="margin-top:6px;">${parts.join(' · ') || 'No heartbeat yet'}</div>${aaBtn}</div>`;
  }).join('') : '<div class="muted">No devices yet.</div>';

  const tbody = document.getElementById('callsBody');
  // Preserve active audio player DOM nodes so 2s polling does not interrupt playback
  const savedAudioNodes = new Map();
  tbody.querySelectorAll('audio[data-call-id]').forEach(el => {
    if (!el.paused || el.currentTime > 0) {
      savedAudioNodes.set(el.getAttribute('data-call-id'), el);
    }
  });
  tbody.innerHTML = data.calls.length ? data.calls.map(c => {
    const tags = [];
    if (c.direction === 'incoming') tags.push(`<span class="pill pill-blue">INCOMING</span>`);
    if (c.conference_group) tags.push(`<span class="pill pill-blue">CONF</span>`);
    if (c.audio_file) tags.push(`<span class="pill pill-warn">AUDIO</span>`);
    if (c.stream_audio) tags.push(`<span class="pill pill-on">STREAM</span>`);
    const audioHtml = c.has_stream
      ? `<div style="display:flex;align-items:center;gap:6px;" data-audio-slot="${c.id}"><audio data-call-id="${c.id}" controls preload="none" src="audio.php?action=stream&call_id=${c.id}"></audio><button class="sec" type="button" title="Refresh latest chunk" onclick="refreshAudio(${c.id})">↻</button></div>`
      : '<span class="muted">—</span>';
    const actions = [];
    if (c.can_hangup) actions.push(`<button class="hangup" type="button" onclick="hangupCall(${c.id})">Hangup</button>`);
    actions.push(`<button class="redial" type="button" onclick="callAgain(${c.id})">Call Again</button>`);
    const err = c.error_message ? `<div class="muted" style="color:#FCA5A5;">${esc(c.error_message)}</div>` : '';
    return `<tr>
      <td>#${c.id}</td>
      <td>${esc(c.device_label)}</td>
      <td>${esc(c.phone)} ${tags.join(' ')}${err}</td>
      <td><span class="pill ${pillClass(c.status)}">${esc(c.status)}</span></td>
      <td>${audioHtml}</td>
      <td>${c.duration_sec}s</td>
      <td><div class="actions">${actions.join('')}</div></td>
    </tr>`;
  }).join('') : '<tr><td colspan="7" class="muted">No calls yet.</td></tr>';

  lastContacts = data.contacts || [];
  renderContacts();

  lastLogs = data.logs || [];
  const errBadge = document.getElementById('logErrorBadge');
  const errCount = k.error_logs || 0;
  if (errCount > 0) {
    errBadge.style.display = 'inline-block';
    errBadge.textContent = errCount + (errCount === 1 ? ' error' : ' errors');
  } else {
    errBadge.style.display = 'none';
  }
  renderLogs();
  savedAudioNodes.forEach((oldAudio, cid) => {
    const slot = tbody.querySelector(`[data-audio-slot="${cid}"]`);
    if (slot) {
      const placeholder = slot.querySelector('audio');
      if (placeholder) placeholder.replaceWith(oldAudio);
    }
  });
  // Trigger local JS PC playback 1s after a call becomes active & stop immediately on call end
  (data.calls || []).forEach(c => {
    const cid = String(c.id);
    const isEnded = (c.status === 'ended' || c.status === 'failed' || c.status === 'cancelled');

    // Stop currently playing PC clip when its call ends
    if (isEnded && localAudioCallId === cid) {
      stopLocalAudio();
    }

    // Stop Gemini Live session when its call ends
    if (isEnded && geminiCallId === cid) {
      stopGeminiLive();
    }

    // Auto-start Gemini Live 1s after call becomes active if enabled
    if (document.getElementById('geminiAutoCheck')?.checked && !geminiPc && !geminiStartedCalls.has(cid)) {
      if (c.status === 'active') {
        if (!geminiAutoTimers.has(cid)) {
          setGeminiStatus(`Call #${c.id} active — starting Gemini Live in 1s…`);
          const gtid = setTimeout(() => {
            geminiAutoTimers.delete(cid);
            if (!geminiPc && !geminiStartedCalls.has(cid)) {
              geminiStartedCalls.add(cid);
              startGeminiLive(cid);
            }
          }, 1000);
          geminiAutoTimers.set(cid, gtid);
        }
      } else if (isEnded && geminiAutoTimers.has(cid)) {
        clearTimeout(geminiAutoTimers.get(cid));
        geminiAutoTimers.delete(cid);
      }
    }

    if (pendingLocalAudio.has(cid) && !playedLocalAudio.has(cid)) {
      if (c.status === 'active') {
        if (!pendingLocalTimers.has(cid)) {
          const fname = pendingLocalAudio.get(cid);
          const st = document.getElementById('localAudioStatus');
          if (st) st.textContent = `Call #${c.id} active — starting PC audio in 1s…`;
          const tid = setTimeout(() => {
            pendingLocalTimers.delete(cid);
            if (!pendingLocalAudio.has(cid) || playedLocalAudio.has(cid)) return;
            playedLocalAudio.add(cid);
            pendingLocalAudio.delete(cid);
            playLocalClip(fname, `Call #${c.id}`, cid);
          }, 1000);
          pendingLocalTimers.set(cid, tid);
        }
      } else if (isEnded) {
        pendingLocalAudio.delete(cid);
        if (pendingLocalTimers.has(cid)) {
          clearTimeout(pendingLocalTimers.get(cid));
          pendingLocalTimers.delete(cid);
        }
      }
    }
  });
  document.getElementById('syncText').textContent = 'Live · ' + new Date().toLocaleTimeString();
}

function refreshAudio(callId) {
  const el = document.querySelector(`audio[data-call-id="${callId}"]`);
  if (!el) return;
  el.src = `audio.php?action=stream&call_id=${callId}&_t=${Date.now()}`;
  el.load();
  el.play().catch(() => {});
}

async function poll() {
  try {
    const r = await fetch('index.php?ajax=1', { cache: 'no-store', credentials: 'same-origin' });
    const data = await r.json();
    render(data);
    document.getElementById('liveDot').style.background = '#10B981';
  } catch (e) {
    document.getElementById('liveDot').style.background = '#EF4444';
  }
}

async function placeCall(mode) {
  const deviceId = document.getElementById('deviceSelect').value;
  const phone = document.getElementById('phoneInput').value.trim();
  const audioFile = document.getElementById('audioSelect').value;
  const speaker = document.getElementById('speakerCheck').checked;
  const streamAudio = document.getElementById('streamCheck').checked;
  const playLocal = document.getElementById('playLocalCheck').checked;
  if (!deviceId || !phone) { showToast('Select a line and enter phone number(s).', false); return; }
  // Only send audio_file to phone if NOT playing locally on PC
  const phoneAudioFile = playLocal ? '' : audioFile;
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: mode, device_id: Number(deviceId), phone, audio_file: phoneAudioFile, speaker, stream_audio: streamAudio, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed'), !!res.ok);
  if (res.ok) {
    if (playLocal && audioFile && Array.isArray(res.call_ids)) {
      res.call_ids.forEach(cid => pendingLocalAudio.set(String(cid), audioFile));
      const st = document.getElementById('localAudioStatus');
      if (st) st.textContent = 'Armed for PC playback when call becomes active…';
    }
    document.getElementById('phoneInput').value = '';
  }
  if (res.snapshot) render(res.snapshot);
}

document.getElementById('uploadForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const fileEl = document.getElementById('audioFileInput');
  if (!fileEl.files.length) return;
  const fd = new FormData();
  fd.append('audio', fileEl.files[0]);
  fd.append('_csrf', CSRF);
  const r = await fetch('audio.php?action=upload', { method: 'POST', credentials: 'same-origin', body: fd });
  const res = await r.json();
  showToast(res.ok ? 'Uploaded: ' + res.original_name : (res.error || 'Upload failed'), !!res.ok);
  fileEl.value = '';
  poll();
});

async function deleteClip(id) {
  const r = await fetch('audio.php?action=delete', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ id, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? 'Clip deleted.' : 'Delete failed.', !!res.ok);
  poll();
}

async function hangupCall(id) {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'hangup', call_id: id, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : 'Failed.', !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

async function toggleAutoAnswer(deviceId, enabled) {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'toggle_auto_answer', device_id: Number(deviceId), enabled: !!enabled, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed.'), !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

function renderContacts() {
  const q = (document.getElementById('contactSearch').value || '').trim().toLowerCase();
  const filtered = lastContacts.filter(ct =>
    !q ||
    (ct.name || '').toLowerCase().includes(q) ||
    (ct.phone || '').toLowerCase().includes(q) ||
    (ct.notes || '').toLowerCase().includes(q)
  );
  const tbody = document.getElementById('contactsBody');
  tbody.innerHTML = filtered.length ? filtered.map(ct => `<tr>
    <td><strong>${esc(ct.name)}</strong></td>
    <td><code>${esc(ct.phone)}</code></td>
    <td class="muted">${esc(ct.notes || '—')}</td>
    <td><div class="actions">
      <button class="redial" type="button" onclick="dialNumber('${escJs(ct.phone)}')">Call</button>
      <button class="sec" type="button" onclick="fillDialBox('${escJs(ct.phone)}')">Fill</button>
      <button class="hangup" type="button" onclick="deleteContact(${ct.id})">Delete</button>
    </div></td>
  </tr>`).join('') : `<tr><td colspan="4" class="muted">${q ? 'No matching contacts.' : 'No contacts saved yet.'}</td></tr>`;
}

function setLogFilter(level) {
  logFilter = level;
  ['all', 'error', 'warn', 'info'].forEach(l => {
    const el = document.getElementById('logFilter-' + l);
    if (el) el.classList.toggle('active', l === level);
  });
  renderLogs();
}

function renderLogs() {
  const box = document.getElementById('logsBox');
  const filtered = lastLogs.filter(lg => logFilter === 'all' || lg.level === logFilter);
  if (!filtered.length) {
    box.innerHTML = `<div class="muted" style="padding:12px;">No ${logFilter === 'all' ? '' : logFilter + ' '}logs yet.</div>`;
    return;
  }
  box.innerHTML = filtered.map(lg => {
    const lvlCls = lg.level === 'error' ? 'pill-err' : (lg.level === 'warn' ? 'pill-warn' : 'pill-blue');
    const srcCls = lg.source === 'gemini' ? 'pill-warn' : 'pill-off';
    const ctxHtml = lg.context ? `<div class="log-ctx">${esc(lg.context)}</div>` : '';
    return `<div class="log-row lvl-${esc(lg.level)}">
      <span class="muted">${esc(lg.time_label)}</span>
      <span><span class="pill ${lvlCls}">${esc(lg.level)}</span></span>
      <span class="log-src"><span class="pill ${srcCls}">${esc(lg.source)}</span></span>
      <div>${esc(lg.message)}${ctxHtml}</div>
    </div>`;
  }).join('');
}

async function callAgain(id) {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'redial', call_id: id, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Call again failed.'), !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

async function dialNumber(phone) {
  const deviceId = document.getElementById('deviceSelect').value;
  const audioFile = document.getElementById('audioSelect').value;
  const speaker = document.getElementById('speakerCheck').checked;
  const streamAudio = document.getElementById('streamCheck').checked;
  const playLocal = document.getElementById('playLocalCheck').checked;
  if (!deviceId) { showToast('Select an active calling line first.', false); return; }
  const phoneAudioFile = playLocal ? '' : audioFile;
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'dial', device_id: Number(deviceId), phone, audio_file: phoneAudioFile, speaker, stream_audio: streamAudio, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed'), !!res.ok);
  if (res.ok && playLocal && audioFile && Array.isArray(res.call_ids)) {
    res.call_ids.forEach(cid => pendingLocalAudio.set(String(cid), audioFile));
  }
  if (res.snapshot) render(res.snapshot);
}

function fillDialBox(phone) {
  const input = document.getElementById('phoneInput');
  const cur = input.value.trim();
  input.value = cur ? (cur + ', ' + phone) : phone;
  input.focus();
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

document.getElementById('contactForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const name = document.getElementById('contactName').value.trim();
  const phone = document.getElementById('contactPhone').value.trim();
  const notes = document.getElementById('contactNotes').value.trim();
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'add_contact', name, phone, notes, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed to save contact.'), !!res.ok);
  if (res.ok) {
    document.getElementById('contactName').value = '';
    document.getElementById('contactPhone').value = '';
    document.getElementById('contactNotes').value = '';
  }
  if (res.snapshot) render(res.snapshot);
});

async function deleteContact(id) {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'delete_contact', contact_id: id, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed.'), !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

async function clearLogs() {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'clear_logs', _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : 'Failed.', !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

async function clearHistory() {
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: 'clear_history', _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : 'Failed.', !!res.ok);
  if (res.snapshot) render(res.snapshot);
}

// -------- Gemini Live API (v1beta WebRTC via PC Mic) --------
let geminiPc = null;
let geminiStream = null;
let geminiDc = null;
let geminiMuted = false;
let geminiCallId = null;
let geminiMicCtx = null;
let geminiMicRaf = null;
let geminiGreetingSent = false;
const geminiStartedCalls = new Set();
const geminiAutoTimers = new Map();
const geminiTranscripts = new Map();

function startGeminiMicMeter(stream) {
  stopGeminiMicMeter();
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    geminiMicCtx = new AudioCtx();
    const src = geminiMicCtx.createMediaStreamSource(stream);
    const analyser = geminiMicCtx.createAnalyser();
    analyser.fftSize = 256;
    src.connect(analyser);
    const buf = new Uint8Array(analyser.frequencyBinCount);
    const bar = document.getElementById('geminiMicBar');
    const tick = () => {
      if (!geminiMicCtx) return;
      analyser.getByteTimeDomainData(buf);
      let sum = 0;
      for (let i = 0; i < buf.length; i++) {
        const v = (buf[i] - 128) / 128;
        sum += v * v;
      }
      const rms = Math.sqrt(sum / buf.length);
      const pct = Math.min(100, Math.round(rms * 320));
      if (bar) {
        bar.style.width = pct + '%';
        bar.style.background = pct > 6 ? '#10B981' : '#334155';
      }
      geminiMicRaf = requestAnimationFrame(tick);
    };
    tick();
  } catch (e) {}
}

function stopGeminiMicMeter() {
  if (geminiMicRaf) {
    cancelAnimationFrame(geminiMicRaf);
    geminiMicRaf = null;
  }
  if (geminiMicCtx) {
    try { geminiMicCtx.close(); } catch (e) {}
    geminiMicCtx = null;
  }
  const bar = document.getElementById('geminiMicBar');
  if (bar) bar.style.width = '0%';
}

function unmuteGeminiAudio() {
  const audioEl = document.getElementById('geminiRemoteAudio');
  const btn = document.getElementById('btnGeminiUnmute');
  if (!audioEl) return;
  audioEl.muted = false;
  audioEl.volume = 1.0;
  audioEl.play().then(() => {
    if (btn) btn.style.display = 'none';
    showToast('Gemini audio enabled.', true);
    reportClientLog('info', 'gemini', 'User enabled Gemini audio playback');
  }).catch((e) => {
    showToast('Could not play audio: ' + (e?.message || e), false);
    reportClientLog('warn', 'gemini', 'Manual Gemini audio play failed: ' + (e?.message || e));
  });
}

function sendGeminiTextTurn(text, isGreeting = false) {
  if (!geminiDc || geminiDc.readyState !== 'open') {
    if (!isGreeting) showToast('Gemini DataChannel is not open yet.', false);
    return false;
  }
  const clean = String(text || '').trim();
  if (!clean) return false;
  try {
    geminiDc.send(JSON.stringify({
      clientContent: {
        turns: [{ role: 'user', parts: [{ text: clean }] }],
        turnComplete: true,
      },
    }));
    reportClientLog('info', 'gemini', (isGreeting ? 'Sent opening greeting: ' : 'Sent text prompt: ') + clean);
    return true;
  } catch (e) {
    reportClientLog('error', 'gemini', 'Failed to send text to Gemini: ' + (e?.message || e));
    return false;
  }
}

function sendGeminiTestText() {
  const input = document.getElementById('geminiGreetingInput');
  const text = (input?.value || '').trim();
  if (!text) { showToast('Enter a message to send to Gemini.', false); return; }
  if (sendGeminiTextTurn(text, false)) {
    showToast('Sent prompt to Gemini.', true);
  }
}

function setGeminiBadge(text, cls) {
  const b = document.getElementById('geminiBadge');
  if (!b) return;
  b.textContent = text;
  b.className = 'pill ' + cls;
}

function setGeminiStatus(text) {
  const el = document.getElementById('geminiStatus');
  if (el) el.textContent = text;
}

function toggleGeminiSettings() {
  const box = document.getElementById('geminiSettings');
  if (!box) return;
  box.style.display = box.style.display === 'none' ? 'block' : 'none';
}

async function loadGeminiConfig() {
  try {
    const r = await fetch('gemini_live.php?action=config', { cache: 'no-store', credentials: 'same-origin' });
    const res = await r.json();
    if (!res.ok) return;
    document.getElementById('geminiVoiceInput').value = res.voice || 'Fola';
    document.getElementById('geminiLangInput').value = res.language || 'en-US';
    document.getElementById('geminiPersonaInput').value = res.system_instruction || '';
    document.getElementById('geminiKeyStatus').textContent = res.has_key
      ? `API key configured (${res.key_source}). Leave key blank to keep it.`
      : 'No Gemini API key saved yet.';
  } catch (e) {}
}

async function saveGeminiConfig() {
  const apiKey = document.getElementById('geminiKeyInput').value.trim();
  const voice = document.getElementById('geminiVoiceInput').value.trim() || 'Fola';
  const language = document.getElementById('geminiLangInput').value.trim() || 'en-US';
  const systemInstruction = document.getElementById('geminiPersonaInput').value.trim();
  const r = await fetch('gemini_live.php?action=save_config', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ api_key: apiKey, voice, language, system_instruction: systemInstruction, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? 'Gemini Live settings saved.' : (res.error || 'Save failed'), !!res.ok);
  if (res.ok) {
    document.getElementById('geminiKeyInput').value = '';
    loadGeminiConfig();
  }
}

function renderGeminiTranscript(ev) {
  const box = document.getElementById('geminiTranscript');
  if (!box || !ev || !ev.event_type) return;
  if (ev.event_type === 'output.transcript.start' || ev.event_type === 'output.transcript.delta' || ev.event_type === 'output.transcript.stop') {
    const tid = ev.transcript_id || (ev.source || 'model');
    const prev = geminiTranscripts.get(tid) || { source: ev.source || 'model', text: '' };
    if (typeof ev.text === 'string') {
      if (ev.event_type === 'output.transcript.delta') prev.text += ev.text;
      else if (ev.text) prev.text = ev.text;
    }
    geminiTranscripts.set(tid, prev);
    const items = Array.from(geminiTranscripts.values()).slice(-6);
    box.style.display = 'block';
    box.innerHTML = items.map(t =>
      `<div><strong style="color:${t.source === 'user' ? '#60A5FA' : '#10B981'};">${t.source === 'user' ? 'Caller' : 'Gemini'}:</strong> ${esc(t.text)}</div>`
    ).join('');
    box.scrollTop = box.scrollHeight;
  }
}

async function startGeminiLive(callId = null) {
  if (geminiPc) return;
  try {
    setGeminiBadge('CONNECTING', 'pill-warn');
    setGeminiStatus('Requesting PC microphone…');
    geminiStream = await navigator.mediaDevices.getUserMedia({
      audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
    });
    const micTrack = geminiStream.getAudioTracks()[0];
    reportClientLog('info', 'gemini', 'Mic acquired: ' + (micTrack?.label || 'default microphone'));
    startGeminiMicMeter(geminiStream);
    geminiCallId = callId !== null ? String(callId) : null;
    geminiMuted = false;
    geminiGreetingSent = false;
    geminiTranscripts.clear();

    const startRes = await fetch('gemini_live.php?action=start', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify({
        voice: document.getElementById('geminiVoiceInput').value.trim() || 'Fola',
        language: document.getElementById('geminiLangInput').value.trim() || 'en-US',
        system_instruction: document.getElementById('geminiPersonaInput').value.trim(),
        _csrf: CSRF,
      }),
    });
    const startData = await startRes.json();
    if (!startData.ok) {
      throw new Error(startData.error || 'Failed to create Gemini Live session');
    }

    geminiPc = new RTCPeerConnection();
    const audioEl = document.getElementById('geminiRemoteAudio');
    const unmuteBtn = document.getElementById('btnGeminiUnmute');
    geminiPc.ontrack = (e) => {
      reportClientLog('info', 'gemini', 'Remote audio track received from Gemini', { kind: e.track?.kind || 'audio' });
      if (audioEl && e.streams && e.streams[0]) {
        audioEl.srcObject = e.streams[0];
        audioEl.muted = false;
        audioEl.volume = 1.0;
        audioEl.play().then(() => {
          if (unmuteBtn) unmuteBtn.style.display = 'none';
        }).catch((playErr) => {
          if (unmuteBtn) unmuteBtn.style.display = 'inline-block';
          setGeminiStatus('Audio blocked by browser — click "Enable Audio" or Play.');
          reportClientLog('warn', 'gemini', 'Browser blocked Gemini audio autoplay: ' + (playErr?.message || playErr));
        });
      }
    };
    geminiStream.getAudioTracks().forEach(track => geminiPc.addTrack(track, geminiStream));
    geminiDc = geminiPc.createDataChannel('events');
    geminiDc.onopen = () => {
      reportClientLog('info', 'gemini', 'Gemini events DataChannel open', { call_id: geminiCallId });
      const btnSend = document.getElementById('btnGeminiSend');
      if (btnSend) btnSend.style.display = 'inline-block';
      const greeting = (document.getElementById('geminiGreetingInput')?.value || '').trim();
      if (greeting && !geminiGreetingSent) {
        geminiGreetingSent = true;
        setTimeout(() => sendGeminiTextTurn(greeting, true), 400);
      }
    };
    geminiDc.onerror = (ev) => {
      reportClientLog('error', 'gemini', 'Gemini data channel error', { call_id: geminiCallId, type: ev?.type || 'error' });
    };
    geminiDc.onmessage = (msg) => {
      try {
        const ev = JSON.parse(msg.data);
        if (ev && (ev.type === 'error' || ev.event_type === 'error' || ev.error)) {
          const emsg = (ev.error && ev.error.message) ? ev.error.message : (ev.message || JSON.stringify(ev));
          reportClientLog('error', 'gemini', 'Gemini Live event error: ' + emsg, { call_id: geminiCallId });
        }
        renderGeminiTranscript(ev);
      } catch (e) {}
    };
    geminiPc.oniceconnectionstatechange = () => {
      if (!geminiPc) return;
      const ice = geminiPc.iceConnectionState;
      if (ice === 'failed' || ice === 'disconnected') {
        reportClientLog(ice === 'failed' ? 'error' : 'warn', 'gemini', 'Gemini ICE state: ' + ice, { call_id: geminiCallId });
      }
    };
    geminiPc.onconnectionstatechange = () => {
      if (!geminiPc) return;
      const st = geminiPc.connectionState;
      if (st === 'connected') {
        setGeminiBadge('LIVE', 'pill-on');
        setGeminiStatus('Connected — listening on PC mic & speaking via PC audio.');
        reportClientLog('info', 'gemini', 'Gemini Live WebRTC connected', { call_id: geminiCallId });
      } else if (st === 'failed' || st === 'closed' || st === 'disconnected') {
        reportClientLog(st === 'failed' ? 'error' : 'warn', 'gemini', 'Gemini Live WebRTC state: ' + st, { call_id: geminiCallId });
        stopGeminiLive();
      }
    };

    const offer = await geminiPc.createOffer();
    await geminiPc.setLocalDescription(offer);
    await new Promise(resolve => {
      if (geminiPc.iceGatheringState === 'complete') return resolve();
      const check = () => {
        if (!geminiPc || geminiPc.iceGatheringState === 'complete') {
          if (geminiPc) geminiPc.removeEventListener('icegatheringstatechange', check);
          resolve();
        }
      };
      geminiPc.addEventListener('icegatheringstatechange', check);
      setTimeout(resolve, 2500);
    });

    setGeminiStatus('Negotiating WebRTC with Gemini Live…');
    const sdpRes = await fetch('gemini_live.php?action=webrtc', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify({ interaction_id: startData.interaction_id, offer_sdp: geminiPc.localDescription.sdp, _csrf: CSRF }),
    });
    const sdpData = await sdpRes.json();
    if (!sdpData.ok) {
      throw new Error(sdpData.error || 'WebRTC SDP exchange failed');
    }

    await geminiPc.setRemoteDescription({ type: 'answer', sdp: sdpData.answer_sdp });
    document.getElementById('btnGeminiStart').style.display = 'none';
    document.getElementById('btnGeminiMute').style.display = 'inline-block';
    document.getElementById('btnGeminiStop').style.display = 'inline-block';
    setGeminiBadge('LIVE', 'pill-on');
    setGeminiStatus('Gemini Live active — talking via PC mic & speaker.');
  } catch (err) {
    const emsg = err && err.message ? err.message : String(err || 'Gemini Live failed to start.');
    reportClientLog('error', 'gemini', 'Gemini Live start error: ' + emsg, { call_id: geminiCallId });
    showToast(emsg, false);
    stopGeminiLive();
    setGeminiStatus('Error: ' + emsg);
  }
}

function toggleGeminiMute() {
  if (!geminiStream) return;
  geminiMuted = !geminiMuted;
  geminiStream.getAudioTracks().forEach(t => { t.enabled = !geminiMuted; });
  const btn = document.getElementById('btnGeminiMute');
  if (btn) btn.textContent = geminiMuted ? 'Unmute Mic' : 'Mute Mic';
  setGeminiStatus(geminiMuted ? 'PC mic muted.' : 'Gemini Live active — talking via PC mic & speaker.');
}

function stopGeminiLive() {
  stopGeminiMicMeter();
  if (geminiDc) {
    try { geminiDc.close(); } catch (e) {}
    geminiDc = null;
  }
  if (geminiPc) {
    try { geminiPc.close(); } catch (e) {}
    geminiPc = null;
  }
  if (geminiStream) {
    try { geminiStream.getTracks().forEach(t => t.stop()); } catch (e) {}
    geminiStream = null;
  }
  const audioEl = document.getElementById('geminiRemoteAudio');
  if (audioEl) audioEl.srcObject = null;
  geminiCallId = null;
  geminiMuted = false;
  geminiGreetingSent = false;
  document.getElementById('btnGeminiStart').style.display = 'inline-block';
  document.getElementById('btnGeminiMute').style.display = 'none';
  document.getElementById('btnGeminiMute').textContent = 'Mute Mic';
  document.getElementById('btnGeminiStop').style.display = 'none';
  const btnSend = document.getElementById('btnGeminiSend');
  if (btnSend) btnSend.style.display = 'none';
  const btnUnmute = document.getElementById('btnGeminiUnmute');
  if (btnUnmute) btnUnmute.style.display = 'none';
  setGeminiBadge('OFFLINE', 'pill-off');
  setGeminiStatus('Listens via PC mic and speaks through PC speaker / TRRS cable (gemini-live-1 WebRTC).');
}

poll();
loadGeminiConfig();
setInterval(poll, 2000);
</script>
</body>
</html>
