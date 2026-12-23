<?php
declare(strict_types=1);
namespace App;

/* Read side of the catalogue for the storefront. One query set per request, memoised. */
final class Catalog
{
    private static ?array $products = null;

    /** Can anybody pay online right now? Payments (or COD) on, a way to price delivery, and no incident stop. */
    public static function shopOpen(): bool
    {
        return !Settings::bool('checkout_disabled') && (Env::paymentsMode() !== 'off' || Settings::bool('cod_enabled')) && (Env::shippingMode() !== 'off' || Settings::bool('fallback_enabled'));
    }

    /** Published products with category, department, media, occasions, every active variant and the price a customer pays now. */
    public static function products(bool $includeDrafts = false): array
    {
        if (!$includeDrafts && self::$products !== null) return self::$products;
        $rows = Db::all("SELECT p.*, c.slug AS cat_slug, c.name AS cat_name, d.slug AS dept_slug, d.name AS dept_name, tc.rate_bp, tc.confirmed AS tax_ok
            FROM products p JOIN categories c ON c.id=p.category_id JOIN departments d ON d.id=c.department_id LEFT JOIN tax_classes tc ON tc.id=p.tax_class_id
            WHERE " . ($includeDrafts ? "p.status<>'archived'" : "p.status='published'") . " ORDER BY p.sort, p.id");
        if (!$rows) return $includeDrafts ? [] : (self::$products = []);
        $where = $includeDrafts ? "p.status<>'archived'" : "p.status='published'"; // one query per kind of data, never one per product
        $media = []; foreach (Db::all("SELECT m.product_id, m.file, m.alt FROM product_media m JOIN products p ON p.id=m.product_id WHERE $where ORDER BY m.sort, m.id") as $m) $media[$m['product_id']][] = $m;
        $occ = []; foreach (Db::all("SELECT po.product_id, o.slug FROM product_occasions po JOIN occasions o ON o.id=po.occasion_id ORDER BY o.sort") as $o) $occ[$o['product_id']][] = $o['slug'];
        $vars = []; foreach (Db::all("SELECT v.*, COALESCE(i.on_hand,0)-COALESCE(i.reserved,0) AS available FROM variants v JOIN products p ON p.id=v.product_id LEFT JOIN inventory i ON i.variant_id=v.id WHERE v.active=1 AND $where ORDER BY v.sort, v.id") as $v) $vars[$v['product_id']][] = $v;
        $rate = array_column(Db::all("SELECT product_id, COUNT(*) n, ROUND(AVG(rating),1) avg FROM reviews WHERE status='approved' AND product_id IS NOT NULL GROUP BY product_id"), null, 'product_id');
        foreach ($rows as &$r) {
            $r['media'] = $media[$r['id']] ?? [];
            $r['img'] = $r['media'][0]['file'] ?? '';
            $r['occ'] = $occ[$r['id']] ?? [];
            $r['attributes'] = json_decode((string) $r['attributes'], true) ?: [];
            $r['rating'] = isset($rate[$r['id']]) ? ['n' => (int) $rate[$r['id']]['n'], 'avg' => (float) $rate[$r['id']]['avg']] : null;
            $r['variants'] = array_map(fn ($v) => self::variant($r, $v), $vars[$r['id']] ?? []);
            $pick = null; foreach ($r['variants'] as $v) if ($v['stock'] === 'in') { $pick = $v; break; }
            $r = self::select($r, $pick ?? $r['variants'][0] ?? null);
        }
        unset($r);
        if (!$includeDrafts) self::$products = $rows;
        return $rows;
    }

    /** One variant as the shop shows it. Values left empty on the variant come from the product. */
    private static function variant(array $p, array $v): array
    {
        foreach (['weight_g', 'length_mm', 'width_mm', 'height_mm', 'free_shipping', 'cod_allowed'] as $k) $v[$k] ??= $p[$k];
        $verified = (int) $p['listing_verified'] === 1 && (int) $v['price_paise'] > 0;
        $pr = $verified ? Promotions::price($v + ['code' => $p['code'], 'cat_slug' => $p['cat_slug']]) : null;
        $why = Cart::blockReason($v + ['status' => $p['status'], 'listing_verified' => $p['listing_verified'], 'rate_bp' => $p['rate_bp'], 'tax_ok' => $p['tax_ok']]);
        $was = null;
        if ($pr) {
            // a struck-through price must have been charged for real (28 of the last 90 days)
            if ($pr['unit'] < $pr['list'] && Pricing::compareAtProblem($pr['list'], $pr['unit'], Db::all('SELECT price_paise, started_at, ended_at FROM price_history WHERE variant_id=?', [$v['id']]), Db::now()) === '') $was = $pr['list'];
            elseif ($v['compare_at_paise'] && (int) $v['compare_at_paise'] > $pr['unit']) $was = (int) $v['compare_at_paise'];
        }
        return ['id' => (int) $v['id'], 'sku' => $v['sku'], 'o1' => $v['option1'] === 'Standard' ? '' : $v['option1'], 'o2' => $v['option2'], 'label' => Cart::variantLabel($v), 'price' => $pr['unit'] ?? null, 'was' => $was, 'mrp' => $verified && $v['mrp_paise'] ? (int) $v['mrp_paise'] : null,
            'offer' => $pr['label'] ?? '', 'offer_ends' => $pr['ends'] ?? null, 'available' => (int) $v['available'], 'stock' => $p['listing_verified'] ? ($why === '' && (int) $v['available'] > 0 ? 'in' : ($why === '' ? 'out' : 'ask')) : 'ask',
            'buyable' => $why === '' && (int) $v['available'] > 0 && self::shopOpen(), 'img' => $v['media_file'] ?: null, 'weight_g' => (int) $v['weight_g'], 'free' => (bool) $v['free_shipping'], 'cod' => (bool) $v['cod_allowed'], 'max' => (int) ($v['max_per_order'] ?: $p['max_per_order'] ?: 20)];
    }

    /** The product seen through one of its variants: price, stock, photo and weight all follow it. */
    public static function select(array $p, ?array $v): array
    {
        $p['variant'] = $v; $p['variant_id'] = $v['id'] ?? null; $p['sku'] = $v['sku'] ?? null; $p['shown_price'] = $v['price'] ?? null; $p['was'] = $v['was'] ?? null; $p['available'] = $v['available'] ?? 0;
        $p['stock'] = $v['stock'] ?? 'ask'; $p['buyable'] = $v['buyable'] ?? false;
        if (!empty($v['img'])) { $m = array_values(array_filter($p['media'], fn ($x) => $x['file'] === $v['img'])); $p['media'] = array_merge($m ?: [['file' => $v['img'], 'alt' => $p['name'] . ' ' . $v['label']]], array_values(array_filter($p['media'], fn ($x) => $x['file'] !== $v['img']))); }
        $prices = array_filter(array_column($p['variants'], 'price')); $p['price_from'] = $prices && min($prices) !== max($prices) ? min($prices) : null;
        return $p;
    }

    /** What is still missing: ['publish' => […], 'sell' => […]]. The same check guards the editor, bulk actions and scheduled publishing. */
    public static function missing(array $p, ?array $variants = null, ?int $media = null): array
    {
        $variants ??= Db::all('SELECT * FROM variants WHERE product_id=? AND active=1', [$p['id']]);
        $media ??= (int) Db::val('SELECT COUNT(*) FROM product_media WHERE product_id=?', [$p['id']]);
        static $tax = null; $tax ??= array_column(Db::all('SELECT id, confirmed FROM tax_classes'), 'confirmed', 'id');
        $pub = []; $sell = [];
        if (!$media) $pub[] = 'photo';
        if (trim((string) $p['description']) === '') $sell[] = 'description';
        if (!$p['tax_class_id']) $sell[] = 'tax class'; elseif (!($tax[$p['tax_class_id']] ?? 0)) $sell[] = 'GST rate confirmation';
        $live = array_filter($variants, fn ($v) => $v['active']);
        if (!$live) $sell[] = 'an active variant';
        foreach ($live as $v) {
            $n = count($live) > 1 ? ' for ' . $v['sku'] : '';
            if (!$v['price_paise']) $sell[] = 'price' . $n;
            if (!($v['weight_g'] ?? $p['weight_g'])) $sell[] = 'parcel weight' . $n;
            if (!($v['length_mm'] ?? $p['length_mm']) || !($v['width_mm'] ?? $p['width_mm']) || !($v['height_mm'] ?? $p['height_mm'])) $sell[] = 'folded size' . $n;
        }
        return ['publish' => $pub, 'sell' => array_values(array_unique(array_merge($pub, $sell)))];
    }

    /** The word staff see: "enquiry" is a published product that is not sold online. */
    public static function state(array $p): string { return $p['status'] === 'published' && !$p['listing_verified'] ? 'enquiry' : $p['status']; }

    public static function bySlug(string $slug): ?array
    {
        foreach (self::products() as $p) if ($p['slug'] === strtolower($slug)) return $p;
        return null;
    }

    public static function flush(): void { self::$products = null; Promotions::flush(); }

    /** Every saved staff change calls this, so visitors see it at once. */
    public static function bump(): void { Db::run("INSERT INTO settings (k, v) VALUES ('_page_version', '1') ON DUPLICATE KEY UPDATE v=v+1"); self::flush(); }

    public static function departments(): array { return Db::all('SELECT * FROM departments WHERE active=1 ORDER BY sort, id'); }
    public static function categories(): array { return Db::all('SELECT c.*, d.slug AS dept FROM categories c JOIN departments d ON d.id=c.department_id WHERE c.active=1 ORDER BY c.sort, c.id'); }
    public static function occasions(): array { return Db::all('SELECT * FROM occasions ORDER BY sort, id'); }

    /** Changes whenever anything the public pages show changes → used for cache keys and ETags. */
    public static function version(): string
    {
        static $v = null; if ($v !== null && PHP_SAPI !== 'cli') return $v;
        $parts = Db::one("SELECT (SELECT v FROM settings WHERE k='_page_version') a, (SELECT CONCAT(COALESCE(SUM(on_hand),0), '/', COALESCE(SUM(reserved),0), '/', COALESCE(SUM(CRC32(CONCAT(variant_id, ':', on_hand - reserved))),0)) FROM inventory) b,
            (SELECT MAX(updated_at) FROM products) c, (SELECT MAX(updated_at) FROM content_blocks) d, (SELECT CONCAT(COUNT(*), MAX(updated_at)) FROM settings WHERE k NOT LIKE '\\_%') e,
            (SELECT CONCAT(COUNT(*), MAX(updated_at)) FROM cms_pages) f, (SELECT CONCAT(COUNT(*), MAX(updated_at)) FROM reviews WHERE status='approved') g");
        return $v = substr(sha1(json_encode($parts) . Promotions::fingerprint() . Env::paymentsMode() . Env::shippingMode() . Env::siteUrl() . filemtime(APP_ROOT . '/views/pages.json') . max(array_map('filemtime', array_merge(array_filter(glob(PUBLIC_ROOT . '/assets/css/*.css') ?: [], fn ($f) => !str_contains($f, '/all-')), glob(PUBLIC_ROOT . '/assets/js/*.js') ?: [], [__FILE__]))) . filemtime(__DIR__ . '/Storefront.php')), 0, 12);
    }

    /** window.ETM for the existing front-end scripts, built from the database. */
    public static function clientData(): array
    {
        $c = Content::all();
        $S = [
            'name' => Settings::get('store_name'), 'nameTamil' => 'இனியன் டெக்ஸ் மார்ட்', 'tagline' => 'Style · Quality · Value',
            'promise' => 'Your Fashion · Your Choice · Our Priority', 'city' => 'Rasipuram',
            'phone' => Settings::get('support_phone'), 'whatsapp' => Settings::get('whatsapp'), 'email' => Settings::get('support_email'),
            'street' => Settings::get('pickup_address'), 'address' => $c['showroom']['address'] ?? '', 'hours' => $c['showroom']['hours'] ?? '', 'mapQuery' => $c['showroom']['mapQuery'] ?? '',
            'instagram' => $c['showroom']['instagram'] ?? '', 'instagramHandle' => $c['showroom']['instagramHandle'] ?? '', 'facebook' => $c['showroom']['facebook'] ?? '',
            'enquiryEndpoint' => '/api/enquiry', 'announcements' => $c['announcements'] ?? [], 'heroSlides' => $c['hero'] ?? [],
            'festival' => self::festival($c['festival'] ?? null), 'member' => $c['member'] ?? null, 'perPage' => 12,
            'shopping' => self::shopOpen(), 'nav' => $c['nav'] ?? null, 'reviews' => Settings::bool('reviews_enabled'),
        ];
        $products = array_map(fn ($p) => [
            'code' => $p['code'], 'slug' => $p['slug'], 'name' => $p['name'], 'cat' => $p['cat_slug'], 'colour' => $p['colour'], 'design' => $p['design'],
            'fabric' => $p['fabric'], 'desc' => (string) $p['description'], 'img' => $p['img'], 'gallery' => array_slice(array_column($p['media'], 'file'), 1),
            'occ' => $p['occ'], 'featured' => (bool) $p['featured'], 'isNew' => (bool) $p['is_new'],
            'price' => $p['shown_price'] !== null ? $p['shown_price'] / 100 : null, 'from' => $p['price_from'] !== null ? $p['price_from'] / 100 : null, 'was' => $p['was'] ? $p['was'] / 100 : null, 'offer' => $p['variant']['offer'] ?? '',
            'stock' => $p['stock'], 'buyable' => $p['buyable'], 'variant' => (int) $p['variant_id'], 'options' => count($p['variants']), 'rating' => $p['rating'], 'free' => $p['buyable'] && ($p['variant']['free'] ?? false),
        ], self::products());
        return [
            'SETTINGS' => $S, 'VIDEOS' => $c['videos'] ?? [], 'RANGE' => $c['range'] ?? [],
            'DEPARTMENTS' => array_map(fn ($d) => ['slug' => $d['slug'], 'name' => $d['name'], 'sub' => $d['sub'], 'icon' => $d['icon'], 'img' => $d['img']], self::departments()),
            'CATEGORIES' => array_map(fn ($x) => ['slug' => $x['slug'], 'dept' => $x['dept'], 'name' => $x['name'], 'sub' => $x['sub'], 'img' => $x['img']], self::categories()),
            'OCCASIONS' => array_map(fn ($o) => ['slug' => $o['slug'], 'name' => $o['name'], 'sub' => $o['sub'], 'img' => $o['img']], self::occasions()),
            'PRODUCTS' => $products,
            'GALLERY_SECTIONS' => $c['gallery_sections'] ?? [],
            'GALLERY' => Db::all('SELECT img, title, section, alt FROM gallery WHERE active=1 ORDER BY sort, id'),
        ];
    }

    /** A running promotion with a banner replaces the hand-written festival block, with its real end time; afterwards the block returns by itself. */
    private static function festival(?array $block): ?array
    {
        if ($b = Promotions::banner()) return ['eyebrow' => 'Offer', 'title' => $b['banner_title'], 'highlight' => '', 'text' => $b['banner_text'], 'link' => $b['banner_link'] ?: 'products.html', 'cta' => 'Shop the offer', 'img' => $b['banner_img'] ?: ($block['img'] ?? 'saree-25.jpg'), 'endsAt' => gmdate('c', strtotime($b['ends_at'] . ' UTC')), 'endLabel' => 'Offer ends in'];
        if ($block && !empty($block['endsAt']) && ($t = strtotime($block['endsAt'])) && $t < time()) return null; // an old countdown never stays on the page
        return $block;
    }
}
