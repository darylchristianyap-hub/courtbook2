<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_staff();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = db()->query('SELECT p.id, p.court_id, c.court_name, p.pricing_type, p.start_time, p.end_time, p.hourly_rate FROM pricing p JOIN courts c ON c.id = p.court_id ORDER BY c.id, p.pricing_type')->fetchAll();
    ok(['pricing' => $rows, 'settings' => settings_all(), 'can_edit' => $u['role'] === 'admin']);
}
require_post(); require_admin(); $action = in('action'); $pdo = db();
if ($action === 'save_price') {
    $type = in('pricing_type'); $s = valid_time(in('start_time')); $e = valid_time(in('end_time')); $rate = in('hourly_rate');
    if (!in_array($type, ['peak', 'off-peak'], true)) fail('Invalid price type.', 422);
    if ($e <= $s) fail('End time must be after start time.', 422);
    if (!is_numeric($rate) || $rate < 0 || $rate > 100000) fail('Enter a valid rate.', 422);
    $ids = in('court_id') === 'all' ? $pdo->query('SELECT id FROM courts')->fetchAll(PDO::FETCH_COLUMN) : [valid_id(in('court_id'), 'court')];
    $st = $pdo->prepare('INSERT INTO pricing (court_id, pricing_type, start_time, end_time, hourly_rate) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE start_time = VALUES(start_time), end_time = VALUES(end_time), hourly_rate = VALUES(hourly_rate)');
    foreach ($ids as $cid) $st->execute([$cid, $type, $s, $e, $rate]);
    ok(['message' => 'Pricing saved.']);
}
if ($action === 'save_settings') {
    $rules = ['hold_minutes' => [1, 120], 'verify_window_hours' => [1, 168], 'deposit_percent' => [1, 100], 'free_cancel_hours' => [0, 168], 'advance_days' => [1, 90], 'max_hours' => [1, 16], 'gcash_window_minutes' => [5, 120], 'max_pay_later' => [1, 20], 'reminder_minutes' => [5, 720]];
    $st = $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?');
    foreach ($rules as $k => [$lo, $hi]) if (in($k) !== null) {
        if (!is_numeric(in($k)) || in($k) < $lo || in($k) > $hi) fail("$k must be between $lo and $hi.", 422);
        $st->execute([(string)(0 + in($k)), $k]);
    }
    $open = in('open_time') !== null ? substr(valid_time(in('open_time')), 0, 5) : setting('open_time');
    $close = in('close_time') !== null ? substr(valid_time(in('close_time')), 0, 5) : setting('close_time');
    if ($open >= $close) fail('Opening time must be before closing time.', 422);
    $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$open, 'open_time']);
    $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$close, 'close_time']);
    ok(['message' => 'Settings saved.']);
}
fail('Unknown action.', 422);
