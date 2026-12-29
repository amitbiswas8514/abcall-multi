<?php
declare(strict_types=1);

function call_headers(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
}

call_headers();

function call_json(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function call_db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $path = trim((string) getenv('CALL_GATEWAY_DB_PATH'));
    $allowLocalFallback = false;
    if ($path === '') {
        $path = __DIR__.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'abcall.sqlite';
        $allowLocalFallback = true;
    }

    $directory = dirname($path);
    if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
        throw new RuntimeException('Unable to create database directory.');
    }
    @chmod($directory, 0700);

    if ($allowLocalFallback) {
        $htaccess = $directory.DIRECTORY_SEPARATOR.'.htaccess';
        if (! file_exists($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes\nRequire all denied\n");
        }
    }

    $pdo = new PDO('sqlite:'.$path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS devices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        label TEXT NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        device_id TEXT UNIQUE,
        active INTEGER NOT NULL DEFAULT 1,
        auto_answer INTEGER NOT NULL DEFAULT 0,
        last_seen INTEGER,
        battery_level INTEGER,
        app_version TEXT,
        current_call_state TEXT NOT NULL DEFAULT 'idle',
        current_call_phone TEXT,
        created_at INTEGER NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS calls (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        target_device_id INTEGER NOT NULL REFERENCES devices(id),
        phone TEXT NOT NULL,
        direction TEXT NOT NULL DEFAULT 'outgoing',
        speaker INTEGER NOT NULL DEFAULT 0,
        conference_group TEXT,
        audio_file TEXT,
        stream_audio INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'queued'
            CHECK (status IN ('queued','dialing','ringing','active','ending','ended','failed','cancelled')),
        hangup_requested INTEGER NOT NULL DEFAULT 0,
        duration_sec INTEGER NOT NULL DEFAULT 0,
        error_message TEXT,
        locked_by TEXT,
        locked_at INTEGER,
        started_at INTEGER,
        ended_at INTEGER,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS calls_queue_idx ON calls(target_device_id, status, id)');

    // Safe auto-migration for existing DBs
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(calls)')->fetchAll() as $col) {
        $cols[(string) $col['name']] = true;
    }
    if (! isset($cols['conference_group'])) {
        $pdo->exec('ALTER TABLE calls ADD COLUMN conference_group TEXT');
    }
    if (! isset($cols['audio_file'])) {
        $pdo->exec('ALTER TABLE calls ADD COLUMN audio_file TEXT');
    }
    if (! isset($cols['stream_audio'])) {
        $pdo->exec('ALTER TABLE calls ADD COLUMN stream_audio INTEGER NOT NULL DEFAULT 0');
    }
    if (! isset($cols['direction'])) {
        $pdo->exec("ALTER TABLE calls ADD COLUMN direction TEXT NOT NULL DEFAULT 'outgoing'");
    }
    $devCols = [];
    foreach ($pdo->query('PRAGMA table_info(devices)')->fetchAll() as $col) {
        $devCols[(string) $col['name']] = true;
    }
    if (! isset($devCols['auto_answer'])) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN auto_answer INTEGER NOT NULL DEFAULT 0');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS audio_clips (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename TEXT NOT NULL UNIQUE,
        original_name TEXT NOT NULL,
        size_bytes INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS api_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        label TEXT NOT NULL,
        key_hash TEXT NOT NULL UNIQUE,
        active INTEGER NOT NULL DEFAULT 1,
        last_used INTEGER,
        created_at INTEGER NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY,
        value TEXT NOT NULL,
        updated_at INTEGER NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ip_hash TEXT NOT NULL,
        attempted_at INTEGER NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS contacts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        phone TEXT NOT NULL,
        notes TEXT,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS contacts_phone_idx ON contacts(phone)');

    $pdo->exec("CREATE TABLE IF NOT EXISTS logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        level TEXT NOT NULL DEFAULT 'info' CHECK (level IN ('info','warn','error')),
        source TEXT NOT NULL DEFAULT 'system',
        message TEXT NOT NULL,
        context TEXT,
        created_at INTEGER NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS logs_created_idx ON logs(id DESC)');

    @chmod($path, 0600);

    return $pdo;
}

function call_log(string $level, string $source, string $message, ?array $context = null): void
{
    try {
        $lvl = strtolower(trim($level));
        if (! in_array($lvl, ['info', 'warn', 'error'], true)) {
            $lvl = 'info';
        }
        $src = substr(preg_replace('/[^a-zA-Z0-9._-]/', '', strtolower(trim($source))) ?: 'system', 0, 32);
        $msg = substr(trim($message), 0, 500);
        if ($msg === '') {
            return;
        }
        $ctx = null;
        if ($context !== null && $context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $ctx = $encoded !== false ? substr($encoded, 0, 1000) : null;
        }
        $pdo = call_db();
        $pdo->prepare(
            'INSERT INTO logs (level, source, message, context, created_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$lvl, $src, $msg, $ctx, time()]);

        // Keep log table compact (latest 500 entries)
        $pdo->exec('DELETE FROM logs WHERE id NOT IN (SELECT id FROM logs ORDER BY id DESC LIMIT 500)');
    } catch (Throwable) {
        // Logging must never break normal request flow
    }
}

function call_get_setting(string $key, ?string $default = null): ?string
{
    $stmt = call_db()->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    $val = $stmt->fetchColumn();

    return $val === false ? $default : (string) $val;
}

function call_set_setting(string $key, string $value): void
{
    call_db()->prepare(
        'INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
    )->execute([$key, $value, time()]);
}

function call_admin_password_hash(): string
{
    $env = trim((string) getenv('CALL_GATEWAY_ADMIN_PASSWORD_HASH'));
    if ($env !== '') {
        return $env;
    }

    return (string) (call_get_setting('admin_password_hash', '') ?? '');
}

function call_is_setup_complete(): bool
{
    return call_admin_password_hash() !== '';
}

function call_is_https(): bool
{
    if (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }

    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function call_admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('abcall_admin');
    $scriptPath = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
    $cookiePath = str_replace('\\', '/', dirname($scriptPath));
    $cookiePath = $cookiePath === '.' || $cookiePath === '/' ? '/' : rtrim($cookiePath, '/').'/';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => call_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function call_require_admin(): void
{
    if (! call_is_setup_complete()) {
        header('Location: setup.php', true, 303);
        exit;
    }
    call_admin_session();
    if (empty($_SESSION['admin_authenticated'])) {
        header('Location: login.php', true, 303);
        exit;
    }
}

function call_csrf_token(): string
{
    call_admin_session();
    if (! isset($_SESSION['csrf_token']) || ! is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function call_verify_csrf(): void
{
    call_admin_session();
    $submitted = (string) ($_POST['_csrf'] ?? '');
    if ($submitted === '' || ! hash_equals(call_csrf_token(), $submitted)) {
        http_response_code(419);
        exit('Form session expired. Reload and try again.');
    }
}

function call_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function call_ip_hash(): string
{
    return hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function call_login_throttled(): bool
{
    $pdo = call_db();
    $cutoff = time() - 600;
    $pdo->prepare('DELETE FROM admin_login_attempts WHERE attempted_at < ?')->execute([$cutoff]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin_login_attempts WHERE ip_hash = ? AND attempted_at >= ?');
    $stmt->execute([call_ip_hash(), $cutoff]);

    return (int) $stmt->fetchColumn() >= 10;
}

function call_record_login_failure(): void
{
    call_db()->prepare('INSERT INTO admin_login_attempts (ip_hash, attempted_at) VALUES (?, ?)')
        ->execute([call_ip_hash(), time()]);
}

function call_clear_login_failures(): void
{
    call_db()->prepare('DELETE FROM admin_login_attempts WHERE ip_hash = ?')->execute([call_ip_hash()]);
}

function call_bearer_token(): string
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth = (string) (
        $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? ($headers['Authorization'] ?? $headers['authorization'] ?? '')
    );
    if (! preg_match('/^Bearer ([a-f0-9]{64})$/i', trim($auth), $m)) {
        return '';
    }

    return strtolower($m[1]);
}

function call_require_api_key(): array
{
    $token = call_bearer_token();
    if ($token === '') {
        call_log('warn', 'api', 'API request rejected: missing or malformed Bearer key');
        call_json(['error' => 'API key required (Bearer 64-char hex token).'], 401);
    }
    $hash = hash('sha256', $token);
    $pdo = call_db();
    $stmt = $pdo->prepare('SELECT id, label, key_hash, active FROM api_keys WHERE key_hash = ? AND active = 1');
    $stmt->execute([$hash]);
    $key = $stmt->fetch();
    if (! $key || ! hash_equals((string) $key['key_hash'], $hash)) {
        call_log('warn', 'api', 'API request rejected: invalid or revoked API key');
        call_json(['error' => 'Invalid or revoked API key.'], 401);
    }
    $pdo->prepare('UPDATE api_keys SET last_used = ? WHERE id = ?')->execute([time(), $key['id']]);

    return $key;
}

function call_require_device(): array
{
    $token = call_bearer_token();
    if ($token === '') {
        call_log('warn', 'device', 'Device request rejected: missing Bearer token');
        call_json(['error' => 'Device authorization required.'], 401);
    }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $deviceId = trim((string) ($_SERVER['HTTP_X_DEVICE_ID'] ?? $headers['X-Device-ID'] ?? $headers['x-device-id'] ?? ''));
    if (! preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $deviceId)) {
        call_log('warn', 'device', 'Device request rejected: invalid X-Device-ID header');
        call_json(['error' => 'Invalid X-Device-ID header.'], 400);
    }

    $hash = hash('sha256', $token);
    $pdo = call_db();
    $stmt = $pdo->prepare('SELECT id, label, token_hash, device_id, active FROM devices WHERE token_hash = ? AND active = 1');
    $stmt->execute([$hash]);
    $device = $stmt->fetch();
    if (! $device || ! hash_equals((string) $device['token_hash'], $hash)) {
        call_log('warn', 'device', 'Device auth failed: invalid or revoked token', ['device_id' => substr($deviceId, 0, 12)]);
        call_json(['error' => 'Device authorization failed.'], 401);
    }

    if ($device['device_id'] === null) {
        $pdo->prepare('UPDATE devices SET device_id = ? WHERE id = ? AND device_id IS NULL AND active = 1')
            ->execute([$deviceId, $device['id']]);
        $stmt->execute([$hash]);
        $device = $stmt->fetch();
        call_log('info', 'device', "Device paired: {$device['label']}", ['device_db_id' => (int) $device['id']]);
    }
    if (! $device || ! is_string($device['device_id']) || ! hash_equals($device['device_id'], $deviceId)) {
        call_log('warn', 'device', "Device token bound to another device: {$device['label']}", ['device_db_id' => (int) $device['id']]);
        call_json(['error' => 'Token is bound to another device.'], 403);
    }

    return $device;
}

function call_read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

function call_valid_phone(string $phone): bool
{
    return (bool) preg_match('/^\+?[1-9][0-9]{5,14}$/', $phone);
}
