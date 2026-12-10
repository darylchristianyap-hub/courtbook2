<?php
require_once __DIR__ . '/../includes/auth.php';
require_staff(); expire_holds();
$st = in('status', 'Pending'); $w = ''; $p = [];
if ($st !== 'all') { $w = 'WHERE p.payment_status = ?'; $p[] = $st; }
$s = db()->prepare("SELECT p.id, p.booking_id, b.booking_reference, COALESCE(b.guest_name, u.full_name) AS customer, c.court_name, b.booking_date, b.start_time, p.transaction_reference, p.payment_method, p.payment_type, p.amount, p.payment_status, p.is_test, p.gateway, p.reference_no, (p.proof_image IS NOT NULL) AS has_proof, p.failure_reason, p.payment_date, p.created_at, b.booking_status, (p.payment_status = 'Paid' AND b.booking_status IN ('Expired','Cancelled') AND b.payment_status <> 'Refunded') AS needs_refund
  FROM payments p JOIN bookings b ON b.id = p.booking_id JOIN courts c ON c.id = b.court_id LEFT JOIN users u ON u.id = b.user_id $w ORDER BY p.created_at DESC LIMIT 200");
$s->execute($p);
ok(['payments' => $s->fetchAll()]);
