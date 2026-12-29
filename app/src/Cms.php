<?php
declare(strict_types=1);
namespace App;

/* Editable pages: information pages, services & packages, blog posts and FAQs. Text uses the same safe formatting as policies (no raw HTML).
   Every save keeps a revision; a changed web address leaves a permanent redirect behind. */
final class Cms
{
    public const KINDS = ['page' => ['Page', 'page/'], 'service' => ['Service or package', 'services/'], 'post' => ['Blog post', 'blog/'], 'faq' => ['Question & answer', 'faq#']];

    public static function live(string $kind, int $limit = 200): array { return array_map([self::class, 'row'], Db::all("SELECT * FROM cms_pages WHERE kind=? AND status='published' ORDER BY " . ($kind === 'post' ? 'published_at DESC, id DESC' : 'sort, id') . ' LIMIT ' . $limit, [$kind])); }
    public static function one(string $kind, string $slug): ?array { $r = Db::one("SELECT * FROM cms_pages WHERE kind=? AND slug=? AND status='published'", [$kind, $slug]); return $r ? self::row($r) : null; }
    public static function row(array $r): array { $r['data'] = json_decode((string) $r['data'], true) ?: []; return $r; }
    public static function url(array $r): string { return self::KINDS[$r['kind']][1] . $r['slug']; }

    public static function save(?int $id, array $f, int $staffId): int
    {
        return Db::tx(function () use ($id, $f, $staffId) {
            $old = $id ? Db::one('SELECT * FROM cms_pages WHERE id=? FOR UPDATE', [$id]) : null;
            if (Db::val('SELECT 1 FROM cms_pages WHERE kind=? AND slug=? AND id<>?', [$f['kind'], $f['slug'], (int) $id])) throw new \DomainException('Another page already uses that web address.');
            if (Db::val('SELECT 1 FROM redirects WHERE from_path=?', ['/' . self::KINDS[$f['kind']][1] . $f['slug']])) Db::run('DELETE FROM redirects WHERE from_path=?', ['/' . self::KINDS[$f['kind']][1] . $f['slug']]);
            if ($old) {
                self::revision('page', (string) $id, $old, $staffId);
                if ($old['slug'] !== $f['slug'] && $old['published_at'] && $f['kind'] !== 'faq') Db::run('INSERT INTO redirects (from_path, to_path) VALUES (?,?) ON DUPLICATE KEY UPDATE to_path=VALUES(to_path)', ['/' . self::url($old), '/' . self::KINDS[$f['kind']][1] . $f['slug']]);
                Db::update('cms_pages', $f, 'id=?', [$id]);
            } else $id = Db::insert('cms_pages', $f);
            Audit::log('cms.save', 'page', $id, ['slug' => $f['slug'], 'status' => $f['status']]);
            return $id;
        });
    }

    public static function revision(string $type, string $id, array $snapshot, ?int $staffId): void
    {
        Db::insert('cms_revisions', ['target_type' => $type, 'target_id' => $id, 'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE), 'staff_id' => $staffId]);
        $keep = Db::val('SELECT id FROM cms_revisions WHERE target_type=? AND target_id=? ORDER BY id DESC LIMIT 1 OFFSET 20', [$type, $id]);
        if ($keep) Db::run('DELETE FROM cms_revisions WHERE target_type=? AND target_id=? AND id<=?', [$type, $id, $keep]);
    }

    public static function restore(int $rev, int $staffId): array
    {
        $r = Db::one('SELECT * FROM cms_revisions WHERE id=?', [$rev]) ?? throw HttpException::notFound(); $d = json_decode($r['snapshot'], true);
        if ($r['target_type'] === 'page') self::save((int) $r['target_id'], array_intersect_key($d, array_flip(['kind', 'slug', 'title', 'excerpt', 'body', 'data', 'img', 'img_alt', 'seo_title', 'seo_desc', 'sort'])) + ['status' => 'draft'], $staffId); // restored text is checked before it goes live again
        else Content::set($r['target_id'], $d, $staffId);
        Audit::log('cms.restore', $r['target_type'], $r['target_id'], ['revision' => $rev]);
        return $r;
    }

    /* ---------------- public pages ---------------- */

    private static function hero(string $h1, string $text, array $crumbs): string
    {
        $c = '<a href="/">Home</a>'; foreach ($crumbs as [$l, $u]) $c .= '<span aria-hidden="true">/</span>' . ($u ? '<a href="' . View::e($u) . '">' . View::e($l) . '</a>' : '<span>' . View::e($l) . '</span>');
        return '<div class="page-hero"><div class="wrap"><nav class="crumbs" aria-label="Breadcrumb">' . $c . '</nav><h1>' . View::e($h1) . '</h1>' . ($text ? '<p>' . View::e($text) . '</p>' : '') . '</div></div>';
    }

    private static function crumbLd(array $c): array { return Storefront::crumbLd(array_merge([['Home', '']], $c)); }

    private static function tiers(array $d): string
    {
        $o = '';
        foreach ($d['tiers'] ?? [] as $t) $o .= '<article class="tier"><h3>' . View::e($t['name'] ?? '') . '</h3>' . (($t['price_paise'] ?? null) ? '<div class="pd-price"><b>' . Money::format((int) $t['price_paise']) . '</b>' . (!empty($t['unit']) ? '<small>' . View::e($t['unit']) . '</small>' : '') . '</div>' : '<p class="muted">Price on enquiry</p>')
            . '<ul class="checks">' . implode('', array_map(fn ($x) => '<li>' . View::e($x) . '</li>', $t['includes'] ?? [])) . '</ul></article>';
        return $o ? '<div class="tiers">' . $o . '</div>' : '';
    }

    public static function servicesPage(): string
    {
        $cards = '';
        foreach (self::live('service') as $s) $cards .= '<a class="svc" href="' . self::url($s) . '">' . ($s['img'] ? View::pic($s['img'], $s['img_alt'], '(max-width:640px) 100vw, 400px') : '') . '<span><b>' . View::e($s['title']) . '</b><small>' . View::e($s['excerpt']) . '</small><span class="link">See details ' . Storefront::icon('arrow') . '</span></span></a>';
        return Storefront::layout(['key' => 'services', 'title' => 'Services & Packages | ' . Storefront::NAME . ', Rasipuram', 'desc' => 'Wedding and bulk orders, showroom help and packages from ' . Storefront::NAME . ', Rasipuram.', 'canonical' => 'services', 'csrf' => true,
            'extraHead' => self::css(), 'main' => self::hero('Services & packages', 'Help beyond the shelf: weddings, bulk orders and showroom services.', [['Services & packages', '']]) . '<section><div class="wrap"><div class="svcs">' . ($cards ?: '<p class="muted">Service details are being added. Please ask us on WhatsApp.</p>') . '</div></div></section>',
            'ld' => [self::crumbLd([['Services & packages', 'services']])]]);
    }

    public static function css(): string { return '<link rel="stylesheet" href="' . View::asset('assets/css/shop.css') . '">'; }

    public static function page(array $r): string
    {
        $path = self::url($r); $svc = $r['kind'] === 'service'; $post = $r['kind'] === 'post';
        $crumbs = $svc ? [['Services & packages', 'services'], [$r['title'], '']] : ($post ? [['Blog', 'blog'], [$r['title'], '']] : [[$r['title'], '']]);
        $form = $svc ? '<aside class="panel"><h2>Ask about this</h2><form class="form" id="serviceForm" data-service="' . View::e($r['title']) . '" novalidate><div class="full"><label for="s-n">Your name</label><input class="field" id="s-n" name="name" required autocomplete="name"></div><div class="full"><label for="s-p">Mobile number</label><input class="field" id="s-p" name="phone" type="tel" inputmode="tel" required autocomplete="tel"></div>'
            . '<div class="full"><label for="s-m">What do you need?</label><textarea class="field" id="s-m" name="message" required>Service: ' . View::e($r['title']) . '. </textarea></div><input class="hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true"><div class="full"><button class="btn btn-wa btn-block" type="submit"><span>Send enquiry</span></button><div class="form-msg" role="status"></div></div></form></aside>' : '';
        $body = ($r['img'] ? '<div class="cms-img">' . View::pic($r['img'], $r['img_alt'], '(max-width:860px) 100vw, 820px', 'fetchpriority="high"') . '</div>' : '') . '<div class="prose">' . Markup::safe((string) $r['body']) . '</div>' . self::tiers($r['data']);
        $desc = $r['seo_desc'] ?: ($r['excerpt'] ?: mb_substr(trim(strip_tags(Markup::safe((string) $r['body']))), 0, 155));
        $ld = [self::crumbLd($svc ? [['Services & packages', 'services'], [$r['title'], $path]] : ($post ? [['Blog', 'blog'], [$r['title'], $path]] : [[$r['title'], $path]]))];
        if ($post) $ld[] = array_filter(['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => mb_substr($r['title'], 0, 110), 'description' => $desc, 'datePublished' => gmdate('c', strtotime($r['published_at'] . ' UTC')), 'dateModified' => gmdate('c', strtotime($r['updated_at'] . ' UTC')), 'image' => $r['img'] ? [Storefront::url('assets/img/' . $r['img'])] : null,
            'author' => ['@type' => 'Organization', 'name' => Storefront::NAME, 'url' => Storefront::url()], 'publisher' => ['@id' => Storefront::url('#store')], 'mainEntityOfPage' => Storefront::url($path)]);
        return Storefront::layout(['key' => $svc ? 'services' : 'page', 'title' => $r['seo_title'] ?: $r['title'] . ' | ' . Storefront::NAME, 'desc' => $desc, 'canonical' => $path, 'image' => $r['img'] ? 'assets/img/' . $r['img'] : 'assets/og/eniyan-share.jpg', 'csrf' => $svc, 'extraHead' => self::css(), 'ld' => $ld, 'lcp' => $r['img'] ?: null, 'lcpSizes' => '(max-width:860px) 100vw, 820px',
            'main' => self::hero($r['title'], $post ? gmdate('j F Y', strtotime($r['published_at'] . ' UTC') + 19800) : $r['excerpt'], $crumbs) . '<section><div class="wrap ' . ($form ? 'flow-grid' : 'cms-one') . '"><div>' . $body . '</div>' . $form . '</div></section>']);
    }

    public static function blog(): string
    {
        $h = ''; foreach (self::live('post', 60) as $p) $h .= '<a class="svc" href="' . self::url($p) . '">' . ($p['img'] ? View::pic($p['img'], $p['img_alt'], '(max-width:640px) 100vw, 400px') : '') . '<span><small>' . gmdate('j M Y', strtotime($p['published_at'] . ' UTC') + 19800) . '</small><b>' . View::e($p['title']) . '</b><small>' . View::e($p['excerpt']) . '</small></span></a>';
        return Storefront::layout(['key' => 'blog', 'title' => 'Blog | ' . Storefront::NAME, 'desc' => 'Saree care, draping and collection notes from ' . Storefront::NAME . ', Rasipuram.', 'canonical' => 'blog', 'noindex' => $h === '', 'extraHead' => self::css(),
            'main' => self::hero('Blog', 'Notes from the showroom.', [['Blog', '']]) . '<section><div class="wrap"><div class="svcs">' . ($h ?: '<p class="muted">No posts yet.</p>') . '</div></div></section>', 'ld' => [self::crumbLd([['Blog', 'blog']])]]);
    }

    public static function faq(): string
    {
        $q = self::live('faq'); $h = '';
        foreach ($q as $x) $h .= '<details class="faq" id="' . View::e($x['slug']) . '"><summary>' . View::e($x['title']) . '</summary><div class="prose">' . Markup::safe((string) $x['body']) . '</div></details>';
        return Storefront::layout(['key' => 'faq', 'title' => 'Questions & answers | ' . Storefront::NAME, 'desc' => 'Ordering, delivery, returns and showroom questions answered by ' . Storefront::NAME . '.', 'canonical' => 'faq', 'noindex' => !$q, 'extraHead' => self::css(),
            'main' => self::hero('Questions & answers', '', [['Questions & answers', '']]) . '<section><div class="wrap cms-one">' . ($h ?: '<p class="muted">Answers are being written. Please ask us on WhatsApp.</p>') . '</div></section>', 'ld' => [self::crumbLd([['Questions & answers', 'faq']])]]);
    }

    /** Address for an old path, if one was recorded. */
    public static function redirect(string $path): ?string { return Db::val('SELECT to_path FROM redirects WHERE from_path=?', [$path]); }
}
