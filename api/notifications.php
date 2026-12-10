<?php
// The player's notifications (bell + profile). Polling this also triggers due "starting soon" reminders (no scheduled task needed).
require_once __DIR__ . '/../includes/auth.php';
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') { require_post(); db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$u['id']]); ok(); }
run_reminders(); expire_holds();
$s = db()->prepare('SELECT id, title, message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 30'); $s->execute([$u['id']]);
$n = array_map(fn($r) => $r + ['ago_seconds' => max(0, time() - strtotime($r['created_at']))], $s->fetchAll()); $c = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0'); $c->execute([$u['id']]);
ok(['notifications' => $n, 'unread' => (int)$c->fetchColumn()]);
