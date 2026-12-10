<?php
// Run from the command line / Windows Task Scheduler every minute:  C:\xampp\php\php.exe C:\xampp\htdocs\courtbook\cron\expire_bookings.php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../includes/functions.php';
$pm = db()->prepare("SELECT id FROM payments WHERE payment_status = 'Pending' AND gateway = 'paymongo' AND gateway_session_id IS NOT NULL AND created_at > ?"); $pm->execute([date('Y-m-d H:i:s', time() - 86400)]);
foreach ($pm->fetchAll(PDO::FETCH_COLUMN) as $pid) reconcile_payment((int)$pid);   // backup for missed webhooks
$rem = run_reminders(true);
$expired = expire_holds(); $done = complete_past_bookings();
// reminders for confirmed bookings starting within 24h
$s = db()->prepare("SELECT id, user_id, booking_reference, booking_date, start_time FROM bookings WHERE booking_status = 'Confirmed' AND reminder_sent = 0 AND user_id IS NOT NULL AND CONCAT(booking_date, ' ', start_time) BETWEEN ? AND ?");
$s->execute([now_s(), date('Y-m-d H:i:s', time() + 86400)]); $n = 0;
foreach ($s->fetchAll() as $b) { notify((int)$b['user_id'], 'Upcoming reservation', "Reminder: {$b['booking_reference']} on {$b['booking_date']} at " . hhmm($b['start_time']) . '.'); db()->prepare('UPDATE bookings SET reminder_sent = 1 WHERE id = ?')->execute([$b['id']]); $n++; }
echo date('c') . " expired=$expired completed=$done reminders=$n soon_reminders={$rem['notified']} sms={$rem['sms']}\n";
