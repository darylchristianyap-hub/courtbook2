<?php
require_once __DIR__ . '/../includes/auth.php';
$date = valid_date(in('date', date('Y-m-d')));
$max = date('Y-m-d', strtotime('+' . (int)setting('advance_days') . ' days'));
if ($date < date('Y-m-d') || $date > $max) fail('Please choose a date within the next ' . (int)setting('advance_days') . ' days.', 422);
$pdo = db(); expire_holds();
$courts = $pdo->query("SELECT id, court_name, hourly_rate, status FROM courts WHERE status <> 'inactive' ORDER BY id")->fetchAll();
$b = $pdo->prepare("SELECT s.court_id, s.slot_hour, b.booking_status FROM booking_slots s JOIN bookings b ON b.id = s.booking_id WHERE s.slot_date = ?"); $b->execute([$date]);
$taken = []; foreach ($b->fetchAll() as $r) $taken[$r['court_id']][sprintf('%02d:00', $r['slot_hour'])] = $r['booking_status'] === 'Pending' ? 'held' : 'booked';
$k = $pdo->prepare('SELECT court_id, start_time, end_time FROM court_blocks WHERE block_date = ?'); $k->execute([$date]);
$blocks = []; foreach ($k->fetchAll() as $r) $blocks[$r['court_id']][] = $r;
$pr = []; foreach ($pdo->query('SELECT court_id, pricing_type, start_time, end_time, hourly_rate FROM pricing')->fetchAll() as $r) $pr[$r['court_id']][] = $r;
[$o, $c] = open_close(); $out = [];
foreach ($courts as $court) {
    $slots = [];
    for ($h = $o; $h < $c; $h++) {
        $st = sprintf('%02d:00', $h); $s = $st . ':00'; $e = sprintf('%02d:00:00', $h + 1);
        $status = 'available';
        $blocked = false; foreach ($blocks[$court['id']] ?? [] as $bl) if ($bl['start_time'] < $e && $bl['end_time'] > $s) $blocked = true;
        if ($court['status'] === 'maintenance' || $blocked) $status = 'maintenance';
        elseif (isset($taken[$court['id']][$st])) $status = $taken[$court['id']][$st];
        elseif (strtotime("$date $s") <= time()) $status = 'past';
        $slots[] = ['start' => $st, 'end' => sprintf('%02d:00', $h + 1), 'price' => price_from($pr[$court['id']] ?? [], (float)$court['hourly_rate'], $s), 'status' => $status];
    }
    $out[] = ['id' => (int)$court['id'], 'court_name' => $court['court_name'], 'status' => $court['status'], 'slots' => $slots];
}
ok(['date' => $date, 'courts' => $out, 'server_time' => now_s()]);
