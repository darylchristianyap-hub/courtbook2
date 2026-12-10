<?php
require_once __DIR__ . '/functions.php';

const AVATAR_PRESETS = ['paddle', 'ball', 'court', 'trophy', 'star', 'bolt', 'leaf', 'smile'];
function avatar_url(?string $a): string {
    if ($a && str_starts_with($a, 'preset:') && in_array(substr($a, 7), AVATAR_PRESETS, true)) return 'assets/avatars/' . substr($a, 7) . '.svg';
    if ($a && preg_match('/^upload:(u\d+_[a-f0-9]+\.(?:jpg|png|webp))$/', $a, $m)) return 'uploads/avatars/' . $m[1];
    return 'assets/avatars/default.svg';
}
function fetch_user(int $id): ?array {
    $s = db()->prepare('SELECT id, full_name, email, phone_number, sms_opt_in, avatar, role, created_at, pw_version FROM users WHERE id = ?'); $s->execute([$id]); $u = $s->fetch();
    if (!$u) return null;
    $u['avatar_url'] = avatar_url($u['avatar']); $u['has_avatar'] = $u['avatar'] !== null; $u['sms_opt_in'] = (bool)$u['sms_opt_in']; unset($u['avatar']);
    return $u;
}
function current_user(): ?array {
    static $u = false;
    if ($u === false) {
        $u = empty($_SESSION['uid']) ? null : fetch_user((int)$_SESSION['uid']);   // re-read each request so role changes apply immediately
        if ($u && (int)$u['pw_version'] !== (int)($_SESSION['pwv'] ?? 0)) { $_SESSION = ['csrf' => bin2hex(random_bytes(32)), 'last_seen' => time()]; session_regenerate_id(true); $u = null; }   // password was reset after this session began: sign it out (keep a fresh CSRF token so the page can log in again)
        if ($u) unset($u['pw_version']);
    }
    return $u;
}
function require_login(): array { $u = current_user(); if (!$u) fail('Please log in to continue.', 401); return $u; }
function require_staff(): array { $u = require_login(); if (!in_array($u['role'], ['staff', 'admin'], true)) fail('You do not have permission to do that.', 403); return $u; }
function require_admin(): array { $u = require_login(); if ($u['role'] !== 'admin') fail('Administrator access required.', 403); return $u; }
function require_post(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed.', 405);
    $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($t) || !hash_equals($_SESSION['csrf'], $t)) fail('Security token expired. Please refresh the page.', 419);
}
function login_session(int $uid): void {
    $v = db()->prepare('SELECT pw_version FROM users WHERE id = ?'); $v->execute([$uid]);
    session_regenerate_id(true); $_SESSION['uid'] = $uid; $_SESSION['pwv'] = (int)$v->fetchColumn();   // this session is valid until the password changes
}
