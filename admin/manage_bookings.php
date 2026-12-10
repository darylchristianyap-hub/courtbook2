<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_staff();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    expire_holds(); complete_past_bookings();
    $w = []; $p = [];
    if ($q = clean(in('q'), 100)) { $w[] = '(b.booking_reference LIKE ? OR COALESCE(b.guest_name, u.full_name) LIKE ?)'; $like = '%' . addcslashes($q, '%_\\') . '%'; array_push($p, $like, $like); }
    if (in('date')) { $w[] = 'b.booking_date = ?'; $p[] = valid_date(in('date')); }
    if (in('court_id')) { $w[] = 'b.court_id = ?'; $p[] = valid_id(in('court_id'), 'court'); }
    if (in('payment_status')) { $w[] = 'b.payment_status = ?'; $p[] = (string)in('payment_status'); }
    if (in('booking_status')) { $w[] = 'b.booking_status = ?'; $p[] = (string)in('booking_status'); }
    $s = db()->prepare(BOOKING_SQL . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY b.booking_date DESC, b.start_time DESC LIMIT 300'); $s->execute($p);
    ok(['bookings' => array_map('shape_booking', $s->fetchAll())]);
}
require_post();
$action = in('action'); $pdo = db();
if ($action === 'walkin') {
    $guest = clean(in('guest_name'), 100) ?: 'Walk-in';
    $b = create_booking_core(null, $guest, valid_id(in('court_id'), 'court'), valid_date(in('date')), valid_time(in('start_time')), in('end_time'), true);
    if (!empty(in('paid_cash'))) {   // staff taking cash at the desk = authorised payment recording
        $pdo->prepare("INSERT INTO payments (transaction_reference, booking_id, payment_method, payment_type, amount, payment_status, is_test, verified_by, payment_date) VALUES (?,?,?,?,?, 'Paid', 0, ?, ?)")
            ->execute(['CASH-' . strtoupper(bin2hex(random_bytes(4))), $b['id'], 'Cash', 'full', $b['total_amount'], $u['id'], now_s()]);
        refresh_payment_status($b['id']); $b = load_booking($b['id']);
    }
    ok(['booking' => $b, 'message' => "Walk-in booking {$b['booking_reference']} created."]);
}
$id = valid_id(in('id'), 'booking'); $b = load_booking($id); if (!$b) fail('Booking not found.', 404);
if ($action === 'record_cash') {   // customer paid the balance at the desk (Pay at venue bookings)
    if (!in_array($b['booking_status'], ['Pending', 'Confirmed', 'Completed'], true)) fail('This booking is not payable.', 409);
    if ($b['pending_gateway'] > 0) fail('A GCash payment is still open for this booking. Wait for it or ask the customer to cancel it.', 409);
    if ($b['balance'] <= 0) fail('Nothing left to pay on this booking.', 409);
    $pdo->prepare("INSERT INTO payments (transaction_reference, booking_id, payment_method, payment_type, amount, payment_status, is_test, verified_by, payment_date) VALUES (?,?,?,?,?, 'Paid', 0, ?, ?)")
        ->execute(['CASH-' . strtoupper(bin2hex(random_bytes(4))), $id, 'Cash at venue', $b['paid_amount'] > 0 ? 'balance' : 'full', $b['balance'], $u['id'], now_s()]);
    if ($b['booking_status'] === 'Pending') $pdo->prepare("UPDATE bookings SET booking_status = 'Confirmed', held_until = NULL WHERE id = ?")->execute([$id]);
    refresh_payment_status($id); notify($b['user_id'], 'Payment received', "We received your payment for {$b['booking_reference']}. Thank you!");
    ok(['booking' => load_booking($id), 'message' => 'Cash payment recorded.']);
}
$map = ['confirm' => ['Confirmed', ['Pending']], 'complete' => ['Completed', ['Confirmed']], 'no_show' => ['No-show', ['Confirmed']]];
if (!isset($map[$action])) fail('Unknown action.', 422);
[$to, $from] = $map[$action];
if (!in_array($b['booking_status'], $from, true)) fail("Only {$from[0]} bookings can be marked $to.", 409);
if ($action === 'confirm' && $b['pending_payments'] > 0) fail('Verify or reject the pending payment instead; it confirms the booking.', 409);
$pdo->prepare('UPDATE bookings SET booking_status = ?, held_until = NULL WHERE id = ?')->execute([$to, $id]);
notify($b['user_id'], "Booking $to", "Booking {$b['booking_reference']} is now $to.");
ok(['booking' => load_booking($id), 'message' => "Booking marked $to."]);
