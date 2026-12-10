<?php
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login(); $isStaff = $u['role'] !== 'player';
$id = valid_id(in('id'), 'booking'); $date = valid_date(in('date')); $start = valid_time(in('start_time'));
$pdo = db(); expire_holds(); $pdo->beginTransaction();
try {
    $s = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE'); $s->execute([$id]); $raw = $s->fetch();
    if (!$raw || (!$isStaff && (int)$raw['user_id'] !== (int)$u['id'])) throw new ApiError('Booking not found.', 404);
    if (!in_array($raw['booking_status'], ['Pending', 'Confirmed'], true)) throw new ApiError('Only active bookings can be changed.', 409);
    $courtId = ($isStaff && in('court_id')) ? valid_id(in('court_id'), 'court') : (int)$raw['court_id'];
    $c = $pdo->prepare('SELECT * FROM courts WHERE id = ? FOR UPDATE'); $c->execute([$courtId]); $court = $c->fetch();
    if (!$court) throw new ApiError('That court does not exist.', 404);
    $h1 = (int)substr($start, 0, 2);   // keeps the booking's length unless an end time is supplied
    $h2 = in('end_time') ? parse_range($start, in('end_time'))[1] : $h1 + (int)$raw['duration_hours'];
    check_range($court, $date, $h1, $h2, $isStaff);
    release_slots($id);   // free this booking's own hours first so it can overlap its old position
    if ($taken = conflicting_hours($courtId, $date, $h1, $h2)) throw new ApiError('Not available: ' . implode(', ', array_map('hour_label', $taken)) . ' already reserved.', 409);
    $total = range_price($courtId, (float)$court['hourly_rate'], $h1, $h2);
    $paid = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id = $id AND payment_status = 'Paid'")->fetchColumn();
    if (!$isStaff && $paid > 0 && abs($total - (float)$raw['total_amount']) > 0.001) throw new ApiError('That time has a different price. Please contact the venue to change a paid booking.', 409);
    try {
        $pdo->prepare('UPDATE bookings SET court_id = ?, booking_date = ?, start_time = ?, end_time = ?, duration_hours = ?, total_amount = ? WHERE id = ?')->execute([$courtId, $date, hour_time($h1), hour_time($h2), $h2 - $h1, $total, $id]);
        reserve_slots($id, $courtId, $date, $h1, $h2);
    } catch (PDOException $e) { if (is_slot_conflict($e)) throw new ApiError('That time is already taken.', 409); throw $e; }
    refresh_payment_status($id);
    $pdo->commit();
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
ok(['booking' => load_booking($id), 'message' => 'Booking updated.']);
