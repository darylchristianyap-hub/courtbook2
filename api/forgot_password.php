<?php
// Step 1 of "forgot password": emails a single-use link. The answer is identical whether or not the email is registered (no account enumeration).
require_once __DIR__ . '/../includes/auth.php';
require_post();
$email = strtolower(clean(in('email'), 150)); $ip = $_SERVER['REMOTE_ADDR'] ?? '0'; $pdo = db();
if (!valid_email($email)) fail('Please enter a valid email address, like juandelacruz@gmail.com.', 422);
$n = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE email = '~reset~' AND ip = ? AND attempted_at > ?"); $n->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
if ($n->fetchColumn() >= 10) fail('Too many reset requests. Please try again in an hour.', 429);
$pdo->prepare("INSERT INTO login_attempts (email, ip, attempted_at) VALUES ('~reset~', ?, ?)")->execute([$ip, now_s()]);
$generic = ['message' => "If that email is registered, we've sent a link to reset your password. It expires in 60 minutes.", 'delivery' => (mail_mode() === 'log' && is_local_request()) ? 'dev-log' : 'email'];
$s = $pdo->prepare('SELECT id, full_name FROM users WHERE email = ?'); $s->execute([$email]); $u = $s->fetch();
if (!$u) { usleep(random_int(400000, 900000)); ok($generic); }   // similar response time for unknown emails
$c = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > ?'); $c->execute([$u['id'], date('Y-m-d H:i:s', time() - 3600)]);
if ($c->fetchColumn() >= 3) ok($generic);   // at most 3 emails per hour per account; stay silent
$token = bin2hex(random_bytes(32));
$pdo->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([now_s(), $u['id']]);   // older links stop working
$pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, ip) VALUES (?,?,?,?)')->execute([$u['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600), $ip]);
$link = trusted_site_url() . '/reset-password.html?token=' . $token;
send_mail($email, 'Reset your CourtBook password', "Hi {$u['full_name']},\n\nWe received a request to reset your CourtBook password. Open this link to choose a new one (valid for 60 minutes, works once):\n\n$link\n\nIf you did not ask for this, you can ignore this email: your password stays the same.\n\n- CourtBook");
ok($generic);
