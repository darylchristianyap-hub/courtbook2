<?php
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login();
$b = create_booking_core((int)$u['id'], null, valid_id(in('court_id'), 'court'), valid_date(in('date')), valid_time(in('start_time')), in('end_time'), false);
ok(['booking' => $b, 'message' => 'Court held for you. Choose how to pay before the timer runs out.']);
