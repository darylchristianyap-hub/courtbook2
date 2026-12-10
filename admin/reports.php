<?php
require_once __DIR__ . '/../includes/auth.php';
require_staff(); expire_holds(); complete_past_bookings();
$pdo = db();
$type = in('type', 'daily'); if (!in_array($type, ['daily', 'weekly', 'monthly'], true)) fail('Invalid report type.', 422);
$from = valid_date(in('from', date('Y-m-d', strtotime('-29 days')))); $to = valid_date(in('to', date('Y-m-d')));
if ($to < $from) fail('The end date must be after the start date.', 422);
if (strtotime($to) - strtotime($from) > 366 * 86400) fail('Please choose a range of one year or less.', 422);
$cid = in('court_id') ? valid_id(in('court_id'), 'court') : null; $cw = $cid ? ' AND b.court_id = ' . $cid : '';
$period = ['daily' => 'b.booking_date', 'weekly' => 'DATE_SUB(b.booking_date, INTERVAL WEEKDAY(b.booking_date) DAY)', 'monthly' => "DATE_FORMAT(b.booking_date, '%Y-%m-01')"][$type];
$paidSub = "(SELECT COALESCE(SUM(amount),0) FROM payments p WHERE p.booking_id = b.id AND p.payment_status = 'Paid')";
$st = $pdo->prepare("SELECT $period AS period,
    SUM(b.booking_status IN ('Pending','Confirmed','Completed','No-show')) AS bookings,
    COALESCE(SUM(IF(b.booking_status IN ('Confirmed','Completed','No-show'), $paidSub, 0)),0) AS revenue,
    SUM(b.booking_status = 'Cancelled') AS cancelled, SUM(b.booking_status = 'No-show') AS no_shows,
    COALESCE(SUM(IF(b.booking_status IN ('Pending','Confirmed') AND b.payment_status <> 'Paid', b.total_amount - $paidSub, 0)),0) AS pending_amount
    FROM bookings b WHERE b.booking_date BETWEEN ? AND ? $cw GROUP BY period ORDER BY period");
$st->execute([$from, $to]); $rows = $st->fetchAll();
// utilization per court: booked hours / open hours in range
[$o, $c] = open_close(); $days = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
$u = $pdo->prepare("SELECT c.id, c.court_name, COALESCE(SUM(b.duration_hours), 0) AS booked_hours FROM courts c LEFT JOIN bookings b ON b.court_id = c.id AND b.booking_date BETWEEN ? AND ? AND b.booking_status IN ('Confirmed','Completed','No-show') WHERE c.status <> 'inactive' " . ($cid ? "AND c.id = $cid" : '') . ' GROUP BY c.id ORDER BY c.id');
$u->execute([$from, $to]); $util = [];
foreach ($u->fetchAll() as $r) $util[] = ['court' => $r['court_name'], 'booked_hours' => (int)$r['booked_hours'], 'available_hours' => $days * ($c - $o), 'utilization_pct' => round(100 * $r['booked_hours'] / max(1, $days * ($c - $o)), 1)];
$list = function (string $status) use ($pdo, $from, $to, $cw) {
    $s = $pdo->prepare('SELECT b.booking_reference, COALESCE(b.guest_name, u.full_name) AS customer, c.court_name AS court, b.booking_date, TIME_FORMAT(b.start_time, \'%H:%i\') AS start_time, b.total_amount, b.payment_status FROM bookings b JOIN courts c ON c.id = b.court_id LEFT JOIN users u ON u.id = b.user_id WHERE b.booking_status = ? AND b.booking_date BETWEEN ? AND ?' . $cw . ' ORDER BY b.booking_date DESC, b.start_time');
    $s->execute([$status, $from, $to]); return $s->fetchAll();
};
$tot = ['bookings' => 0, 'revenue' => 0, 'cancelled' => 0, 'no_shows' => 0, 'pending_amount' => 0];
foreach ($rows as &$r) { foreach ($tot as $k => $_) { $r[$k] = $k === 'revenue' || $k === 'pending_amount' ? money($r[$k]) : (int)$r[$k]; $tot[$k] += $r[$k]; } } unset($r);
$data = ['rows' => $rows, 'totals' => $tot, 'utilization' => $util, 'cancelled' => $list('Cancelled'), 'no_shows' => $list('No-show'), 'from' => $from, 'to' => $to, 'type' => $type];
if (in('format') === 'csv') {
    $sections = ['summary' => [$rows, ['period', 'bookings', 'revenue', 'cancelled', 'no_shows', 'pending_amount']], 'utilization' => [$util, ['court', 'booked_hours', 'available_hours', 'utilization_pct']],
        'cancelled' => [$data['cancelled'], ['booking_reference', 'customer', 'court', 'booking_date', 'start_time', 'total_amount', 'payment_status']], 'noshows' => [$data['no_shows'], ['booking_reference', 'customer', 'court', 'booking_date', 'start_time', 'total_amount', 'payment_status']]];
    $sec = in('section', 'summary'); if (!isset($sections[$sec])) fail('Unknown report section.', 422);
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename=\"courtbook-$sec-$from-to-$to.csv\"");
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF"); fputcsv($out, $sections[$sec][1]);
    foreach ($sections[$sec][0] as $r) fputcsv($out, array_map(fn($k) => preg_match('/^[=+\-@\t\r]/', (string)($r[$k] ?? '')) ? "'" . $r[$k] : ($r[$k] ?? ''), $sections[$sec][1]));   // block spreadsheet formula injection
    exit;
}
ok($data);
