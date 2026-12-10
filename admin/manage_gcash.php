<?php
// Admin: the GCash receiving QR shown to players, and whether GCash works by manual QR or automatic PayMongo checkout.
require_once __DIR__ . '/../includes/auth.php';
$u = require_staff();
if ($_SERVER['REQUEST_METHOD'] === 'GET') ok(['mode' => gcash_mode(), 'configured_mode' => setting('gcash_mode') ?: 'qr', 'paymongo_ready' => pm_configured(), 'qr_url' => gcash_qr_url(), 'custom_qr' => setting('gcash_qr_file') !== '', 'can_edit' => $u['role'] === 'admin']);
require_post(); require_admin(); $action = in('action'); $pdo = db();
$set = fn($k, $v) => $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
if ($action === 'set_mode') {
    $m = in('mode'); if (!in_array($m, ['qr', 'paymongo'], true)) fail('Invalid mode.', 422);
    if ($m === 'paymongo' && !pm_configured()) fail('PayMongo is not set up. Add your key in config/payments.php first.', 409);
    $set('gcash_mode', $m); ok(['message' => $m === 'qr' ? 'GCash now uses your QR code (staff verify payments).' : 'GCash now uses automatic PayMongo checkout.']);
}
$qrDir = __DIR__ . '/../uploads/qr'; $old = setting('gcash_qr_file');
$dropOld = function () use ($old, $qrDir) { if (preg_match('#^uploads/qr/(gq_[a-f0-9]+\.(?:png|jpg|webp))$#', $old, $m) && is_file("$qrDir/{$m[1]}")) @unlink("$qrDir/{$m[1]}"); };
if ($action === 'upload_qr') { $name = save_image_upload('photo', $qrDir, 'gq_', 3 * 1024 * 1024, 1600); $set('gcash_qr_file', 'uploads/qr/' . $name); $dropOld(); ok(['qr_url' => 'uploads/qr/' . $name, 'message' => 'GCash QR updated.']); }
if ($action === 'reset_qr') { $set('gcash_qr_file', ''); $dropOld(); ok(['qr_url' => 'assets/images/gcash-qr.png', 'message' => 'Back to the default QR.']); }
fail('Unknown action.', 422);
