<?php
// Safe image upload helper (JPG / PNG / WEBP). Checks real file contents, size and dimensions; re-encodes with GD when available.
// Returns the stored file name (inside $dir). Throws ApiError with a friendly message otherwise.
function save_image_upload(string $field, string $dir, string $prefix, int $maxBytes, int $maxDim = 2000): string {
    $f = $_FILES[$field] ?? null;
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) throw new ApiError('Please choose an image to upload.', 422);
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > $maxBytes) throw new ApiError('That image is too large. The limit is ' . round($maxBytes / 1048576) . ' MB.', 413);
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new ApiError('The upload failed. Please try again.', 400);
    $info = @getimagesize($f['tmp_name']); $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) throw new ApiError('Please upload a JPG, PNG or WEBP image.', 422);
    if ($info[0] > 12000 || $info[1] > 12000 || $info[0] < 32 || $info[1] < 32) throw new ApiError('That image size is not supported.', 422);
    $ext = $types[$info[2]]; if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('cannot create upload folder');
    $saved = false; $name = $prefix . bin2hex(random_bytes(8)) . '.' . $ext;
    if (function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
        if ($img) {
            $w = imagesx($img); $h = imagesy($img); $k = min(1, $maxDim / max($w, $h)); $out = $k < 1 ? imagescale($img, (int)($w * $k), (int)($h * $k)) : $img;
            if ($ext === 'png') { imagesavealpha($out, true); $saved = imagepng($out, "$dir/$name", 6); }
            elseif ($ext === 'webp' && function_exists('imagewebp')) $saved = imagewebp($out, "$dir/$name", 88);
            else { if ($ext === 'webp') { $ext = 'jpg'; $name = preg_replace('/webp$/', 'jpg', $name); } $saved = imagejpeg($out, "$dir/$name", 90); }
        }
    }
    if (!$saved) $saved = move_uploaded_file($f['tmp_name'], "$dir/$name");
    if (!$saved) throw new ApiError('Could not save that image. Please try another one.', 422);
    return $name;
}
