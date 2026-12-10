<?php
// SMS sending via Semaphore. Every attempt is recorded in sms_log. Without an API key it only logs (nothing is sent).
if (is_file(__DIR__ . '/../config/sms.php')) require_once __DIR__ . '/../config/sms.php';
function sms_cfg(string $k): string {
    $map = ['provider' => ['CB_SMS_PROVIDER', 'SMS_PROVIDER'], 'key' => ['CB_SEMAPHORE_KEY', 'SEMAPHORE_API_KEY'], 'base' => ['CB_SEMAPHORE_BASE', 'SEMAPHORE_BASE'], 'sender' => ['CB_SMS_SENDER', 'SMS_SENDER_NAME']];
    [$env, $const] = $map[$k]; $v = getenv($env); return ($v !== false && $v !== '') ? $v : (defined($const) ? (string)constant($const) : '');
}
function sms_provider(): string {
    $p = sms_cfg('provider') ?: 'log';
    if ($p === 'semaphore' && !preg_match('/^[A-Za-z0-9]{10,}$/', sms_cfg('key'))) return 'log';   // no usable key: never pretend to send
    return in_array($p, ['semaphore', 'log', 'off'], true) ? $p : 'log';
}
function send_sms(?int $uid, ?int $bid, string $phone, string $message): string {
    $provider = sms_provider(); if ($provider === 'off') return 'off';
    $message = mb_substr(preg_replace('/\s+/', ' ', trim($message)), 0, 300); $status = 'logged'; $detail = null;
    if ($provider === 'semaphore') {
        try {
            $f = ['apikey' => sms_cfg('key'), 'number' => $phone, 'message' => $message]; if (sms_cfg('sender') !== '') $f['sendername'] = sms_cfg('sender');
            [$code, $raw] = http_send('POST', rtrim(sms_cfg('base') ?: 'https://api.semaphore.co/api/v4', '/') . '/messages', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($f), 15);
            $r = json_decode($raw, true); $first = is_array($r) && isset($r[0]) ? $r[0] : [];
            $ok = $code >= 200 && $code < 300 && !empty($first) && !in_array(strtolower($first['status'] ?? ''), ['failed', 'refunded'], true);
            $status = $ok ? 'sent' : 'failed'; $detail = $ok ? ($first['status'] ?? 'queued') : mb_substr("HTTP $code " . $raw, 0, 250);
        } catch (Throwable $e) { $status = 'failed'; $detail = mb_substr($e->getMessage(), 0, 250); }
    }
    db()->prepare('INSERT INTO sms_log (user_id, booking_id, phone, message, status, provider, detail) VALUES (?,?,?,?,?,?,?)')->execute([$uid, $bid, $phone, $message, $status, $provider, $detail]);
    return $status;
}
