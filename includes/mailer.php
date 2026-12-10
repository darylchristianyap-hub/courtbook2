<?php
// Email sending: SMTP (own minimal client), PHP mail(), or "log" (development: stored in mail_log, not sent).
if (is_file(__DIR__ . '/../config/mail.php')) require_once __DIR__ . '/../config/mail.php';
function mail_cfg(string $k): string {
    $map = ['mode' => ['CB_MAIL_MODE', 'MAIL_MODE'], 'from' => ['CB_MAIL_FROM', 'MAIL_FROM'], 'name' => ['CB_MAIL_FROM_NAME', 'MAIL_FROM_NAME'], 'host' => ['CB_SMTP_HOST', 'SMTP_HOST'], 'port' => ['CB_SMTP_PORT', 'SMTP_PORT'],
        'sec' => ['CB_SMTP_SECURITY', 'SMTP_SECURITY'], 'user' => ['CB_SMTP_USER', 'SMTP_USER'], 'pass' => ['CB_SMTP_PASS', 'SMTP_PASS']];
    [$env, $const] = $map[$k]; $v = getenv($env); return ($v !== false && $v !== '') ? $v : (defined($const) ? (string)constant($const) : '');
}
function mail_mode(): string { $m = mail_cfg('mode') ?: 'log'; return in_array($m, ['smtp', 'mail', 'log'], true) ? $m : 'log'; }
function is_local_request(): bool { return in_array(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true); }

function smtp_deliver(string $to, string $subject, string $text): void {
    $host = mail_cfg('host'); $port = (int)(mail_cfg('port') ?: 587); $sec = mail_cfg('sec') ?: 'tls'; $from = mail_cfg('from');
    $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, 15, STREAM_CLIENT_CONNECT);
    if (!$fp) throw new RuntimeException("cannot connect to mail server: $es");
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, array $ok) use ($fp, $read) { if ($c !== '') fwrite($fp, $c . "\r\n"); $r = $read(); if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('SMTP error: ' . trim(mb_substr($r, 0, 200))); return $r; };
    try {
        $cmd('', [220]); $cmd('EHLO localhost', [250]);
        if ($sec === 'tls') { $cmd('STARTTLS', [220]); if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('TLS handshake failed'); $cmd('EHLO localhost', [250]); }
        if (mail_cfg('user') !== '') { $cmd('AUTH LOGIN', [334]); $cmd(base64_encode(mail_cfg('user')), [334]); $cmd(base64_encode(mail_cfg('pass')), [235]); }
        $cmd("MAIL FROM:<$from>", [250]); $cmd("RCPT TO:<$to>", [250, 251]); $cmd('DATA', [354]);
        $name = preg_replace('/[\r\n"]/', '', mail_cfg('name') ?: 'CourtBook');
        $hdr = "From: =?UTF-8?B?" . base64_encode($name) . "?= <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@courtbook>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        fwrite($fp, $hdr . chunk_split(base64_encode($text), 76, "\r\n") . "\r\n.\r\n"); $cmd('', [250]); $cmd('QUIT', [221, 250]);
    } finally { @fclose($fp); }
}
// Returns true when delivered (or logged in dev mode). Failures are recorded and returned as false; callers must not reveal them to the user.
function send_mail(string $to, string $subject, string $text): bool {
    if (!valid_email($to)) return false;
    $subject = preg_replace('/[\r\n]+/', ' ', $subject); $mode = mail_mode(); $status = 'sent'; $detail = null;
    try {
        if ($mode === 'smtp') smtp_deliver($to, $subject, $text);
        elseif ($mode === 'mail') { if (!@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, "From: " . (mail_cfg('from') ?: 'no-reply@localhost') . "\r\nContent-Type: text/plain; charset=UTF-8")) throw new RuntimeException('mail() failed'); }
        else $status = 'logged';
    } catch (Throwable $e) { $status = 'failed'; $detail = mb_substr($e->getMessage(), 0, 250); error_log('[CourtBook] mail failed: ' . $detail); }
    db()->prepare('INSERT INTO mail_log (to_email, subject, body, status, mode, detail) VALUES (?,?,?,?,?,?)')->execute([$to, mb_substr($subject, 0, 200), $mode === 'log' ? $text : null, $status, $mode, $detail]);   // body kept only in dev "log" mode
    return $status !== 'failed';
}
