<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
call_admin_session();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    call_verify_csrf();
    $_SESSION = [];
    session_destroy();
}
header('Location: login.php', true, 303);
exit;
