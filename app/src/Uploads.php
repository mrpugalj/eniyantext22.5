<?php
declare(strict_types=1);
namespace App;

/* Restrictive image uploads: JPEG/PNG/WebP only, ≤ 5 MB, ≤ 6000 px, actually decoded and re-encoded (drops EXIF/GPS and
   anything hidden in the file), stored outside the web root and served only through an authorised route. */
final class Uploads
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** @return array{path:string,mime:string,bytes:int} relative to storage/private */
    public static function storeImage(array $file, string $folder, int $maxBytes = self::MAX_BYTES): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw HttpException::invalid(['evidence' => 'Upload failed. Try a smaller photo.']);
        if ($file['size'] > $maxBytes) throw HttpException::invalid(['evidence' => 'Each photo must be under ' . intdiv($maxBytes, 1048576) . ' MB.']);
        $tmp = $file['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) throw HttpException::invalid(['evidence' => 'Upload failed.']);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw HttpException::invalid(['evidence' => 'Photos must be JPG, PNG or WebP.']);
        $info = @getimagesize($tmp);
        if (!$info || $info[0] > 6000 || $info[1] > 6000 || $info[0] * $info[1] > 30_000_000) throw HttpException::invalid(['evidence' => 'That image is too large or not a valid photo.']);
        $img = match ($mime) { 'image/jpeg' => @imagecreatefromjpeg($tmp), 'image/png' => @imagecreatefrompng($tmp), default => @imagecreatefromwebp($tmp) };
        if (!$img) throw HttpException::invalid(['evidence' => 'That photo could not be read.']);
        $max = 2000; [$w, $h] = [imagesx($img), imagesy($img)];
        // flat white behind transparent PNG/WebP photos; also turns palette images into true colour
        $flat = imagecreatetruecolor($w, $h); imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255)); imagecopy($flat, $img, 0, 0, 0, 0, $w, $h); $img = $flat;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data') && ($o = (int) (@exif_read_data($tmp)['Orientation'] ?? 0)) && isset([3 => 180, 6 => -90, 8 => 90][$o])) { $img = imagerotate($img, [3 => 180, 6 => -90, 8 => 90][$o], 0); [$w, $h] = [imagesx($img), imagesy($img)]; }
        if ($w > $max || $h > $max) { $r = min($max / $w, $max / $h); $img = imagescale($img, (int) ($w * $r), (int) ($h * $r)) ?: $img; }
        $dir = BASE_ROOT . '/storage/private/' . trim($folder, '/');
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $name = bin2hex(random_bytes(12)) . '.jpg';
        imagejpeg($img, "$dir/$name", 85);
        imagedestroy($img);
        return ['path' => trim($folder, '/') . '/' . $name, 'mime' => 'image/jpeg', 'bytes' => (int) filesize("$dir/$name")];
    }

    public static function privatePath(string $rel): string
    {
        $base = realpath(BASE_ROOT . '/storage/private');
        $p = realpath($base . '/' . $rel);
        if (!$p || !str_starts_with($p, $base . DIRECTORY_SEPARATOR)) throw HttpException::notFound();
        return $p;
    }
}
