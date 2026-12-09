<?php

session_start();
require_once __DIR__ . '/admin/classes/Util.php';
require_once __DIR__ . '/admin/classes/DbConection.php';
require_once __DIR__ . '/admin/classes/PgsRememberSession.php';

PgsRememberSession::forget();
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? '',
    ]);
}
session_destroy();
header('Cache-Control: no-store');
header('Location: login.php', true, 303);
exit;
