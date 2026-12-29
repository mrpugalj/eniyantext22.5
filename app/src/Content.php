<?php
declare(strict_types=1);
namespace App;

/* Editable storefront content blocks (hero order, festival banner, member card, announcements, showroom, reels, range, Google rating and reviews). */
final class Content
{
    public const KEYS = ['hero', 'festival', 'member', 'announcements', 'showroom', 'videos', 'range', 'gallery_sections', 'nav', 'pages', 'google', 'google_reviews'];
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Db::all('SELECT k, v FROM content_blocks') as $r) self::$cache[$r['k']] = json_decode($r['v'], true);
        }
        return self::$cache;
    }

    public static function get(string $k): mixed { return self::all()[$k] ?? null; }

    public static function set(string $k, mixed $v, ?int $staffId = null): void
    {
        if (!in_array($k, self::KEYS, true)) throw new \InvalidArgumentException("Unknown content block $k");
        $before = self::get($k);
        if ($before !== null && $before !== $v) Cms::revision('block', $k, (array) $before, $staffId);
        Db::run('INSERT INTO content_blocks (k, v, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_by=VALUES(updated_by)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE), $staffId]);
        self::$cache = null;
        Audit::log('content.update', 'content', $k, ['bytes' => strlen((string) json_encode($v))]); // the old version is kept as a revision
    }

    public static function policy(string $kind): ?array
    {
        return Db::one('SELECT * FROM policies WHERE kind=? AND published_at IS NOT NULL ORDER BY version DESC LIMIT 1', [$kind]);
    }
}
