<?php
require_once __DIR__ . '/../includes/auth.php';
require_post();
$email = strtolower(clean(in('email'), 150)); $pw = (string)in('password', ''); $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$pdo = db(); $since = date('Y-m-d H:i:s', time() - 600);
$n = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ip = ? AND attempted_at > ?'); $n->execute([$email, $ip, $since]);
if ($n->fetchColumn() >= 5) fail('Too many failed attempts. Please wait 10 minutes and try again.', 429);
$s = $pdo->prepare('SELECT id, password, role FROM users WHERE email = ?'); $s->execute([$email]); $u = $s->fetch();
$good = password_verify($pw, $u['password'] ?? '$2y$10$usesomesillystringforsaltuOxO8vE3pFfXq7b0lN9h5r9g8yQe6');   // constant-ish time when email unknown
if (!$u || !$good) {
    $pdo->prepare('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?,?,?)')->execute([$email, $ip, now_s()]);
    fail('Incorrect email or password.', 401);
}
$pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
login_session((int)$u['id']);
ok(['user' => current_user(), 'redirect' => in_array($u['role'], ['admin', 'staff'], true) ? 'admin.html' : 'booking.html']);
