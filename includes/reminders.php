<?php
// "Your court starts soon": in-app notification + optional SMS, once per confirmed booking, N minutes before it starts.
// Runs from cron/expire_bookings.php AND lazily whenever a logged-in player's page polls notifications (so it works even without a scheduled task).
function run_reminders(bool $force = false): array {
    $pdo = db();
    if (!$force) {   // at most one run per 30 seconds across all requests
        $u = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'reminders_last_run' AND setting_value < ?");
        $u->execute([now_s(), date('Y-m-d H:i:s', time() - 30)]); if (!$u->rowCount()) return ['skipped' => true, 'notified' => 0, 'sms' => 0];
    }
    $mins = max(5, (int)(setting('reminder_minutes') ?: 60));
    $s = $pdo->prepare("SELECT b.id, b.user_id, b.booking_reference, b.booking_date, b.start_time, c.court_name, u.phone_number, u.sms_opt_in
        FROM bookings b JOIN courts c ON c.id = b.court_id JOIN users u ON u.id = b.user_id
        WHERE b.booking_status = 'Confirmed' AND b.soon_reminder_sent = 0 AND b.user_id IS NOT NULL
          AND CONCAT(b.booking_date, ' ', b.start_time) > ? AND CONCAT(b.booking_date, ' ', b.start_time) <= ? LIMIT 200");
    $s->execute([now_s(), date('Y-m-d H:i:s', time() + $mins * 60)]); $n = 0; $sms = 0;
    foreach ($s->fetchAll() as $b) {
        $claim = $pdo->prepare('UPDATE bookings SET soon_reminder_sent = 1 WHERE id = ? AND soon_reminder_sent = 0'); $claim->execute([$b['id']]);
        if (!$claim->rowCount()) continue;   // another run already took it: never remind twice
        $left = max(1, (int)ceil((strtotime($b['booking_date'] . ' ' . $b['start_time']) - time()) / 60)); $h = (int)substr($b['start_time'], 0, 2);
        $in = $left >= 60 ? (floor($left / 60) . ' hr' . ($left % 60 ? ' ' . ($left % 60) . ' min' : '')) : "$left min";
        notify((int)$b['user_id'], 'Court starting soon', "Your booking {$b['booking_reference']} at {$b['court_name']} starts in $in (" . hour_label($h) . '). Please arrive a few minutes early.');
        $n++;
        if ($b['sms_opt_in'] && $b['phone_number'] && valid_phone($b['phone_number'])) { if (in_array(send_sms((int)$b['user_id'], (int)$b['id'], valid_phone($b['phone_number']), "CourtBook: {$b['court_name']} starts in $in (" . hour_label($h) . "). Ref {$b['booking_reference']}. See you there!"), ['sent', 'logged'], true)) $sms++; }
    }
    return ['skipped' => false, 'notified' => $n, 'sms' => $sms];
}
