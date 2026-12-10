<?php
// Manual GCash (venue QR): the player paid by scanning the QR and now reports the GCash reference number (+ optional receipt screenshot).
// This only records a PENDING payment. Staff compare it with the venue's GCash transactions and press Verify; nothing is paid until then.
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login();
if (gcash_mode() !== 'qr') fail('Manual GCash is not enabled.', 409);
$id = valid_id(in('booking_id'), 'booking'); $type = in('payment_type', 'full'); $ref = strtoupper(preg_replace('/[\s\-]/', '', (string)in('reference_no', '')));
if (!in_array($type, ['deposit', 'full'], true)) fail('Choose deposit or full payment.', 422);
if (!preg_match('/^[A-Z0-9]{8,24}$/', $ref)) fail('Enter the reference number shown on your GCash receipt (letters/numbers, no spaces).', 422, ['fields' => ['reference_no' => 'Enter the reference number from your GCash receipt.']]);
$pdo = db(); expire_holds();
own_booking_or_fail($id, $u);
$proof = null; if (!empty($_FILES['proof']) && $_FILES['proof']['error'] !== UPLOAD_ERR_NO_FILE) $proof = save_image_upload('proof', __DIR__ . '/../uploads/proofs', 'pf_', 3 * 1024 * 1024, 1600);
try {
    $pdo->beginTransaction();
    $s = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE'); $s->execute([$id]); $raw = $s->fetch();
    if (!$raw || (int)$raw['user_id'] !== (int)$u['id']) throw new ApiError('Booking not found.', 404);
    if (!in_array($raw['booking_status'], ['Pending', 'Confirmed'], true)) throw new ApiError($raw['booking_status'] === 'Expired' ? 'This reservation expired. Please book again.' : 'This booking can no longer be paid.', 409);
    $b = load_booking($id);
    if ($b['pending_payments'] > 0) throw new ApiError('A payment for this booking is already waiting for staff to verify.', 409);
    if ($b['balance'] <= 0) throw new ApiError('This booking is already fully paid.', 409);
    if ($type === 'deposit' && $b['paid_amount'] > 0) throw new ApiError('A deposit was already paid. Choose full payment for the balance.', 422);
    $amount = $type === 'deposit' ? min($b['balance'], money($b['total_amount'] * (float)setting('deposit_percent') / 100)) : $b['balance'];
    try {
        $pdo->prepare("INSERT INTO payments (transaction_reference, booking_id, payment_method, payment_type, amount, payment_status, is_test, reference_no, proof_image) VALUES (?,?,?,?,?, 'Pending', 0, ?, ?)")
            ->execute(['QR-' . strtoupper(bin2hex(random_bytes(5))), $id, 'GCash (QR)', $b['paid_amount'] > 0 ? 'balance' : $type, $amount, $ref, $proof]);
    } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) == 1062 && str_contains($e->getMessage(), 'uq_ref_active')) throw new ApiError('That GCash reference number was already submitted. Please check it, or contact the venue.', 409); throw $e; }
    $pdo->prepare("UPDATE bookings SET held_until = ? WHERE id = ? AND booking_status = 'Pending'")->execute([date('Y-m-d H:i:s', time() + (int)setting('verify_window_hours') * 3600), $id]);   // keep the court while staff verify
    refresh_payment_status($id); $pdo->commit();
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($proof) @unlink(__DIR__ . '/../uploads/proofs/' . $proof); throw $e; }
notify((int)$u['id'], 'Payment submitted', "Your GCash payment (ref $ref) for {$b['booking_reference']} is waiting for staff to verify.");
ok(['booking' => load_booking($id), 'outcome' => 'pending_verification', 'payment' => ['amount' => $amount, 'reference_no' => $ref], 'message' => 'Thanks! Staff will verify your GCash payment shortly.']);
