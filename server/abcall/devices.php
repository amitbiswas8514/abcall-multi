<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
call_require_admin();

$pdo = call_db();
$error = '';
$createdToken = '';
$createdApiKey = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    call_verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '' || strlen($label) > 80) {
            $error = 'Enter a device name (1-80 chars).';
        } else {
            $createdToken = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO devices (label, token_hash, created_at) VALUES (?, ?, ?)')
                ->execute([$label, hash('sha256', $createdToken), time()]);
        }
    } elseif ($action === 'revoke') {
        $id = filter_var($_POST['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $pdo->prepare('UPDATE devices SET active = 0 WHERE id = ?')->execute([$id]);
        }
    } elseif ($action === 'create_api_key') {
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '' || strlen($label) > 80) {
            $error = 'Enter an API key label (1-80 chars).';
        } else {
            $createdApiKey = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO api_keys (label, key_hash, created_at) VALUES (?, ?, ?)')
                ->execute([$label, hash('sha256', $createdApiKey), time()]);
        }
    } elseif ($action === 'revoke_api_key') {
        $id = filter_var($_POST['api_key_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $pdo->prepare('UPDATE api_keys SET active = 0 WHERE id = ?')->execute([$id]);
        }
    }
}

$devices = $pdo->query('SELECT * FROM devices ORDER BY created_at DESC')->fetchAll();
$apiKeys = $pdo->query('SELECT id, label, active, last_used, created_at FROM api_keys ORDER BY created_at DESC')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Devices &amp; API Keys · ABCall Multi</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, sans-serif; background: #0B1120; color: #F8FAFC; margin: 0; padding: 24px; }
  .wrap { max-width: 960px; margin: 0 auto; }
  nav { display: flex; gap: 10px; margin-bottom: 20px; align-items: center; }
  nav a, nav button { background: #131C31; border: 1px solid #23304D; color: #F8FAFC; text-decoration: none; padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; }
  .card { background: #131C31; border: 1px solid #23304D; border-radius: 14px; padding: 18px; margin-bottom: 14px; }
  label { display: block; font-size: 12px; color: #94A3B8; margin-top: 10px; }
  input { width: 100%; background: #0F172A; border: 1px solid #23304D; border-radius: 8px; padding: 9px 10px; color: #F8FAFC; margin-top: 4px; }
  button.primary { background: #10B981; color: #fff; border: none; border-radius: 8px; padding: 9px 14px; font-weight: 700; margin-top: 10px; cursor: pointer; }
  button.danger { background: rgba(239,68,68,.2); color: #FCA5A5; border: 1px solid rgba(239,68,68,.4); border-radius: 8px; padding: 6px 12px; cursor: pointer; font-weight: 600; }
  .token { background: #0F172A; border: 1px solid #10B981; padding: 10px; border-radius: 8px; font-family: ui-monospace, monospace; font-size: 13px; word-break: break-all; margin-top: 8px; }
  .muted { color: #64748B; font-size: 13px; }
  .error { color: #FCA5A5; }
</style>
</head>
<body>
<div class="wrap">
  <nav>
    <a href="index.php">← Dashboard</a>
    <form method="post" action="logout.php" style="margin:0"><input type="hidden" name="_csrf" value="<?= call_escape(call_csrf_token()) ?>"><button type="submit">Sign out</button></form>
  </nav>
  <h1>Devices &amp; API Keys <span style="font-size:13px;color:#60A5FA;">· by Amit Biswas</span></h1>
  <?php if ($error !== ''): ?><p class="error"><?= call_escape($error) ?></p><?php endif ?>
  <?php if ($createdToken !== ''): ?><div class="card"><strong>Copy this device token now (shown once):</strong><div class="token"><?= call_escape($createdToken) ?></div></div><?php endif ?>
  <?php if ($createdApiKey !== ''): ?><div class="card"><strong>Copy this REST API key now (shown once):</strong><div class="token"><?= call_escape($createdApiKey) ?></div></div><?php endif ?>

  <div class="grid">
    <div class="card">
      <h2 style="margin:0">New Device Token</h2>
      <p class="muted">One unique token per Android calling line.</p>
      <form method="post" action="devices.php">
        <input type="hidden" name="_csrf" value="<?= call_escape(call_csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <label>Device name</label>
        <input name="label" maxlength="80" placeholder="Calling Line 1" required>
        <button class="primary" type="submit">Create Device Token</button>
      </form>
    </div>
    <div class="card">
      <h2 style="margin:0">New REST API Key</h2>
      <p class="muted">For external apps calling <code>api.php</code>.</p>
      <form method="post" action="devices.php">
        <input type="hidden" name="_csrf" value="<?= call_escape(call_csrf_token()) ?>">
        <input type="hidden" name="action" value="create_api_key">
        <label>API key label</label>
        <input name="label" maxlength="80" placeholder="CRM Dialer" required>
        <button class="primary" type="submit">Create API Key</button>
      </form>
    </div>
  </div>

  <h2>Registered Devices</h2>
  <?php foreach ($devices as $d): ?>
    <div class="card">
      <strong><?= call_escape($d['label']) ?></strong> <span class="muted">(ID: <?= (int) $d['id'] ?>)</span>
      <p class="muted"><?= $d['device_id'] ? 'Paired: '.call_escape(substr($d['device_id'], 0, 8)).'…' : 'Not paired yet' ?> · <?= $d['active'] ? 'Active' : 'Revoked' ?> · State: <?= call_escape($d['current_call_state']) ?></p>
      <?php if ($d['active']): ?><form method="post" action="devices.php"><input type="hidden" name="_csrf" value="<?= call_escape(call_csrf_token()) ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="device_id" value="<?= (int) $d['id'] ?>"><button class="danger" type="submit">Revoke</button></form><?php endif ?>
    </div>
  <?php endforeach ?>

  <h2>REST API Keys</h2>
  <?php foreach ($apiKeys as $k): ?>
    <div class="card">
      <strong><?= call_escape($k['label']) ?></strong>
      <p class="muted"><?= $k['active'] ? 'Active' : 'Revoked' ?> · <?= $k['last_used'] ? 'Last used: '.date('Y-m-d H:i', (int) $k['last_used']) : 'Never used' ?></p>
      <?php if ($k['active']): ?><form method="post" action="devices.php"><input type="hidden" name="_csrf" value="<?= call_escape(call_csrf_token()) ?>"><input type="hidden" name="action" value="revoke_api_key"><input type="hidden" name="api_key_id" value="<?= (int) $k['id'] ?>"><button class="danger" type="submit">Revoke</button></form><?php endif ?>
    </div>
  <?php endforeach ?>
</div>
</body>
</html>
