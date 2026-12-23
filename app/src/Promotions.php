<?php
declare(strict_types=1);
namespace App;

/* Scheduled sales (Diwali, Pongal …). A piece gets at most ONE reduction: the lower of its own scheduled price and the best promotion.
   Promotions are compared by priority first, then by the bigger saving. Coupons may come on top only when the promotion allows it. */
final class Promotions
{
    private static ?array $live = null;

    public static function live(): array
    {
        return self::$live ??= array_map([self::class, 'row'], Db::all('SELECT * FROM promotions WHERE active=1 AND starts_at <= UTC_TIMESTAMP() AND ends_at > UTC_TIMESTAMP() AND (usage_cap IS NULL OR used_count < usage_cap) ORDER BY priority DESC, id'));
    }
    public static function flush(): void { self::$live = null; }
    public static function row(array $p): array { $p['scope_list'] = json_decode($p['scope_list'], true) ?: []; $p['exclude_list'] = json_decode($p['exclude_list'], true) ?: []; return $p; }

    /** @param array{sku:string,code:string,cat_slug:string} $v */
    public static function covers(array $p, array $v): bool
    {
        if (in_array($v['sku'], $p['exclude_list'], true) || in_array($v['code'], $p['exclude_list'], true)) return false;
        return match ($p['scope']) { 'all' => true, 'category' => in_array($v['cat_slug'], $p['scope_list'], true), 'product' => in_array($v['code'], $p['scope_list'], true), default => in_array($v['sku'], $p['scope_list'], true) };
    }

    public static function reduction(array $p, int $price): int
    {
        $d = $p['kind'] === 'percent' ? intdiv($price * (int) $p['value'], 10000) : (int) $p['value'];
        if ($p['max_per_piece_paise'] !== null) $d = min($d, (int) $p['max_per_piece_paise']);
        return min($d, $price - 100); // a sale never takes a price below ₹1
    }

    /**
     * The price a customer pays for one piece right now.
     * @param array $v price_paise, sale_price_paise, sale_starts_at, sale_ends_at, sku, code, cat_slug
     * @return array{unit:int,list:int,promo_id:?int,label:string,coupon_ok:bool,ends:?string}
     */
    public static function price(array $v, ?array $live = null, ?string $now = null): array
    {
        $now ??= Db::now(); $list = (int) $v['price_paise'];
        $out = ['unit' => $list, 'list' => $list, 'promo_id' => null, 'label' => '', 'coupon_ok' => true, 'ends' => null];
        $sale = (int) ($v['sale_price_paise'] ?? 0);
        if ($sale > 0 && $sale < $list && (!$v['sale_starts_at'] || $v['sale_starts_at'] <= $now) && (!$v['sale_ends_at'] || $v['sale_ends_at'] > $now)) $out = ['unit' => $sale, 'label' => 'Special price', 'ends' => $v['sale_ends_at']] + $out;
        $best = null;
        foreach ($live ?? self::live() as $p) {
            if (!self::covers($p, $v)) continue;
            $d = self::reduction($p, $list);
            if ($d > 0 && (!$best || (int) $p['priority'] > $best[2] || ((int) $p['priority'] === $best[2] && $d > $best[1]))) $best = [$p, $d, (int) $p['priority']];
        }
        if ($best && $list - $best[1] < $out['unit']) $out = ['unit' => $list - $best[1], 'list' => $list, 'promo_id' => (int) $best[0]['id'], 'label' => $best[0]['name'], 'coupon_ok' => (bool) $best[0]['stack_coupon'], 'ends' => $best[0]['ends_at']];
        return $out;
    }

    /** Banner for the shop: the live promotion with the highest priority that has a banner. */
    public static function banner(): ?array { foreach (self::live() as $p) if ($p['banner_title'] !== '') return $p; return null; }

    /** Part of the page-cache key: changes the moment a sale starts, ends or runs out. */
    public static function fingerprint(): string
    {
        return json_encode([array_map(fn ($p) => [$p['id'], $p['value'], $p['ends_at']], self::live()),
            Db::val('SELECT COALESCE(SUM(CRC32(CONCAT(id, sale_price_paise))),0) FROM variants WHERE sale_price_paise IS NOT NULL AND (sale_starts_at IS NULL OR sale_starts_at <= UTC_TIMESTAMP()) AND (sale_ends_at IS NULL OR sale_ends_at > UTC_TIMESTAMP())')]);
    }
}
