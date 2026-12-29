<?php
declare(strict_types=1);
namespace App;

/* Server-rendered storefront: real HTML, metadata, JSON-LD, sitemap. The existing JS upgrades it in place. */
final class Storefront
{
    /** The only inline script on public pages. Allowed by its hash in the CSP (a nonce would go stale in cached HTML). */
    public const BOOT_JS = 'document.documentElement.className+=" js"';

    public const NAME = 'Eniyan Tex Mart';
    /** The shop's Google Maps listing. Content studio → Home page → Google rating can replace it. */
    public const GOOGLE_MAPS = 'https://maps.app.goo.gl/u4iBwmFaNdAy9FMm7';
    private const ICONS = [
        'arrow' => '<svg class="ic ic-go" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
        'store' => '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9 5.5 4h13L20 9M4 9v11h16V9M4 9a2.7 2.7 0 0 0 5.3 0 2.7 2.7 0 0 0 5.4 0A2.7 2.7 0 0 0 20 9"/><path d="M10 20v-5h4v5"/></svg>',
        'chat' => '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/></svg>',
        'users' => '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.3-5.5 6.5-5.5s5.7 2 6.5 5.5M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.8c1.8.7 3 2.3 3.5 5.2"/></svg>',
        'shield' => '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/></svg>',
        'bag' => '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>',
    ];
    public const WA = '<svg class="wa" viewBox="0 0 32 32" aria-hidden="true"><path d="M16 3a13 13 0 0 0-11.2 19.6L3 29l6.6-1.7A13 13 0 1 0 16 3zm0 23.6c-2 0-4-.5-5.6-1.6l-.4-.2-3.9 1 1-3.8-.3-.4A10.6 10.6 0 1 1 16 26.6zm5.8-7.9c-.3-.2-1.9-.9-2.2-1s-.5-.2-.7.2-.8 1-1 1.2-.4.2-.7.1a8.7 8.7 0 0 1-4.3-3.8c-.3-.6.3-.5.9-1.7.1-.2 0-.4 0-.5l-1-2.3c-.2-.6-.5-.5-.7-.5h-.6a1.2 1.2 0 0 0-.9.4 3.8 3.8 0 0 0-1.2 2.8 6.6 6.6 0 0 0 1.4 3.5 15 15 0 0 0 5.8 5.1c2.1.9 2.9 1 3.9.8a3.3 3.3 0 0 0 2.2-1.6 2.7 2.7 0 0 0 .2-1.6c-.1-.1-.3-.2-.6-.4z"/></svg>';
    private const STOCK = ['in' => 'In stock', 'out' => 'Out of stock', 'ask' => 'Check availability'];

    public static function icon(string $n): string { return self::ICONS[$n] ?? ''; }
    public static function url(string $path = ''): string { return Env::siteUrl() . '/' . ltrim($path, '/'); }
    public static function productPath(array $p): string { return 'product/' . $p['slug']; }

    private static ?array $pages = null;
    public static function pages(): array { return self::$pages ??= json_decode((string) file_get_contents(APP_ROOT . '/views/pages.json'), true); }

    public static function mapsUrl(): string { $u = (string) ((Content::get('google') ?? [])['url'] ?? ''); return $u !== '' ? $u : self::GOOGLE_MAPS; }

    private static function org(): array
    {
        $c = Content::get('showroom') ?? [];
        return ['@context' => 'https://schema.org', '@type' => 'ClothingStore', '@id' => self::url('#store'), 'name' => self::NAME, 'alternateName' => 'இனியன் டெக்ஸ் மார்ட்',
            'url' => self::url(), 'logo' => self::url('assets/brand/icon-512.png'), 'image' => [self::url('assets/og/eniyan-share.jpg'), self::url('assets/brand/logo-full.jpg')], 'hasMap' => self::mapsUrl(), 'priceRange' => '₹₹',
            'telephone' => Settings::get('support_phone'), 'email' => Settings::get('support_email'),
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => Settings::get('pickup_address'), 'addressLocality' => Settings::get('pickup_city'), 'addressRegion' => Tax::STATES[Settings::get('pickup_state_code')] ?? 'Tamil Nadu', 'postalCode' => Settings::get('pickup_pin'), 'addressCountry' => 'IN'],
            'sameAs' => array_values(array_filter([$c['instagram'] ?? '', $c['facebook'] ?? '', self::mapsUrl()]))];
    }

    /** Full HTML document around a page body. */
    public static function layout(array $p): string
    {
        $e = [View::class, 'e'];
        $canon = $p['canonical'] ?? null;
        $ogImg = self::url($p['image'] ?? 'assets/og/eniyan-share.jpg');
        $ld = $p['noindex'] ?? false ? [] : array_merge([self::org()], $p['ld'] ?? []);
        $robots = ($p['noindex'] ?? false) ? 'noindex, follow' : 'index, follow, max-image-preview:large, max-snippet:-1';
        $css = View::css(['fonts', 'tokens', 'motion', 'base', 'components', 'pages', 'premium', 'mobile']);
        $scripts = $p['scripts'] ?? ['catalog.js?v=' . Catalog::version(), View::asset('assets/js/motion.js'), View::asset('assets/js/components.js'), View::asset('assets/js/pages.js'), View::asset('assets/js/shop.js')];
        $preload = '';
        if (!empty($p['lcp']) && ($m = View::images()[$p['lcp']] ?? null)) {
            $base = preg_replace('/\.[^.]+$/', '', $p['lcp']);
            $preload = '<link rel="preload" as="image" type="image/' . ($f = ($m['fmt'] ?? '') === 'webp' ? 'webp' : 'avif') . '" imagesrcset="' . implode(', ', array_map(fn ($w) => "assets/img/opt/$base-$w.$f {$w}w", $m['sizes'])) . '" imagesizes="' . ($p['lcpSizes'] ?? '100vw') . '" fetchpriority="high">';
        }
        $h = '<!DOCTYPE html>
<html lang="en-IN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<base href="/">
<title>' . $e($p['title']) . '</title>
<meta name="description" content="' . $e($p['desc']) . '">
<meta name="robots" content="' . $robots . '">
<meta name="theme-color" content="#0a5134">
<meta name="csrf-token" content="' . (($p['csrf'] ?? false) ? Security::csrfToken() : '') . '">
' . ($canon !== null ? '<link rel="canonical" href="' . $e(self::url($canon)) . '">' . "\n" : '') . '<meta property="og:site_name" content="' . self::NAME . '">
<meta property="og:locale" content="en_IN">
<meta property="og:type" content="' . (($p['key'] ?? '') === 'product' ? 'product' : 'website') . '">
<meta property="og:title" content="' . $e($p['ogTitle'] ?? $p['title']) . '">
<meta property="og:description" content="' . $e($p['desc']) . '">
' . ($canon !== null ? '<meta property="og:url" content="' . $e(self::url($canon)) . '">' . "\n" : '') . '<meta property="og:image" content="' . $e($ogImg) . '">
<meta property="og:image:width" content="' . (int) ($p['imgW'] ?? 1200) . '">
<meta property="og:image:height" content="' . (int) ($p['imgH'] ?? 630) . '">
<meta property="og:image:secure_url" content="' . $e($ogImg) . '">
<meta property="og:image:alt" content="' . $e($p['imageAlt'] ?? self::NAME . ' — Style · Quality · Value, Rasipuram') . '">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="' . $e($p['ogTitle'] ?? $p['title']) . '">
<meta name="twitter:description" content="' . $e($p['desc']) . '">
<meta name="twitter:image" content="' . $e($ogImg) . '">
<link rel="icon" href="favicon.ico?v=2" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="assets/brand/favicon-32.png?v=2">
<link rel="icon" type="image/png" sizes="16x16" href="assets/brand/favicon-16.png?v=2">
<link rel="apple-touch-icon" sizes="180x180" href="assets/brand/apple-touch-icon.png?v=2">
<link rel="manifest" href="site.webmanifest?v=2">
' . $preload . '
<link rel="preload" href="assets/fonts/cormorant-garamond-latin-600-normal.woff2" as="font" type="font/woff2" crossorigin>
' . $css . '
' . ($p['extraHead'] ?? '') . '
<script>' . self::BOOT_JS . '</script>
' . implode("\n", array_map(fn ($x) => '<script type="application/ld+json"' . (($x['@type'] ?? '') === 'Product' ? ' data-product' : '') . '>' . json_encode($x, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>', $ld)) . '
</head>
<body data-page="' . $e($p['key'] ?? 'page') . '"' . (isset($p['slug']) ? ' data-p="' . $e($p['slug']) . '"' : '') . '>
<a class="sr" href="#main">Skip to content</a>
<div id="site-header"></div>
<main id="main">
' . $p['main'] . '
</main>
<div id="site-footer">' . self::staticFooter() . '</div>
' . implode("\n", array_map(fn ($s) => '<script src="' . $e($s) . '" defer></script>', $scripts)) . '
</body>
</html>
';
        return $h;
    }

    public static function staticFooter(): string
    {
        $l = [['/', 'Home'], ['products.html', 'Shop'], ['new-arrivals.html', 'New arrivals'], ['collections.html', 'Collections'], ['gallery.html', 'Gallery'], ['about.html', 'About'],
              ['wholesale.html', 'Bulk & wedding orders'], ['services', 'Services & packages'], ['blog', 'Blog'], ['faq', 'Questions'], ['contact.html', 'Contact'], [self::mapsUrl(), 'Google reviews'], ['cart', 'Bag'], ['account', 'My orders'], ['policies/shipping', 'Shipping'], ['policies/returns', 'Returns'], ['privacy.html', 'Privacy'], ['policies/terms', 'Terms']];
        return '<footer class="wrap" style="padding:32px 0"><nav aria-label="Site">' . implode(' · ', array_map(fn ($x) => '<a href="' . $x[0] . '">' . View::e($x[1]) . '</a>', $l)) . '</nav><p>'
            . self::NAME . ' · ' . View::e(Settings::get('seller_address')) . ' · <a href="tel:' . View::e(preg_replace('/[^+\d]/', '', Settings::get('support_phone'))) . '">' . View::e(Settings::get('support_phone')) . '</a></p></footer>';
    }

    /* ---------------- pages ---------------- */

    public static function staticPage(string $key): string
    {
        $pg = self::pages()[$key] ?? throw HttpException::notFound();
        $main = $pg['main'];
        $ld = [];
        $lcp = null; $lcpSizes = null;
        if ($key === 'home') {
            $main = str_replace(['<!--@hero-->', '<!--@reviews-->'], [self::hero($lcp), self::googleReviews()], $main); $lcpSizes = '(max-width:640px) 70vw, 420px';
            $ld[] = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => self::NAME, 'url' => self::url(), 'potentialAction' => ['@type' => 'SearchAction', 'target' => self::url('products.html?q={search_term_string}'), 'query-input' => 'required name=search_term_string']];
        }
        if (in_array($key, ['shop', 'new'], true)) {
            $list = Catalog::products();
            if ($key === 'new') $list = array_values(array_filter($list, fn ($p) => $p['is_new']));
            usort($list, fn ($a, $b) => ($b['featured'] <=> $a['featured']) ?: ($a['sort'] <=> $b['sort']) ?: ($a['id'] <=> $b['id']));
            $main = str_replace('<!--@grid-->', implode('', array_map(fn ($p, $i) => self::card($p, $i), array_slice($list, 0, 12), array_keys(array_slice($list, 0, 12)))), $main);
            $lcp = $list[0]['img'] ?? null; $lcpSizes = self::CARD_SIZES; // the first photo is the largest thing on a phone screen
        }
        if ($key === 'privacy' && ($pol = Content::policy('privacy'))) $main = self::policyMain('Privacy policy', $pol);
        // words changed in Content studio → Main pages; the layout itself stays in the template
        if ($own = (Content::get('pages') ?? [])[$key] ?? null) {
            $h1 = preg_replace('/\*(.+?)\*/', '<em>$1</em>', View::e($own['heading'] ?? '')); $in = View::e($own['intro'] ?? '');
            if ($h1 !== '') $main = preg_replace_callback('#(<h1 id="pageTitle"[^>]*>).*?(</h1>)#s', fn ($m) => $m[1] . $h1 . $m[2], $main, 1);
            if ($in !== '') $main = preg_replace_callback('#(</h1>\s*<p[^>]*>).*?(</p>)#s', fn ($m) => $m[1] . $in . $m[2], $main, 1);
            if (trim($own['body'] ?? '') !== '') $main .= '<section><div class="wrap cms-one"><div class="prose">' . Markup::safe($own['body']) . '</div></div></section>';
            foreach (['title', 'desc'] as $k) if (trim($own[$k] ?? '') !== '') $pg[$k] = $own[$k];
            $css = Cms::css();
        }
        if ($pg['crumb'] && $key !== '404') $ld[] = self::crumbLd([['Home', ''], [$pg['crumb'], $pg['file']]]);
        return self::layout(['key' => $key, 'title' => $pg['title'], 'desc' => $pg['desc'], 'main' => $main, 'ld' => $ld, 'extraHead' => $css ?? '',
            'canonical' => $key === '404' ? null : ($pg['file'] === 'index.html' ? '' : $pg['file']), 'noindex' => $key === '404', 'lcp' => $lcp, 'lcpSizes' => $lcpSizes, 'csrf' => in_array($key, ['contact', 'bulk'], true)]);
    }

    public static function policyMain(string $title, array $pol): string
    {
        return '<div class="page-hero"><div class="wrap"><nav class="crumbs" aria-label="Breadcrumb"><a href="/">Home</a><span aria-hidden="true">/</span><span>' . View::e($title) . '</span></nav><h1>' . View::e($title) . '</h1>'
            . '<p>Version ' . (int) $pol['version'] . ' · published ' . View::e(substr((string) $pol['published_at'], 0, 10)) . '</p></div></div><section><div class="wrap prose">' . Markup::safe((string) $pol['body']) . '</div></section>';
    }

    public static function policyPage(string $kind): string
    {
        $titles = ['shipping' => 'Shipping policy', 'returns' => 'Returns & refunds policy', 'terms' => 'Terms of sale', 'privacy' => 'Privacy policy'];
        if (!isset($titles[$kind])) throw HttpException::notFound();
        $pol = Content::policy($kind);
        if (!$pol) {
            return self::layout(['key' => 'policy', 'title' => $titles[$kind] . ' | ' . self::NAME, 'desc' => $titles[$kind] . ' for ' . self::NAME . ', Rasipuram.', 'noindex' => true,
                'main' => '<section class="nf"><div class="wrap"><h1>' . View::e($titles[$kind]) . '</h1><p class="muted">This policy is being finalised. Please contact us on WhatsApp for details.</p></div></section>']);
        }
        return self::layout(['key' => 'policy', 'title' => $titles[$kind] . ' | ' . self::NAME, 'desc' => $titles[$kind] . ' for ' . self::NAME . ', Rasipuram.', 'canonical' => 'policies/' . $kind,
            'main' => self::policyMain($titles[$kind], $pol), 'ld' => [self::crumbLd([['Home', ''], [$titles[$kind], 'policies/' . $kind]])]]);
    }

    public static function product(array $p): string
    {
        $desc = $p['seo_desc'] ?: sprintf('%s (%s) — %s%s at %s, 48C TVS Street, Rasipuram. %s', $p['name'], $p['code'], $p['cat_name'], $p['colour'] ? ', ' . $p['colour'] : '', self::NAME,
            $p['shown_price'] ? 'Price ' . Money::format($p['shown_price']) . '.' : 'Price on enquiry — order on WhatsApp ' . Settings::get('support_phone') . '.');
        $path = self::productPath($p);
        $ld = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p['name'], 'sku' => $p['sku'] ?: $p['code'], 'mpn' => $p['code'], 'category' => $p['cat_name'],
            'color' => $p['colour'] ?: null, 'image' => array_map(fn ($m) => self::url('assets/img/' . $m['file']), $p['media']), 'description' => $desc, 'brand' => ['@type' => 'Brand', 'name' => self::NAME], 'url' => self::url($path)];
        // Offer only for a real, verified, priced listing; availability from live stock. Ratings only from approved reviews of delivered orders.
        if ($p['shown_price']) $ld['offers'] = ['@type' => 'Offer', 'price' => Money::plain($p['shown_price']), 'priceCurrency' => 'INR', 'url' => self::url($path),
            'availability' => $p['stock'] === 'in' ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'itemCondition' => 'https://schema.org/NewCondition', 'seller' => ['@type' => 'Organization', 'name' => self::NAME]];
        $revs = Settings::bool('reviews_enabled') ? Reviews::approved((int) $p['id']) : [];
        if ($p['rating'] && $revs) {
            $ld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $p['rating']['avg'], 'reviewCount' => $p['rating']['n'], 'bestRating' => 5, 'worstRating' => 1];
            $ld['review'] = array_map(fn ($r) => array_filter(['@type' => 'Review', 'author' => ['@type' => 'Person', 'name' => $r['display_name']], 'datePublished' => substr($r['created_at'], 0, 10), 'reviewBody' => $r['body'], 'name' => $r['title'] ?: null, 'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (int) $r['rating'], 'bestRating' => 5, 'worstRating' => 1]]), array_slice($revs, 0, 5));
        }
        $ld = array_filter($ld, fn ($v) => $v !== null);
        $m = View::images()[$p['img']] ?? ['w' => 736, 'h' => 920];
        $related = self::related($p);
        $main = '<section style="padding-top:clamp(20px,3vw,36px)"><div class="wrap"><nav class="crumbs" id="crumbs" aria-label="Breadcrumb">' . self::crumbs($p) . '</nav><div class="pd" id="pd" data-ssr="1">' . self::pd($p) . '</div>' . self::pdMore($p) . self::reviewsHtml($p, $revs) . '</div></section>'
            . (!$related ? '' : '<section id="relSec" class="flush-top"><div class="wrap"><div class="sec-head" data-reveal="up"><div><div class="eyebrow">You may also like</div><h2 data-words>Related <em>designs</em></h2></div><a class="link" href="products.html">Shop all ' . self::icon('arrow') . '</a></div><div class="grid g5" id="related" data-stagger>'
            . implode('', array_map([self::class, 'card'], $related)) . '</div></div></section>');
        return self::layout(['key' => 'product', 'slug' => $p['slug'], 'title' => $p['seo_title'] ?: sprintf('%s (%s) | %s, Rasipuram', $p['name'], $p['code'], self::NAME),
            'ogTitle' => $p['name'] . ' — ' . self::NAME, 'desc' => $desc, 'canonical' => $path, 'image' => 'assets/img/' . $p['img'], 'imgW' => $m['w'], 'imgH' => $m['h'], 'imageAlt' => $p['media'][0]['alt'] ?? $p['name'],
            'lcp' => $p['img'], 'lcpSizes' => '(max-width:860px) 100vw, 560px', 'main' => $main, 'extraHead' => '<link rel="stylesheet" href="' . View::asset('assets/css/shop.css') . '">',
            'ld' => [self::crumbLd([['Home', ''], ['Shop', 'products.html'], [$p['cat_name'], 'products.html?cat=' . $p['cat_slug']], [$p['name'], $path]]), $ld]]);
    }

    public static function notFound(): string { return self::staticPage('404'); }

    public static function crumbLd(array $items): array
    {
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn ($x, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $x[0], 'item' => self::url($x[1])], $items, array_keys($items))];
    }

    /* ---------------- fragments (same markup the JS components produce) ---------------- */

    public static function waLink(string $text): string { return 'https://wa.me/' . Settings::get('whatsapp') . '?text=' . rawurlencode($text); }
    public static function productMsg(array $p): string { return "Hi " . self::NAME . ", I would like to enquire about this product:\n\nProduct: {$p['name']}\nCode: {$p['code']}\nLink: " . self::url(self::productPath($p)) . "\n\nPlease share price and availability."; }

    public static function priceHtml(array $p): string
    {
        if ($p['shown_price']) return '<div class="price"><b>' . ($p['price_from'] !== null ? '<small class="from">From</small> ' . Money::format($p['price_from']) : Money::format($p['shown_price'])) . '</b>' . ($p['was'] && $p['price_from'] === null ? ' <s>' . Money::format($p['was']) . '</s>' : '') . ($p['stock'] === 'out' ? '<span class="stock out">Sold out</span>' : '') . '</div>';
        return '<div class="price q"><b>Price on enquiry</b><span class="stock ' . $p['stock'] . '">' . self::STOCK[$p['stock']] . '</span></div>';
    }

    private const CARD_SIZES = '(max-width:640px) 46vw, (max-width:1100px) 31vw, 280px';
    /** $i = place in the list: the first two photos load at once, the rest when they come near. */
    public static function card(array $p, int $i = 9): string
    {
        $e = [View::class, 'e'];
        $chips = implode('', array_map(fn ($x) => '<span>' . $e($x) . '</span>', array_filter([$p['colour'], $p['design']])));
        $u = self::productPath($p);
        return '<article class="pcard" data-code="' . $e($p['code']) . '"><div class="pcard-media"><a class="thumb" href="' . $u . '" aria-label="' . $e($p['name']) . '">'
            . View::pic($p['img'], $p['name'], self::CARD_SIZES, $i === 0 ? 'fetchpriority="high"' : ($i === 1 ? '' : 'loading="lazy"')) . '</a><div class="tags">' . ($p['is_new'] ? '<span class="tag tag-new">New</span>' : '') . (!empty($p['variant']['offer']) ? '<span class="tag tag-offer">' . $e($p['variant']['offer']) . '</span>' : '') . '</div></div>'
            . '<div class="pcard-body"><div class="meta"><span class="cat">' . $e($p['cat_name']) . '</span><span class="code">' . $e($p['code']) . '</span></div><h3><a href="' . $u . '">' . $e($p['name']) . '</a></h3>'
            . ($chips ? '<div class="spec-chips">' . $chips . '</div>' : '') . '<div class="pcard-foot">' . self::priceHtml($p)
            . '<div class="pcard-acts"><a class="wa-btn" href="' . $e(self::waLink(self::productMsg($p))) . '" target="_blank" rel="noopener" aria-label="Ask about ' . $e($p['name']) . ' on WhatsApp">' . self::WA . '</a></div></div></div></article>';
    }

    public static function hero(?string &$lcp): string
    {
        $e = [View::class, 'e'];
        $items = [];
        foreach (Content::get('hero') ?? [] as $s) foreach (Catalog::products() as $p) if ($p['code'] === $s['code']) $items[] = $s + ['p' => $p];
        if (!$items) return '';
        $s = $items[0]; $p = $s['p']; $lcp = $p['img'];
        $fan = '';
        foreach ([1, 2] as $k) $fan .= '<span class="card c' . $k . '" aria-hidden="true"><span class="ph">' . View::pic($items[$k % count($items)]['p']['img'], '', '(max-width:640px) 42vw, 300px') . '</span></span>';
        return '<div class="slides"><div class="slide is-active" role="group" aria-roledescription="slide" aria-label="1 of ' . count($items) . '"><div class="slide-copy"><div class="slide-tags">'
            . ($p['is_new'] ? '<span class="tag tag-new">New</span>' : '<span class="tag tag-brand">Featured</span>') . '<span class="tag tag-soft">' . $e($s['eyebrow'] ?? $p['cat_name']) . '</span></div>'
            . '<span class="slide-brand">' . self::NAME . ' · Rasipuram</span><h1>' . $e($p['name']) . '</h1><div class="spec-chips">' . implode('', array_map(fn ($x) => '<span>' . $e($x) . '</span>', array_merge([$p['code']], $s['chips'] ?? []))) . '</div>'
            . '<div class="slide-price' . ($p['shown_price'] ? '' : ' q') . '">' . ($p['shown_price'] ? '<b>' . Money::format($p['shown_price']) . '</b>' : '<b>Price on enquiry</b><small>Ask for today\'s price on WhatsApp</small>') . '</div>'
            . '<div class="slide-acts"><a class="btn btn-primary" href="' . self::productPath($p) . '"><span>Shop now</span>' . self::icon('arrow') . '</a></div></div>'
            . '<div class="slide-visual"><div class="fan">' . $fan . '<a class="card c0" href="' . self::productPath($p) . '" tabindex="-1" aria-hidden="true"><span class="ph">' . View::pic($p['img'], '', '(max-width:640px) 70vw, 420px', 'fetchpriority="high"') . '</span></a></div></div></div></div>'
            . '<div class="rail" aria-label="Featured products">' . implode('', array_map(fn ($x, $i) => '<a class="' . ($i ? '' : 'is-active') . '" href="' . self::productPath($x['p']) . '">' . View::pic($x['p']['img'], '', '64px') . '<span>' . $e($x['p']['name']) . '<small>' . $e($x['eyebrow'] ?? '') . '</small></span><i class="bar"></i></a>', $items, array_keys($items))) . '</div>';
    }

    /** Home page band: the Google rating and real reviews copied by the owner (Content studio → Home page). Links to the Google listing to read all or write one. */
    public static function googleReviews(): string
    {
        $e = [View::class, 'e'];
        $g = Content::get('google') ?? []; $url = self::mapsUrl();
        $revs = array_slice(array_values(array_filter(Content::get('google_reviews') ?? [], fn ($r) => trim($r['text'] ?? '') !== '')), 0, 6);
        $rating = is_numeric($g['rating'] ?? null) ? round((float) $g['rating'], 1) : null; $count = (int) str_replace(',', '', (string) ($g['count'] ?? ''));
        $sum = $rating ? '<p class="g-sum">' . self::stars($rating) . ' <b>' . $rating . '</b> out of 5' . ($count ? ' · ' . number_format($count) . ' Google reviews' : ' on Google') . '</p>' : '';
        $cards = implode('', array_map(fn ($r) => '<figure class="g-rev">' . self::stars((float) ($r['stars'] ?? 5)) . '<blockquote>' . nl2br($e(mb_substr(trim($r['text']), 0, 420))) . '</blockquote><figcaption><span class="g-av" aria-hidden="true">' . $e(mb_strtoupper(mb_substr(trim($r['name'] ?? ''), 0, 1))) . '</span><b>' . $e($r['name'] ?? '') . '</b>' . (trim($r['when'] ?? '') !== '' ? '<small>' . $e($r['when']) . ' · Google</small>' : '<small>Google review</small>') . '</figcaption></figure>', $revs));
        $logo = '<svg class="g-logo" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.4h6.5a5.5 5.5 0 0 1-2.4 3.6v3h3.9c2.2-2.1 3.5-5.1 3.5-8.7z"/><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0 0 12 24z"/><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 0 1 0-4.6V6.6h-4a12 12 0 0 0 0 10.8z"/><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 0 0 1.3 6.6l4 3.1c.9-2.8 3.6-4.9 6.7-4.9z"/></svg>';
        return '<section class="sec-alt g-reviews" id="reviews" aria-labelledby="gRevTitle"><div class="wrap"><div class="sec-center" data-reveal="up"><div class="eyebrow">' . $logo . ' Google reviews</div><h2 class="sec-title" id="gRevTitle">Loved by families <em>across Rasipuram</em></h2>' . $sum . '</div>'
            . ($cards ? '<div class="g-revs">' . $cards . '</div>' : '')
            . '<p class="g-acts"><a class="btn btn-primary" href="' . $e($url) . '" target="_blank" rel="noopener"><span>Read all reviews on Google</span>' . self::icon('arrow') . '</a><a class="btn btn-outline" href="' . $e($url) . '" target="_blank" rel="noopener"><span>Write a review</span></a></p></div></section>';
    }

    public static function crumbs(array $p): string
    {
        $e = [View::class, 'e'];
        return '<a href="/">Home</a><span aria-hidden="true">/</span><a href="products.html">Shop</a><span aria-hidden="true">/</span><a href="products.html?dept=' . $e($p['dept_slug']) . '">' . $e($p['dept_name']) . '</a><span aria-hidden="true">/</span>'
            . '<a href="products.html?cat=' . $e($p['cat_slug']) . '">' . $e($p['cat_name']) . '</a><span aria-hidden="true">/</span><span>' . $e($p['code']) . '</span>';
    }

    public static function pd(array $p): string
    {
        $e = [View::class, 'e'];
        $occNames = [];
        foreach (Catalog::occasions() as $o) if (in_array($o['slug'], $p['occ'], true)) $occNames[] = $o['name'];
        $rows = array_filter([['Product code', $p['code']], ['Department', $p['dept_name']], ['Category', $p['cat_name']], ['Fabric', $p['fabric']], ['Colour', $p['colour']], ['Design', $p['design']], ['Occasion', implode(', ', $occNames)], ...array_map(null, array_keys($p['attributes']), array_values($p['attributes'])), ['SKU', count($p['variants']) > 1 ? $p['sku'] : ''], ['Availability', self::STOCK[$p['stock']]]], fn ($r) => $r[1] !== '' && $r[1] !== null);
        $thumbs = count($p['media']) > 1 ? '<div class="pd-thumbs">' . implode('', array_map(fn ($m, $i) => '<a class="' . ($i ? '' : 'on') . '" href="assets/img/' . $e($m['file']) . '" aria-label="Photo ' . ($i + 1) . '">' . View::pic($m['file'], '', '80px') . '</a>', $p['media'], array_keys($p['media']))) . '</div>' : '';
        $v = $p['variant']; $opts = self::options($p);
        $ask = '<a class="btn btn-wa btn-lg" href="' . $e(self::waLink(self::productMsg($p))) . '" target="_blank" rel="noopener">' . self::WA . '<span>Ask on WhatsApp</span></a>';
        if ($p['buyable']) {
            $max = min(20, $v['available'], $v['max']);
            $acts = '<form method="post" action="cart/add" class="pd-buy"><input type="hidden" name="_csrf" value="" data-csrf><input type="hidden" name="variant" value="' . (int) $p['variant_id'] . '"><label class="sr" for="pdQty">Quantity</label><input class="field qty" id="pdQty" name="qty" type="number" min="1" max="' . $max . '" value="1" inputmode="numeric">'
                . '<button class="btn btn-dark btn-lg" type="submit">' . self::icon('bag') . '<span>Add to bag</span></button></form>' . $ask;
            $pin = '<form class="pin-check" data-pin-check action="api/pincode" method="get"><input type="hidden" name="variant" value="' . (int) $p['variant_id'] . '"><label for="pinIn">Delivery price for your PIN code</label><div class="row"><input class="field" id="pinIn" name="pin" inputmode="numeric" pattern="[1-9][0-9]{5}" maxlength="6" placeholder="6-digit PIN" required><button class="btn btn-outline btn-sm" type="submit">Check</button></div><div class="form-msg" role="status" aria-live="polite"></div></form>';
        } else {
            $acts = $ask;
            $pin = !$p['listing_verified'] ? '<p class="muted" style="font-size:13px">This piece is sold through the showroom and WhatsApp. Ask us for price, live photos and delivery.</p>'
                : ($p['stock'] === 'out' && Settings::bool('campaigns_enabled') ? '<form class="pin-check" data-restock><input type="hidden" name="variant" value="' . (int) $p['variant_id'] . '"><label for="rsIn">Tell me when it is back</label><div class="row"><input class="field" id="rsIn" name="email" type="email" autocomplete="email" placeholder="Your email" required><button class="btn btn-outline btn-sm" type="submit">Notify me</button></div><div class="form-msg" role="status" aria-live="polite"></div></form>' : '');
        }
        $off = $p['was'] ? intdiv(($p['was'] - $p['shown_price']) * 100, $p['was']) : 0;
        $price = $p['shown_price'] ? '<b>' . Money::format($p['shown_price']) . '</b>' . ($p['was'] ? ' <s>' . Money::format($p['was']) . '</s>' . ($off ? '<em class="off">' . $off . '% off</em>' : '') : '') . '<small>Inclusive of GST' . ($v['mrp'] ? ' · MRP ' . Money::format($v['mrp']) : '') . '</small>'
            . ($v['offer'] ? '<small class="offer">' . $e($v['offer']) . ($v['offer_ends'] ? ' until ' . gmdate('j M, g:i a', strtotime($v['offer_ends'] . ' UTC') + 19800) : '') . '</small>' : '')
            : '<b>Price on enquiry</b><small>We reply on WhatsApp with today\'s price and stock.</small>';
        $low = $p['buyable'] && $v['available'] <= 3 ? ' <span class="stock low">Only ' . $v['available'] . ' left</span>' : '';
        $perks = $p['buyable'] ? implode('', array_map(fn ($x) => '<li>' . $x . '</li>', array_filter([$v['free'] ? 'Free standard delivery on this item, where couriers reach' : '', Settings::bool('cod_enabled') && $v['cod'] ? 'Cash on delivery in many PIN codes' : '', '<a href="policies/returns">Returns within ' . Settings::int('return_window_days') . ' days of delivery</a>']))) : '';
        return '<div class="pd-gallery"><div class="pd-main" id="pdMain">' . View::pic($p['img'], $p['media'][0]['alt'] ?? $p['name'], '(max-width:860px) 100vw, 560px', 'fetchpriority="high"') . '</div>' . $thumbs . '</div>'
            . '<div class="pd-info"><div class="row">' . ($p['is_new'] ? '<span class="tag tag-new">New arrival</span>' : '') . '<span class="eyebrow">' . $e($p['cat_name']) . '</span></div><h1>' . $e($p['name']) . '</h1>'
            . '<div class="spec-chips">' . implode('', array_map(fn ($x) => '<span>' . $e($x) . '</span>', array_filter([$p['code'], $p['colour'], $p['design']]))) . '</div>'
            . '<div class="pd-price">' . $price . '</div><span class="stock ' . $p['stock'] . '">' . self::STOCK[$p['stock']] . '</span>' . $low . ($p['rating'] ? '<a class="stars-line" href="' . self::productPath($p) . '#reviews">' . self::stars($p['rating']['avg']) . ' ' . $p['rating']['avg'] . ' (' . $p['rating']['n'] . ')</a>' : '') . $opts . ($p['description'] ? '<p class="muted" style="margin-top:12px">' . $e($p['description']) . '</p>' : '')
            . '<table class="spec"><tbody>' . implode('', array_map(fn ($r) => '<tr><th>' . $e($r[0]) . '</th><td>' . $e($r[1]) . '</td></tr>', $rows)) . '</tbody></table>'
            . '<div class="pd-acts">' . $acts . '<button type="button" class="btn btn-outline btn-lg" data-wish="' . $e($p['code']) . '"><span>Save to wishlist</span></button></div>' . $pin . ($perks ? '<ul class="perks">' . $perks . '</ul>' : '')
            . '<div class="pd-trust"><div>' . self::icon('store') . '<b>See it in store</b>Rasipuram showroom</div><div>' . self::icon('chat') . '<b>Quick replies</b>On WhatsApp</div><div>' . self::icon('users') . '<b>Bulk orders</b><a class="link" style="font-size:12px" href="wholesale.html?product=' . rawurlencode($p['code']) . '">Enquire</a></div></div>'
            . '<div class="pd-note">' . self::icon('shield') . '<span>Colours can look slightly different on screen. Ask us for a live photo or video on WhatsApp before you decide.</span></div></div>';
    }

    /** Size and colour choices. Each choice is a normal link (?v=…), so price, stock, photo, SKU and delivery weight always belong to the same variant, with or without JavaScript. */
    private static function options(array $p): string
    {
        if (count($p['variants']) < 2) return '';
        $e = [View::class, 'e']; $cur = $p['variant']; $h = '';
        foreach ([['o1', $p['option1_name']], ['o2', $p['option2_name']]] as [$k, $label]) {
            $vals = array_values(array_unique(array_filter(array_column($p['variants'], $k), fn ($x) => $x !== '')));
            if (count($vals) < 2) continue;
            $h .= '<div class="opts" role="group" aria-label="' . $e($label) . '"><b>' . $e($label) . ': <span>' . $e($cur[$k]) . '</span></b><div>';
            $other = $k === 'o1' ? 'o2' : 'o1';
            foreach ($vals as $val) {
                $match = null; foreach ($p['variants'] as $x) if ($x[$k] === $val && (!$match || $x[$other] === $cur[$other])) $match = $x;
                $h .= '<a class="optb' . ($val === $cur[$k] ? ' on' : '') . ($match['stock'] === 'out' ? ' out' : '') . '" href="' . self::productPath($p) . '?v=' . $match['id'] . '"' . ($val === $cur[$k] ? ' aria-current="true"' : '') . ' rel="nofollow" data-variant>' . $e($val) . ($match['stock'] === 'out' ? '<span class="sr-only"> (sold out)</span>' : '') . '</a>';
            }
            $h .= '</div></div>';
        }
        return $h;
    }

    public static function stars(float $n): string { return '<span class="stars" role="img" aria-label="' . $n . ' out of 5 stars" style="--n:' . $n . '"></span>'; }

    private static function pdMore(array $p): string
    {
        $h = '';
        foreach ([['Size guide', $p['size_guide']], ['Fabric care', $p['care']]] as [$t, $b]) if (trim((string) $b) !== '') $h .= '<details class="faq"><summary>' . $t . '</summary><div class="prose">' . Markup::safe((string) $b) . '</div></details>';
        return $h ? '<div class="pd-more">' . $h . '</div>' : '';
    }

    private static function reviewsHtml(array $p, array $revs): string
    {
        if (!$revs) return '';
        $e = [View::class, 'e'];
        $h = '<div class="pd-more" id="reviews"><h2>Reviews from buyers</h2><p>' . self::stars($p['rating']['avg']) . ' <b>' . $p['rating']['avg'] . '</b> from ' . $p['rating']['n'] . ' delivered order' . ($p['rating']['n'] === 1 ? '' : 's') . '</p>';
        foreach ($revs as $r) $h .= '<article class="rev">' . self::stars((float) $r['rating']) . ($r['title'] ? '<b>' . $e($r['title']) . '</b>' : '') . ($r['body'] ? '<p>' . nl2br($e($r['body'])) . '</p>' : '') . '<small>' . $e($r['display_name']) . ' · verified buyer · ' . gmdate('M Y', strtotime($r['created_at'] . ' UTC')) . ' · <button type="button" class="link" data-report="' . (int) $r['id'] . '">Report</button></small>' . ($r['reply'] ? '<p class="reply"><b>' . self::NAME . ':</b> ' . nl2br($e($r['reply'])) . '</p>' : '') . '</article>';
        return $h . '</div>';
    }

    public static function related(array $p): array
    {
        $all = Catalog::products(); $out = [];
        foreach ($all as $x) if ($x['cat_slug'] === $p['cat_slug'] && $x['id'] !== $p['id']) $out[] = $x;
        foreach ($all as $x) if ($x['cat_slug'] !== $p['cat_slug'] && array_intersect($x['occ'], $p['occ'])) $out[] = $x;
        return array_slice($out, 0, 5);
    }

    /* ---------------- crawl files ---------------- */

    public static function sitemap(): string
    {
        $u = [];
        $lastProduct = (string) Db::val("SELECT MAX(updated_at) FROM products WHERE status='published'");
        foreach (self::pages() as $k => $pg) {
            if (in_array($k, ['404', 'product'], true)) continue;
            $u[] = ['loc' => self::url($pg['file'] === 'index.html' ? '' : $pg['file']), 'mod' => in_array($k, ['home', 'shop', 'new', 'collections'], true) ? $lastProduct : null, 'img' => []];
        }
        if ($svc = Cms::live('service')) $u[] = ['loc' => self::url('services'), 'mod' => max(array_column($svc, 'updated_at')), 'img' => []];
        if ($posts = Cms::live('post')) $u[] = ['loc' => self::url('blog'), 'mod' => max(array_column($posts, 'updated_at')), 'img' => []];
        if ($faq = Cms::live('faq')) $u[] = ['loc' => self::url('faq'), 'mod' => max(array_column($faq, 'updated_at')), 'img' => []];
        foreach (array_merge($svc, $posts, Cms::live('page')) as $c) $u[] = ['loc' => self::url(Cms::url($c)), 'mod' => $c['updated_at'], 'img' => $c['img'] ? [[self::url('assets/img/' . $c['img']), $c['img_alt']]] : []];
        foreach (['shipping', 'returns', 'terms'] as $kind) if ($pol = Content::policy($kind)) $u[] = ['loc' => self::url('policies/' . $kind), 'mod' => $pol['published_at'], 'img' => []];
        foreach (Catalog::products() as $p) $u[] = ['loc' => self::url(self::productPath($p)), 'mod' => $p['updated_at'], 'img' => array_map(fn ($m) => [self::url('assets/img/' . $m['file']), $m['alt'] ?: $p['name']], $p['media'])];
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($u as $r) {
            $x .= '  <url><loc>' . View::e($r['loc']) . '</loc>' . ($r['mod'] ? '<lastmod>' . substr((string) $r['mod'], 0, 10) . '</lastmod>' : '');
            foreach ($r['img'] as [$src]) $x .= '<image:image><image:loc>' . View::e($src) . '</image:loc></image:image>';
            $x .= "</url>\n";
        }
        return $x . "</urlset>\n";
    }

    public static function robots(): string
    {
        return "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /cart\nDisallow: /checkout\nDisallow: /account\nDisallow: /offers/\nDisallow: /pay/\nDisallow: /order/\nDisallow: /api/\nDisallow: /webhooks/\n\nSitemap: " . self::url('sitemap.xml') . "\n";
    }
}
