<?php
declare(strict_types=1);
namespace App;

/* Product and content photos: stored as files, described in MySQL (size, bytes, responsive widths). Limits are checked under a lock so parallel uploads cannot exceed them. */
final class Media
{
    private const WIDTHS = [360, 720, 1080];

    public static function lim(string $k): int { return Settings::int($k) * 1048576; }

    /** Built-in photos (shipped with the site) + uploads, in the shape View::pic and the browser scripts use. */
    public static function manifest(): array
    {
        static $m = null;
        if ($m !== null) return $m;
        $m = [];
        try { foreach (Db::all('SELECT file, w, h, sizes, formats FROM media_files') as $f) $m[$f['file']] = ['w' => (int) $f['w'], 'h' => (int) $f['h'], 'sizes' => json_decode($f['sizes'], true)] + ($f['formats'] === 'webp' ? ['fmt' => 'webp'] : []); } catch (\Throwable) {}
        return $m;
    }

    /** Validate → re-encode → responsive copies → database row. Identical photos are stored once. Returns the file name used everywhere. */
    public static function store(array $file, ?int $productId, ?int $staffId): string
    {
        $r = Uploads::storeImage($file, 'tmp-product', self::lim('media_max_mb'));
        $src = BASE_ROOT . '/storage/private/' . $r['path']; $sha = sha1_file($src);
        $made = [];
        try {
            return Db::tx(function () use ($src, $sha, $productId, $staffId, &$made) {
                Db::nextSeq('media_lock'); // one upload at a time: the sums below stay true until commit
                if ($productId !== null && (int) Db::val('SELECT COUNT(*) FROM product_media WHERE product_id=?', [$productId]) >= Settings::int('media_per_product')) throw HttpException::invalid(['photo' => 'This product already has ' . Settings::int('media_per_product') . ' photos, the limit in Store settings. Remove one first.']);
                if ($old = Db::one('SELECT file FROM media_files WHERE sha1=?', [$sha])) return $old['file'];
                $img = imagecreatefromjpeg($src); [$w, $h] = [imagesx($img), imagesy($img)];
                $pub = PUBLIC_ROOT . '/assets/img/uploads'; $opt = PUBLIC_ROOT . '/assets/img/opt/uploads';
                foreach ([$pub, $opt] as $d) if (!is_dir($d)) mkdir($d, 0755, true);
                $base = bin2hex(random_bytes(12)); $file = "uploads/$base.jpg";
                copy($src, "$pub/$base.jpg"); $made[] = "$pub/$base.jpg";
                $sizes = array_values(array_filter(self::WIDTHS, fn ($x) => $x < $w)); if (!$sizes || end($sizes) < $w * 0.9) $sizes[] = min($w, 1600);
                $avif = function_exists('imageavif') && !empty(gd_info()['AVIF Support']); $derived = 0;
                foreach ($sizes as $s) {
                    $c = $s < $w ? imagescale($img, $s) : $img;
                    imagewebp($c, "$opt/$base-$s.webp", 74); $made[] = "$opt/$base-$s.webp"; $derived += (int) filesize("$opt/$base-$s.webp");
                    if ($avif && $avif = @imageavif($c, "$opt/$base-$s.avif", 52)) { $made[] = "$opt/$base-$s.avif"; $derived += (int) filesize("$opt/$base-$s.avif"); }
                }
                $bytes = (int) filesize("$pub/$base.jpg");
                if ($productId !== null && self::product($productId)['bytes'] + $bytes + $derived > self::lim('media_product_mb')) throw HttpException::invalid(['photo' => 'This photo would take the product over its ' . Settings::int('media_product_mb') . ' MB limit.']);
                if (self::totalBytes() + $bytes + $derived > self::lim('media_total_mb')) throw HttpException::invalid(['photo' => 'The shop’s photo storage limit (' . Settings::int('media_total_mb') . ' MB) is reached. Remove unused photos in Settings → Storage.']);
                Db::insert('media_files', ['file' => $file, 'w' => $w, 'h' => $h, 'sizes' => json_encode($sizes), 'formats' => $avif ? 'webp,avif' : 'webp', 'bytes_original' => $bytes, 'bytes_derived' => $derived, 'sha1' => $sha, 'staff_id' => $staffId]);
                $made = [];
                return $file;
            });
        } finally { @unlink($src); foreach ($made as $f) @unlink($f); }
    }

    private static function totalBytes(): int { return (int) Db::val('SELECT COALESCE(SUM(bytes_original+bytes_derived),0) FROM media_files'); }

    /** Photos of one product: how many, how much disk they use and how much is left. Built-in photos are measured on disk. */
    public static function product(int $id): array
    {
        $rows = Db::all('SELECT m.file, f.bytes_original, f.bytes_derived, (SELECT COUNT(DISTINCT x.product_id) FROM product_media x WHERE x.file=m.file) refs FROM product_media m LEFT JOIN media_files f ON f.file=m.file WHERE m.product_id=? ORDER BY m.sort, m.id', [$id]);
        $b = 0; $shared = 0;
        foreach ($rows as &$r) { $r['bytes'] = $r['bytes_original'] === null ? self::diskBytes($r['file']) : (int) $r['bytes_original'] + (int) $r['bytes_derived']; $b += $r['bytes']; if ((int) $r['refs'] > 1) $shared++; }
        return ['files' => $rows, 'count' => count($rows), 'bytes' => $b, 'shared' => $shared, 'limit' => self::lim('media_product_mb'), 'left' => max(0, self::lim('media_product_mb') - $b), 'max' => Settings::int('media_per_product')];
    }

    private static function diskBytes(string $file): int
    {
        $n = is_file($f = PUBLIC_ROOT . '/assets/img/' . $file) ? (int) filesize($f) : 0;
        foreach (glob(PUBLIC_ROOT . '/assets/img/opt/' . preg_replace('/\.[^.]+$/', '', $file) . '-*') ?: [] as $g) $n += (int) filesize($g);
        return $n;
    }

    /** Every place that can point at a photo. A file is "unused" only when none of them does. */
    private static function used(): string
    {
        return implode("\n", array_merge(array_column(Db::all('SELECT file FROM product_media UNION SELECT media_file FROM variants WHERE media_file IS NOT NULL UNION SELECT img FROM gallery UNION SELECT img FROM categories UNION SELECT img FROM departments UNION SELECT img FROM occasions UNION SELECT img FROM cms_pages UNION SELECT banner_img FROM promotions'), 'file'),
            array_column(Db::all("SELECT v FROM content_blocks"), 'v'), array_column(Db::all('SELECT body FROM cms_pages'), 'body'), array_column(Db::all('SELECT snapshot FROM order_items'), 'snapshot'), array_column(Db::all('SELECT snapshot FROM cms_revisions'), 'snapshot')));
    }

    public static function unused(): array
    {
        $used = str_replace('\\/', '/', self::used());
        return array_values(array_filter(Db::all('SELECT *, bytes_original+bytes_derived bytes FROM media_files WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY ORDER BY created_at'), fn ($f) => !str_contains($used, $f['file'])));
    }

    /** @param string[] $files deleted only if still unused now */
    public static function cleanup(array $files): int
    {
        $n = 0;
        foreach (self::unused() as $f) {
            if (!in_array($f['file'], $files, true)) continue;
            Db::run('DELETE FROM media_files WHERE file=?', [$f['file']]);
            @unlink(PUBLIC_ROOT . '/assets/img/' . $f['file']);
            foreach (glob(PUBLIC_ROOT . '/assets/img/opt/' . preg_replace('/\.jpg$/', '', $f['file']) . '-*') ?: [] as $g) @unlink($g);
            $n++;
        }
        Audit::log('media.cleanup', 'media', (string) $n);
        return $n;
    }

    public static function mb(int $b): string { return $b < 1048576 ? round($b / 1024) . ' KB' : round($b / 1048576, 1) . ' MB'; }

    /** Disk use by kind. Folder sizes are measured; the database size is MySQL's own estimate; the plan quota is whatever the merchant typed in. */
    public static function usage(): array
    {
        $dir = function (string $d): int { if (!is_dir($d)) return 0; $n = 0; foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS)) as $f) $n += $f->getSize(); return $n; };
        $s = BASE_ROOT . '/storage/';
        $db = Db::val('SELECT SUM(data_length+index_length) FROM information_schema.tables WHERE table_schema=DATABASE()');
        $q = Settings::int('host_quota_mb') * 1048576;
        $u = ['Photos (all sizes)' => $dir(PUBLIC_ROOT . '/assets/img'), 'Private photos and evidence' => $dir($s . 'private'), 'Logs' => $dir($s . 'logs'), 'Backups on this server' => $dir($s . 'backups'), 'Exports waiting' => $dir($s . 'exports'), 'Page cache and sessions' => $dir($s . 'cache') + $dir($s . 'sessions')];
        return ['parts' => $u, 'database' => $db === null ? null : (int) $db, 'uploads' => self::totalBytes(), 'upload_limit' => self::lim('media_total_mb'), 'quota' => $q ?: null, 'left' => $q ? $q - array_sum($u) - (int) $db : null];
    }
}
