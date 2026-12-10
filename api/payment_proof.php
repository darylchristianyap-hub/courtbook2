<?php
// Streams a payment receipt screenshot, only to staff or to the player who uploaded it (files are not directly reachable).
require_once __DIR__ . '/../includes/auth.php';
$u = require_login(); $id = valid_id(in('id'), 'payment');
$s = db()->prepare('SELECT p.proof_image, b.user_id FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE p.id = ?'); $s->execute([$id]); $p = $s->fetch();
if (!$p || !$p['proof_image'] || !preg_match('/^pf_[a-f0-9]+\.(jpg|png|webp)$/', $p['proof_image']) || ($u['role'] === 'player' && (int)$p['user_id'] !== (int)$u['id'])) { http_response_code(404); exit; }
$file = __DIR__ . '/../uploads/proofs/' . $p['proof_image']; if (!is_file($file)) { http_response_code(404); exit; }
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($file, PATHINFO_EXTENSION)]); header('Cache-Control: private, max-age=300'); header('Content-Length: ' . filesize($file)); readfile($file);
