<?php
// Profile picture: upload your own, pick a built-in avatar, or remove it. Multipart for upload, JSON/form for the rest.
require_once __DIR__ . '/../includes/auth.php';
require_post(); $u = require_login(); $action = in('action'); $pdo = db();
const MAX_AVATAR_BYTES = 2 * 1024 * 1024;
$dir = __DIR__ . '/../uploads/avatars';
$old = $pdo->prepare('SELECT avatar FROM users WHERE id = ?'); $old->execute([$u['id']]); $oldAvatar = $old->fetchColumn();
function drop_upload(?string $a): void { global $dir; if ($a && preg_match('/^upload:(u\d+_[a-f0-9]+\.(?:jpg|png|webp))$/', $a, $m) && is_file("$dir/{$m[1]}")) @unlink("$dir/{$m[1]}"); }
$set = fn(?string $v) => $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$v, $u['id']]);

if ($action === 'preset') {
    $name = (string)in('name'); if (!in_array($name, AVATAR_PRESETS, true)) fail('Unknown avatar.', 422);
    $set('preset:' . $name); drop_upload($oldAvatar);
} elseif ($action === 'remove') {
    $set(null); drop_upload($oldAvatar);
} elseif ($action === 'upload') {
    $f = $_FILES['photo'] ?? null;
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) fail('Please choose a picture to upload.', 422);
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > MAX_AVATAR_BYTES) fail('That picture is too large. The limit is 2 MB.', 413);
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('The upload failed. Please try again.', 400);
    $info = @getimagesize($f['tmp_name']);   // inspects the real file contents, not the name or the browser-supplied type
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) fail('Please upload a JPG, PNG or WEBP image.', 422);
    if ($info[0] > 8000 || $info[1] > 8000 || $info[0] < 32 || $info[1] < 32) fail('That image size is not supported.', 422);
    $ext = $types[$info[2]]; $name = 'u' . $u['id'] . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('cannot create upload folder');
    $saved = false;
    if (function_exists('imagecreatefromstring')) {   // re-encode: strips metadata and anything hidden in the file; also shrinks big photos
        $img = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
        if ($img) {
            $w = imagesx($img); $h = imagesy($img); $side = min($w, $h); $sq = imagecrop($img, ['x' => (int)(($w - $side) / 2), 'y' => (int)(($h - $side) / 2), 'width' => $side, 'height' => $side]);
            if ($sq) { $out = imagescale($sq, min(512, $side), min(512, $side)) ?: $sq;
                if ($ext === 'png') { imagesavealpha($out, true); $saved = imagepng($out, "$dir/$name", 6); }
                elseif ($ext === 'webp' && function_exists('imagewebp')) $saved = imagewebp($out, "$dir/$name", 85);
                else { if ($ext === 'webp') { $name = preg_replace('/webp$/', 'jpg', $name); } $saved = imagejpeg($out, "$dir/$name", 88); } }
        }
    }
    if (!$saved) $saved = move_uploaded_file($f['tmp_name'], "$dir/$name");   // no GD: keep the validated original
    if (!$saved) fail('Could not save that image. Please try another one.', 422);
    $set('upload:' . $name); drop_upload($oldAvatar);
} else fail('Unknown action.', 422);
ok(['user' => fetch_user((int)$u['id']), 'message' => $action === 'remove' ? 'Profile picture removed.' : 'Profile picture updated.']);
