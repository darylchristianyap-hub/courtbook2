<?php
// Player chooses how to pay: GCash (real PayMongo checkout) or Pay at venue.
// Nothing here marks money as received. GCash becomes "Paid" only when PayMongo confirms it server-to-server (see includes/payments.php).
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login();
$id = valid_id(in('booking_id'), 'booking'); $method = in('payment_method'); $type = in('payment_type', 'full');
if (!in_array($method, ['GCash', 'Pay at venue'], true)) fail('Choose GCash or Pay at venue.', 422);
if (!in_array($type, ['deposit', 'full'], true)) fail('Choose deposit or full payment.', 422);
$pdo = db(); expire_holds();
$b = own_booking_or_fail($id, $u); reconcile_booking_payments($id); $b = load_booking($id);   // pick up a payment that just completed
if (!in_array($b['booking_status'], ['Pending', 'Confirmed'], true)) fail($b['booking_status'] === 'Expired' ? 'This reservation expired. Please book again.' : 'This booking can no longer be paid.', 409);
if ($b['balance'] <= 0) fail('This booking is already fully paid.', 409);

/* ---------- Pay at venue ---------- */
if ($method === 'Pay at venue') {
    if ($b['pending_gateway'] > 0) fail('Finish or cancel your GCash payment first.', 409);
    $pdo->beginTransaction();
    $pdo->prepare('SELECT id FROM bookings WHERE id = ? FOR UPDATE')->execute([$id]);
    if (!$b['pay_at_venue']) {   // fair-use limit on unpaid reservations
        $n = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id = ? AND pay_at_venue = 1 AND booking_status = 'Confirmed' AND payment_status IN ('Pay at Venue','Partially Paid') AND CONCAT(booking_date, ' ', end_time) > ?");
        $n->execute([$u['id'], now_s()]); $max = (int)(setting('max_pay_later') ?: 3);
        if ($n->fetchColumn() >= $max) { $pdo->rollBack(); fail("You already have $max unpaid reservations waiting at the venue. Please pay one of them, or use GCash.", 409); }
    }
    $pdo->prepare("UPDATE bookings SET pay_at_venue = 1, booking_status = 'Confirmed', held_until = NULL WHERE id = ?")->execute([$id]);
    refresh_payment_status($id); $pdo->commit();
    notify((int)$u['id'], 'Reservation confirmed', "Booking {$b['booking_reference']} is confirmed. Please pay " . peso_text($b['balance']) . ' at the venue.');
    ok(['booking' => load_booking($id), 'outcome' => 'pay_at_venue', 'message' => 'Reservation confirmed. Please pay at the venue before you play.']);
}

/* ---------- GCash by the venue's QR (manual): show the QR + exact amount; the player then submits the reference number ---------- */
if (gcash_mode() === 'qr') {
    if ($b['pending_payments'] > 0) fail('A payment for this booking is already waiting for staff to verify.', 409);
    if ($type === 'deposit' && $b['paid_amount'] > 0) fail('A deposit was already paid. Choose full payment for the balance.', 422);
    $amount = $type === 'deposit' ? min($b['balance'], money($b['total_amount'] * (float)setting('deposit_percent') / 100)) : $b['balance'];
    $exp = date('Y-m-d H:i:s', time() + (int)(setting('gcash_window_minutes') ?: 30) * 60);   // enough time to scan, pay and note the reference
    $pdo->prepare("UPDATE bookings SET held_until = GREATEST(COALESCE(held_until, '1970-01-01'), ?) WHERE id = ? AND booking_status = 'Pending'")->execute([$exp, $id]);
    ok(['booking' => load_booking($id), 'outcome' => 'qr', 'amount' => $amount, 'payment_type' => $b['paid_amount'] > 0 ? 'balance' : $type, 'qr_url' => gcash_qr_url(), 'message' => 'Scan the QR with GCash and pay the exact amount, then enter your reference number.']);
}
/* ---------- GCash via PayMongo ---------- */
if (!pm_configured()) fail('GCash is not available right now. Please choose Pay at venue.', 503);
if ($type === 'deposit' && $b['paid_amount'] > 0) fail('A deposit was already paid. Choose full payment for the balance.', 422);
$amount = $type === 'deposit' ? min($b['balance'], money($b['total_amount'] * (float)setting('deposit_percent') / 100)) : $b['balance'];
if ($amount < 20) fail('The GCash minimum is ₱20. Please choose Pay at venue or full payment.', 422);
$ref = 'GC-' . strtoupper(bin2hex(random_bytes(5)));
$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM bookings WHERE id = ? FOR UPDATE')->execute([$id]);   // serialises double-clicks
$ex = $pdo->prepare("SELECT id, checkout_url, expires_at FROM payments WHERE booking_id = ? AND payment_status = 'Pending' AND gateway = 'paymongo' ORDER BY id DESC LIMIT 1"); $ex->execute([$id]); $existing = $ex->fetch();
if ($existing) {
    $pdo->commit();
    if (!$existing['checkout_url']) fail('Your payment is being set up. Please wait a moment and try again.', 409);
    ok(['booking' => $b, 'outcome' => 'redirect', 'checkout_url' => $existing['checkout_url'], 'resumed' => true, 'message' => 'Taking you back to your open GCash payment.']);
}
$pdo->prepare("INSERT INTO payments (transaction_reference, booking_id, payment_method, payment_type, amount, payment_status, is_test, gateway) VALUES (?,?,?,?,?, 'Pending', ?, 'paymongo')")
    ->execute([$ref, $id, 'GCash', $b['paid_amount'] > 0 ? 'balance' : $type, $amount, pm_sandbox() ? 1 : 0]);
$pid = (int)$pdo->lastInsertId(); $pdo->commit();
try { $cs = pm_create_checkout($b, $amount, $ref, $b['paid_amount'] > 0 ? 'balance' : $type); }
catch (Throwable $e) { $pdo->prepare("UPDATE payments SET payment_status = 'Failed', failure_reason = 'gateway_error' WHERE id = ?")->execute([$pid]); refresh_payment_status($id); throw $e; }
$sid = $cs['data']['id'] ?? null; $url = $cs['data']['attributes']['checkout_url'] ?? null;
if (!$sid || !$url) { $pdo->prepare("UPDATE payments SET payment_status = 'Failed', failure_reason = 'bad_gateway_response' WHERE id = ?")->execute([$pid]); refresh_payment_status($id); fail('The payment provider returned an unexpected response. Please try again.', 502); }
$window = (int)(setting('gcash_window_minutes') ?: 30); $exp = date('Y-m-d H:i:s', time() + $window * 60);
$pdo->prepare('UPDATE payments SET gateway_session_id = ?, checkout_url = ?, expires_at = ? WHERE id = ?')->execute([$sid, $url, $exp, $pid]);
$pdo->prepare("UPDATE bookings SET held_until = GREATEST(COALESCE(held_until, '1970-01-01'), ?) WHERE id = ? AND booking_status = 'Pending'")->execute([$exp, $id]);   // keep the court while they pay
refresh_payment_status($id);
ok(['booking' => load_booking($id), 'outcome' => 'redirect', 'checkout_url' => $url, 'payment' => ['transaction_reference' => $ref, 'amount' => $amount, 'status' => 'Pending'], 'message' => 'Redirecting you to GCash…']);
function peso_text(float $n): string { return '₱' . number_format($n, 2); }
