<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_login(); expire_holds(); complete_past_bookings();
$s = db()->prepare(BOOKING_SQL . ' WHERE b.user_id = ? ORDER BY b.booking_date DESC, b.start_time DESC'); $s->execute([$u['id']]);
$bookings = array_map('shape_booking', $s->fetchAll());
$p = db()->prepare('SELECT p.id, p.booking_id, b.booking_reference, p.transaction_reference, p.payment_method, p.payment_type, p.amount, p.payment_status, p.is_test, p.payment_date, p.created_at
  FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.user_id = ? ORDER BY p.created_at DESC'); $p->execute([$u['id']]);
ok(['bookings' => $bookings, 'payments' => $p->fetchAll(), 'venue' => venue()]);
