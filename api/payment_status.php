<?php
// Called when the player comes back from GCash (and by the page while it waits). It asks PayMongo for the truth.
//   GET  ?booking_id=N              -> reconcile + report outcome
//   POST {booking_id, action:'abandon'}  -> player left the GCash page: close the open session so they can choose again
require_once __DIR__ . '/../includes/auth.php';
$u = require_login(); $id = valid_id(in('booking_id'), 'booking');
own_booking_or_fail($id, $u); expire_holds(); reconcile_booking_payments($id);
$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    if (in('action') !== 'abandon') fail('Unknown action.', 422);
    $s = $pdo->prepare("SELECT id, gateway_session_id FROM payments WHERE booking_id = ? AND payment_status = 'Pending' AND gateway = 'paymongo'"); $s->execute([$id]);
    foreach ($s->fetchAll() as $p) {
        if (!$p['gateway_session_id']) continue;
        pm_expire_checkout($p['gateway_session_id']);   // close it first so it can no longer be paid...
        try { $state = pm_parse_session(pm_get_checkout($p['gateway_session_id'])); } catch (Throwable $e) { $state = ['state' => 'pending']; }
        if ($state['state'] === 'paid') { apply_gateway_paid($p, $state); continue; }   // ...but if they paid a second earlier, honour it
        $pdo->prepare("UPDATE payments SET payment_status = 'Failed', failure_reason = 'cancelled_by_customer' WHERE id = ? AND payment_status = 'Pending'")->execute([$p['id']]);
    }
    refresh_payment_status($id);
}
$l = $pdo->prepare("SELECT transaction_reference, amount, payment_status, failure_reason FROM payments WHERE booking_id = ? AND gateway = 'paymongo' ORDER BY id DESC LIMIT 1"); $l->execute([$id]); $p = $l->fetch();
$map = ['Paid' => 'paid', 'Pending' => 'pending', 'Failed' => 'failed', 'Expired' => 'expired'];
ok(['booking' => load_booking($id), 'payment' => $p ?: null, 'outcome' => $p ? ($map[$p['payment_status']] ?? 'none') : 'none']);
