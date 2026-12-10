<?php
// API replies must be clean JSON: log PHP problems to the error log instead of printing them into the response, and buffer output so stray bytes can be discarded.
ini_set('display_errors', '0'); ini_set('log_errors', '1'); error_reporting(E_ALL);
if (ob_get_level() === 0) ob_start();
// Secure session bootstrap, shared by every endpoint.
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('CBSESS');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}
if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 7200) {   // 2h idle timeout
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['last_seen'] = time();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
