<?php
// Step 2: GET ?token= checks a link; POST {token, password, confirm_password} sets the new password.
require_once __DIR__ . '/../includes/auth.php';
$token = (string)in('token', ''); $pdo = db();
if (!preg_match('/^[a-f0-9]{64}$/', $token)) fail('This reset link is not valid.', 410);
$find = "SELECT r.id, r.user_id, u.email, u.full_name FROM password_resets r JOIN users u ON u.id = r.user_id WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ?";
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $s = $pdo->prepare($find); $s->execute([hash('sha256', $token), now_s()]); $r = $s->fetch();
    if (!$r) fail('This reset link has expired or was already used. Please request a new one.', 410);
    $e = explode('@', $r['email']); ok(['valid' => true, 'email_hint' => mb_substr($e[0], 0, 2) . '***@' . $e[1]]);
}
require_post();
$pw = (string)in('password', ''); $err = [];
if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) $err['password'] = 'Use at least 8 characters with a letter and a number.';
if ((string)in('confirm_password', $pw) !== $pw) $err['confirm_password'] = 'Passwords do not match.';
if ($err) fail('Please fix the highlighted fields.', 422, ['fields' => $err]);
$pdo->beginTransaction();
$s = $pdo->prepare($find . ' FOR UPDATE'); $s->execute([hash('sha256', $token), now_s()]); $r = $s->fetch();
if (!$r) { $pdo->rollBack(); fail('This reset link has expired or was already used. Please request a new one.', 410); }
$pdo->prepare('UPDATE users SET password = ?, pw_version = pw_version + 1 WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $r['user_id']]);
$pdo->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([now_s(), $r['user_id']]);   // this link and any others
$pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$r['email']]);
$pdo->commit();
notify((int)$r['user_id'], 'Password changed', 'Your CourtBook password was just changed. If this was not you, reset it again right away and contact the venue.');
send_mail($r['email'], 'Your CourtBook password was changed', "Hi {$r['full_name']},\n\nYour CourtBook password was just changed. If you did not do this, please reset it again immediately and contact the venue.\n\n- CourtBook");
ok(['message' => 'Your password has been changed. You can log in now.']);
