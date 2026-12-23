<?php
declare(strict_types=1);
namespace App;

/* Server-side bag for buyable items. Identified by an HttpOnly cookie; prices always re-read from the database. */
final class Cart
{
    public const COOKIE = 'etm_cart';

    public static function id(bool $create = false): ?string
    {
        $id = $_COOKIE[self::COOKIE] ?? null;
        if ($id && preg_match('/^[a-f0-9]{32}$/', $id) && Db::val('SELECT 1 FROM carts WHERE id=?', [$id])) return $id;
        if (!$create) return null;
        $id = bin2hex(random_bytes(16));
        Db::insert('carts', ['id' => $id, 'customer_id' => CustomerAuth::id()]);
        $_COOKIE[self::COOKIE] = $id;
        if (PHP_SAPI !== 'cli') setcookie(self::COOKIE, $id, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => str_starts_with(Env::siteUrl(), 'https'), 'httponly' => true, 'samesite' => 'Lax']);
        return $id;
    }

    public static function add(int $variantId, int $qty): string
    {
        $v = self::sellable($variantId);
        if (!$v) return 'This item cannot be bought online. Ask us on WhatsApp.';
        $id = self::id(true);
        $cur = (int) Db::val('SELECT qty FROM cart_items WHERE cart_id=? AND variant_id=?', [$id, $variantId]);
        $want = min(20, max(1, $cur + $qty));
        foreach ([$v['v_max'], $v['p_max']] as $m) if ($m && $want > (int) $m) return 'At most ' . (int) $m . ' per order.';
        if ($want > (int) $v['available']) return 'Only ' . (int) $v['available'] . ' available.';
        Db::run('INSERT INTO cart_items (cart_id, variant_id, qty) VALUES (?,?,?) ON DUPLICATE KEY UPDATE qty=VALUES(qty)', [$id, $variantId, $want]);
        self::badge();
        return '';
    }

    public static function set(int $variantId, int $qty): void
    {
        $id = self::id(); if (!$id) return;
        if ($qty <= 0) Db::run('DELETE FROM cart_items WHERE cart_id=? AND variant_id=?', [$id, $variantId]);
        else Db::run('UPDATE cart_items SET qty=? WHERE cart_id=? AND variant_id=?', [min(20, $qty), $id, $variantId]);
        self::badge();
    }

    public static function setCoupon(?string $code): void
    {
        $id = self::id(true);
        Db::update('carts', ['coupon_code' => $code ? strtoupper(trim($code)) : null], 'id=?', [$id]);
    }

    public static function setPin(string $pin): void { $id = self::id(true); Db::update('carts', ['pin' => $pin], 'id=?', [$id]); }
    public static function row(): ?array { $id = self::id(); return $id ? Db::one('SELECT * FROM carts WHERE id=?', [$id]) : null; }
    public static function clear(): void { $id = self::id(); if ($id) Db::run('DELETE FROM cart_items WHERE cart_id=?', [$id]); if ($id) Db::update('carts', ['coupon_code' => null], 'id=?', [$id]); self::badge(); }

    private const SELECT = "SELECT v.id AS variant_id, v.sku, v.price_paise, v.sale_price_paise, v.sale_starts_at, v.sale_ends_at, v.option1, v.option2, v.active, v.cost_paise,
            p.id AS product_id, p.name, p.code, p.slug, p.status, p.listing_verified, p.hsn_override, c.slug AS cat_slug,
            COALESCE(v.weight_g, p.weight_g) AS weight_g, COALESCE(v.length_mm, p.length_mm) AS length_mm, COALESCE(v.width_mm, p.width_mm) AS width_mm, COALESCE(v.height_mm, p.height_mm) AS height_mm,
            COALESCE(v.free_shipping, p.free_shipping) AS free_shipping, COALESCE(v.cod_allowed, p.cod_allowed) AS cod_allowed, p.package_preset_id, v.max_per_order AS v_max, p.max_per_order AS p_max,
            tc.rate_bp, tc.threshold_paise, tc.rate_above_bp, tc.hsn, tc.confirmed AS tax_ok, COALESCE(i.on_hand,0)-COALESCE(i.reserved,0) AS available,
            COALESCE(v.media_file, (SELECT file FROM product_media m WHERE m.product_id=p.id ORDER BY sort, id LIMIT 1)) AS img
        FROM variants v JOIN products p ON p.id=v.product_id JOIN categories c ON c.id=p.category_id
        LEFT JOIN tax_classes tc ON tc.id=p.tax_class_id LEFT JOIN inventory i ON i.variant_id=v.id";

    /** Why this piece cannot be paid for online ('' = it can). The one server-side gate for product page, bag, checkout and stock alerts. */
    public static function blockReason(array $r): string
    {
        if ($r['status'] !== 'published' || !$r['listing_verified'] || !$r['active'] || !$r['price_paise']) return 'No longer available online';
        if ($r['rate_bp'] === null || !$r['tax_ok']) return 'Being checked by the store — ask us on WhatsApp';
        if (!$r['weight_g'] || !$r['length_mm'] || !$r['width_mm'] || !$r['height_mm']) return 'Delivery details missing — ask us on WhatsApp';
        return '';
    }

    public static function sellable(int $variantId): ?array
    {
        $v = Db::one(self::SELECT . ' WHERE v.id=?', [$variantId]);
        return $v && self::blockReason($v) === '' && (int) $v['available'] > 0 ? $v : null;
    }

    public static function variantLabel(array $r): string { return trim(($r['option1'] === 'Standard' ? '' : $r['option1']) . ($r['option2'] !== '' ? ($r['option1'] === 'Standard' ? '' : ' · ') . $r['option2'] : '')); }

    /** Current lines with live prices. Lines that stopped being sellable come back with an 'issue'. */
    public static function lines(): array
    {
        $id = self::id(); if (!$id) return [];
        $rows = Db::all(str_replace('SELECT v.id AS', 'SELECT ci.qty, v.id AS', self::SELECT) . ' JOIN cart_items ci ON ci.variant_id=v.id WHERE ci.cart_id=? ORDER BY p.name, v.id', [$id]);
        $perProduct = []; foreach ($rows as $r) $perProduct[$r['product_id']] = ($perProduct[$r['product_id']] ?? 0) + (int) $r['qty'];
        return array_map(fn ($r) => self::line($r, $perProduct[$r['product_id']]), $rows);
    }

    private static function line(array $r, int $productQty): array
    {
        $qty = (int) $r['qty']; $issue = self::blockReason($r);
        if (!$issue && (int) $r['available'] < $qty) $issue = (int) $r['available'] > 0 ? 'Only ' . (int) $r['available'] . ' left' : 'Sold out';
        if (!$issue && $r['v_max'] && $qty > (int) $r['v_max']) $issue = 'At most ' . (int) $r['v_max'] . ' per order';
        if (!$issue && $r['p_max'] && $productQty > (int) $r['p_max']) $issue = 'At most ' . (int) $r['p_max'] . ' of this design per order';
        $pr = $r['price_paise'] ? Promotions::price($r) : ['unit' => 0, 'list' => 0, 'promo_id' => null, 'label' => '', 'coupon_ok' => true];
        return ['variant_id' => (int) $r['variant_id'], 'product_id' => (int) $r['product_id'], 'sku' => $r['sku'], 'name' => $r['name'], 'code' => $r['code'], 'slug' => $r['slug'], 'img' => $r['img'],
            'variant' => self::variantLabel($r), 'qty' => $qty, 'unit_paise' => $pr['unit'], 'list_paise' => $pr['list'], 'promo_id' => $pr['promo_id'], 'promo_label' => $pr['label'], 'coupon_ok' => $pr['coupon_ok'],
            'hsn' => $r['hsn_override'] ?: (string) $r['hsn'], 'issue' => $issue, 'weight_g' => (int) $r['weight_g'], 'length_mm' => (int) $r['length_mm'], 'width_mm' => (int) $r['width_mm'], 'height_mm' => (int) $r['height_mm'],
            'free' => (bool) $r['free_shipping'], 'cod' => (bool) $r['cod_allowed'], 'preset_id' => $r['package_preset_id'] === null ? null : (int) $r['package_preset_id'], 'cost_paise' => $r['cost_paise'] === null ? null : (int) $r['cost_paise'],
            'tax' => ['rate_bp' => (int) $r['rate_bp'], 'threshold_paise' => $r['threshold_paise'] === null ? null : (int) $r['threshold_paise'], 'rate_above_bp' => $r['rate_above_bp'] === null ? null : (int) $r['rate_above_bp']]];
    }

    /** Lines for one product page estimate or the staff calculator, without touching anybody's bag. @param array<int,int> $qty variant_id => qty */
    public static function linesFor(array $qty): array
    {
        $out = [];
        foreach ($qty as $vid => $n) if ($n > 0 && ($r = Db::one(self::SELECT . ' WHERE v.id=?', [$vid]))) $out[] = self::line(['qty' => min(50, $n)] + $r, $n);
        return $out;
    }

    /** A readable count for the header badge, so cached pages can show it without asking the server. */
    public static function badge(): void { if (PHP_SAPI !== 'cli' && !headers_sent()) setcookie('etm_n', (string) self::count(), ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => str_starts_with(Env::siteUrl(), 'https'), 'samesite' => 'Lax']); }

    public static function count(): int { $id = self::id(); return $id ? (int) Db::val('SELECT COALESCE(SUM(qty),0) FROM cart_items WHERE cart_id=?', [$id]) : 0; }

    /** Goods prices for the bag (no delivery yet). $codes are coupon codes; $email lets per-customer coupon limits work for guests too. */
    public static function goods(array $lines, array $codes, string $email = ''): array
    {
        $coupons = []; $missing = [];
        foreach (array_unique(array_filter(array_map(fn ($c) => strtoupper(trim((string) $c)), $codes))) as $c) {
            if ($row = Db::one('SELECT * FROM coupons WHERE code=?', [$c])) $coupons[] = $row; else $missing[] = "Coupon $c was not found.";
        }
        $usage = [];
        if ($email) foreach ($coupons as $c) $usage[$c['id']] = (int) Db::val('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id=? AND customer_key=?', [$c['id'], Security::hash('cust:' . strtolower($email))]);
        $g = Pricing::goods(array_values(array_filter($lines, fn ($l) => !$l['issue'])), $coupons, ['now' => Db::now(), 'usage' => $usage]);
        $g['errors'] = array_merge($g['errors'], $missing);
        return $g;
    }

    public static function totals(array $goods, int $shipping, string $state, bool $cod): array
    {
        return Pricing::total($goods, $shipping, ['cod' => $cod, 'cod_enabled' => Settings::bool('cod_enabled'), 'cod_fee' => Settings::int('cod_fee_paise'), 'cod_max' => Settings::int('cod_max_paise'),
            'ship_state' => $state ?: Settings::get('seller_state_code'), 'seller_state' => Settings::get('seller_state_code')]);
    }
}
