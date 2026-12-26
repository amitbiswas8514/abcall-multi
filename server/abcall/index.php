<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
call_require_admin();

$pdo = call_db();
$now = time();

function build_dashboard_snapshot(PDO $pdo, int $now): array
{
    $devices = $pdo->query(
        'SELECT d.id, d.label, d.device_id, d.active, d.last_seen, d.battery_level, d.app_version,
                d.current_call_state, d.current_call_phone
         FROM devices d
         ORDER BY d.created_at DESC'
    )->fetchAll();

    $onlineCount = 0;
    foreach ($devices as &$d) {
        $d['id'] = (int) $d['id'];
        $d['active'] = (bool) $d['active'];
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
        'SELECT c.id, c.target_device_id, d.label AS device_label, c.phone, c.speaker,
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
        ],
        'devices' => $devices,
        'calls' => $calls,
        'clips' => $clips,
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
        call_json(['ok' => true, 'message' => $msg, 'call_ids' => $ids, 'snapshot' => build_dashboard_snapshot($pdo, $now)], 201);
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
        call_json(['ok' => true, 'message' => "Hangup sent for call #{$id}.", 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
    }

    if ($action === 'clear_history') {
        $pdo->exec("DELETE FROM calls WHERE status IN ('ended','failed','cancelled')");
        call_json(['ok' => true, 'message' => 'Finished call history cleared.', 'snapshot' => build_dashboard_snapshot($pdo, $now)]);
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
  button.sec { background: #0F172A; color: #94A3B8; border: 1px solid #23304D; border-radius: 8px; padding: 5px 11px; font-size: 12px; cursor: pointer; }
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
      </div>
      <div class="dial-row" style="margin-bottom:0;">
        <button class="dial" type="button" onclick="placeCall('dial')">Call Now</button>
        <button class="conf" type="button" onclick="placeCall('conference')">Start Conference</button>
      </div>
      <div class="muted" style="margin-top:8px;">Tip: For conference calls, enter 2+ numbers separated by commas. Pre-recorded clips play over speakerphone during the call.</div>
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
    <div class="card-head"><h2>Calling Lines</h2></div>
    <div id="devicesGrid" class="devices"><div class="muted">Loading devices…</div></div>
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

  <footer>Built by <strong>Amit Biswas</strong> (<code>@amitbiswas8514</code>) · ABCall Multi Live Call Server</footer>
</div>
<div id="toast"></div>

<script>
let CSRF = <?= json_encode($csrf) ?>;
let toastTimer = null;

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
    `<div class="clip"><span>${esc(c.original_name)} <span class="muted">(${Math.round(c.size_bytes/1024)} KB)</span></span><button class="sec" type="button" onclick="deleteClip(${c.id})">Delete</button></div>`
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
    return `<div class="dev"><div style="display:flex;justify-content:space-between;align-items:center;"><strong>${esc(d.label)} (#${d.id})</strong><span class="pill ${pCls}">${pTxt}</span></div><div class="muted" style="margin-top:6px;">${parts.join(' · ') || 'No heartbeat yet'}</div></div>`;
  }).join('') : '<div class="muted">No devices yet.</div>';

  const tbody = document.getElementById('callsBody');
  tbody.innerHTML = data.calls.length ? data.calls.map(c => {
    const tags = [];
    if (c.conference_group) tags.push(`<span class="pill pill-blue">CONF</span>`);
    if (c.audio_file) tags.push(`<span class="pill pill-warn">AUDIO</span>`);
    if (c.stream_audio) tags.push(`<span class="pill pill-on">STREAM</span>`);
    const audioHtml = c.has_stream
      ? `<audio controls preload="none" src="audio.php?action=stream&call_id=${c.id}&_t=${Date.now()}"></audio>`
      : '<span class="muted">—</span>';
    const btn = c.can_hangup ? `<button class="hangup" type="button" onclick="hangupCall(${c.id})">Hangup</button>` : '<span class="muted">—</span>';
    const err = c.error_message ? `<div class="muted" style="color:#FCA5A5;">${esc(c.error_message)}</div>` : '';
    return `<tr>
      <td>#${c.id}</td>
      <td>${esc(c.device_label)}</td>
      <td>${esc(c.phone)} ${tags.join(' ')}${err}</td>
      <td><span class="pill ${pillClass(c.status)}">${esc(c.status)}</span></td>
      <td>${audioHtml}</td>
      <td>${c.duration_sec}s</td>
      <td>${btn}</td>
    </tr>`;
  }).join('') : '<tr><td colspan="7" class="muted">No calls yet.</td></tr>';

  document.getElementById('syncText').textContent = 'Live · ' + new Date().toLocaleTimeString();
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
  if (!deviceId || !phone) { showToast('Select a line and enter phone number(s).', false); return; }
  const r = await fetch('index.php?ajax=1', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ action: mode, device_id: Number(deviceId), phone, audio_file: audioFile, speaker, stream_audio: streamAudio, _csrf: CSRF }),
  });
  const res = await r.json();
  showToast(res.ok ? res.message : (res.error || 'Failed'), !!res.ok);
  if (res.ok) document.getElementById('phoneInput').value = '';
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

poll();
setInterval(poll, 2000);
</script>
</body>
</html>
