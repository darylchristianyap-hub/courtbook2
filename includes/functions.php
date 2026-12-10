<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/session.php';

// PHP 7.4 compatibility (these two helpers arrived in PHP 8.0)
if (!function_exists('str_contains')) { function str_contains(string $h, string $n): bool { return $n === '' || strpos($h, $n) !== false; } }
if (!function_exists('str_starts_with')) { function str_starts_with(string $h, string $n): bool { return $n === '' || strncmp($h, $n, strlen($n)) === 0; } }
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null) { return substr($s, $a, $l); } }   // fallback when mbstring is disabled
if (!function_exists('mb_strlen')) { function mb_strlen($s) { return strlen($s); } }

class ApiError extends Exception {}
set_exception_handler(function (Throwable $e) {
    if ($e instanceof ApiError) fail($e->getMessage(), $e->getCode() ?: 400);
    error_log('[CourtBook] ' . $e);
    fail('Something went wrong on the server. Please try again.', 500);
});

function json_out(array $d, int $code = 200) { while (ob_get_level() > 0) ob_end_clean(); http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); exit; }
function ok(array $d = []) { json_out(['ok' => true] + $d); }
function fail(string $m, int $code = 400, array $x = []) { json_out(['ok' => false, 'error' => $m] + $x, $code); }
function body(): array { static $b = null; if ($b === null) { $b = json_decode(file_get_contents('php://input'), true); if (!is_array($b)) $b = $_POST; } return $b; }
function in(string $k, $d = null) { $b = body(); return $b[$k] ?? $_GET[$k] ?? $d; }
function now_s(): string { return date('Y-m-d H:i:s'); }
function hhmm($t): string { return substr((string)$t, 0, 5); }

function settings_all(): array { static $c = null; if ($c === null) $c = db()->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR); return $c; }
function setting(string $k): string { return settings_all()[$k] ?? ''; }
function open_close(): array { return [(int)substr(setting('open_time'), 0, 2), (int)substr(setting('close_time'), 0, 2)]; }
// GCash can work two ways: 'qr' = player scans the venue's own GCash QR and staff verify the payment; 'paymongo' = automatic online checkout.
function gcash_mode(): string { return setting('gcash_mode') === 'paymongo' && pm_configured() ? 'paymongo' : 'qr'; }
function gcash_qr_url(): string { $f = setting('gcash_qr_file'); return preg_match('#^uploads/qr/gq_[a-f0-9]+\.(png|jpg|webp)$#', $f) && is_file(__DIR__ . '/../' . $f) ? $f : 'assets/images/gcash-qr.png'; }
// Where links in emails point. A forged Host header must never decide this (password-reset poisoning), so outside localhost it must be configured.
function trusted_site_url(): string {
    if ($u = pm_cfg('site')) return rtrim($u, '/');
    if (is_local_request()) return site_url();
    throw new ApiError('The site address is not configured. The administrator must set SITE_URL in config/payments.php.', 500);
}
function venue(): array {
    return ['open_time' => setting('open_time'), 'close_time' => setting('close_time'), 'advance_days' => (int)setting('advance_days'), 'hold_minutes' => (int)setting('hold_minutes'),
        'deposit_percent' => (float)setting('deposit_percent'), 'free_cancel_hours' => (int)setting('free_cancel_hours'), 'max_hours' => (int)(setting('max_hours') ?: 8),
        'gcash_mode' => gcash_mode(), 'gcash_enabled' => gcash_mode() === 'qr' || pm_configured(), 'gcash_sandbox' => gcash_mode() === 'paymongo' && pm_sandbox(), 'gcash_qr_url' => gcash_qr_url(), 'reminder_minutes' => (int)(setting('reminder_minutes') ?: 60), 'gcash_window_minutes' => (int)(setting('gcash_window_minutes') ?: 30), 'timezone' => APP_TIMEZONE];
}

// ---------- validation ----------
function clean(?string $s, int $max = 255): string { return mb_substr(trim(strip_tags((string)$s)), 0, $max); }
function valid_email(string $e): bool { return strlen($e) <= 150 && filter_var($e, FILTER_VALIDATE_EMAIL) && preg_match('/@[^@]+\.[A-Za-z]{2,}$/', $e); }
// Philippine mobile: 09XX XXX XXXX, +63 9XX XXX XXXX or 63 9XX... -> stored as 09XXXXXXXXX. Returns null when invalid.
function valid_phone(string $p): ?string { $d = preg_replace('/[\s\-().]/', '', $p); return preg_match('/^(?:\+?63|0)(9\d{9})$/', $d, $m) ? '0' . $m[1] : null; }
function valid_date($d): string { if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new ApiError('Please choose a valid date.', 422); return $d; }
function valid_time($t): string { if (!is_string($t) || !preg_match('/^([01]\d|2[0-3]):00(:00)?$/', $t)) throw new ApiError('Bookings start and end on the hour (for example 18:00).', 422); return substr($t, 0, 5) . ':00'; }
function valid_id($v, string $what = 'item'): int { if (!is_numeric($v) || (int)$v < 1) throw new ApiError("Invalid $what.", 422); return (int)$v; }
function hour_time(int $h): string { return sprintf('%02d:00:00', $h); }
function end_time_of(string $start): string { return hour_time((int)substr($start, 0, 2) + 1); }
function money($v): float { return round((float)$v, 2); }
function notify(?int $uid, string $title, string $msg): void { if ($uid) db()->prepare('INSERT INTO notifications (user_id, title, message) VALUES (?,?,?)')->execute([$uid, $title, $msg]); }
function hour_label(int $h): string { return ($h % 12 ?: 12) . ':00 ' . ($h < 12 || $h == 24 ? 'AM' : 'PM'); }

// ---------- pricing ----------
function price_from(array $rows, float $base, string $start): float {
    $best = null;
    foreach ($rows as $r) if ($r['start_time'] <= $start && $start < $r['end_time'] && ($best === null || $r['pricing_type'] === 'peak')) $best = (float)$r['hourly_rate'];
    return $best ?? $base;
}
function range_price(int $courtId, float $base, int $h1, int $h2): float {   // each hour is priced separately (peak / off-peak)
    $s = db()->prepare('SELECT pricing_type, start_time, end_time, hourly_rate FROM pricing WHERE court_id = ?'); $s->execute([$courtId]); $rows = $s->fetchAll();
    $t = 0.0; for ($h = $h1; $h < $h2; $h++) $t += price_from($rows, $base, hour_time($h));
    return $t;
}

// ---------- per-hour slot reservations (what makes multi-hour bookings conflict-proof) ----------
function reserve_slots(int $bid, int $court, string $date, int $h1, int $h2): void {
    $st = db()->prepare('INSERT INTO booking_slots (booking_id, court_id, slot_date, slot_hour) VALUES (?,?,?,?)');
    for ($h = $h1; $h < $h2; $h++) $st->execute([$bid, $court, $date, $h]);   // UNIQUE(court, date, hour) rejects any overlap
}
function release_slots(int $bid): void { db()->prepare('DELETE FROM booking_slots WHERE booking_id = ?')->execute([$bid]); }
function conflicting_hours(int $court, string $date, int $h1, int $h2): array {
    $s = db()->prepare('SELECT slot_hour FROM booking_slots WHERE court_id = ? AND slot_date = ? AND slot_hour >= ? AND slot_hour < ? ORDER BY slot_hour');
    $s->execute([$court, $date, $h1, $h2]); return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}
function is_slot_conflict(PDOException $e): bool { return ($e->errorInfo[1] ?? 0) == 1062 && (str_contains($e->getMessage(), 'uq_slot') || str_contains($e->getMessage(), 'uq_active_slot')); }

// ---------- housekeeping (also run by cron/expire_bookings.php) ----------
function expire_holds(): int {
    $pdo = db();
    $c = $pdo->prepare("SELECT id FROM bookings WHERE booking_status = 'Pending' AND held_until IS NOT NULL AND held_until < ?"); $c->execute([now_s()]);
    $n = 0;
    foreach ($c->fetchAll(PDO::FETCH_COLUMN) as $id) {
        reconcile_booking_payments((int)$id);   // the customer may have paid at the last second: ask the gateway before releasing the court
        $pdo->beginTransaction();
        $r = $pdo->prepare("SELECT id, user_id, booking_reference FROM bookings WHERE id = ? AND booking_status = 'Pending' AND held_until < ? FOR UPDATE"); $r->execute([$id, now_s()]); $b = $r->fetch();
        if (!$b) { $pdo->commit(); continue; }
        $sess = $pdo->prepare("SELECT gateway_session_id FROM payments WHERE booking_id = ? AND payment_status = 'Pending' AND gateway_session_id IS NOT NULL"); $sess->execute([$id]); $open = $sess->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare("UPDATE bookings SET booking_status = 'Expired' WHERE id = ?")->execute([$id]);
        release_slots((int)$id);
        $pdo->prepare("UPDATE payments SET payment_status = IF(gateway IS NULL, 'Rejected', 'Expired') WHERE booking_id = ? AND payment_status = 'Pending'")->execute([$id]);
        refresh_payment_status((int)$id);
        $pdo->commit();
        foreach ($open as $sid) pm_expire_checkout($sid);
        notify($b['user_id'] ? (int)$b['user_id'] : null, 'Reservation expired', "Booking {$b['booking_reference']} expired because payment was not completed. The court has been released.");
        $n++;
    }
    return $n;
}
function complete_past_bookings(): int {
    $s = db()->prepare("UPDATE bookings SET booking_status = 'Completed' WHERE booking_status = 'Confirmed' AND CONCAT(booking_date, ' ', end_time) < ?");
    $s->execute([now_s()]); return $s->rowCount();
}

// ---------- bookings ----------
const BOOKING_SQL = "SELECT b.*, c.court_name, COALESCE(b.guest_name, u.full_name) AS customer, u.email AS customer_email,
  COALESCE((SELECT SUM(amount) FROM payments p WHERE p.booking_id = b.id AND p.payment_status = 'Paid'), 0) AS paid_amount,
  (SELECT COUNT(*) FROM payments p WHERE p.booking_id = b.id AND p.payment_status = 'Pending') AS pending_payments,
  (SELECT COUNT(*) FROM payments p WHERE p.booking_id = b.id AND p.payment_status = 'Pending' AND p.gateway IS NOT NULL) AS pending_gateway
  FROM bookings b JOIN courts c ON c.id = b.court_id LEFT JOIN users u ON u.id = b.user_id";

function shape_booking(array $b): array {
    $startTs = strtotime($b['booking_date'] . ' ' . $b['start_time']);
    $live = in_array($b['booking_status'], ['Pending', 'Confirmed'], true) && $startTs > time();
    $free = $startTs - time() >= (int)setting('free_cancel_hours') * 3600;
    return [
        'id' => (int)$b['id'], 'booking_reference' => $b['booking_reference'], 'user_id' => $b['user_id'] ? (int)$b['user_id'] : null,
        'court_id' => (int)$b['court_id'], 'court_name' => $b['court_name'], 'customer' => $b['customer'], 'customer_email' => $b['customer_email'] ?? null,
        'booking_date' => $b['booking_date'], 'start_time' => hhmm($b['start_time']), 'end_time' => hhmm($b['end_time']), 'duration_hours' => (int)($b['duration_hours'] ?? 1),
        'total_amount' => money($b['total_amount']), 'paid_amount' => money($b['paid_amount']), 'balance' => max(0, money($b['total_amount'] - $b['paid_amount'])),
        'payment_status' => $b['payment_status'], 'booking_status' => $b['booking_status'], 'pay_at_venue' => (bool)($b['pay_at_venue'] ?? 0),
        'held_until' => $b['held_until'], 'hold_seconds_left' => $b['held_until'] && $b['booking_status'] === 'Pending' ? max(0, strtotime($b['held_until']) - time()) : null, 'created_at' => $b['created_at'],
        'starts_in_minutes' => $startTs > time() && in_array($b['booking_status'], ['Pending', 'Confirmed'], true) ? (int)ceil(($startTs - time()) / 60) : null, 'pending_payments' => (int)$b['pending_payments'], 'pending_gateway' => (int)($b['pending_gateway'] ?? 0), 'can_cancel' => $live, 'free_cancel' => $live && $free,
    ];
}
function load_booking(int $id): ?array {
    $s = db()->prepare(BOOKING_SQL . ' WHERE b.id = ?'); $s->execute([$id]); $r = $s->fetch();
    return $r ? shape_booking($r) : null;
}
function own_booking_or_fail(int $id, array $user): array {
    $b = load_booking($id);
    // players only ever see their own bookings; a foreign id looks identical to a missing one
    if (!$b || ($user['role'] === 'player' && $b['user_id'] !== (int)$user['id'])) fail('Booking not found.', 404);
    return $b;
}
function refresh_payment_status(int $bid): void {
    $pdo = db();
    $s = $pdo->prepare("SELECT b.total_amount, b.payment_status, b.pay_at_venue,
        COALESCE((SELECT SUM(amount) FROM payments WHERE booking_id = b.id AND payment_status = 'Paid'), 0) paid,
        (SELECT COUNT(*) FROM payments WHERE booking_id = b.id AND payment_status = 'Pending') pend FROM bookings b WHERE b.id = ?");
    $s->execute([$bid]); $r = $s->fetch(); if (!$r || $r['payment_status'] === 'Refunded') return;
    $st = $r['paid'] >= $r['total_amount'] ? 'Paid' : ($r['paid'] > 0 ? 'Partially Paid' : ($r['pend'] > 0 ? 'Pending' : ($r['pay_at_venue'] ? 'Pay at Venue' : 'Unpaid')));
    $pdo->prepare('UPDATE bookings SET payment_status = ? WHERE id = ?')->execute([$st, $bid]);
}

// Validates a time range [h1, h2). $staff = true lets staff book earlier today (walk-ins). Returns nothing; throws ApiError.
function check_range(array $court, string $date, int $h1, int $h2, bool $staff): void {
    if ($court['status'] !== 'available') throw new ApiError($court['status'] === 'maintenance' ? 'This court is under maintenance.' : 'This court is not available.', 409);
    $today = date('Y-m-d'); $max = date('Y-m-d', strtotime('+' . (int)setting('advance_days') . ' days'));
    if ($date < $today) throw new ApiError('That date has already passed.', 422);
    if ($date > $max) throw new ApiError('You can book up to ' . (int)setting('advance_days') . ' days in advance.', 422);
    if (!$staff && strtotime("$date " . hour_time($h1)) <= time()) throw new ApiError('That time has already passed.', 422);
    [$o, $c] = open_close();
    if ($h1 < $o || $h2 > $c) throw new ApiError(sprintf('We are open %02d:00 to %02d:00.', $o, $c), 422);
    $maxH = (int)(setting('max_hours') ?: 8);
    if ($h2 - $h1 > $maxH) throw new ApiError("You can book up to $maxH hours in one reservation.", 422);
    $b = db()->prepare('SELECT start_time, end_time, reason FROM court_blocks WHERE court_id = ? AND block_date = ? AND start_time < ? AND end_time > ? LIMIT 1');
    $b->execute([$court['id'], $date, hour_time($h2), hour_time($h1)]);
    if ($blk = $b->fetch()) throw new ApiError('Part of that time is blocked (' . hhmm($blk['start_time']) . '-' . hhmm($blk['end_time']) . ')' . ($blk['reason'] ? ': ' . $blk['reason'] : '') . '.', 409);
}
// "start"/"end" arrive as HH:00 strings; $end may be null/empty for the classic single-hour booking.
function parse_range(string $start, $end): array {
    $h1 = (int)substr($start, 0, 2); $h2 = ($end === null || $end === '') ? $h1 + 1 : (int)substr(valid_time((string)$end), 0, 2);
    if ($h2 <= $h1) throw new ApiError('Please choose an end time after the start time.', 422);
    return [$h1, $h2];
}

function create_booking_core(?int $userId, ?string $guest, int $courtId, string $date, string $start, $end, bool $manual): array {
    $pdo = db(); expire_holds(); [$h1, $h2] = parse_range($start, $end);
    $pdo->beginTransaction();
    try {
        $c = $pdo->prepare('SELECT * FROM courts WHERE id = ? FOR UPDATE'); $c->execute([$courtId]);   // serialises bookings per court
        $court = $c->fetch(); if (!$court) throw new ApiError('That court does not exist.', 404);
        check_range($court, $date, $h1, $h2, $manual);
        if ($taken = conflicting_hours($courtId, $date, $h1, $h2)) throw new ApiError('Not available: ' . implode(', ', array_map('hour_label', $taken)) . (count($taken) > 1 ? ' are' : ' is') . ' already reserved. Please choose another time.', 409);
        $total = range_price($courtId, (float)$court['hourly_rate'], $h1, $h2);
        $hold = $manual ? null : date('Y-m-d H:i:s', time() + (int)setting('hold_minutes') * 60);
        for ($try = 0; ; $try++) {
            $ref = 'CB-' . strtoupper(bin2hex(random_bytes(4)));
            try {
                $pdo->prepare('INSERT INTO bookings (booking_reference, user_id, guest_name, court_id, booking_date, start_time, end_time, total_amount, duration_hours, payment_status, booking_status, held_until) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$ref, $userId, $guest, $courtId, $date, hour_time($h1), hour_time($h2), $total, $h2 - $h1, 'Unpaid', $manual ? 'Confirmed' : 'Pending', $hold]);
                break;
            } catch (PDOException $e) {
                if (is_slot_conflict($e)) throw new ApiError('Sorry, that time was just taken. Please choose another.', 409);
                if (($e->errorInfo[1] ?? 0) != 1062 || $try > 4) throw $e;   // reference collision: retry
            }
        }
        $id = (int)$pdo->lastInsertId();
        try { reserve_slots($id, $courtId, $date, $h1, $h2); }
        catch (PDOException $e) { if (is_slot_conflict($e)) throw new ApiError('Sorry, that time was just taken. Please choose another.', 409); throw $e; }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    notify($userId, 'Reservation received', "Booking $ref for $date, " . hour_label($h1) . ' to ' . hour_label($h2) . ($manual ? ' is confirmed.' : ' is on hold. Please complete payment within ' . (int)setting('hold_minutes') . ' minutes.'));
    return load_booking($id);
}

function trigger_booking_status_history(
    PDO $pdo,
    int $bookingId,
    string $oldStatus,
    string $newStatus
): void {
    if ($oldStatus === $newStatus) {
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO booking_status_history
        (booking_id, old_status, new_status)
        VALUES (?, ?, ?)
    ");

    $stmt->execute([
        $bookingId,
        $oldStatus,
        $newStatus
    ]);
}

function trigger_new_booking_admin(
    PDO $pdo,
    string $reference,
    string $customer
): void {

    $stmt = $pdo->query("
        SELECT id FROM users
        WHERE role IN ('admin', 'staff')
    ");

    $insert = $pdo->prepare("
        INSERT INTO notifications
        (user_id, title, message)
        VALUES (?, ?, ?)
    ");

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $insert->execute([
            (int)$id,
            'New Court Booking',
            "New reservation: $reference. " .
            "Customer: $customer. Please review."
        ]);
    }
}

function fn_payment_balance(
    float $totalAmount,
    float $paidAmount
): float {

    return max(
        0,
        round($totalAmount - $paidAmount, 2)
    );
}

function sp_daily_booking_report(
    PDO $pdo,
    string $date
): array {

    $stmt = $pdo->prepare("
        SELECT
            b.id AS booking_id,
            b.booking_reference,
            COALESCE(
                u.full_name,
                b.guest_name,
                'Walk-in'
            ) AS customer_name,
            c.court_name,
            b.booking_date,
            b.start_time,
            b.end_time,
            b.duration_hours,
            b.total_amount,
            b.booking_status,
            b.payment_status

        FROM bookings b

        LEFT JOIN users u
            ON b.user_id = u.id

        INNER JOIN courts c
            ON b.court_id = c.id

        WHERE b.booking_date = ?

        ORDER BY b.start_time ASC
    ");

    $stmt->execute([$date]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sp_monthly_revenue(
    PDO $pdo,
    int $year,
    int $month
): array {

    if ($month < 1 || $month > 12) {
        throw new InvalidArgumentException(
            'Invalid month.'
        );
    }

    $stmt = $pdo->prepare("
        SELECT
            payment_method,
            COUNT(*) AS total_transactions,
            SUM(amount) AS total_revenue

        FROM payments

        WHERE payment_status = 'Paid'
          AND is_test = 0
          AND YEAR(
              COALESCE(payment_date, created_at)
          ) = ?
          AND MONTH(
              COALESCE(payment_date, created_at)
          ) = ?

        GROUP BY payment_method

        ORDER BY total_revenue DESC
    ");

    $stmt->execute([$year, $month]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/reminders.php';
require_once __DIR__ . '/uploads.php';
