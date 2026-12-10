<?php
// PayMongo webhook endpoint (no session / CSRF: PayMongo calls it, authenticated by an HMAC signature).
// Even with a valid signature we do not trust the payload: we use it only to learn WHICH checkout session to re-check with PayMongo's API.
require_once __DIR__ . '/../includes/functions.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$raw = file_get_contents('php://input');
if (!pm_verify_signature($raw, $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '')) { http_response_code(401); echo 'invalid signature'; exit; }
$evt = json_decode($raw, true); $type = $evt['data']['attributes']['type'] ?? '';
$sid = $evt['data']['attributes']['data']['id'] ?? '';
if (!is_string($sid) || !str_starts_with($sid, 'cs_')) { http_response_code(200); echo json_encode(['ok' => true, 'ignored' => $type]); exit; }
$s = db()->prepare("SELECT id FROM payments WHERE gateway_session_id = ?"); $s->execute([$sid]); $pid = $s->fetchColumn();
$status = $pid ? reconcile_payment((int)$pid) : 'unknown_session';
http_response_code(200); header('Content-Type: application/json'); echo json_encode(['ok' => true, 'event' => $type, 'payment' => $status]);
