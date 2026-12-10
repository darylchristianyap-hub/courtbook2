<?php
require_once __DIR__ . '/../includes/auth.php';
require_staff(); expire_holds(); complete_past_bookings();
$pdo = db(); $today = date('Y-m-d'); [$o, $c] = open_close(); $hours = $c - $o;
$live = "booking_status IN ('Pending','Confirmed','Completed','No-show')";
$q = function (string $sql, array $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); };
$courts = (int)$q("SELECT COUNT(*) FROM courts WHERE status = 'available'");
$blockedHrs = (float)$q("SELECT COALESCE(SUM(TIME_TO_SEC(TIMEDIFF(k.end_time, k.start_time))) / 3600, 0) FROM court_blocks k JOIN courts c ON c.id = k.court_id WHERE k.block_date = ? AND c.status = 'available'", [$today]);
$capacity = max(0, $courts * $hours - $blockedHrs);
$booked = (int)$q("SELECT COALESCE(SUM(duration_hours), 0) FROM bookings WHERE booking_date = ? AND $live", [$today]);
$up = $pdo->prepare(BOOKING_SQL . " WHERE CONCAT(b.booking_date, ' ', b.start_time) >= ? AND b.booking_status IN ('Pending','Confirmed') ORDER BY b.booking_date, b.start_time LIMIT 10"); $up->execute([now_s()]);
$hourly = $pdo->query("SELECT s.slot_hour h, COUNT(*) n FROM booking_slots s JOIN bookings b ON b.id = s.booking_id WHERE b.booking_status IN ('Confirmed','Completed','No-show') AND s.slot_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) GROUP BY h")->fetchAll(PDO::FETCH_KEY_PAIR);
$by_hour = []; for ($h = $o; $h < $c; $h++) $by_hour[] = ['hour' => $h, 'bookings' => (int)($hourly[$h] ?? 0)];
ok([
    'bookings_today' => (int)$q("SELECT COUNT(*) FROM bookings WHERE booking_date = ? AND booking_status IN ('Pending','Confirmed','Completed','No-show')", [$today]),
    'utilization_pct' => $capacity > 0 ? round(100 * $booked / $capacity, 1) : 0,
    'pending_payments' => (int)$q("SELECT COUNT(*) FROM bookings WHERE booking_status IN ('Pending','Confirmed') AND payment_status IN ('Unpaid','Pending','Partially Paid','Pay at Venue')"),
    'pay_at_venue' => (int)$q("SELECT COUNT(*) FROM bookings WHERE booking_status = 'Confirmed' AND payment_status = 'Pay at Venue'"),
    'awaiting_verification' => (int)$q("SELECT COUNT(*) FROM payments WHERE payment_status = 'Pending'"),
    'amount_outstanding' => money($q("SELECT COALESCE(SUM(b.total_amount - COALESCE((SELECT SUM(amount) FROM payments p WHERE p.booking_id = b.id AND p.payment_status = 'Paid'),0)),0) FROM bookings b WHERE b.booking_status IN ('Pending','Confirmed') AND b.payment_status <> 'Paid'")),
    'no_shows_30d' => (int)$q("SELECT COUNT(*) FROM bookings WHERE booking_status = 'No-show' AND booking_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)"),
    'total_revenue' => money($q("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status = 'Paid'")),
    'income_today' => money($q("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status = 'Paid' AND DATE(payment_date) = ?", [$today])),
    'upcoming' => array_map('shape_booking', $up->fetchAll()),
    'by_hour' => $by_hour,
]);
