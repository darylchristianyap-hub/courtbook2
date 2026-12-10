<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_login(); expire_holds();
$b = own_booking_or_fail(valid_id(in('id'), 'booking'), $u);
$p = db()->prepare('SELECT transaction_reference, payment_method, payment_type, amount, payment_status, is_test, payment_date, created_at FROM payments WHERE booking_id = ? ORDER BY id'); $p->execute([$b['id']]);
ok(['booking' => $b, 'payments' => $p->fetchAll()]);
