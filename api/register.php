<?php
require_once __DIR__ . '/../includes/auth.php';
require_post();
$name = clean(in('full_name'), 100); $email = strtolower(clean(in('email'), 150)); $phone = clean(in('phone_number'), 30); $pw = (string)in('password', '');
$err = [];
if (mb_strlen($name) < 2) $err['full_name'] = 'Please enter your full name.';
if (!valid_email($email)) $err['email'] = 'Please enter a valid email address, like juandelacruz@gmail.com.';
if ($phone !== '') { $np = valid_phone($phone); if ($np === null) $err['phone_number'] = 'Enter a Philippine mobile number, like 09XX XXX XXXX.'; else $phone = $np; }
if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) $err['password'] = 'Use at least 8 characters with a letter and a number.';
if (in('confirm_password') !== null && (string)in('confirm_password') !== $pw) $err['confirm_password'] = 'Passwords do not match.';
if ($err) fail('Please fix the highlighted fields.', 422, ['fields' => $err]);
try {
    db()->prepare("INSERT INTO users (full_name, email, password, phone_number, role) VALUES (?,?,?,?, 'player')")   // role is never taken from the request
        ->execute([$name, $email, password_hash($pw, PASSWORD_DEFAULT), $phone ?: null]);
} catch (PDOException $e) {
    if (($e->errorInfo[1] ?? 0) == 1062) fail('That email is already registered. Try logging in.', 409, ['fields' => ['email' => 'Already registered.']]);
    throw $e;
}
login_session((int)db()->lastInsertId());
ok(['user' => current_user(), 'redirect' => 'booking.html']);
