<?php
// Staff-only: the ONLY way a payment becomes Paid.
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_staff();
$pid = valid_id(in('payment_id'), 'payment'); $decision = in('decision');
if (!in_array($decision, ['verify', 'reject', 'refresh'], true)) fail('Invalid decision.', 422);
$pdo = db();
$g = $pdo->prepare('SELECT gateway FROM payments WHERE id = ?'); $g->execute([$pid]); $gw = $g->fetch();
if (!$gw) fail('Payment not found.', 404);
if ($gw['gateway'] !== null) {   // GCash payments are confirmed only by PayMongo, never by a person clicking a button
    if ($decision !== 'refresh') fail('GCash payments are confirmed automatically by PayMongo. Use "Check status" to refresh this one.', 409);
    $st = reconcile_payment($pid); $bk = $pdo->prepare('SELECT booking_id FROM payments WHERE id = ?'); $bk->execute([$pid]);
    ok(['booking' => load_booking((int)$bk->fetchColumn()), 'status' => $st, 'message' => $st === 'Paid' ? 'PayMongo confirms this payment. Booking confirmed.' : ($st === 'Pending' ? 'Still waiting for the customer to pay in GCash.' : "PayMongo reports this payment as $st.")]);
}
if ($decision === 'refresh') fail('Only GCash payments can be refreshed.', 422);
$pdo->beginTransaction();
$s = $pdo->prepare('SELECT * FROM payments WHERE id = ? FOR UPDATE'); $s->execute([$pid]); $p = $s->fetch();
if (!$p) { $pdo->rollBack(); fail('Payment not found.', 404); }
if ($p['payment_status'] !== 'Pending') { $pdo->rollBack(); fail('This payment was already processed.', 409); }
$bs = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE'); $bs->execute([$p['booking_id']]); $b = $bs->fetch();
if ($decision === 'verify') {
    if (!in_array($b['booking_status'], ['Pending', 'Confirmed'], true)) { $pdo->rollBack(); fail("This booking is {$b['booking_status']}. Reject the payment and refund the customer manually.", 409); }
    $pdo->prepare("UPDATE payments SET payment_status = 'Paid', payment_date = ?, verified_by = ? WHERE id = ?")->execute([now_s(), $u['id'], $pid]);
    $pdo->prepare("UPDATE bookings SET booking_status = 'Confirmed', held_until = NULL WHERE id = ? AND booking_status = 'Pending'")->execute([$b['id']]);
} else {
    $pdo->prepare("UPDATE payments SET payment_status = 'Rejected', verified_by = ? WHERE id = ?")->execute([$u['id'], $pid]);
    $pdo->prepare('UPDATE bookings SET held_until = ? WHERE id = ? AND booking_status = \'Pending\'')->execute([date('Y-m-d H:i:s', time() + (int)setting('hold_minutes') * 60), $b['id']]);
}
refresh_payment_status((int)$b['id']);
$pdo->commit();
notify($b['user_id'] ? (int)$b['user_id'] : null, $decision === 'verify' ? 'Payment confirmed' : 'Payment rejected',
    $decision === 'verify' ? "Your payment {$p['transaction_reference']} was verified. Booking {$b['booking_reference']} is confirmed." : "Payment {$p['transaction_reference']} could not be verified. Please try again or contact the venue.");
ok(['booking' => load_booking((int)$b['id']), 'message' => $decision === 'verify' ? 'Payment verified and booking confirmed.' : 'Payment rejected.']);
