<?php
require_once __DIR__ . '/../includes/auth.php';
$u = require_staff();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $courts = db()->query('SELECT id, court_name, description, hourly_rate, status FROM courts ORDER BY id')->fetchAll();
    $bl = db()->prepare('SELECT k.id, k.court_id, c.court_name, k.block_date, k.start_time, k.end_time, k.reason FROM court_blocks k JOIN courts c ON c.id = k.court_id WHERE k.block_date >= ? ORDER BY k.block_date, k.start_time'); $bl->execute([date('Y-m-d')]);
    ok(['courts' => $courts, 'blocks' => $bl->fetchAll(), 'can_edit' => $u['role'] === 'admin']);
}
require_post(); $action = in('action'); $pdo = db();
$statuses = ['available', 'maintenance', 'inactive'];
if (in_array($action, ['add', 'update'], true)) {
    require_admin();
    $name = clean(in('court_name'), 60); $desc = clean(in('description'), 255); $rate = in('hourly_rate'); $st = in('status', 'available');
    if ($name === '') fail('Court name is required.', 422);
    if (!is_numeric($rate) || $rate < 0 || $rate > 100000) fail('Enter a valid hourly rate.', 422);
    if (!in_array($st, $statuses, true)) fail('Invalid status.', 422);
    try {
        if ($action === 'add') $pdo->prepare('INSERT INTO courts (court_name, description, hourly_rate, status) VALUES (?,?,?,?)')->execute([$name, $desc ?: null, $rate, $st]);
        else $pdo->prepare('UPDATE courts SET court_name = ?, description = ?, hourly_rate = ?, status = ? WHERE id = ?')->execute([$name, $desc ?: null, $rate, $st, valid_id(in('id'), 'court')]);
    } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) == 1062) fail('A court with that name already exists.', 409); throw $e; }
    ok(['message' => $action === 'add' ? 'Court added.' : 'Court updated.']);
}
if ($action === 'block_add') {
    $cid = valid_id(in('court_id'), 'court'); $date = valid_date(in('date')); $s = valid_time(in('start_time')); $e = valid_time(in('end_time'));
    if ($e <= $s) fail('End time must be after start time.', 422);
    if ($date < date('Y-m-d')) fail('Choose today or a future date.', 422);
    $pdo->beginTransaction();
    $pdo->prepare('SELECT id FROM courts WHERE id = ? FOR UPDATE')->execute([$cid]);
    $c = $pdo->prepare('SELECT booking_reference, start_time FROM bookings WHERE court_id = ? AND booking_date = ? AND booking_status IN (\'Pending\',\'Confirmed\') AND start_time < ? AND end_time > ?'); $c->execute([$cid, $date, $e, $s]);
    if ($hit = $c->fetchAll()) { $pdo->rollBack(); fail('Existing bookings overlap that time: ' . implode(', ', array_map(fn($r) => $r['booking_reference'] . ' at ' . hhmm($r['start_time']), $hit)) . '. Cancel or move them first.', 409); }
    $pdo->prepare('INSERT INTO court_blocks (court_id, block_date, start_time, end_time, reason) VALUES (?,?,?,?,?)')->execute([$cid, $date, $s, $e, clean(in('reason'), 150) ?: null]);
    $pdo->commit();
    ok(['message' => 'Schedule blocked.']);
}
if ($action === 'block_remove') { $pdo->prepare('DELETE FROM court_blocks WHERE id = ?')->execute([valid_id(in('id'), 'block')]); ok(['message' => 'Schedule restored.']); }
fail('Unknown action.', 422);
