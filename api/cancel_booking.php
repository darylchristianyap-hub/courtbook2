<?php
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login();
$id = valid_id(in('id'), 'booking'); $pdo = db();
reconcile_booking_payments($id);   // if a GCash payment just went through, record it before deciding about refunds
$open = $pdo->prepare("SELECT gateway_session_id FROM payments WHERE booking_id = ? AND payment_status = 'Pending' AND gateway_session_id IS NOT NULL"); $open->execute([$id]); $openSessions = $open->fetchAll(PDO::FETCH_COLUMN);
$pdo->beginTransaction();
$s = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE'); $s->execute([$id]); $raw = $s->fetch();
if (!$raw || ($u['role'] === 'player' && (int)$raw['user_id'] !== (int)$u['id'])) { $pdo->rollBack(); fail('Booking not found.', 404); }
$b = load_booking($id);
if (!in_array($b['booking_status'], ['Pending', 'Confirmed'], true)) { $pdo->rollBack(); fail('This booking can no longer be cancelled.', 409); }
$isStaff = $u['role'] !== 'player';
if (!$isStaff && $b['booking_status'] === 'Confirmed' && !$b['free_cancel']) { $pdo->rollBack(); fail('Free cancellation ended ' . (int)setting('free_cancel_hours') . ' hours before the booking. Please contact the venue.', 403); }
$refund = $b['paid_amount'] > 0 && ($b['free_cancel'] || ($isStaff && !empty(in('refund'))));
$pdo->prepare("UPDATE bookings SET booking_status = 'Cancelled', held_until = NULL WHERE id = ?")->execute([$id]);
release_slots($id);
$pdo->prepare("UPDATE payments SET payment_status = IF(gateway IS NULL, 'Rejected', 'Expired'), failure_reason = IF(gateway IS NULL, NULL, 'booking_cancelled') WHERE booking_id = ? AND payment_status = 'Pending'")->execute([$id]);
if ($refund) {
    $pdo->prepare("UPDATE payments SET payment_status = 'Refunded' WHERE booking_id = ? AND payment_status = 'Paid'")->execute([$id]);
    $pdo->prepare("UPDATE bookings SET payment_status = 'Refunded' WHERE id = ?")->execute([$id]);
} else refresh_payment_status($id);
$pdo->commit();
foreach ($openSessions as $sid) pm_expire_checkout($sid);   // stop an open GCash page from being paid after cancellation
notify($b['user_id'], 'Booking cancelled', "Booking {$b['booking_reference']} was cancelled." . ($refund ? ' Your payment is marked for refund; the venue will send it back to you.' : ''));
ok(['booking' => load_booking($id), 'refund_due' => $refund, 'message' => $refund ? 'Booking cancelled. Your refund has been recorded and the venue will return your payment.' : 'Booking cancelled.']);
