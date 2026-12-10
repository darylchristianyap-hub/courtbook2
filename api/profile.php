<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'GET') ok(['user' => $u]);
require_post();
$name = clean(in('full_name'), 100); $phone = clean(in('phone_number'), 30);
if (mb_strlen($name) < 2) fail('Please enter your full name.', 422);
if ($phone !== '') { $np = valid_phone($phone); if ($np === null) fail('Enter a Philippine mobile number, like 09XX XXX XXXX.', 422); $phone = $np; }
$sms = in('sms_opt_in') === null ? null : (int)filter_var(in('sms_opt_in'), FILTER_VALIDATE_BOOLEAN);
if ($sms === 1 && $phone === '') fail('Add your mobile number first to get SMS reminders.', 422);
$new = (string)in('new_password', '');
if ($new !== '') {
    $s = db()->prepare('SELECT password FROM users WHERE id = ?'); $s->execute([$u['id']]);
    if (!password_verify((string)in('current_password', ''), $s->fetchColumn())) fail('Your current password is incorrect.', 403);
    if (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) fail('Use at least 8 characters with a letter and a number.', 422);
    db()->prepare('UPDATE users SET password = ?, pw_version = pw_version + 1 WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $u['id']]);
    $pv = db()->prepare('SELECT pw_version FROM users WHERE id = ?'); $pv->execute([$u['id']]); $_SESSION['pwv'] = (int)$pv->fetchColumn();   // other devices are signed out, this one stays
}
db()->prepare('UPDATE users SET full_name = ?, phone_number = ?, sms_opt_in = COALESCE(?, sms_opt_in) WHERE id = ?')->execute([$name, $phone ?: null, $sms, $u['id']]);
ok(['user' => fetch_user((int)$u['id']), 'message' => 'Profile updated.']);
