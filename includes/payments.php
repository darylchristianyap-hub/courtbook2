<?php
// PayMongo (GCash) integration. Secrets come from config/payments.php or environment variables, never from the browser.
// The rule: a payment is "Paid" ONLY when PayMongo's API (asked server-to-server with our secret key) says so.
// Webhooks and the customer's return redirect merely *trigger* that check; their content is never trusted as proof.
if (is_file(__DIR__ . '/../config/payments.php')) require_once __DIR__ . '/../config/payments.php';

function pm_cfg(string $k): string {
    $map = ['secret' => ['CB_PAYMONGO_SECRET', 'PAYMONGO_SECRET_KEY'], 'webhook' => ['CB_PAYMONGO_WEBHOOK_SECRET', 'PAYMONGO_WEBHOOK_SECRET'], 'base' => ['CB_PAYMONGO_BASE', 'PAYMONGO_API_BASE'], 'site' => ['CB_SITE_URL', 'SITE_URL']];
    [$env, $const] = $map[$k]; $v = getenv($env);
    return ($v !== false && $v !== '') ? $v : (defined($const) ? (string)constant($const) : '');
}
function pm_configured(): bool { return preg_match('/^sk_(test|live)_[A-Za-z0-9]{8,}$/', pm_cfg('secret')) === 1; }
function pm_sandbox(): bool { return str_starts_with(pm_cfg('secret'), 'sk_test_'); }
function pm_base(): string { return rtrim(pm_cfg('base') ?: 'https://api.paymongo.com/v1', '/'); }
function site_url(): string {
    if ($u = pm_cfg('site')) return rtrim($u, '/');
    $host = preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_HOST'] : 'localhost';
    return (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $host . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x')), '/\\');
}

// Returns [httpStatus, decodedJson].
function pm_http(string $method, string $url, ?array $json): array {
    [$code, $raw] = http_send($method, $url, ['Authorization: Basic ' . base64_encode(pm_cfg('secret') . ':'), 'Accept: application/json', 'Content-Type: application/json'], $json === null ? null : json_encode($json));
    return [$code, json_decode($raw, true) ?: []];
}
function pm_call(string $method, string $path, ?array $json = null): array {
    if (!pm_configured()) throw new ApiError('GCash payments are not set up yet. Please choose Pay at venue.', 503);
    [$code, $data] = pm_http($method, pm_base() . $path, $json);
    if ($code < 200 || $code >= 300) { error_log("[CourtBook] PayMongo $method $path -> $code " . json_encode($data)); throw new ApiError('The payment provider rejected the request. Please try again or choose Pay at venue.', 502); }
    return $data;
}

function pm_create_checkout(array $b, float $amount, string $ref, string $type): array {
    $site = site_url();
    return pm_call('POST', '/checkout_sessions', ['data' => ['attributes' => [
        'line_items' => [['name' => "CourtBook {$b['booking_reference']}: {$b['court_name']} " . ($type === 'deposit' ? '(deposit)' : ($type === 'balance' ? '(balance)' : '')), 'amount' => (int)round($amount * 100), 'currency' => 'PHP', 'quantity' => 1]],
        'payment_method_types' => ['gcash'],
        'description' => "Court booking {$b['booking_reference']}",
        'reference_number' => $ref,
        'metadata' => ['booking_id' => (string)$b['id'], 'booking_reference' => $b['booking_reference'], 'payment_ref' => $ref],
        'success_url' => "$site/booking.html?pay=return&b={$b['id']}",
        'cancel_url' => "$site/booking.html?pay=cancel&b={$b['id']}",
        'send_email_receipt' => false, 'show_description' => true, 'show_line_items' => true,
    ]]]);
}
function pm_get_checkout(string $id): array { return pm_call('GET', '/checkout_sessions/' . rawurlencode($id)); }
function pm_expire_checkout(string $id): void { try { pm_call('POST', '/checkout_sessions/' . rawurlencode($id) . '/expire'); } catch (Throwable $e) { /* best effort: session may already be closed */ } }

// Reads PayMongo's view of a checkout session. state: paid | expired | pending
function pm_parse_session(array $r): array {
    $a = $r['data']['attributes'] ?? []; $paid = null; $failed = false;
    foreach (($a['payments'] ?? []) as $p) { $st = $p['attributes']['status'] ?? ''; if ($st === 'paid') $paid = $p; elseif ($st === 'failed') $failed = true; }
    $intent = $a['payment_intent']['attributes']['status'] ?? null;
    if ($paid || $intent === 'succeeded') return ['state' => 'paid', 'payment_id' => $paid['id'] ?? null, 'amount' => isset($paid['attributes']['amount']) ? (int)$paid['attributes']['amount'] : null, 'failed' => $failed];
    if (($a['status'] ?? '') === 'expired') return ['state' => 'expired', 'failed' => $failed];
    return ['state' => 'pending', 'failed' => $failed];
}

// Webhook signature: header "Paymongo-Signature: t=...,te=<test hmac>,li=<live hmac>"; hmac = SHA256("$t.$rawBody", webhookSecret)
function pm_verify_signature(string $raw, string $header): bool {
    $secret = pm_cfg('webhook'); if ($secret === '') return false;
    $parts = []; foreach (explode(',', $header) as $kv) { $p = explode('=', trim($kv), 2); if (count($p) === 2) $parts[$p[0]] = $p[1]; }
    $t = $parts['t'] ?? ''; $live = !empty((json_decode($raw, true)['data']['attributes']['livemode'] ?? false));
    $sig = $live ? ($parts['li'] ?? '') : ($parts['te'] ?? '');
    return $t !== '' && $sig !== '' && hash_equals(hash_hmac('sha256', "$t.$raw", $secret), $sig);
}

// Ask PayMongo about one pending payment and update our records. Idempotent. Returns the payment's resulting status.
function reconcile_payment(int $paymentId): string {
    $pdo = db(); $s = $pdo->prepare('SELECT * FROM payments WHERE id = ?'); $s->execute([$paymentId]); $p = $s->fetch();
    if (!$p) return 'Missing';
    if ($p['payment_status'] !== 'Pending' || $p['gateway'] !== 'paymongo' || !$p['gateway_session_id']) return $p['payment_status'];
    try { $state = pm_parse_session(pm_get_checkout($p['gateway_session_id'])); }
    catch (Throwable $e) { error_log('[CourtBook] reconcile failed: ' . $e->getMessage()); return 'Pending'; }   // gateway unreachable: stay Pending, retry later
    if ($state['state'] === 'paid') return apply_gateway_paid($p, $state);
    $localExpired = $p['expires_at'] && strtotime($p['expires_at']) < time();
    if ($state['state'] === 'expired' || $localExpired) {
        if ($state['state'] !== 'expired') {   // close it on PayMongo's side so it can't be paid after we gave up, then re-check once
            pm_expire_checkout($p['gateway_session_id']);
            try { $again = pm_parse_session(pm_get_checkout($p['gateway_session_id'])); if ($again['state'] === 'paid') return apply_gateway_paid($p, $again); $state['failed'] = $state['failed'] || $again['failed']; } catch (Throwable $e) {}
        }
        $new = $state['failed'] ? 'Failed' : 'Expired';
        $u = $pdo->prepare("UPDATE payments SET payment_status = ?, failure_reason = ? WHERE id = ? AND payment_status = 'Pending'");
        $u->execute([$new, $state['failed'] ? 'payment_failed' : 'checkout_expired', $p['id']]);
        if ($u->rowCount()) refresh_payment_status((int)$p['booking_id']);
        return $new;
    }
    return 'Pending';
}
function reconcile_booking_payments(int $bookingId): void {
    $s = db()->prepare("SELECT id FROM payments WHERE booking_id = ? AND payment_status = 'Pending' AND gateway = 'paymongo' AND gateway_session_id IS NOT NULL"); $s->execute([$bookingId]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) reconcile_payment((int)$id);
}

function apply_gateway_paid(array $p, array $state): string {
    $pdo = db(); $pdo->beginTransaction();
    $ls = $pdo->prepare('SELECT * FROM payments WHERE id = ? FOR UPDATE'); $ls->execute([$p['id']]); $pay = $ls->fetch();
    if (!$pay || $pay['payment_status'] !== 'Pending') { $pdo->commit(); return $pay['payment_status'] ?? 'Missing'; }   // already handled (webhook + return page can race)
    if ($state['amount'] !== null && $state['amount'] < (int)round($pay['amount'] * 100)) {   // never accept less than we asked for
        $pdo->prepare("UPDATE payments SET payment_status = 'Failed', failure_reason = 'amount_mismatch', gateway_payment_id = ? WHERE id = ?")->execute([$state['payment_id'], $pay['id']]);
        $pdo->commit(); error_log("[CourtBook] amount mismatch on payment {$pay['id']}"); return 'Failed';
    }
    $pdo->prepare("UPDATE payments SET payment_status = 'Paid', payment_date = ?, gateway_payment_id = ?, failure_reason = NULL WHERE id = ?")->execute([now_s(), $state['payment_id'], $pay['id']]);
    $bs = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE'); $bs->execute([$pay['booking_id']]); $b = $bs->fetch();
    $msg = "Your GCash payment {$pay['transaction_reference']} was received. Booking {$b['booking_reference']} is confirmed.";
    if ($b['booking_status'] === 'Pending') $pdo->prepare("UPDATE bookings SET booking_status = 'Confirmed', held_until = NULL WHERE id = ?")->execute([$b['id']]);
    elseif ($b['booking_status'] === 'Expired') {   // paid just after the hold ran out: re-claim the court if nobody else took it
        $h1 = (int)substr($b['start_time'], 0, 2); $h2 = (int)substr($b['end_time'], 0, 2);
        try {
            if (conflicting_hours((int)$b['court_id'], $b['booking_date'], $h1, $h2) || strtotime($b['booking_date'] . ' ' . $b['end_time']) < time()) throw new PDOException('taken');
            reserve_slots((int)$b['id'], (int)$b['court_id'], $b['booking_date'], $h1, $h2);
            $pdo->prepare("UPDATE bookings SET booking_status = 'Confirmed', held_until = NULL WHERE id = ?")->execute([$b['id']]);
        } catch (PDOException $e) { $msg = "Your GCash payment {$pay['transaction_reference']} arrived after the hold expired and the court was taken. The venue will refund you."; }
    } elseif ($b['booking_status'] === 'Cancelled') $msg = "Your GCash payment {$pay['transaction_reference']} arrived after the booking was cancelled. The venue will refund you.";
    refresh_payment_status((int)$b['id']);
    $pdo->commit();
    notify($b['user_id'] ? (int)$b['user_id'] : null, 'Payment received', $msg);
    return 'Paid';
}
