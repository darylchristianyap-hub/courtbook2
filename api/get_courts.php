<?php
require_once __DIR__ . '/../includes/auth.php';
$rows = db()->query("SELECT c.id, c.court_name, c.description, c.hourly_rate, c.status,
  (SELECT hourly_rate FROM pricing p WHERE p.court_id = c.id AND p.pricing_type = 'peak') AS peak_rate,
  (SELECT hourly_rate FROM pricing p WHERE p.court_id = c.id AND p.pricing_type = 'off-peak') AS offpeak_rate
  FROM courts c WHERE c.status <> 'inactive' ORDER BY c.id")->fetchAll();
ok(['courts' => $rows, 'venue' => venue()]);
