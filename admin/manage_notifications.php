<?php
// Admin/staff: delivery logs for SMS reminders (staff + admin) and emails (admin only, because dev-mode emails contain reset links).
require_once __DIR__ . '/../includes/auth.php';
$u = require_staff();
$sms = db()->query('SELECT s.id, s.phone, s.message, s.status, s.provider, s.detail, s.created_at, b.booking_reference FROM sms_log s LEFT JOIN bookings b ON b.id = s.booking_id ORDER BY s.id DESC LIMIT 50')->fetchAll();
$mail = $u['role'] === 'admin' ? db()->query("SELECT id, to_email, subject, IF(mode = 'log', body, NULL) AS body, status, mode, detail, created_at FROM mail_log ORDER BY id DESC LIMIT 30")->fetchAll() : null;
ok(['sms' => $sms, 'sms_provider' => sms_provider(), 'sms_live' => sms_provider() === 'semaphore', 'mail' => $mail, 'mail_mode' => mail_mode(), 'reminder_minutes' => (int)(setting('reminder_minutes') ?: 60)]);
