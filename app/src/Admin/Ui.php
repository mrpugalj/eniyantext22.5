<?php
declare(strict_types=1);
namespace App\Admin;

use App\{Db, Env, HttpException, Money, Perm, Request, Response, Security, Session, StaffAuth, View};

/* Admin console shell and small HTML helpers. Every admin page is private, no-store, noindex. */
final class Ui
{
    /** work area => [key => [label, permission, path (may carry ?query), icon]]. The key is the "section" a page passes to page(). */
    public const NAV = [
        'Main' => ['overview' => ['Dashboard', 'dashboard.view', '', 'home'], 'orders' => ['Orders', 'orders.view', 'orders', 'bag'], 'products' => ['Products', 'products.view', 'products', 'tag'], 'categories' => ['Categories', 'content.edit', 'content?tab=departments', 'grid'], 'inventory' => ['Stock', 'inventory.view', 'inventory', 'box']],
        'Website' => ['content' => ['Edit website', 'content.edit', 'content', 'brush'], 'banners' => ['Home page', 'content.edit', 'content?tab=blocks', 'layout'], 'gallery' => ['Photos & gallery', 'content.edit', 'content?tab=gallery', 'image'], 'promotions' => ['Offers & coupons', 'coupons.edit', 'promotions', 'gift'], 'campaigns' => ['Campaigns', 'campaigns.manage', 'campaigns', 'send']],
        'Delivery' => ['shipping' => ['Packing & shipping', 'shipping.view', 'shipping', 'truck'], 'shiprules' => ['Delivery charges', 'shipping.rules', 'shipping/rules', 'route'], 'returns' => ['Returns', 'returns.view', 'returns', 'undo'], 'labels' => ['Barcodes & labels', 'inventory.view', 'labels', 'barcode']],
        'Customers' => ['customers' => ['Customers', 'customers.view', 'customers', 'users'], 'support' => ['Messages', 'leads.manage', 'support', 'chat'], 'reviews' => ['Reviews', 'reviews.view', 'reviews', 'star']],
        'Business' => ['business' => ['Sales report', 'reports.view', 'business', 'chart'], 'finance' => ['Payments & money', 'finance.view', 'finance', 'wallet'], 'reports' => ['Downloads', 'dashboard.view', 'reports', 'download'], 'queue' => ['To-do list', 'dashboard.view', 'queue', 'check']],
        'Settings' => ['storeset' => ['Store settings', 'settings.edit', 'settings?tab=store', 'store'], 'settings' => ['System & staff', 'system.view', 'settings', 'gear']],
    ];

    /** Simple line icons (24×24 strokes). */
    private const ICONS = [
        'home' => 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z', 'bag' => 'M5 8h14l-1 13H6zM9 8V6a3 3 0 0 1 6 0v2', 'tag' => 'M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9zM8 8h.01',
        'grid' => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z', 'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8', 'brush' => 'M4 20c3 0 5-2 5-4a2 2 0 0 0-4 0c0 2-1 3-1 4zM9 14 20 3l1 1-11 11',
        'layout' => 'M3 4h18v16H3zM3 10h18M9 10v10', 'image' => 'M3 5h18v14H3zM3 16l5-5 4 4 3-3 6 6M15.5 9.5h.01', 'gift' => 'M3 9h18v4H3zM5 13h14v8H5zM12 9v12M12 9C10 5 7 5 7 7s3 2 5 2c2 0 5 0 5-2s-3-2-5 2',
        'send' => 'M22 2 11 13M22 2l-7 20-4-9-9-4z', 'truck' => 'M1 5h13v11H1zM14 9h4l4 4v3h-8M5.5 19a1.5 1.5 0 1 0 0-.01M17.5 19a1.5 1.5 0 1 0 0-.01', 'route' => 'M6 19a2 2 0 1 0 0-.01M18 7a2 2 0 1 0 0-.01M8 19h8a3 3 0 0 0 0-6H8a3 3 0 0 1 0-6h8',
        'undo' => 'M9 14 4 9l5-5M4 9h11a5 5 0 0 1 0 10h-3', 'barcode' => 'M4 5v14M7 5v14M10 5v14M14 5v14M17 5v14M20 5v14', 'users' => 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21c0-4 3-6 7-6s7 2 7 6M16 3.5a4 4 0 0 1 0 7.5M22 21c0-3-1.5-5-4-5.7',
        'chat' => 'M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-6.4A8 8 0 1 1 21 12z', 'star' => 'M12 3l2.8 5.8 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.3l1-6.2L3 9.7l6.2-.9z', 'chart' => 'M3 3v18h18M7 15l4-4 3 3 6-6',
        'wallet' => 'M3 6h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3zM3 6l13-3v3M17 13h.01', 'download' => 'M12 3v12M7 10l5 5 5-5M4 21h16', 'check' => 'M9 11l3 3 8-8M20 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11',
        'store' => 'M3 9l2-5h14l2 5M3 9v11h18V9M3 9h18M9 20v-6h6v6', 'gear' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
        'plus' => 'M12 5v14M5 12h14', 'menu' => 'M4 6h16M4 12h16M4 18h16', 'eye' => 'M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z', 'search' => 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM21 21l-5-5', 'out' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9', 'bell' => 'M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0',
    ];

    public static function icon(string $name, string $cls = 'ic'): string
    {
        return '<svg class="' . $cls . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' . (self::ICONS[$name] ?? self::ICONS['grid']) . '"/></svg>';
    }

    /** The menu entry for this address: an exact address (with its ?tab) wins over the page's section. */
    private static function activeKey(string $section): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? ''); $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/'); parse_str((string) parse_url($uri, PHP_URL_QUERY), $cq);
        $best = ''; $score = 0;
        foreach (self::NAV as $list) foreach ($list as $k => [, , $to]) {
            [$p, $iq] = array_pad(explode('?', $to, 2), 2, ''); parse_str($iq, $want);
            if ($path !== rtrim('/admin/' . $p, '/')) continue;
            if (array_diff_assoc($want, array_intersect_key($cq, $want))) continue;
            if (($s = 1 + count($want)) > $score) [$best, $score] = [$k, $s];
        }
        return $best ?: $section;
    }

    /** Signed-in, rotated, MFA-passed staff member with the permission, or a redirect to sign-in. */
    public static function staff(string $perm = 'dashboard.view'): array
    {
        $u = StaffAuth::user();
        if (!$u) throw HttpException::redirect('/admin/login');
        if ($u['must_rotate']) throw HttpException::redirect('/admin/rotate');
        if (StaffAuth::mfaRequired()) {
            if (!$u['mfa_enabled']) throw HttpException::redirect('/admin/mfa/enrol');
            if (!$u['mfa_passed']) throw HttpException::redirect('/admin/mfa');
        }
        Perm::require($u, $perm);
        return $u;
    }

    /** POST guard: CSRF + permission. */
    public static function act(Request $r, string $perm): array
    {
        Security::checkCsrf($r);
        return self::staff($perm);
    }

    public static function page(string $section, string $title, string $body, ?array $u = null): Response
    {
        $u ??= StaffAuth::ready(); // the menu only appears once sign-in is complete
        $nav = ''; $on = self::activeKey($section);
        foreach (self::NAV as $area => $list) {
            $h = '';
            foreach ($list as $k => [$label, $perm, $path, $ic]) if ($u && Perm::can($u, $perm)) $h .= '<a href="/admin/' . $path . '"' . ($k === $on ? ' aria-current="page"' : '') . '>' . self::icon($ic) . '<span>' . View::e($label) . '</span></a>';
            if ($h) $nav .= '<div class="area"><span class="areal">' . View::e($area) . '</span>' . $h . '</div>';
        }
        $flash = '';
        foreach (Session::takeFlash() as [$t, $m]) $flash .= '<div class="note ' . ($t === 'ok' ? 'ok' : 'bad') . '" role="status">' . View::e($m) . '</div>';
        $alerts = $u ? (int) Db::val("SELECT COUNT(*) FROM alerts WHERE status='open'") : 0;
        $pm = Env::paymentsMode(); $sm = Env::shippingMode();
        $modes = '<span class="mode m-' . View::e($pm) . '" title="Online payments">Payments: ' . View::e($pm) . '</span><span class="mode m-' . View::e($sm) . '" title="Courier booking">Shipping: ' . View::e($sm) . '</span>';
        $me = StaffAuth::user();
        $initial = $me ? mb_strtoupper(mb_substr(trim((string) $me['name']) ?: '?', 0, 1)) : '';
        $who = $me ? '<form method="post" action="/admin/logout" class="who">' . Security::csrfField() . '<span class="avatar" aria-hidden="true">' . View::e($initial) . '</span><span class="whoname">' . View::e($me['name']) . '<small>' . View::e($me['role']) . '</small></span><button class="btn sm ghost" title="Sign out">' . self::icon('out') . '<span class="hide-s">Sign out</span></button></form>' : '';
        $canAdd = $u && Perm::can($u, 'products.edit');
        $dock = $nav ? '<nav class="dock" aria-label="Quick menu">'
            . '<a href="/admin/"' . ($on === 'overview' ? ' aria-current="page"' : '') . '>' . self::icon('home') . '<span>Home</span></a>'
            . (Perm::can($u, 'orders.view') ? '<a href="/admin/orders"' . ($on === 'orders' ? ' aria-current="page"' : '') . '>' . self::icon('bag') . '<span>Orders</span></a>' : '')
            . ($canAdd ? '<a class="dock-add" href="/admin/products/new" aria-label="Add product">' . self::icon('plus') . '</a>' : '')
            . (Perm::can($u, 'products.view') ? '<a href="/admin/products"' . ($on === 'products' ? ' aria-current="page"' : '') . '>' . self::icon('tag') . '<span>Products</span></a>' : '')
            . '<button type="button" data-menu aria-controls="side" aria-expanded="false">' . self::icon('menu') . '<span>More</span></button></nav>' : '';
        $html = '<!DOCTYPE html><html lang="en-IN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><base href="/"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#4b1d31">'
            . '<meta name="csrf-token" content="' . Security::csrfToken() . '"><title>' . View::e($title) . ' · Admin · Eniyan Tex Mart</title>'
            . '<link rel="icon" href="/favicon.ico?v=2"><link rel="stylesheet" href="/' . View::asset('assets/css/admin.css') . '"><script src="/' . View::asset('assets/js/admin.js') . '" defer></script></head>'
            . '<body class="admin' . ($nav ? '' : ' nonav') . '"><a class="skip" href="#main">Skip to content</a><header class="top">'
            . ($nav ? '<button type="button" class="iconbtn burger" data-menu aria-expanded="false" aria-controls="side" aria-label="Open menu">' . self::icon('menu') . '</button>' : '')
            . '<a class="brand" href="/admin/"><img src="/assets/brand/eniyan-mark-96.webp" alt="" width="34" height="34"><span>Eniyan Tex Mart<small>Admin</small></span></a>'
            . ($u ? '<form class="lookup" action="/admin/find" method="get" role="search">' . self::icon('search') . '<label class="sr" for="find">Find an order, product, SKU, barcode or tracking number</label><input id="find" name="q" type="search" placeholder="Search orders, products, customers…" autocomplete="off"></form>' : '')
            . '<div class="topact">' . ($canAdd ? '<a class="btn add" href="/admin/products/new">' . self::icon('plus') . '<span>Add product</span></a>' : '')
            . ($u ? '<a class="iconbtn" href="/" target="_blank" rel="noopener" title="View website">' . self::icon('eye') . '<span class="sr">View website</span></a>' : '')
            . ($alerts && Perm::can($u, 'system.view') ? '<a class="iconbtn bell" href="/admin/settings?tab=system#alerts" title="' . $alerts . ' alert' . ($alerts === 1 ? '' : 's') . '">' . self::icon('bell') . '<i>' . $alerts . '</i></a>' : '') . $who . '</div></header>'
            . ($nav ? '<div class="scrim" data-menu hidden></div><nav class="side" id="side" aria-label="Admin sections">' . $nav . '<div class="sidefoot"><div class="modes">' . $modes . '</div><a class="viewshop" href="/" target="_blank" rel="noopener">' . self::icon('eye') . '<span>View website</span></a></div></nav>' : '')
            . '<main id="main" class="main' . ($nav ? '' : ' solo') . '">' . self::crumbs($section, $title) . '<h1>' . View::e($title) . '</h1>' . $flash . $body . '</main>' . $dock . '</body></html>';
        return Response::html($html, 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    /** Home › list (with the filters you came from) › this page. */
    private static function crumbs(string $section, string $title): string
    {
        foreach (self::NAV as $area => $list) if (isset($list[$section]) && $section !== 'overview') {
            [$label, , $path] = $list[$section]; $path = explode('?', $path)[0]; $q = Session::get('last:' . $section);
            if ($label === $title && !$q) return '';
            return '<nav class="crumbs" aria-label="Breadcrumb"><a href="/admin/">Home</a> › <a href="/admin/' . $path . ($q ? '?' . View::e($q) : '') . '">' . View::e($label) . '</a>' . ($label === $title ? '' : ' › <span>' . View::e($title) . '</span>') . '</nav>';
        }
        return '';
    }

    /** Address of a list with the filters last used there. */
    public static function last(string $section, string $path): string { $q = Session::get('last:' . $section); return '/admin/' . $path . ($q ? '?' . $q : ''); }

    /** @param array<string,string> $tabs key => label */
    public static function tabs(string $base, array $tabs, string $cur, string $param = 'tab'): string
    {
        $h = '<nav class="tabs" aria-label="Sections">'; $sep = str_contains($base, '?') ? '&' : '?';
        foreach ($tabs as $k => $l) $h .= '<a href="' . self::e($base . $sep . $param . '=' . $k) . '"' . ($k === $cur ? ' aria-current="true"' : '') . '>' . self::e($l) . '</a>';
        return $h . '</nav>';
    }

    /** Period picker shared by every figure screen. @return array{0:string,1:string,2:string,3:string} [from, to, html, preset] */
    public static function period(Request $r, string $path, string $default = '30d', array $keep = []): array
    {
        $p = isset(\App\Metrics::PRESETS[$r->q('range')]) ? $r->q('range') : ($r->q('from') !== '' ? 'custom' : $default);
        [$from, $to] = \App\Metrics::range($p, $r->q('from'), $r->q('to')); $hid = '';
        foreach ($keep as $k => $v) $hid .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '">';
        $h = '<form class="filters period" method="get" action="' . self::e($path) . '">' . $hid . self::select('range', 'Period', \App\Metrics::PRESETS, $p) . self::input('from', 'From', $p === 'custom' ? $r->q('from') : self::ist($from, 'Y-m-d'), 'date') . self::input('to', 'To', $p === 'custom' ? $r->q('to') : self::ist(gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') - 1), 'Y-m-d'), 'date') . '<button class="btn sm">Show</button></form>';
        return [$from, $to, $h, $p];
    }

    public static function age(string $utc): string { $m = max(0, intdiv(time() - strtotime($utc . ' UTC'), 60)); return $m < 60 ? "$m min" : ($m < 2880 ? intdiv($m, 60) . ' h' : intdiv($m, 1440) . ' days'); }

    public static function stamp(): string { return '<p class="stamp">Figures as of ' . self::ist(gmdate('Y-m-d H:i:s'), 'd M Y, H:i:s') . ' IST. Reload to refresh.</p>'; }

    /** Bars with the same numbers in a table underneath. @param array<int,array{0:string,1:int,2:string}> $rows label, value, shown text */
    public static function bars(string $caption, array $rows, string $col = 'Value'): string
    {
        if (!$rows) return '<p class="empty">No sales in this period.</p>';
        $max = max(1, ...array_column($rows, 1)); $h = '<table class="bars"><caption>' . self::e($caption) . '</caption><thead><tr><th scope="col">' . 'Name' . '</th><th scope="col">' . self::e($col) . '</th></tr></thead><tbody>';
        foreach ($rows as [$l, $v, $t]) $h .= '<tr><th scope="row">' . self::e($l) . '</th><td><span class="bar" style="--w:' . round(100 * max(0, $v) / $max, 1) . '%"></span><b>' . self::e($t) . '</b></td></tr>';
        return $h . '</tbody></table>';
    }

    /** Daily columns as an SVG plus a table for screen readers and checking. @param array<int,array{d:string,net:int,orders:int}> $days */
    public static function trend(array $days): string
    {
        if (!array_sum(array_column($days, 'orders'))) return '<p class="empty">No confirmed orders in this period.</p>';
        $n = count($days); $W = 900; $H = 220; $B = 26; $L = 64; $max = max(1, ...array_column($days, 'net')); $pow = 10 ** max(0, strlen((string) intdiv($max, 100)) - 1) * 100; $top = (int) (ceil($max / $pow) * $pow); $bw = ($W - $L) / $n; $g = '';
        foreach ([0, .5, 1] as $f) { $y = $H - $B - ($H - $B - 12) * $f; $g .= "<line x1=\"$L\" x2=\"$W\" y1=\"$y\" y2=\"$y\" class=\"grid\"/><text x=\"" . ($L - 8) . "\" y=\"" . ($y + 4) . '" text-anchor="end">' . self::e(Money::format((int) ($top * $f))) . '</text>'; }
        $every = max(1, (int) ceil($n / 8));
        foreach ($days as $i => $d) {
            $h = ($H - $B - 12) * max(0, $d['net']) / $top; $x = $L + $i * $bw;
            $g .= '<rect class="col" x="' . round($x + $bw * .14, 1) . '" y="' . round($H - $B - $h, 1) . '" width="' . round($bw * .72, 1) . '" height="' . round($h, 1) . '" rx="2"><title>' . self::e(gmdate('j M', strtotime($d['d'])) . ': ' . Money::format($d['net']) . ', ' . $d['orders'] . ' orders') . '</title></rect>';
            if ($i % $every === 0) $g .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 8) . '" text-anchor="middle">' . gmdate('j M', strtotime($d['d'])) . '</text>';
        }
        $t = self::table(array_reverse($days), ['Day' => fn ($d) => gmdate('j M Y', strtotime($d['d'])), 'Orders' => 'orders', 'Net sales' => fn ($d) => Money::format($d['net'])]);
        return '<div class="trendbox"><svg class="trend" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Net merchandise sales per day">' . $g . '</svg></div><details><summary>Same figures as a table</summary>' . $t . '</details>';
    }

    public static function e(mixed $v): string { return View::e($v); }
    public static function m(?int $p): string { return $p === null ? '—' : Money::format($p); }
    public static function csrf(): string { return Security::csrfField(); }

    public static function ist(?string $utc, string $fmt = 'd M Y, H:i'): string
    {
        if (!$utc) return '—';
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format($fmt);
    }

    /** @param array<int,array> $rows @param array<string,string|callable> $cols */
    public static function table(array $rows, array $cols, string $empty = 'Nothing here yet.'): string
    {
        if (!$rows) return '<p class="empty">' . self::e($empty) . '</p>';
        $h = '<div class="tbl"><table class="grid"><thead><tr>';
        foreach (array_keys($cols) as $k) $h .= '<th scope="col">' . self::e($k) . '</th>';
        $h .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr>';
            foreach ($cols as $k => $c) $h .= '<td data-l="' . self::e($k) . '">' . ($c instanceof \Closure ? $c($r) : self::e($r[$c] ?? '')) . '</td>';
            $h .= '</tr>';
        }
        return $h . '</tbody></table></div>';
    }

    public static function input(string $name, string $label, mixed $value = '', string $type = 'text', string $attrs = ''): string
    {
        $id = 'a-' . preg_replace('/\W/', '-', $name);
        if ($type === 'textarea') return '<label class="f" for="' . $id . '"><span>' . self::e($label) . '</span><textarea id="' . $id . '" name="' . self::e($name) . '" ' . $attrs . '>' . self::e($value) . '</textarea></label>';
        if ($type === 'checkbox') return '<label class="f chk" for="' . $id . '"><input type="checkbox" id="' . $id . '" name="' . self::e($name) . '" value="1"' . ($value ? ' checked' : '') . ' ' . $attrs . '><span>' . self::e($label) . '</span></label>';
        return '<label class="f" for="' . $id . '"><span>' . self::e($label) . '</span><input id="' . $id . '" type="' . $type . '" name="' . self::e($name) . '" value="' . self::e($value) . '" ' . $attrs . '></label>';
    }

    /** @param array<string,string> $opts */
    public static function select(string $name, string $label, array $opts, string $value = '', string $attrs = ''): string
    {
        $id = 'a-' . preg_replace('/\W/', '-', $name);
        $o = '';
        foreach ($opts as $k => $v) $o .= '<option value="' . self::e($k) . '"' . ((string) $k === $value ? ' selected' : '') . '>' . self::e($v) . '</option>';
        return '<label class="f" for="' . $id . '"><span>' . self::e($label) . '</span><select id="' . $id . '" name="' . self::e($name) . '" ' . $attrs . '>' . $o . '</select></label>';
    }

    /** One-button POST form (with optional reason field). */
    public static function button(string $action, string $label, array $hidden = [], string $cls = '', bool $reason = false, string $confirm = ''): string
    {
        $h = '<form method="post" action="' . self::e($action) . '" class="inline"' . ($confirm ? ' data-confirm="' . self::e($confirm) . '"' : '') . '>' . self::csrf();
        foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '">';
        if ($reason) $h .= '<input name="reason" placeholder="Reason (required)" required maxlength="200" aria-label="Reason">';
        return $h . '<button class="btn sm ' . self::e($cls) . '">' . self::e($label) . '</button></form>';
    }

    public static function pill(string $s): string { return '<span class="pill p-' . self::e($s) . '">' . self::e(preg_replace(['/^cod\b/', '/^rto\b/'], ['COD', 'RTO'], str_replace('_', ' ', $s))) . '</span>'; }

    public static function card(string $label, string $value, string $sub = '', string $href = ''): string
    {
        $in = '<span class="lbl">' . self::e($label) . '</span><b>' . $value . '</b>' . ($sub ? '<small>' . $sub . '</small>' : '');
        return $href ? '<a class="card" href="' . self::e($href) . '">' . $in . '</a>' : '<div class="card">' . $in . '</div>';
    }

    public static function pager(int $total, int $page, int $per, string $base): string
    {
        $pages = max(1, (int) ceil($total / $per));
        if ($pages === 1) return '';
        $sep = str_contains($base, '?') ? '&' : '?';
        $h = '<nav class="pager" aria-label="Pages">';
        if ($page > 1) $h .= '<a href="' . self::e($base . $sep . 'page=' . ($page - 1)) . '">← Previous</a>';
        $h .= '<span>Page ' . $page . ' of ' . $pages . '</span>';
        if ($page < $pages) $h .= '<a href="' . self::e($base . $sep . 'page=' . ($page + 1)) . '">Next →</a>';
        return $h . '</nav>';
    }

    public static function notes(string $type, int|string $id, bool $canAdd): string
    {
        $rows = Db::all('SELECT n.*, s.name FROM notes n JOIN staff_users s ON s.id=n.staff_id WHERE target_type=? AND target_id=? ORDER BY n.id DESC', [$type, $id]);
        $h = '<section class="panel"><h2>Internal notes</h2>';
        foreach ($rows as $n) $h .= '<div class="noteline"><small>' . self::e($n['name']) . ' · ' . self::ist($n['created_at']) . '</small><p>' . nl2br(self::e($n['body'])) . '</p></div>';
        if (!$rows) $h .= '<p class="empty">No notes yet.</p>';
        if ($canAdd) $h .= '<form method="post" action="/admin/notes" class="stack">' . self::csrf() . '<input type="hidden" name="type" value="' . self::e($type) . '"><input type="hidden" name="id" value="' . self::e($id) . '">'
            . self::input('body', 'Add a note (customers never see this)', '', 'textarea', 'required maxlength="2000" rows="2"') . '<button class="btn sm">Add note</button></form>';
        return $h . '</section>';
    }

    /** Rupees field value from paise. */
    public static function rupees(?int $p): string { return $p === null ? '' : Money::plain($p); }

    public static function back(string $to, string $msg, string $type = 'ok'): Response
    {
        Session::flash($msg, $type);
        return Response::redirect($to);
    }
}
