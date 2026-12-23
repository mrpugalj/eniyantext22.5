<?php
declare(strict_types=1);
/* Products, variants, photos, CSV import, stock and barcode labels. A product is a draft, an enquiry item (shown, not sold online) or sold online; Catalog::missing decides what is still needed. */

use App\Admin\{Grid, Ui};
use App\{Audit, Barcode, Cart, Catalog, Csv, Db, Exporter, HttpException, Inventory, Media, Money, Perm, Pricing, Request, Response, Sales, Session, Storefront, View};
use App\Shipping\Packer;

function admin_touch_product(int $id): void { Db::run('UPDATE products SET updated_at=CURRENT_TIMESTAMP(0) + INTERVAL 1 SECOND WHERE id=?', [$id]); Catalog::flush(); }
/** Indian date-time field → UTC, or null. */
function admin_dt(string $v): ?string { $d = $v === '' ? false : DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v, new DateTimeZone('Asia/Kolkata')); return $d ? $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null; }
function admin_dt_field(?string $utc): string { return $utc ? Ui::ist($utc, 'Y-m-d\TH:i') : ''; }
function admin_product(int $id): array { return Db::one('SELECT * FROM products WHERE id=?', [$id]) ?? throw HttpException::notFound(); }

/** A new sellable variant with its stock row and internal barcode. */
function admin_variant_add(array $p, string $o1, string $o2, string $sku = ''): int
{
    if ($sku === '') { $n = (int) Db::val('SELECT COUNT(*) FROM variants WHERE product_id=?', [$p['id']]); $sku = $p['code'] . '-' . ($n || trim($o1 . $o2) !== '' ? $n + 1 : 'STD'); while (Db::val('SELECT 1 FROM variants WHERE sku=?', [$sku])) $sku = $p['code'] . '-' . (++$n + 1); }
    $id = Db::insert('variants', ['product_id' => $p['id'], 'sku' => $sku, 'option1' => mb_substr($o1 ?: 'Standard', 0, 64), 'option2' => mb_substr($o2, 0, 64), 'sort' => 1 + (int) Db::val('SELECT MAX(sort) FROM variants WHERE product_id=?', [$p['id']])]);
    Db::update('variants', ['barcode' => Barcode::forVariant($id)], 'id=?', [$id]); Db::insert('inventory', ['variant_id' => $id]);
    return $id;
}

function admin_price_change(int $variantId, ?int $old, ?int $new): void
{
    if ($old === $new) return;
    Db::run('UPDATE price_history SET ended_at=UTC_TIMESTAMP() WHERE variant_id=? AND ended_at IS NULL', [$variantId]);
    if ($new !== null) Db::insert('price_history', ['variant_id' => $variantId, 'price_paise' => $new, 'started_at' => Db::now()]);
    Db::update('variants', ['price_paise' => $new], 'id=?', [$variantId]);
}

/** Check and save the posted fields of one variant. Fields that were not posted keep their value. @param array<string,string> $f */
function admin_variant_save(array $v, array $f): void
{
    $sku = $v['sku']; $set = []; $int = fn (string $k, int $max) => trim($f[$k]) === '' ? null : (preg_match('/^\d{1,7}$/', trim($f[$k])) && (int) $f[$k] > 0 && (int) $f[$k] <= $max ? (int) $f[$k] : throw new DomainException("$sku: check “" . str_replace('_', ' ', $k) . '”.'));
    $rs = fn (string $k) => trim($f[$k]) === '' ? null : (Money::fromRupees($f[$k]) ?: throw new DomainException("$sku: prices must be amounts in rupees, like 1499 or 1499.50."));
    foreach (['option1' => 'Standard', 'option2' => ''] as $k => $d) if (isset($f[$k])) $set[$k] = mb_substr(trim($f[$k]) ?: $d, 0, 64);
    if (Db::val('SELECT 1 FROM variants WHERE product_id=? AND option1=? AND option2=? AND id<>?', [$v['product_id'], $set['option1'] ?? $v['option1'], $set['option2'] ?? $v['option2'], $v['id']])) throw new DomainException("$sku: another variant already has these options.");
    foreach (['weight_g' => 50000, 'length_mm' => 2000, 'width_mm' => 2000, 'height_mm' => 2000, 'max_per_order' => 999] as $k => $max) if (isset($f[$k])) $set[$k] = $int($k, $max);
    foreach (['mrp' => 'mrp_paise', 'cost' => 'cost_paise', 'sale_price' => 'sale_price_paise', 'compare_at' => 'compare_at_paise'] as $k => $c) if (isset($f[$k])) $set[$c] = $rs($k);
    foreach (['free_shipping', 'cod_allowed'] as $k) if (isset($f[$k])) $set[$k] = $f[$k] === '' ? null : (int) ($f[$k] === '1');
    foreach (['sale_starts_at', 'sale_ends_at'] as $k) if (isset($f[$k])) $set[$k] = admin_dt($f[$k]);
    if (isset($f['media_file'])) $set['media_file'] = $f['media_file'] !== '' && Db::val('SELECT 1 FROM product_media WHERE product_id=? AND file=?', [$v['product_id'], $f['media_file']]) ? $f['media_file'] : null;
    if (isset($f['sort'])) $set['sort'] = (int) $f['sort']; if (isset($f['active'])) $set['active'] = $f['active'] === '1' ? 1 : 0;
    if (isset($f['barcode'])) {
        $b = trim($f['barcode']); $set['barcode'] = $b === '' ? null : $b;
        if ($b !== '' && !Barcode::valid($b)) throw new DomainException("$sku: a barcode has 1 to 32 plain characters.");
        if ($b !== '' && Db::val('SELECT 1 FROM variants WHERE id<>? AND (barcode=? OR sku=?)', [$v['id'], $b, $b])) throw new DomainException("$sku: the barcode $b is already used by another item.");
    }
    $price = isset($f['price']) ? $rs('price') : ($v['price_paise'] === null ? null : (int) $v['price_paise']); $x = $set + $v;
    if ($x['mrp_paise'] && $price && $price > (int) $x['mrp_paise']) throw new DomainException("$sku: the selling price cannot be above the MRP.");
    if ($x['sale_price_paise'] && (!$price || (int) $x['sale_price_paise'] >= $price)) throw new DomainException("$sku: the special price must be lower than the normal price.");
    if ($x['sale_starts_at'] && $x['sale_ends_at'] && $x['sale_ends_at'] <= $x['sale_starts_at']) throw new DomainException("$sku: the special price must end after it starts.");
    if ($x['compare_at_paise'] !== null && $price === null) throw new DomainException('Set a selling price before a “was” price.');
    if (isset($set['compare_at_paise']) && (int) $set['compare_at_paise'] !== (int) $v['compare_at_paise'] && ($e = Pricing::compareAtProblem((int) $set['compare_at_paise'], (int) $price, Db::all('SELECT * FROM price_history WHERE variant_id=?', [$v['id']]), Db::now()))) throw new DomainException($e);
    Db::tx(function () use ($v, $set, $price) { admin_price_change((int) $v['id'], $v['price_paise'] === null ? null : (int) $v['price_paise'], $price); if ($set) Db::update('variants', $set, 'id=?', [$v['id']]); });
    if ($d = Audit::diff($v, $set + ['price_paise' => $price])) Audit::log('variant.update', 'product', $v['code'], ['sku' => $sku] + $d);
}

/** One product as a photo card (products list and the dashboard slider). */
function admin_product_card(array $p, bool $pick = true): string
{
    $state = Catalog::state($p); $go = '/admin/products/' . $p['id']; $avail = $p['avail'] ?? null; $miss = $p['miss']['sell'] ?? [];
    $price = ($p['price'] ?? null) === null ? '<span class="warnc">Add price</span>' : Ui::m((int) $p['price']) . (($p['price_to'] ?? 0) > $p['price'] ? '+' : '');
    $stock = $avail === null ? '' : ((int) $avail > 0 ? '<span class="instock">' . (int) $avail . ' in stock</span>' : '<span class="nostock">Out of stock</span>');
    return '<article class="pcard-a">' . ($pick ? '<input class="pick" type="checkbox" name="ids[]" value="' . $p['id'] . '" form="bulk" aria-label="Tick ' . Ui::e($p['code']) . '">' : '')
        . '<a class="pimg" href="' . $go . '">' . (!empty($p['pic']) ? View::pic($p['pic'], '', '220px') : '<span class="nopic">' . Ui::icon('image') . 'No photo yet</span>') . '<span class="pstate">' . Ui::pill($state) . '</span></a>'
        . '<div class="pbody"><small class="pcode">' . Ui::e($p['code']) . (isset($p['cat']) ? ' · ' . Ui::e($p['cat']) : '') . '</small><a class="pname" href="' . $go . '">' . Ui::e($p['name']) . '</a>'
        . '<div class="pmeta"><b>' . $price . '</b>' . $stock . '</div>'
        . ($miss ? '<small class="ptodo" title="' . Ui::e(implode(', ', $miss)) . '">' . count($miss) . ' thing' . (count($miss) === 1 ? '' : 's') . ' to finish</small>' : '<small class="pready">✓ Ready to sell online</small>')
        . '<div class="pacts"><a class="btn sm" href="' . $go . '">Edit</a>' . ($p['status'] === 'published' ? '<a class="btn sm ghost" href="/product/' . Ui::e($p['slug']) . '" target="_blank" rel="noopener">View</a>' : '<a class="btn sm ghost" href="' . $go . '/preview" target="_blank" rel="noopener">Preview</a>') . '</div></div></article>';
}

/* ------------------------------ list and bulk changes ------------------------------ */
const ADMIN_PRODUCT_TABS = ['' => 'All', 'published' => 'Sold online', 'enquiry' => 'Enquiry only', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'archived' => 'Archived'];
const ADMIN_PRODUCT_BULK = ['publish' => ['Publish', 'products.publish'], 'draft' => ['Back to draft', 'products.publish'], 'archive' => ['Archive', 'products.publish'], 'sell' => ['Sell online', 'products.publish'], 'enquiry' => ['Enquiry only', 'products.publish'], 'free_on' => ['Free delivery on', 'products.edit'], 'free_off' => ['Free delivery off', 'products.edit'], 'cod_on' => ['Cash on delivery on', 'products.edit'], 'cod_off' => ['Cash on delivery off', 'products.edit'], 'new_on' => ['Mark as new arrival', 'products.edit'], 'new_off' => ['Remove new arrival mark', 'products.edit']];

$router->get('/admin/products', function (Request $r) {
    $u = Ui::staff('products.view'); $st = isset(ADMIN_PRODUCT_TABS[$r->q('state')]) ? $r->q('state') : ''; $w = []; $a = [];
    if ($r->q('online') !== '' && $st === '') $st = $r->q('online') === '1' ? 'published' : 'enquiry';
    match ($st) { '' => $w[] = "p.status<>'archived'", 'published' => $w[] = "p.status='published' AND p.listing_verified=1", 'enquiry' => $w[] = "p.status='published' AND p.listing_verified=0", default => ($w[] = 'p.status=?') && ($a[] = $st) };
    if (($q = $r->q('q')) !== '') { $w[] = '(p.code LIKE ? OR p.name LIKE ? OR EXISTS (SELECT 1 FROM variants x WHERE x.product_id=p.id AND (x.sku=? OR x.barcode=?)))'; array_push($a, Grid::like($q), Grid::like($q), $q, $q); }
    if ($r->q('cat') !== '') { $w[] = 'p.category_id=?'; $a[] = (int) $r->q('cat'); } if ($r->q('sold') === '0') $w[] = 'COALESCE(s.net,0)=0'; elseif ($r->q('sold') === '1') $w[] = 's.net > 0'; if ($r->q('new') === '1') $w[] = 'p.is_new=1';
    $cats = ['' => 'Any']; foreach (Db::all('SELECT id, name FROM categories ORDER BY sort') as $c) $cats[$c['id']] = $c['name']; $bulk = '';
    foreach (ADMIN_PRODUCT_BULK as $k => [$l, $p]) if (Perm::can($u, $p)) $bulk .= "<option value=\"$k\">$l</option>";
    $g = Grid::render($r, ['screen' => 'products', 'path' => '/admin/products', 'reset' => 'state=' . $st, 'id' => 'p.id', 'sort' => 'sort', 'where' => $w, 'args' => $a, 'empty' => 'No products match.', 'select' => 'p.*, c.name cat, COALESCE(s.net,0) net, s.last_sale, x.price, x.price_to, x.avail, x.n variants_n',
        'from' => "products p JOIN categories c ON c.id=p.category_id LEFT JOIN (SELECT v.product_id, MIN(IF(v.active=1,v.price_paise,NULL)) price, MAX(IF(v.active=1,v.price_paise,NULL)) price_to, SUM(i.on_hand-i.reserved) avail, COUNT(*) n FROM variants v JOIN inventory i ON i.variant_id=v.id GROUP BY v.product_id) x ON x.product_id=p.id LEFT JOIN (SELECT oi.product_id, SUM(" . Sales::KEPT . ") net, MAX(o.confirmed_at) last_sale FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.kind='sale' AND o.confirmed_at IS NOT NULL GROUP BY oi.product_id) s ON s.product_id=p.id",
        'prep' => function (array $rows) {
            if (!$rows) return $rows; $in = implode(',', array_map('intval', array_column($rows, 'id'))); $v = $m = [];
            foreach (Db::all("SELECT * FROM variants WHERE active=1 AND product_id IN ($in)") as $x) $v[$x['product_id']][] = $x; foreach (Db::all("SELECT product_id, COUNT(*) n, MIN(sort) s FROM product_media WHERE product_id IN ($in) GROUP BY product_id") as $x) $m[$x['product_id']] = (int) $x['n'];
            $pic = []; foreach (Db::all("SELECT product_id, file FROM product_media WHERE product_id IN ($in) ORDER BY sort, id") as $x) $pic[$x['product_id']] ??= $x['file'];
            foreach ($rows as &$p) { $p['miss'] = Catalog::missing($p, $v[$p['id']] ?? [], $m[$p['id']] ?? 0); $p['pic'] = $pic[$p['id']] ?? null; } return $rows;
        },
        'card' => fn ($p) => admin_product_card($p),
        'filters' => Grid::filters($r, '/admin/products', ['q' => ['Code, name, SKU or barcode', 'search'], 'cat' => ['Category', $cats], 'sold' => ['Sales', ['' => 'Any', '1' => 'Has sold', '0' => 'Never sold']]], ['state' => $st]),
        'bulk' => $bulk ? '<form id="bulk" method="post" action="/admin/products/bulk" class="row wrap bulkbar">' . Ui::csrf() . '<label class="f"><span>With the ticked products</span><select name="action">' . $bulk . '</select></label><button class="btn sm">Check first…</button></form>' : '',
        'cols' => ['pick' => ['l' => '', 'th' => '<input type="checkbox" data-all="ids[]" aria-label="Tick all products on this page">', 'h' => fn ($p) => '<input type="checkbox" name="ids[]" value="' . $p['id'] . '" form="bulk" aria-label="Tick ' . Ui::e($p['code']) . '">'],
            'photo' => ['l' => 'Photo', 'h' => fn ($p) => '<a class="thumb" href="/admin/products/' . $p['id'] . '" tabindex="-1" aria-hidden="true">' . ($p['pic'] ? View::pic($p['pic'], '', '64px') : '<span class="nopic">No photo</span>') . '</a>'],
            'code' => ['l' => 'Code', 's' => 'p.code', 'h' => fn ($p) => '<a href="/admin/products/' . $p['id'] . '">' . Ui::e($p['code']) . '</a>'], 'name' => ['l' => 'Name', 's' => 'p.name', 'h' => fn ($p) => '<a class="pname" href="/admin/products/' . $p['id'] . '">' . Ui::e($p['name']) . '</a>'], 'cat' => ['l' => 'Category', 's' => 'c.name', 'h' => 'cat'], 'state' => ['l' => 'State', 's' => 'p.status', 'h' => fn ($p) => Ui::pill(Catalog::state($p)) . ($p['publish_at'] ? '<br><small>' . Ui::ist($p['publish_at'], 'd M, H:i') . '</small>' : '')],
            'price' => ['l' => 'Price', 'n' => 1, 's' => 'x.price', 'h' => fn ($p) => $p['price'] === null ? '—' : Ui::m((int) $p['price']) . ($p['price_to'] > $p['price'] ? '+' : '')], 'avail' => ['l' => 'Available', 'n' => 1, 's' => 'x.avail', 't' => 'SUM(x.avail)', 'h' => 'avail'], 'vars' => ['l' => 'Variants', 'n' => 1, 's' => 'x.n', 'off' => 1, 'h' => 'variants_n'], 'net' => ['l' => 'Pieces sold', 'n' => 1, 's' => 'net', 't' => 'SUM(s.net)', 'h' => 'net'], 'last' => ['l' => 'Last sale', 's' => 's.last_sale', 'off' => 1, 'h' => fn ($p) => Ui::ist($p['last_sale'], 'd M Y')],
            'miss' => ['l' => 'Needed to sell online', 'h' => fn ($p) => $p['miss']['sell'] ? '<span class="warnc">' . Ui::e(implode(', ', array_slice($p['miss']['sell'], 0, 4)) . (count($p['miss']['sell']) > 4 ? '…' : '')) . '</span>' : '✓ ready'], 'sort' => ['l' => 'Shop order', 'n' => 1, 'off' => 1, 's' => 'p.sort', 'h' => 'sort'], 'up' => ['l' => 'Changed', 's' => 'p.updated_at', 'off' => 1, 'h' => fn ($p) => Ui::ist($p['updated_at'])]]]);
    return Ui::page('products', 'Products', (Perm::can($u, 'products.edit') ? '<p class="row wrap pagebar"><a class="btn" href="/admin/products/new">' . Ui::icon('plus') . 'Add product</a><a class="btn ghost" href="/admin/content?tab=departments">' . Ui::icon('grid') . 'Categories</a><a class="btn ghost" href="/admin/products/import">' . Ui::icon('download') . 'Import from CSV</a></p>' : '') . Ui::tabs('/admin/products', ADMIN_PRODUCT_TABS, $st, 'state') . $g, $u);
});

function admin_product_skip(array $p, string $act): string
{
    $s = Catalog::state($p);
    return match ($act) {
        'publish' => $p['status'] === 'published' ? 'Already published' : (($m = Catalog::missing($p)) && $m[$p['listing_verified'] ? 'sell' : 'publish'] ? 'Needs: ' . implode(', ', $m[$p['listing_verified'] ? 'sell' : 'publish']) : ''),
        'draft' => $p['status'] === 'draft' ? 'Already a draft' : '', 'archive' => $p['status'] === 'archived' ? 'Already archived' : '', 'sell' => $p['listing_verified'] ? 'Already sold online' : (($m = Catalog::missing($p)['sell']) ? 'Needs: ' . implode(', ', $m) : ''), 'enquiry' => $p['listing_verified'] ? '' : 'Already enquiry only',
        'free_on' => $p['free_shipping'] ? 'Already on' : '', 'free_off' => $p['free_shipping'] ? '' : 'Already off', 'cod_on' => $p['cod_allowed'] ? 'Already on' : '', 'cod_off' => $p['cod_allowed'] ? '' : 'Already off', 'new_on' => $p['is_new'] ? 'Already marked' : '', 'new_off' => $p['is_new'] ? '' : 'Not marked', default => 'Unknown action' };
}
$router->post('/admin/products/bulk', function (Request $r) {
    $act = $r->p('action'); $u = Ui::act($r, ADMIN_PRODUCT_BULK[$act][1] ?? 'settings.edit'); $back = Ui::last('products', 'products'); $run = $r->p('go') === '1';
    $ids = array_slice(array_filter(array_map('intval', $r->arr('ids') ?: explode(',', $r->p('list')))), 0, 200); if (!$ids) return Ui::back($back, 'Tick at least one product first.', 'bad');
    $rows = Db::all('SELECT * FROM products WHERE id IN (' . implode(',', $ids) . ') ORDER BY code'); $go = [];
    foreach ($rows as &$p) { $p['skip'] = admin_product_skip($p, $act); if ($p['skip'] === '') $go[] = (int) $p['id']; } unset($p);
    if ($run) {
        $set = match ($act) { 'publish' => ['status' => 'published', 'publish_at' => null], 'draft' => ['status' => 'draft', 'publish_at' => null], 'archive' => ['status' => 'archived', 'publish_at' => null], 'sell' => ['listing_verified' => 1], 'enquiry' => ['listing_verified' => 0], 'free_on' => ['free_shipping' => 1], 'free_off' => ['free_shipping' => 0], 'cod_on' => ['cod_allowed' => 1], 'cod_off' => ['cod_allowed' => 0], 'new_on' => ['is_new' => 1], 'new_off' => ['is_new' => 0] };
        foreach ($go as $id) { Db::update('products', $set, 'id=?', [$id]); if ($act === 'publish') Db::run('UPDATE products SET published_at=COALESCE(published_at, UTC_TIMESTAMP()) WHERE id=?', [$id]); }
        Audit::log('product.bulk_' . $act, 'products', (string) count($go), ['codes' => array_column(array_filter($rows, fn ($p) => $p['skip'] === ''), 'code')]); Catalog::bump();
        return Ui::back($back, count($go) . ' products changed' . (count($rows) > count($go) ? ', ' . (count($rows) - count($go)) . ' skipped.' : '.'));
    }
    return Ui::page('products', ADMIN_PRODUCT_BULK[$act][0], '<section class="panel"><p><b>' . count($go) . '</b> of ' . count($rows) . ' products will change. Nothing has changed yet.</p>' . ($act === 'sell' ? '<p>Customers can pay for these items after this. Check prices, stock and GST first.</p>' : '') . ($go ? '<form method="post" action="/admin/products/bulk">' . Ui::csrf() . '<input type="hidden" name="go" value="1"><input type="hidden" name="action" value="' . Ui::e($act) . '"><input type="hidden" name="list" value="' . implode(',', $go) . '"><button class="btn">' . ADMIN_PRODUCT_BULK[$act][0] . ' (' . count($go) . ')</button></form>' : '') . '</section>'
        . Ui::table($rows, ['Code' => 'code', 'Name' => 'name', 'State' => fn ($p) => Ui::pill(Catalog::state($p)), 'What happens' => fn ($p) => $p['skip'] === '' ? '✓ Will change' : '<span class="warnc">Skipped: ' . Ui::e($p['skip']) . '</span>']), $u);
});

$router->get('/admin/products/new', function () {
    $u = Ui::staff('products.edit'); $cats = []; foreach (Catalog::categories() as $c) $cats[$c['id']] = $c['name'];
    // suggest the next free code in the shop's own pattern (ET-036 → ET-037)
    $next = '';
    if ($last = Db::val("SELECT code FROM products WHERE code REGEXP '^[A-Za-z]+-[0-9]+$' ORDER BY CAST(SUBSTRING_INDEX(code,'-',-1) AS UNSIGNED) DESC LIMIT 1")) {
        [$pre, $num] = explode('-', (string) $last); $n = (int) $num;
        do { $n++; $next = strtoupper($pre) . '-' . str_pad((string) $n, strlen($num), '0', STR_PAD_LEFT); } while (Db::val('SELECT 1 FROM products WHERE code=?', [$next]));
    }
    $steps = '<ol class="steps"><li class="on"><b>1</b>Basic details</li><li><b>2</b>Photos, price & description</li><li><b>3</b>Publish</li></ol>';
    $form = '<form method="post" action="/admin/products/new" class="panel stack">' . Ui::csrf()
        . '<div class="grid2">' . Ui::input('name', 'Product name', '', 'text', 'required maxlength="190" placeholder="e.g. Red Kanchipuram Silk Saree" autofocus')
        . Ui::input('code', 'Product code', $next, 'text', 'required pattern="[A-Za-z0-9-]{2,32}" placeholder="ET-037"') . '</div>'
        . (count($cats) ? Ui::select('category_id', 'Category', $cats) . '<p class="hint">Need a new category? <a href="/admin/content?tab=departments">Add it here</a>, then come back.</p>' : '<p class="note bad">Add a category first: <a href="/admin/content?tab=departments">Categories</a>.</p>')
        . '<div class="grid2">' . Ui::input('sizes', 'Sizes (optional)', '', 'text', 'placeholder="S, M, L, XL"') . Ui::input('colours', 'Colours (optional)', '', 'text', 'placeholder="Red, Green"') . '</div>'
        . '<p class="hint">Separate sizes and colours with commas. Leave both empty for a single item such as a saree.</p>'
        . '<div class="row"><button class="btn">Continue →</button><a class="btn ghost" href="/admin/products">Cancel</a></div></form>';
    $help = '<aside class="panel helpbox"><h2>How it works</h2><p>1. Give the product a name and pick its category.</p><p>2. On the next screen add <b>photos</b>, the <b>price</b>, a short <b>description</b> and the <b>stock</b>.</p><p>3. Press <b>Publish</b> and it appears on the website.</p><p class="hint">It stays a hidden draft until you publish it.</p></aside>';
    return Ui::page('products', 'Add a product', $steps . '<div class="formwrap">' . $form . $help . '</div>', $u);
});

/** Every size × colour that does not exist yet. */
function admin_matrix(array $p, string $a, string $b): int
{
    $l = fn (string $s) => array_slice(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim($x), 0, 64), explode(',', $s)), 'strlen')), 0, 30) ?: ['']; $n = 0;
    if (count($l($a)) * count($l($b)) > 150) throw new DomainException('That is more than 150 variants. Split the product.');
    foreach ($l($a) as $x) foreach ($l($b) as $y) if (($x !== '' || $y !== '') && !Db::val('SELECT 1 FROM variants WHERE product_id=? AND option1=? AND option2=?', [$p['id'], $x ?: 'Standard', $y])) { admin_variant_add($p, $x, $y); $n++; }
    return $n;
}

$router->post('/admin/products/new', function (Request $r) {
    Ui::act($r, 'products.edit'); $code = strtoupper($r->p('code'));
    if (!preg_match('/^[A-Z0-9-]{2,32}$/', $code) || $r->p('name') === '') return Ui::back('/admin/products/new', 'Enter a code (letters, numbers, dashes) and a name.', 'bad');
    if (Db::val('SELECT 1 FROM products WHERE code=? OR slug=?', [$code, strtolower($code)])) return Ui::back('/admin/products/new', 'That code is already used.', 'bad');
    try { $id = Db::tx(function () use ($r, $code) {
        $id = Db::insert('products', ['code' => $code, 'slug' => strtolower($code), 'name' => mb_substr($r->p('name'), 0, 190), 'category_id' => $r->int('category_id'), 'status' => 'draft', 'sort' => 1 + (int) Db::val('SELECT MAX(sort) FROM products'), 'tax_class_id' => Db::val('SELECT id FROM tax_classes ORDER BY id LIMIT 1') ?: null]);
        if (!admin_matrix(admin_product($id), $r->p('sizes'), $r->p('colours'))) admin_variant_add(admin_product($id), '', ''); return $id;
    }); } catch (DomainException $e) { return Ui::back('/admin/products/new', $e->getMessage(), 'bad'); }
    Audit::log('product.create', 'product', $code);
    return Ui::back("/admin/products/$id", 'Draft created. Add photos, description, price, weight and stock, then publish.');
});

/* ------------------------------ product page ------------------------------ */

/** The everyday card at the top of a product: photos, then price, stock, weight and cash on delivery in one form, with what the customer pays. */
function admin_product_quick(array $p, array $vars, array $media, array $u, array $use, bool $full): string
{
    $id = (int) $p['id']; $go = "/admin/products/$id"; $edit = Perm::can($u, 'products.edit'); $one = count($vars) === 1 ? $vars[0] : null;
    $rs = fn ($v) => Ui::rupees($v === null ? null : (int) $v);
    // photos as cards, the first one is the main photo
    $cards = '';
    foreach ($media as $i => $x) $cards .= '<figure class="qpic">' . View::pic($x['file'], $x['alt'], '160px') . ($i === 0 ? '<span class="badge">Main photo</span>' : '')
        . ($edit ? '<form method="post" action="/admin/media/' . $x['id'] . '" class="qpic-x">' . Ui::csrf() . '<input type="hidden" name="alt" value="' . Ui::e($x['alt']) . '"><input type="hidden" name="sort" value="' . (int) $x['sort'] . '"><button class="iconx" name="do" value="delete" data-confirm="Remove this photo from the product?" title="Remove photo" aria-label="Remove photo">×</button></form>' : '') . '</figure>';
    if ($edit && !$full) $cards .= '<form method="post" enctype="multipart/form-data" action="' . $go . '/media" class="qpic drop">' . Ui::csrf() . '<input type="hidden" name="alt" value="' . Ui::e($p['name']) . '">'
        . '<label class="dropzone">' . Ui::icon('image') . '<b>Add photos</b><small>Tap to choose · JPG, PNG, WebP</small><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required data-autosubmit></label></form>';
    $photos = '<div class="qphotos">' . ($cards ?: '<p class="empty">No photos yet.</p>') . '</div>' . ($full ? '<p class="hint">Photo limit reached. Remove one to add another.</p>' : '');

    // price, stock, weight, COD
    $codFee = App\Settings::int('cod_fee_paise'); $codOn = App\Settings::bool('cod_enabled'); $canFee = Perm::can($u, 'shipping.rules'); $canStock = Perm::can($u, 'inventory.adjust');
    $dis = $edit ? '' : ' disabled'; $f = '';
    if ($one) {
        $f .= '<div class="qgrid">' . Ui::input('price', 'Selling price ₹', $rs($one['price_paise']), 'text', 'inputmode="decimal" placeholder="e.g. 2499" data-pay="price"' . $dis)
            . Ui::input('mrp', 'MRP ₹ (optional)', $rs($one['mrp_paise']), 'text', 'inputmode="decimal" placeholder="e.g. 2999"' . $dis)
            . Ui::input('stock', 'Pieces in stock', (string) (int) $one['on_hand'], 'number', 'min="0" max="99999"' . ($canStock ? '' : ' disabled'))
            . Ui::input('weight_g', 'Weight of one piece (grams)', $p['weight_g'], 'number', 'min="1" max="50000" placeholder="e.g. 650"' . $dis) . '</div>';
    } else {
        $f .= '<p class="note ok">This product has ' . count($vars) . ' sizes or colours. Set each price and stock in <a href="#sizes">Sizes, colours, prices and stock</a> below.</p>'
            . '<div class="qgrid">' . Ui::input('weight_g', 'Weight of one piece (grams)', $p['weight_g'], 'number', 'min="1" max="50000" placeholder="e.g. 650"' . $dis) . '</div>';
    }
    $f .= '<div class="qchecks">' . Ui::input('cod_allowed', 'Cash on delivery allowed', $p['cod_allowed'], 'checkbox', 'data-pay="cod"' . $dis) . Ui::input('free_shipping', 'Free delivery for this product', $p['free_shipping'], 'checkbox', 'data-pay="free"' . $dis) . '</div>';
    if ($canFee) $f .= '<fieldset class="shopwide"><legend>Cash on delivery for the whole shop</legend><input type="hidden" name="cod_shop" value="0">' . Ui::input('cod_shop', 'Offer cash on delivery in the shop', $codOn, 'checkbox', 'data-pay="codon"') . Ui::input('cod_fee', 'COD charge ₹ (added to the order when the customer picks cash on delivery)', $rs($codFee), 'text', 'inputmode="decimal" data-pay="fee"') . '</fieldset>';
    $price = $one && $one['price_paise'] !== null ? (int) $one['price_paise'] : 0;
    $pay = '<div class="paybox" data-paybox data-fee="' . $codFee . '" data-codon="' . ($codOn ? 1 : 0) . '"><h3>What the customer pays</h3><dl>'
        . '<dt>Product price</dt><dd data-out="price">' . ($price ? Ui::m($price) : '—') . '</dd>'
        . '<dt>Delivery</dt><dd data-out="ship">' . ($p['free_shipping'] ? 'Free' : 'By PIN code &amp; weight') . '</dd>'
        . '<dt>COD charge <small>(only if they pay cash on delivery)</small></dt><dd data-out="fee">' . ($codOn && $p['cod_allowed'] ? '+ ' . Ui::m($codFee) : 'Not offered') . '</dd>'
        . '<dt class="tot">Total with cash on delivery</dt><dd class="tot" data-out="total">' . ($price ? Ui::m($price + ($codOn && $p['cod_allowed'] ? $codFee : 0)) : '—') . '</dd></dl>'
        . '<p class="hint" data-out="note">' . ($codOn ? '' : 'Cash on delivery is switched off for the whole shop. ') . 'The delivery charge is added at checkout from <a href="/admin/shipping/rules">Delivery charges</a>.</p></div>';
    $form = '<form method="post" action="' . $go . '/quick" class="qform guard">' . Ui::csrf() . $f . ($edit ? '<div class="row"><button class="btn">Save price, stock &amp; delivery</button></div>' : '') . '</form>';
    return '<section class="panel quick"><div class="quick-photos"><h2>Photos</h2>' . $photos . '</div><div class="quick-main"><h2>Price, stock &amp; delivery</h2><div class="quick-cols">' . $form . $pay . '</div></div></section>';
}

$router->post('/admin/products/{id}/quick', function (Request $r, array $a) {
    $u = Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $id = (int) $p['id']; $go = "/admin/products/$id"; $done = [];
    $w = trim($r->p('weight_g')); if ($w !== '' && (!preg_match('/^\d{1,5}$/', $w) || (int) $w < 1 || (int) $w > 50000)) return Ui::back($go, 'Weight: a whole number of grams between 1 and 50000.', 'bad');
    $set = ['weight_g' => $w === '' ? null : (int) $w, 'cod_allowed' => $r->p('cod_allowed') ? 1 : 0, 'free_shipping' => $r->p('free_shipping') ? 1 : 0];
    $vars = Db::all('SELECT v.*, p.code, i.on_hand FROM variants v JOIN products p ON p.id=v.product_id LEFT JOIN inventory i ON i.variant_id=v.id WHERE v.product_id=?', [$id]);
    try {
        Db::tx(function () use ($id, $set, $vars, $r) {
            Db::update('products', $set, 'id=?', [$id]);
            if (count($vars) === 1 && isset($r->post['price'])) admin_variant_save($vars[0], ['price' => $r->p('price'), 'mrp' => $r->p('mrp')]);
        });
    } catch (DomainException $e) { return Ui::back($go, $e->getMessage() . ' Nothing was saved.', 'bad'); }
    if ($d = Audit::diff($p, $set)) Audit::log('product.update', 'product', $p['code'], $d);
    // stock: the number typed is the count on the shelf
    if (count($vars) === 1 && isset($r->post['stock']) && Perm::can($u, 'inventory.adjust')) {
        $n = trim($r->p('stock'));
        if (!preg_match('/^\d{1,5}$/', $n)) return Ui::back($go, 'Price and delivery saved. Stock: enter a whole number of pieces.', 'bad');
        if ((int) $n !== (int) $vars[0]['on_hand']) {
            try { Inventory::count((int) $vars[0]['id'], (int) $n, 'Set on the product page', (int) $u['id']); Audit::log('inventory.count', 'variant', (int) $vars[0]['id'], ['qty' => (int) $n], 'Set on the product page'); $done[] = "stock set to $n"; }
            catch (InvalidArgumentException $e) { return Ui::back($go, 'Price and delivery saved. Stock not changed: ' . $e->getMessage(), 'bad'); }
        }
    }
    // cash on delivery for the whole shop: on/off and the charge
    if (isset($r->post['cod_fee']) && Perm::can($u, 'shipping.rules')) {
        $want = []; if (Ui::rupees(App\Settings::int('cod_fee_paise')) !== trim($r->p('cod_fee'))) $want['cod_fee_paise'] = $r->p('cod_fee');
        $on = $r->p('cod_shop') === '1'; if ($on !== App\Settings::bool('cod_enabled')) $want['cod_enabled'] = $on ? '1' : '0';
        if ($want) {
            try { admin_save_settings($want, ['cod_enabled' => ['Offer cash on delivery', 'check'], 'cod_fee_paise' => ['COD charge', 'money']], (int) $u['id'], 'shipping'); if (isset($want['cod_enabled'])) $done[] = 'cash on delivery ' . ($on ? 'switched on' : 'switched off') . ' for the shop'; if (isset($want['cod_fee_paise'])) $done[] = 'COD charge set to ' . Ui::m(App\Settings::int('cod_fee_paise')) . ' for every order paid by cash on delivery'; }
            catch (DomainException $e) { return Ui::back($go, 'Product saved. Cash on delivery: ' . $e->getMessage(), 'bad'); }
        }
    }
    admin_touch_product($id);
    $note = ''; if ($p['status'] === 'published' && $p['listing_verified'] && ($m = Catalog::missing(admin_product($id))['sell'])) $note = ' It can no longer be bought online until you add: ' . implode(', ', $m) . '.';
    return Ui::back($go, 'Saved' . ($done ? ': ' . implode(', ', $done) : '') . '.' . $note, $note ? 'bad' : 'ok');
});

$router->get('/admin/products/{id}', function (Request $r, array $a) {
    $u = Ui::staff('products.view'); $p = admin_product((int) $a['id']); $id = (int) $p['id']; $go = "/admin/products/$id"; $edit = Perm::can($u, 'products.edit'); $pub = Perm::can($u, 'products.publish'); $dis = $edit ? '' : ' disabled'; $m = fn ($v) => Ui::m($v === null ? null : (int) $v); $rs = fn ($v) => Ui::rupees($v === null ? null : (int) $v);
    $vars = Db::all('SELECT v.*, i.on_hand, i.reserved, i.incoming, i.low_stock_threshold, i.capacity FROM variants v LEFT JOIN inventory i ON i.variant_id=v.id WHERE v.product_id=? ORDER BY v.sort, v.id', [$id]); $media = Db::all('SELECT * FROM product_media WHERE product_id=? ORDER BY sort, id', [$id]); $use = Media::product($id); $miss = Catalog::missing($p, $vars, count($media)); $state = Catalog::state($p);
    $has = fn (string $t) => '<li' . ($t === '' ? ' class="ok"' : '') . '>'; $need = $miss['sell'];
    $status = '<section class="panel statusbox"><h2>' . Ui::pill($state) . ' ' . ['draft' => 'Not visible to customers', 'scheduled' => 'Goes live ' . Ui::ist($p['publish_at']), 'enquiry' => 'Visible, customers ask on WhatsApp', 'published' => 'Visible and sold online', 'archived' => 'Removed from the shop'][$state] . '</h2>'
        . ($need ? '<p><b>Still needed to sell online:</b></p><ul class="ready">' . implode('', array_map(fn ($x) => '<li>' . Ui::e(ucfirst($x)) . '</li>', $need)) . '</ul>' : '<p>✓ Everything needed to sell online is filled in.</p>') . '<div class="row wrap"><a class="btn ghost sm" href="' . $go . '/preview" target="_blank" rel="noopener">Preview</a>' . ($p['status'] === 'published' ? '<a class="btn ghost sm" href="/product/' . Ui::e($p['slug']) . '" target="_blank" rel="noopener">Open in the shop</a>' : '');
    if ($pub) {
        if ($p['status'] !== 'published') $status .= Ui::button("$go/status", 'Publish now', ['to' => 'published']); else $status .= Ui::button("$go/status", 'Back to draft', ['to' => 'draft'], 'ghost');
        if ($p['status'] !== 'archived') $status .= Ui::button("$go/status", 'Archive', ['to' => 'archived'], 'ghost', false, 'Archive this product? It disappears from the shop. Old orders keep it.');
        $status .= $p['listing_verified'] ? Ui::button("$go/verify", 'Stop selling online', ['on' => 0], 'ghost') : Ui::button("$go/verify", 'Sell online', ['on' => 1], '', false, 'Are the price, stock count, photos, weight and GST class correct? Customers will be able to pay for this item.');
    }
    if ($edit) $status .= Ui::button("$go/duplicate", 'Duplicate', [], 'ghost'); $status .= '</div>';
    if ($pub && in_array($p['status'], ['draft', 'scheduled'], true)) $status .= '<form method="post" action="' . $go . '/status" class="row wrap">' . Ui::csrf() . '<input type="hidden" name="to" value="scheduled">' . Ui::input('at', 'Publish by itself at (Indian time)', admin_dt_field($p['publish_at']), 'datetime-local', 'required') . '<button class="btn sm ghost">Schedule</button></form>';
    $status .= '</section>';

    $cats = []; foreach (Db::all('SELECT id, name FROM categories ORDER BY sort') as $c) $cats[$c['id']] = $c['name']; $tax = ['' => 'Choose']; foreach (Db::all('SELECT * FROM tax_classes') as $t) $tax[$t['id']] = $t['name'] . ($t['confirmed'] ? '' : ' (rate not confirmed)'); $ps = ['' => 'Chosen by size']; foreach (Db::all('SELECT id, name FROM package_presets WHERE active=1 ORDER BY sort') as $x) $ps[$x['id']] = $x['name'];
    $occ = array_column(Db::all('SELECT occasion_id FROM product_occasions WHERE product_id=?', [$id]), 'occasion_id'); $ob = ''; foreach (Catalog::occasions() as $o) $ob .= Ui::input('occ[' . $o['id'] . ']', $o['name'], in_array($o['id'], $occ), 'checkbox', $dis);
    $cb = ''; foreach (Db::all('SELECT c.*, cp.product_id IS NOT NULL inside FROM collections c LEFT JOIN collection_products cp ON cp.collection_id=c.id AND cp.product_id=? ORDER BY c.sort', [$id]) as $c) $cb .= Ui::input('col[' . $c['id'] . ']', $c['name'], (bool) $c['inside'], 'checkbox', $dis);
    $vol = $p['length_mm'] && $p['width_mm'] && $p['height_mm'] ? Packer::volumetricG((int) $p['length_mm'], (int) $p['width_mm'], (int) $p['height_mm']) : null; $attr = implode("\n", array_map(fn ($k, $v) => "$k: $v", array_keys($x = json_decode((string) $p['attributes'], true) ?: []), $x));
    $form = '<form method="post" action="' . $go . '" class="panel grid2 guard">' . Ui::csrf() . '<h2 class="span">Details</h2>' . Ui::input('name', 'Name', $p['name'], 'text', 'required maxlength="190"' . $dis) . Ui::input('slug', 'Web address: product/…', $p['slug'], 'text', 'required pattern="[a-z0-9-]{2,80}"' . $dis)
        . Ui::select('category_id', 'Category', $cats, (string) $p['category_id'], $dis) . Ui::select('tax_class_id', 'GST class', $tax, (string) $p['tax_class_id'], $dis) . Ui::input('fabric', 'Fabric', $p['fabric'], 'text', $dis) . Ui::input('colour', 'Colour', $p['colour'], 'text', $dis) . Ui::input('design', 'Design', $p['design'], 'text', $dis) . Ui::input('hsn_override', 'HSN, if different from the class', $p['hsn_override'], 'text', 'pattern="[0-9]{4,8}"' . $dis)
        . '<div class="span">' . Ui::input('description', 'Description', $p['description'], 'textarea', 'rows="4"' . $dis) . '</div>' . Ui::input('attributes', 'More details, one per line (Blouse piece: Included)', $attr, 'textarea', 'rows="3"' . $dis) . Ui::input('size_guide', 'Size guide', $p['size_guide'], 'textarea', 'rows="3"' . $dis) . Ui::input('care', 'Fabric care', $p['care'], 'textarea', 'rows="3"' . $dis) . Ui::input('max_per_order', 'Most pieces per order (empty = stock)', $p['max_per_order'], 'number', 'min="1"' . $dis)
        . '<h2 class="span">Delivery</h2><p class="span small">Folded and packed size of <b>one piece</b>, without the outer box. Variants use these values unless they have their own.' . ($vol !== null ? " Volume weight of one piece: $vol g." : '') . '</p>' . Ui::input('weight_g', 'Weight of one piece, g', $p['weight_g'], 'number', 'min="1" max="50000"' . $dis) . Ui::input('length_mm', 'Folded length, mm', $p['length_mm'], 'number', 'min="1" max="2000"' . $dis) . Ui::input('width_mm', 'Folded width, mm', $p['width_mm'], 'number', 'min="1" max="2000"' . $dis) . Ui::input('height_mm', 'Folded height, mm', $p['height_mm'], 'number', 'min="1" max="2000"' . $dis)
        . Ui::select('package_preset_id', 'Always pack in', $ps, (string) $p['package_preset_id'], $dis) . '<div>' . Ui::input('free_shipping', 'Free standard delivery for this item', $p['free_shipping'], 'checkbox', $dis) . Ui::input('cod_allowed', 'Cash on delivery allowed', $p['cod_allowed'], 'checkbox', $dis) . '</div>'
        . '<h2 class="span">Where it appears</h2>' . Ui::input('sort', 'Order in the shop', $p['sort'], 'number', $dis) . '<div>' . Ui::input('featured', 'Featured on the home page', $p['featured'], 'checkbox', $dis) . Ui::input('is_new', 'New arrival', $p['is_new'], 'checkbox', $dis) . '</div><fieldset class="span"><legend>Occasions</legend><div class="chips">' . $ob . '</div></fieldset>' . ($cb ? '<fieldset class="span"><legend>Collections</legend><div class="chips">' . $cb . '</div></fieldset>' : '')
        . '<h2 class="span">Search engines</h2>' . Ui::input('seo_title', 'Page title (empty = automatic)', $p['seo_title'], 'text', 'maxlength="70"' . $dis) . Ui::input('seo_desc', 'Search description', $p['seo_desc'], 'text', 'maxlength="160"' . $dis) . ($edit ? '<div class="span"><button class="btn">Save details</button></div>' : '') . '</form>';

    $cell = fn ($v, $k, $val, $t = 'text', $x = '') => '<input form="matrix" type="' . $t . '" name="v[' . $v['id'] . '][' . $k . ']" value="' . Ui::e($val) . '" aria-label="' . Ui::e($v['sku'] . ' ' . str_replace('_', ' ', $k)) . '" ' . $x . $dis . '>';
    $matrix = '<section class="panel" id="sizes"><h2>Sizes, colours, prices and stock</h2>' . ($edit ? '<form id="matrix" method="post" action="' . $go . '/variants/save" class="guard">' . Ui::csrf() . '</form>' : '') . '<div class="vmatrix">' . Ui::table($vars, [
        'SKU' => fn ($v) => Ui::e($v['sku']) . '<br><small class="muted">' . Ui::e($v['barcode'] ?? 'no barcode') . '</small>', $p['option1_name'] => fn ($v) => $cell($v, 'option1', $v['option1']), $p['option2_name'] => fn ($v) => $cell($v, 'option2', $v['option2']), 'Price ₹' => fn ($v) => $cell($v, 'price', $rs($v['price_paise']), 'text', 'inputmode="decimal"'), 'MRP ₹' => fn ($v) => $cell($v, 'mrp', $rs($v['mrp_paise']), 'text', 'inputmode="decimal"'),
        'Weight g' => fn ($v) => $cell($v, 'weight_g', $v['weight_g'], 'number', 'min="1" placeholder="' . (int) $p['weight_g'] . '"'), 'On hand' => 'on_hand', 'Held' => 'reserved', 'Active' => fn ($v) => '<input form="matrix" type="hidden" name="v[' . $v['id'] . '][active]" value="0">' . '<input form="matrix" type="checkbox" name="v[' . $v['id'] . '][active]" value="1" aria-label="' . Ui::e($v['sku']) . ' active"' . ($v['active'] ? ' checked' : '') . $dis . '>',
        '' => fn ($v) => '<a class="btn sm ghost" href="/admin/inventory/' . $v['id'] . '">Stock</a>']) . '</div>' . ($edit ? '<p><button class="btn" form="matrix">Save variants</button></p>' : '');
    if ($edit) {
        $files = ['' => 'Main photo']; foreach ($media as $i => $x) $files[$x['file']] = 'Photo ' . ($i + 1) . ($x['alt'] ? ': ' . mb_substr($x['alt'], 0, 40) : ''); $inh = fn ($on) => ['' => 'Same as product (' . ($on ? 'yes' : 'no') . ')', '1' => 'Yes', '0' => 'No'];
        $matrix .= '<form method="post" action="' . $go . '/variants" class="row wrap">' . Ui::csrf() . Ui::input('option1', 'Add sizes, separated by commas', '') . Ui::input('option2', 'and colours', '') . '<button class="btn sm ghost">Add all combinations</button></form><form method="post" action="' . $go . '/options" class="row wrap">' . Ui::csrf() . Ui::input('option1_name', 'First option is called', $p['option1_name'], 'text', 'maxlength="32"') . Ui::input('option2_name', 'Second option is called', $p['option2_name'], 'text', 'maxlength="32"') . '<button class="btn sm ghost">Save names</button></form>';
        foreach ($vars as $v) $matrix .= '<details id="v' . $v['id'] . '"><summary>More for ' . Ui::e($v['sku'] . ' ' . Cart::variantLabel($v)) . '</summary><form method="post" action="/admin/variants/' . $v['id'] . '" class="grid3">' . Ui::csrf() . Ui::input('sale_price', 'Special price ₹', $rs($v['sale_price_paise']), 'text', 'inputmode="decimal"') . Ui::input('sale_starts_at', 'Special price from', admin_dt_field($v['sale_starts_at']), 'datetime-local') . Ui::input('sale_ends_at', 'Special price until', admin_dt_field($v['sale_ends_at']), 'datetime-local')
            . Ui::input('compare_at', '“Was” price ₹ (must be real)', $rs($v['compare_at_paise']), 'text', 'inputmode="decimal"') . Ui::input('cost', 'What it cost you ₹ (never public)', $rs($v['cost_paise']), 'text', 'inputmode="decimal"') . Ui::input('barcode', 'Barcode', $v['barcode'], 'text', 'maxlength="32"') . Ui::input('length_mm', 'Folded length, mm', $v['length_mm'], 'number', 'min="1"') . Ui::input('width_mm', 'Folded width, mm', $v['width_mm'], 'number', 'min="1"') . Ui::input('height_mm', 'Folded height, mm', $v['height_mm'], 'number', 'min="1"')
            . Ui::select('free_shipping', 'Free delivery', $inh($p['free_shipping']), (string) $v['free_shipping']) . Ui::select('cod_allowed', 'Cash on delivery', $inh($p['cod_allowed']), (string) $v['cod_allowed']) . Ui::select('media_file', 'Photo', $files, (string) $v['media_file']) . Ui::input('max_per_order', 'Most pieces per order', $v['max_per_order'], 'number', 'min="1"') . Ui::input('sort', 'Order', $v['sort'], 'number') . '<div class="span"><button class="btn sm">Save</button></div></form></details>';
    }
    $matrix .= '</section>';

    $mr = ''; foreach ($media as $x) $mr .= '<li class="media">' . View::pic($x['file'], $x['alt'], '120px') . ($edit ? '<form method="post" action="/admin/media/' . $x['id'] . '" class="stack">' . Ui::csrf() . Ui::input('alt', 'Describe the photo', $x['alt'], 'text', 'maxlength="255"') . Ui::input('sort', 'Order', $x['sort'], 'number') . '<div class="row"><button class="btn sm" name="do" value="save">Save</button><button class="btn sm ghost" name="do" value="delete" data-confirm="Remove this photo from the product?">Remove</button></div></form>' : '<small>' . Ui::e($x['alt']) . '</small>') . '</li>';
    $pc = min(100, (int) round(100 * $use['bytes'] / max(1, $use['limit']))); $full = $use['count'] >= $use['max'] || $use['left'] < 1;
    $photos = '<section class="panel"><h2>Photos</h2><p class="small">' . "{$use['count']} of {$use['max']} photos · " . Media::mb($use['bytes']) . ' of ' . Media::mb($use['limit']) . ' used, ' . Media::mb($use['left']) . ' left' . ($use['shared'] ? " · {$use['shared']} also used by another product" : '') . '. The first photo is the main one.</p><div class="meter' . ($pc > 85 ? ' hot' : '') . '" role="img" aria-label="' . $pc . '% used"><i style="width:' . $pc . '%"></i></div><ul class="medias">' . ($mr ?: '<li class="empty">No photos yet.</li>') . '</ul>'
        . ($edit ? ($full ? '<p class="warnc">The limit is reached. Remove a photo to add another.</p>' : '<form method="post" enctype="multipart/form-data" action="' . $go . '/media" class="row wrap">' . Ui::csrf() . '<label class="f"><span>Add photos (JPG, PNG or WebP, up to ' . App\Settings::int('media_max_mb') . ' MB each)</span><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>' . Ui::input('alt', 'Description', $p['name']) . '<button class="btn sm">Upload</button></form>') : '') . '</section>';

    $s = Sales::products()[$id] ?? null; $rep = (int) Db::val("SELECT COUNT(*) FROM (SELECT o.email FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.product_id=? AND o.kind='sale' AND o.confirmed_at IS NOT NULL GROUP BY o.email HAVING COUNT(DISTINCT o.id) > 1) t", [$id]); $rate = Db::one("SELECT COUNT(*) n, ROUND(AVG(rating),1) a FROM reviews WHERE product_id=? AND status='approved'", [$id]);
    $sales = '<section class="panel"><h2>Sales, all time</h2><div class="kpis">' . admin_kpi('Ordered', (string) ($s['ordered'] ?? 0)) . admin_kpi('Delivered', (string) ($s['delivered'] ?? 0)) . admin_kpi('Cancelled', (string) ($s['cancelled'] ?? 0)) . admin_kpi('Returned', (string) ($s['returned'] ?? 0)) . admin_kpi('Net pieces', (string) ($s['net'] ?? 0)) . admin_kpi('Different buyers', (string) ($s['buyers'] ?? 0), $rep ? "$rep bought more than once" : '') . admin_kpi('Revenue from delivered items', Ui::m((int) ($s['realized'] ?? 0))) . admin_kpi('Discounts given', Ui::m((int) ($s['discounts'] ?? 0))) . admin_kpi('Last sale', Ui::ist($s['last_sale'] ?? null, 'd M Y')) . admin_kpi('Reviews', $rate['n'] ? $rate['a'] . ' of 5' : 'None', $rate['n'] ? $rate['n'] . ' approved' : '', Perm::can($u, 'reviews.view') ? '/admin/reviews?product=' . $id : '') . '</div>' . ($s && Perm::can($u, 'orders.view') ? '<p><a href="' . $go . '/sales">Orders and buyers of this product</a></p>' : '') . '</section>';
    $hist = '<details class="panel"><summary>Price history</summary>' . Ui::table(Db::all('SELECT h.*, v.sku FROM price_history h JOIN variants v ON v.id=h.variant_id WHERE v.product_id=? ORDER BY h.id DESC LIMIT 40', [$id]), ['SKU' => 'sku', 'Price' => fn ($h) => $m($h['price_paise']), 'From' => fn ($h) => Ui::ist($h['started_at']), 'Until' => fn ($h) => $h['ended_at'] ? Ui::ist($h['ended_at']) : 'now']) . '</details><details class="panel"><summary>Change log</summary>'
        . Ui::table(Db::all("SELECT a.*, s.name FROM audit_log a LEFT JOIN staff_users s ON s.id=a.actor_id WHERE a.target_type='product' AND a.target_id IN (?, ?) ORDER BY a.id DESC LIMIT 40", [$p['code'], (string) $id]), ['When' => fn ($x) => Ui::ist($x['created_at']), 'Who' => fn ($x) => Ui::e($x['name'] ?? 'system'), 'What' => 'action', 'Reason' => 'reason']) . '</details>';
    $quick = admin_product_quick($p, $vars, $media, $u, $use, $full);
    return Ui::page('products', $p['code'] . ' · ' . $p['name'], $quick . $status . $form . $matrix . '<details class="panel"><summary>Photo details (descriptions and order)</summary>' . $photos . '</details>' . '<details class="panel"><summary>Sales of this product</summary>' . $sales . '</details>' . $hist . Ui::notes('product', $id, $edit), $u);
});

$router->get('/admin/products/{id}/sales', function (Request $r, array $a) {
    $u = Ui::staff('orders.view'); $p = admin_product((int) $a['id']); $w = ['oi.product_id=?', "o.kind='sale'", 'o.confirmed_at IS NOT NULL']; $v = [(int) $p['id']]; $cust = Perm::can($u, 'customers.view'); Grid::dates($r, 'o.confirmed_at', $w, $v); $path = "/admin/products/{$p['id']}/sales";
    return Ui::page('products', $p['code'] . ': orders and buyers', Grid::render($r, ['screen' => 'product-sales', 'path' => $path, 'id' => 'oi.id', 'select' => 'oi.*, o.number, o.public_id, o.confirmed_at, o.status, o.name buyer, o.customer_id', 'from' => 'order_items oi JOIN orders o ON o.id=oi.order_id', 'where' => $w, 'args' => $v, 'sort' => '-at', 'empty' => 'Not sold in this period.', 'filters' => Grid::filters($r, $path, ['from' => ['From', 'date'], 'to' => ['To', 'date']]),
        'cols' => ['order' => ['l' => 'Order', 's' => 'o.number', 'h' => fn ($x) => admin_order_link($x)], 'at' => ['l' => 'Confirmed', 's' => 'o.confirmed_at', 'h' => fn ($x) => Ui::ist($x['confirmed_at'])], 'who' => ['l' => 'Buyer', 's' => 'o.name', 'h' => fn ($x) => $cust ? ($x['customer_id'] ? '<a href="/admin/customers/' . $x['customer_id'] . '">' . Ui::e($x['buyer']) . '</a>' : Ui::e($x['buyer'])) : '<span class="muted">hidden</span>'], 'sku' => ['l' => 'SKU', 's' => 'oi.sku', 'h' => 'sku'], 'qty' => ['l' => 'Ordered', 'n' => 1, 's' => 'oi.qty', 't' => 'SUM(oi.qty)', 'h' => 'qty'],
            'gone' => ['l' => 'Cancelled', 'n' => 1, 't' => 'SUM(oi.cancelled_qty)', 'h' => 'cancelled_qty'], 'ret' => ['l' => 'Returned', 'n' => 1, 't' => 'SUM(oi.returned_qty)', 'h' => 'returned_qty'], 'unit' => ['l' => 'Price', 'n' => 1, 's' => 'oi.unit_price_paise', 'h' => fn ($x) => Ui::m((int) $x['unit_price_paise'])], 'net' => ['l' => 'Net value', 'n' => 1, 't' => 'SUM(oi.line_total_paise-' . Sales::BACK . ')', 'tf' => Grid::money(), 'h' => fn ($x) => Ui::m((int) $x['line_total_paise'] - App\Orders::piecesValue($x, 0, (int) $x['cancelled_qty'] + (int) $x['returned_qty']))], 'st' => ['l' => 'Order status', 's' => 'o.status', 'h' => fn ($x) => Ui::pill($x['status'])]]]), $u);
});

$router->post('/admin/products/{id}', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $id = (int) $a['id']; $before = admin_product($id); $go = "/admin/products/$id"; $slug = strtolower($r->p('slug'));
    if ($r->p('name') === '') return Ui::back($go, 'The product needs a name.', 'bad');
    if (!preg_match('/^[a-z0-9-]{2,80}$/', $slug)) return Ui::back($go, 'Web address: lowercase letters, numbers and dashes only.', 'bad');
    if (Db::val('SELECT 1 FROM products WHERE slug=? AND id<>?', [$slug, $id])) return Ui::back($go, 'Another product already uses that web address.', 'bad');
    if (!Db::val('SELECT 1 FROM categories WHERE id=?', [$r->int('category_id')])) return Ui::back($go, 'Choose a category.', 'bad');
    $int = fn ($k, $max) => $r->p($k) === '' ? null : min($max, max(1, $r->int($k))); $at = [];
    foreach (explode("\n", (string) ($r->post['attributes'] ?? '')) as $l) if (preg_match('/^\s*([^:]{1,60}):\s*(.{1,190})$/u', trim($l), $x)) $at[trim($x[1])] = trim($x[2]);
    $set = ['name' => mb_substr($r->p('name'), 0, 190), 'slug' => $slug, 'category_id' => $r->int('category_id'), 'tax_class_id' => $r->int('tax_class_id') ?: null, 'fabric' => mb_substr($r->p('fabric'), 0, 120), 'colour' => mb_substr($r->p('colour'), 0, 120), 'design' => mb_substr($r->p('design'), 0, 120), 'description' => mb_substr($r->p('description'), 0, 10000),
        'hsn_override' => preg_replace('/\D/', '', $r->p('hsn_override')), 'weight_g' => $int('weight_g', 50000), 'length_mm' => $int('length_mm', 2000), 'width_mm' => $int('width_mm', 2000), 'height_mm' => $int('height_mm', 2000), 'sort' => $r->int('sort'), 'featured' => $r->p('featured') ? 1 : 0, 'is_new' => $r->p('is_new') ? 1 : 0, 'seo_title' => mb_substr($r->p('seo_title'), 0, 190), 'seo_desc' => mb_substr($r->p('seo_desc'), 0, 320)];
    // a form that does not carry the newer fields leaves them alone
    if (isset($r->post['care'])) $set += ['attributes' => $at ? json_encode($at, JSON_UNESCAPED_UNICODE) : null, 'size_guide' => mb_substr($r->p('size_guide'), 0, 5000) ?: null, 'care' => mb_substr($r->p('care'), 0, 5000) ?: null, 'max_per_order' => $int('max_per_order', 999), 'package_preset_id' => $r->int('package_preset_id') ?: null, 'free_shipping' => $r->p('free_shipping') ? 1 : 0, 'cod_allowed' => $r->p('cod_allowed') ? 1 : 0];
    Db::tx(function () use ($id, $set, $r, $before) {
        Db::update('products', $set, 'id=?', [$id]);
        if ($before['slug'] !== $set['slug'] && $before['published_at']) { Db::run('DELETE FROM redirects WHERE from_path=?', ['/product/' . $set['slug']]); Db::run('INSERT INTO redirects (from_path, to_path) VALUES (?,?) ON DUPLICATE KEY UPDATE to_path=VALUES(to_path)', ['/product/' . $before['slug'], '/product/' . $set['slug']]); }
        Db::run('DELETE FROM product_occasions WHERE product_id=?', [$id]); foreach (array_keys($r->arr('occ')) as $o) Db::run('INSERT IGNORE INTO product_occasions VALUES (?,?)', [$id, (int) $o]);
        $want = array_map('intval', array_keys($r->arr('col'))); Db::run('DELETE FROM collection_products WHERE product_id=?' . ($want ? ' AND collection_id NOT IN (' . implode(',', $want) . ')' : ''), [$id]); foreach ($want as $c) Db::run('INSERT IGNORE INTO collection_products (collection_id, product_id) VALUES (?,?)', [$c, $id]);
    });
    Audit::log('product.update', 'product', $before['code'], Audit::diff($before, $set)); admin_touch_product($id);
    $note = ''; if ($before['status'] === 'published' && $before['listing_verified'] && ($m = Catalog::missing(admin_product($id))['sell'])) $note = ' It can no longer be bought online until you add: ' . implode(', ', $m) . '.';
    return Ui::back($go, 'Saved.' . $note, $note ? 'bad' : 'ok');
});

$router->post('/admin/products/{id}/status', function (Request $r, array $a) {
    Ui::act($r, 'products.publish'); $id = (int) $a['id']; $p = admin_product($id); $to = $r->p('to'); $go = "/admin/products/$id"; $at = null;
    if (!in_array($to, ['draft', 'published', 'archived', 'scheduled'], true)) throw HttpException::notFound();
    if (in_array($to, ['published', 'scheduled'], true) && ($m = Catalog::missing($p)[$p['listing_verified'] ? 'sell' : 'publish'])) return Ui::back($go, 'Before this can be published, add: ' . implode(', ', $m) . '.', 'bad');
    if ($to === 'scheduled' && (!($at = admin_dt($r->p('at'))) || strtotime($at . ' UTC') < time())) return Ui::back($go, 'Choose a time in the future.', 'bad');
    if ($to === 'scheduled' && $p['status'] === 'published') return Ui::back($go, 'It is already published.', 'bad');
    Db::update('products', ['status' => $to, 'publish_at' => $at, 'published_at' => $to === 'published' ? ($p['published_at'] ?? Db::now()) : $p['published_at']], 'id=?', [$id]);
    Audit::log('product.' . $to, 'product', $p['code'], ['status' => ['from' => $p['status'], 'to' => $to]]); admin_touch_product($id);
    return Ui::back($go, ['published' => 'Published.', 'draft' => 'Back to draft.', 'archived' => 'Archived.', 'scheduled' => 'It goes live ' . Ui::ist($at) . '.'][$to]);
});
$router->post('/admin/products/{id}/verify', function (Request $r, array $a) {
    Ui::act($r, 'products.publish'); $id = (int) $a['id']; $p = admin_product($id); $on = $r->int('on') === 1;
    if ($on && ($m = Catalog::missing($p)['sell'])) return Ui::back("/admin/products/$id", 'Before selling online add: ' . implode(', ', $m) . '.', 'bad');
    Db::update('products', ['listing_verified' => $on ? 1 : 0], 'id=?', [$id]); Audit::log($on ? 'product.sell_online' : 'product.enquiry_only', 'product', $p['code'], ['listing_verified' => ['from' => (int) $p['listing_verified'], 'to' => (int) $on]]); admin_touch_product($id);
    return Ui::back("/admin/products/$id", $on ? 'Customers can now buy this item online' . (Catalog::shopOpen() ? '.' : ' once payments and delivery are switched on.') : 'Back to enquiry only.');
});

$router->post('/admin/products/{id}/duplicate', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $n = 2; while (Db::val('SELECT 1 FROM products WHERE code=?', [$p['code'] . '-' . $n])) $n++; $code = $p['code'] . '-' . $n;
    $new = Db::tx(function () use ($p, $code) {
        $row = $p; foreach (['id', 'created_at', 'updated_at', 'published_at', 'publish_at', 'announced_at'] as $k) unset($row[$k]);
        $id = Db::insert('products', ['code' => $code, 'slug' => strtolower($code), 'name' => $p['name'] . ' (copy)', 'status' => 'draft', 'listing_verified' => 0, 'featured' => 0] + $row);
        foreach (Db::all('SELECT * FROM variants WHERE product_id=? ORDER BY sort, id', [$p['id']]) as $v) { $vid = admin_variant_add(['id' => $id, 'code' => $code], $v['option1'], $v['option2']); Db::update('variants', array_intersect_key($v, array_flip(['weight_g', 'length_mm', 'width_mm', 'height_mm', 'free_shipping', 'cod_allowed', 'active'])), 'id=?', [$vid]); }
        Db::run('INSERT INTO product_occasions SELECT ?, occasion_id FROM product_occasions WHERE product_id=?', [$id, $p['id']]); return $id;
    });
    Audit::log('product.duplicate', 'product', $code, ['from' => $p['code']]);
    return Ui::back("/admin/products/$new", 'Copied as a draft. Photos, prices and stock are not copied: set them before selling.');
});

$router->get('/admin/products/{id}/preview', function (Request $r, array $a) {
    Ui::staff('products.view');
    foreach (Catalog::products(true) as $p) if ((int) $p['id'] === (int) $a['id']) return Response::html(Storefront::product($p), 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    throw HttpException::notFound('Archived products cannot be previewed.');
});

$router->post('/admin/products/{id}/variants', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $go = "/admin/products/{$p['id']}";
    try { $n = Db::tx(fn () => admin_matrix($p, $r->p('option1'), $r->p('option2'))); } catch (DomainException $e) { return Ui::back($go, $e->getMessage(), 'bad'); }
    if ($n) { Audit::log('variant.create', 'product', $p['code'], ['added' => $n]); admin_touch_product((int) $p['id']); }
    return Ui::back($go, $n ? "$n variant" . ($n === 1 ? '' : 's') . ' added. Set prices and receive stock.' : 'Nothing new: these variants already exist, or no size was written.', $n ? 'ok' : 'bad');
});
$router->post('/admin/products/{id}/options', function (Request $r, array $a) { Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $set = ['option1_name' => mb_substr($r->p('option1_name') ?: 'Size', 0, 32), 'option2_name' => mb_substr($r->p('option2_name') ?: 'Colour', 0, 32)]; Db::update('products', $set, 'id=?', [$p['id']]); Audit::log('product.update', 'product', $p['code'], Audit::diff($p, $set)); admin_touch_product((int) $p['id']); return Ui::back("/admin/products/{$p['id']}", 'Saved.'); });
$router->post('/admin/products/{id}/variants/save', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $go = "/admin/products/{$p['id']}"; $post = $r->arr('v');
    try { Db::tx(function () use ($p, $post) { foreach (Db::all('SELECT v.*, p.code FROM variants v JOIN products p ON p.id=v.product_id WHERE v.product_id=?', [$p['id']]) as $v) if (is_array($post[$v['id']] ?? null)) admin_variant_save($v, array_map('strval', $post[$v['id']])); }); }
    catch (DomainException $e) { return Ui::back($go, $e->getMessage() . ' Nothing was saved.', 'bad'); }
    admin_touch_product((int) $p['id']); return Ui::back($go, 'Variants saved.');
});
$router->post('/admin/variants/{id}', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $v = Db::one('SELECT v.*, p.code FROM variants v JOIN products p ON p.id=v.product_id WHERE v.id=?', [(int) $a['id']]) ?? throw HttpException::notFound(); $go = "/admin/products/{$v['product_id']}";
    try { admin_variant_save($v, array_filter($r->post, 'is_string')); } catch (DomainException $e) { return Ui::back($go, $e->getMessage(), 'bad'); }
    admin_touch_product((int) $v['product_id']); return Ui::back($go, 'Variant saved.');
});

$router->post('/admin/products/{id}/media', function (Request $r, array $a) {
    $u = Ui::act($r, 'products.edit'); $p = admin_product((int) $a['id']); $go = "/admin/products/{$p['id']}"; $f = $r->files['photos'] ?? null; $list = isset($r->files['photo']) ? [$r->files['photo']] : []; $n = 0; $bad = [];
    if ($f) foreach (array_keys((array) $f['name']) as $i) $list[] = ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    foreach ($list as $x) try {
        $file = Media::store($x, (int) $p['id'], (int) $u['id']); if (Db::val('SELECT 1 FROM product_media WHERE product_id=? AND file=?', [$p['id'], $file])) throw HttpException::invalid(['photo' => 'This product already has that photo.']);
        Db::insert('product_media', ['product_id' => $p['id'], 'file' => $file, 'alt' => mb_substr($r->p('alt') ?: $p['name'], 0, 255), 'sort' => (int) Db::val('SELECT COALESCE(MAX(sort),0)+1 FROM product_media WHERE product_id=?', [$p['id']])]); Audit::log('media.add', 'product', $p['code'], ['file' => $file]); $n++;
    } catch (HttpException $e) { $bad[] = mb_substr((string) $x['name'], 0, 60) . ': ' . (implode(' ', $e->errors) ?: $e->getMessage()); }
    if ($n) admin_touch_product((int) $p['id']);
    return Ui::back($go, trim(($n ? "$n photo" . ($n === 1 ? '' : 's') . ' added. ' : '') . implode(' ', $bad)) ?: 'Choose a photo.', $bad || !$n ? 'bad' : 'ok');
});
$router->post('/admin/media/{id}', function (Request $r, array $a) {
    Ui::act($r, 'products.edit'); $m = Db::one('SELECT m.*, p.code FROM product_media m JOIN products p ON p.id=m.product_id WHERE m.id=?', [(int) $a['id']]) ?? throw HttpException::notFound();
    if ($r->p('do') === 'delete') { Db::run('DELETE FROM product_media WHERE id=?', [$m['id']]); Db::run('UPDATE variants SET media_file=NULL WHERE product_id=? AND media_file=?', [$m['product_id'], $m['file']]); Audit::log('media.remove', 'product', $m['code'], ['file' => $m['file']]); }
    else { Db::update('product_media', ['alt' => mb_substr($r->p('alt'), 0, 255), 'sort' => $r->int('sort')], 'id=?', [$m['id']]); Audit::log('media.update', 'product', $m['code'], ['file' => $m['file'], 'alt' => $r->p('alt'), 'sort' => $r->int('sort')]); }
    admin_touch_product((int) $m['product_id']); return Ui::back("/admin/products/{$m['product_id']}", 'Photos updated.');
});

/* ------------------------------ CSV import: upload → match columns → check → choose rows → apply ------------------------------ */
/** field => [label, other header names that mean the same] */
const ADMIN_IMPORT = ['code' => ['Product code', 'product code,item code,style'], 'sku' => ['SKU', 'variant sku'], 'name' => ['Name', 'product,product name,title,item'], 'category' => ['Category (web name)', 'type,category slug'], 'option1' => ['Size', 'size'], 'option2' => ['Variant colour', 'variant colour,variant color'], 'fabric' => ['Fabric', 'material'], 'colour' => ['Colour', 'color'], 'design' => ['Design', 'pattern'], 'description' => ['Description', 'details,body'], 'price' => ['Price ₹', 'selling price,rate,sale rate'], 'mrp' => ['MRP ₹', 'mrp'], 'cost' => ['Cost ₹', 'cost price,purchase price'], 'weight_g' => ['Weight, g', 'weight,weight (g)'], 'length_mm' => ['Folded length, mm', 'length'], 'width_mm' => ['Folded width, mm', 'width'], 'height_mm' => ['Folded height, mm', 'height'], 'barcode' => ['Barcode', 'ean,upc'], 'stock' => ['Stock (full count)', 'qty,quantity,on hand'], 'low_at' => ['Low-stock warning at', 'reorder level']];

/** Check rows without changing anything. @return array<int,array{line:int,code:string,sku:string,action:string,errors:string[],row:array}> */
function admin_import_check(array $rows): array
{
    $cats = array_column(Db::all('SELECT id, LOWER(slug) s FROM categories'), 'id', 's'); $prod = array_column(Db::all('SELECT id, code FROM products'), 'id', 'code'); $by = $sk = $bc = [];
    foreach (Db::all('SELECT id, product_id, sku, option1, option2, barcode, (SELECT reserved FROM inventory i WHERE i.variant_id=variants.id) r FROM variants ORDER BY sort, id') as $v) { $sk[$v['sku']] = $v; $by[$v['product_id']][] = $v; if ($v['barcode']) $bc[$v['barcode']] = $v['id']; }
    $out = []; $seen = $new = $bs = [];
    foreach ($rows as $i => $row) {
        $row = array_map(fn ($x) => trim((string) $x), $row) + array_fill_keys(array_keys(ADMIN_IMPORT), ''); $e = []; $code = strtoupper($row['code']); $sku = strtoupper($row['sku']); $v = $sku !== '' ? ($sk[$sku] ?? null) : null;
        if ($code === '' && $v) $code = (string) array_search((int) $v['product_id'], array_map('intval', $prod), true);
        if (!preg_match('/^[A-Z0-9-]{2,32}$/', $code)) $e[] = 'code must be 2 to 32 letters, numbers or dashes'; if ($sku !== '' && !preg_match('/^[A-Z0-9._-]{2,64}$/', $sku)) $e[] = 'SKU has characters that are not allowed';
        $pid = $prod[$code] ?? null; if ($v && $pid && (int) $v['product_id'] !== (int) $pid) $e[] = "SKU $sku belongs to another product";
        if (!$v && $pid && $sku === '') { $list = $by[$pid] ?? []; if ($row['option1'] === '' && $row['option2'] === '') $v = count($list) === 1 ? $list[0] : (count($list) > 1 && array_filter([$row['price'], $row['stock'], $row['mrp'], $row['cost'], $row['barcode']], 'strlen') ? ($e[] = 'this product has several variants: add the SKU or the size') && false ?: null : ($list[0] ?? null)); else foreach ($list as $x) if (strcasecmp($x['option1'], $row['option1'] ?: 'Standard') === 0 && strcasecmp($x['option2'], $row['option2']) === 0) $v = $x; }
        $key = $code . '|' . ($sku ?: strtolower($row['option1'] . '|' . $row['option2'])); if (isset($seen[$key])) $e[] = 'the same item is already in line ' . $seen[$key]; else $seen[$key] = $i + 2;
        if (!$pid && !isset($new[$code])) { if ($row['name'] === '') $e[] = 'name is needed for a new product'; if ($row['category'] === '') $e[] = 'category is needed for a new product'; }
        if ($row['category'] !== '' && !isset($cats[strtolower($row['category'])])) $e[] = "unknown category “{$row['category']}” (use: " . implode(', ', array_keys($cats)) . ')';
        foreach (['price', 'mrp', 'cost'] as $k) if ($row[$k] !== '' && !Money::fromRupees($row[$k])) $e[] = "$k must be rupees, like 1499 or 1499.50";
        if ($row['price'] !== '' && $row['mrp'] !== '' && Money::fromRupees($row['price']) > Money::fromRupees($row['mrp'])) $e[] = 'price is above the MRP';
        foreach (['weight_g' => 50000, 'length_mm' => 2000, 'width_mm' => 2000, 'height_mm' => 2000] as $k => $max) if ($row[$k] !== '' && (!preg_match('/^\d{1,5}$/', $row[$k]) || (int) $row[$k] < 1 || (int) $row[$k] > $max)) $e[] = str_replace('_', ' in ', $k) . " must be a whole number up to $max";
        foreach (['stock', 'low_at'] as $k) if ($row[$k] !== '' && !preg_match('/^\d{1,5}$/', $row[$k])) $e[] = str_replace('_', ' ', $k) . ' must be a whole number';
        if ($row['stock'] !== '' && $v && (int) $row['stock'] < (int) $v['r']) $e[] = "stock is below the {$v['r']} pieces held for open orders";
        if ($row['barcode'] !== '') { if (!Barcode::valid($row['barcode'])) $e[] = 'barcode has characters that are not allowed'; if (isset($bs[$row['barcode']]) || (isset($bc[$row['barcode']]) && (!$v || (int) $bc[$row['barcode']] !== (int) $v['id']))) $e[] = 'barcode is already used by another item'; $bs[$row['barcode']] = 1; }
        if (!$e && !$pid) $new[$code] = 1;
        $out[] = ['line' => $i + 2, 'code' => $code, 'sku' => $v['sku'] ?? $sku, 'vid' => $v['id'] ?? null, 'action' => !$pid ? (count(array_filter($out, fn ($x) => $x['code'] === $code && !$x['errors'])) ? 'new variant' : 'new product') : ($v ? 'update' : 'new variant'), 'errors' => $e, 'row' => $row];
    }
    return $out;
}

$router->get('/admin/products/import', function () {
    $u = Ui::staff('products.edit');
    return Ui::page('products', 'Import products from CSV', '<section class="panel stack"><p>1. Upload a CSV from Excel or Google Sheets. 2. Match its columns. 3. See every change and problem before anything is saved.</p><p class="small">Empty cells keep the current value. Prices are rupees including GST. Stock is a full count and is written to the stock history. New products start as drafts, enquiry only. Up to 5,000 rows.</p>'
        . '<form method="post" enctype="multipart/form-data" action="/admin/products/import" class="row wrap">' . Ui::csrf() . '<label class="f"><span>CSV file</span><input type="file" name="csv" accept=".csv,text/csv" required></label><button class="btn">Upload</button></form></section><section class="panel"><h2>Start from your current list</h2>' . Ui::button('/admin/products/import/template', 'Download all products in this format', [], 'ghost') . '</section>', $u);
});
$router->post('/admin/products/import/template', function (Request $r) {
    $u = Ui::act($r, 'products.edit'); $k = array_keys(ADMIN_IMPORT); $rows = [];
    foreach (Db::all('SELECT v.*, p.code, p.name, p.fabric, p.colour, p.design, p.description, p.weight_g pw, p.length_mm pl, p.width_mm pwi, p.height_mm ph, c.slug, i.on_hand, i.low_stock_threshold FROM variants v JOIN products p ON p.id=v.product_id JOIN categories c ON c.id=p.category_id JOIN inventory i ON i.variant_id=v.id WHERE p.status<>"archived" ORDER BY p.sort, v.sort, v.id') as $v)
        $rows[] = [$v['code'], $v['sku'], $v['name'], $v['slug'], $v['option1'], $v['option2'], $v['fabric'], $v['colour'], $v['design'], $v['description'], Ui::rupees($v['price_paise'] === null ? null : (int) $v['price_paise']), Ui::rupees($v['mrp_paise'] === null ? null : (int) $v['mrp_paise']), '', $v['weight_g'] ?? $v['pw'], $v['length_mm'] ?? $v['pl'], $v['width_mm'] ?? $v['pwi'], $v['height_mm'] ?? $v['ph'], $v['barcode'], $v['on_hand'], $v['low_stock_threshold']];
    return Response::redirect('/' . Csv::exportStream('product-import', $k, $rows, $u)['link']);
});

/** Header names of an upload → our fields. */
function admin_import_guess(array $heads): array
{
    $n = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower($s)); $map = [];
    foreach ($heads as $h) foreach (ADMIN_IMPORT as $k => [$l, $alt]) if (!in_array($k, $map, true) && in_array($n($h), array_map($n, array_merge([$k, $l], explode(',', $alt))), true)) { $map[$h] = $k; break; }
    return $map;
}
function admin_import_rows(array $rows, array $map): array { return array_map(function ($r) use ($map) { $o = []; foreach ($map as $h => $k) if ($k !== '' && isset(ADMIN_IMPORT[$k])) $o[$k] = $r[$h] ?? ''; return $o; }, $rows); }

$router->post('/admin/products/import', function (Request $r) {
    $u = Ui::act($r, 'products.edit');
    try { $rows = admin_csv($r, []); } catch (InvalidArgumentException | ValueError $e) { return Ui::back('/admin/products/import', $e instanceof ValueError ? 'Two columns have the same name.' : $e->getMessage(), 'bad'); }
    $map = admin_import_guess(array_keys($rows[0])); $token = bin2hex(random_bytes(12)); Session::set('import', ['t' => $token, 'rows' => $rows]);
    $opt = ['' => 'Do not import']; foreach (ADMIN_IMPORT as $k => [$l]) $opt[$k] = $l; $h = '';
    foreach (array_keys($rows[0]) as $i => $c) $h .= '<tr><th scope="row">' . Ui::e($c) . '</th><td>' . Ui::e(mb_substr((string) ($rows[0][$c] ?? ''), 0, 60)) . '</td><td>' . Ui::select("m[$i]", '', $opt, $map[$c] ?? '', 'aria-label="Field for ' . Ui::e($c) . '"') . '</td></tr>';
    return Ui::page('products', 'Match the columns', '<form method="post" action="/admin/products/import/check" class="panel">' . Ui::csrf() . '<input type="hidden" name="token" value="' . $token . '"><p>' . count($rows) . ' rows found. Nothing is saved yet.</p><div class="tbl"><table><thead><tr><th>Column in your file</th><th>First value</th><th>Goes into</th></tr></thead><tbody>' . $h . '</tbody></table></div><p><button class="btn">Check the rows</button></p></form>', $u);
});

$router->post('/admin/products/import/check', function (Request $r) {
    $u = Ui::act($r, 'products.edit'); $s = Session::get('import'); if (!$s || $s['t'] !== $r->p('token')) return Ui::back('/admin/products/import', 'That upload has expired. Upload the file again.', 'bad');
    $heads = array_keys($s['rows'][0]); $map = []; foreach ($r->arr('m') as $i => $k) if ($k !== '' && isset($heads[$i])) $map[$heads[$i]] = (string) $k;
    if (count(array_unique($map)) !== count($map)) return Ui::back('/admin/products/import', 'Two columns go into the same field. Upload the file again and choose one.', 'bad'); if (!in_array('code', $map, true) && !in_array('sku', $map, true)) return Ui::back('/admin/products/import', 'One column must be the product code or the SKU.', 'bad');
    $chk = admin_import_check(admin_import_rows($s['rows'], $map)); Session::set('import', $s + ['map' => $map]); $bad = array_filter($chk, fn ($c) => $c['errors']); $n = array_count_values(array_column(array_filter($chk, fn ($c) => !$c['errors']), 'action'));
    $err = $bad ? Csv::exportStream('import-problems', ['line', 'code', 'sku', 'problem'], array_map(fn ($b) => [$b['line'], $b['code'], $b['sku'], implode('; ', $b['errors'])], $bad), $u)['link'] : ''; $show = array_slice(array_merge($bad, array_filter($chk, fn ($c) => !$c['errors'])), 0, 500);
    return Ui::page('products', 'Check before importing', '<section class="panel"><p>' . count($chk) . ' rows: ' . ($n['new product'] ?? 0) . ' new products, ' . ($n['new variant'] ?? 0) . ' new variants, ' . ($n['update'] ?? 0) . ' updates, <b class="' . ($bad ? 'warnc' : '') . '">' . count($bad) . ' with problems</b>. Nothing has changed yet.</p>' . ($err ? '<p><a class="btn ghost sm" href="/' . Ui::e($err) . '">Download the problem rows</a> <small>Works once, for 15 minutes.</small></p>' : '')
        . '<form id="imp" method="post" action="/admin/products/import/apply">' . Ui::csrf() . '<input type="hidden" name="token" value="' . Ui::e($s['t']) . '">' . (count($chk) > 500 ? '<p>Too many rows to tick one by one: all rows without problems are imported.</p><input type="hidden" name="all" value="1">' : '') . '<button class="btn"' . (count($chk) > count($bad) ? '' : ' disabled') . '>Import the ticked rows</button></form></section>'
        . Ui::table($show, [' ' => fn ($c) => $c['errors'] ? '' : '<input form="imp" type="checkbox" name="line[]" value="' . $c['line'] . '" checked aria-label="Import line ' . $c['line'] . '">', 'Line' => 'line', 'Code' => 'code', 'SKU' => 'sku', 'Action' => 'action', 'Values' => fn ($c) => '<small>' . Ui::e(mb_substr(implode(' · ', array_map(fn ($k, $v) => "$k $v", array_keys($x = array_filter(array_diff_key($c['row'], ['code' => 1, 'sku' => 1, 'description' => 1]), 'strlen')), $x)), 0, 160)) . '</small>', 'Problems' => fn ($c) => $c['errors'] ? '<span class="warnc">' . Ui::e(implode('; ', $c['errors'])) . '</span>' : '✓']), $u);
});

$router->post('/admin/products/import/apply', function (Request $r) {
    $u = Ui::act($r, 'products.edit'); $s = Session::get('import'); Session::forget('import'); if (!$s || empty($s['map']) || $s['t'] !== $r->p('token')) return Ui::back('/admin/products/import', 'That check has expired. Upload the file again.', 'bad');
    $want = array_map('intval', $r->arr('line')); $all = $r->p('all') === '1'; $chk = admin_import_check(admin_import_rows($s['rows'], $s['map'])); $res = []; $n = 0;
    try { Db::tx(function () use ($chk, $want, $all, $u, &$res, &$n) {
        foreach ($chk as $c) {
            if ($c['errors'] || (!$all && !in_array($c['line'], $want, true))) { $res[] = [$c['line'], $c['code'], $c['sku'], $c['errors'] ? 'not imported' : 'left out', implode('; ', $c['errors'])]; continue; }
            $x = $c['row']; $set = []; foreach (['name' => 190, 'fabric' => 120, 'colour' => 120, 'design' => 120, 'description' => 10000] as $k => $max) if ($x[$k] !== '') $set[$k] = mb_substr($x[$k], 0, $max); if ($x['category'] !== '') $set['category_id'] = (int) Db::val('SELECT id FROM categories WHERE slug=?', [strtolower($x['category'])]);
            $p = Db::one('SELECT * FROM products WHERE code=?', [$c['code']]); $dims = []; foreach (['weight_g', 'length_mm', 'width_mm', 'height_mm'] as $k) if ($x[$k] !== '') $dims[$k] = (int) $x[$k];
            if (!$p) { $p = admin_product(Db::insert('products', $set + $dims + ['code' => $c['code'], 'slug' => strtolower($c['code']), 'status' => 'draft', 'sort' => 1 + (int) Db::val('SELECT MAX(sort) FROM products'), 'tax_class_id' => Db::val('SELECT MIN(id) FROM tax_classes')])); }
            else { $one = (int) Db::val('SELECT COUNT(*) FROM variants WHERE product_id=?', [$p['id']]) <= 1; if ($set || ($one && $dims)) Db::update('products', $set + ($one ? $dims : []), 'id=?', [$p['id']]); }
            $vid = $c['vid'] ? (int) $c['vid'] : admin_variant_add($p, $x['option1'], $x['option2'], strtoupper($x['sku'])); $v = Db::one('SELECT v.*, p.code FROM variants v JOIN products p ON p.id=v.product_id WHERE v.id=?', [$vid]); $f = [];
            foreach (['price', 'mrp', 'cost', 'barcode'] as $k) if ($x[$k] !== '') $f[$k] = $x[$k]; if ((int) Db::val('SELECT COUNT(*) FROM variants WHERE product_id=?', [$p['id']]) > 1) foreach ($dims as $k => $d) $f[$k] = (string) $d;
            if ($f) admin_variant_save($v, $f); if ($x['stock'] !== '' && (int) $x['stock'] !== (int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$vid])) Inventory::count($vid, (int) $x['stock'], 'CSV import', (int) $u['id']); if ($x['low_at'] !== '') Db::update('inventory', ['low_stock_threshold' => (int) $x['low_at']], 'variant_id=?', [$vid]);
            $res[] = [$c['line'], $c['code'], $v['sku'], $c['action'] === 'update' ? 'updated' : 'created', '']; $n++;
        }
    }); } catch (DomainException | InvalidArgumentException $e) { return Ui::back('/admin/products/import', 'Nothing was imported: ' . $e->getMessage(), 'bad'); }
    Audit::log('product.import', 'products', 'csv', ['rows' => $n]); Catalog::bump(); $link = Csv::exportStream('import-result', ['line', 'code', 'sku', 'result', 'problem'], $res, $u)['link'];
    return Ui::page('products', 'Import finished', '<section class="panel"><p><b>' . $n . '</b> of ' . count($chk) . ' rows imported.</p><p><a class="btn ghost" href="/' . Ui::e($link) . '">Download the result</a> <a class="btn" href="/admin/products">Products</a></p></section>', $u);
});

/* ------------------------------ stock ------------------------------ */
const ADMIN_STOCK_TABS = ['all' => 'All items', 'low' => 'Low (sold online)', 'out' => 'Out of stock', 'incoming' => 'Coming in', 'moves' => 'Movements'];

$router->get('/admin/inventory', function (Request $r) {
    $u = Ui::staff('inventory.view'); $tab = isset(ADMIN_STOCK_TABS[$r->q('tab')]) ? $r->q('tab') : ($r->q('low') === '1' ? 'low' : 'all'); $w = []; $a = []; $q = $r->q('q'); $tabs = Ui::tabs('/admin/inventory', ADMIN_STOCK_TABS, $tab); $base = ['screen' => 'inventory', 'path' => '/admin/inventory', 'reset' => 'tab=' . $tab];
    if ($tab === 'moves') {
        if ($q !== '') { $w[] = '(v.sku=? OR v.barcode=? OR p.code=?)'; array_push($a, $q, $q, $q); } $kinds = ['' => 'Any', 'receive' => 'Received', 'count' => 'Counted', 'adjust' => 'Adjusted', 'sale' => 'Sold', 'reserve' => 'Held', 'release' => 'Released', 'restock' => 'Returned to stock', 'damage' => 'Damaged', 'cancel' => 'Order cancelled', 'rto' => 'Came back undelivered', 'expected' => 'Expected']; if (($kinds[$r->q('kind')] ?? '') !== '' && $r->q('kind') !== '') { $w[] = 'm.kind=?'; $a[] = $r->q('kind'); } Grid::dates($r, 'm.created_at', $w, $a);
        return Ui::page('inventory', 'Stock', $tabs . Grid::render($r, $base + ['id' => 'm.id', 'select' => 'm.*, v.sku, p.name, s.name staff', 'from' => 'inventory_movements m JOIN variants v ON v.id=m.variant_id JOIN products p ON p.id=v.product_id LEFT JOIN staff_users s ON s.id=m.staff_id', 'where' => $w, 'args' => $a, 'sort' => '-at', 'empty' => 'No movements.', 'filters' => Grid::filters($r, '/admin/inventory', ['q' => ['SKU, barcode or product code', 'search'], 'kind' => ['Type', $kinds], 'from' => ['From', 'date'], 'to' => ['To', 'date']], ['tab' => 'moves']),
            'cols' => ['at' => ['l' => 'When', 's' => 'm.id', 'h' => fn ($x) => Ui::ist(substr($x['created_at'], 0, 19))], 'sku' => ['l' => 'SKU', 's' => 'v.sku', 'h' => fn ($x) => '<a href="/admin/inventory/' . $x['variant_id'] . '">' . Ui::e($x['sku']) . '</a>'], 'name' => ['l' => 'Product', 'h' => 'name'], 'kind' => ['l' => 'Type', 's' => 'm.kind', 'h' => fn ($x) => $kinds[$x['kind']] ?? $x['kind']], 'd' => ['l' => 'Shelf', 'n' => 1, 's' => 'm.on_hand_delta', 't' => 'SUM(m.on_hand_delta)', 'h' => fn ($x) => sprintf('%+d', $x['on_hand_delta'])], 'h' => ['l' => 'Held', 'n' => 1, 't' => 'SUM(m.reserved_delta)', 'h' => fn ($x) => sprintf('%+d', $x['reserved_delta'])], 'after' => ['l' => 'Shelf after', 'n' => 1, 'h' => 'on_hand_after'], 'why' => ['l' => 'Reason', 'h' => 'reason'], 'ref' => ['l' => 'Reference', 'h' => fn ($x) => Ui::e(trim($x['ref_type'] . ' ' . $x['ref_id']))], 'by' => ['l' => 'By', 'h' => fn ($x) => Ui::e($x['staff'] ?? 'system')]]]) . '<p><a href="/admin/reports?tab=exports&set=movements">Download movements</a></p>', $u);
    }
    $w[] = ['all' => "p.status<>'archived'", 'low' => "p.status='published' AND p.listing_verified=1 AND v.active=1 AND i.on_hand-i.reserved <= i.low_stock_threshold", 'out' => "p.status<>'archived' AND v.active=1 AND i.on_hand-i.reserved <= 0", 'incoming' => 'i.incoming > 0'][$tab];
    if ($q !== '') { $w[] = '(v.sku LIKE ? OR v.barcode=? OR p.code=? OR p.name LIKE ?)'; array_push($a, Grid::like($q), $q, $q, Grid::like($q)); }
    return Ui::page('inventory', 'Stock', $tabs . '<p class="small muted">Held pieces wait for a customer who is paying. They are released by themselves when the time runs out.</p>' . Grid::render($r, $base + ['id' => 'v.id', 'select' => 'v.id, v.sku, v.barcode, v.option1, v.option2, v.price_paise, v.cost_paise, p.id pid, p.name, p.listing_verified, p.status, i.*', 'from' => 'variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id', 'where' => $w, 'args' => $a, 'sort' => 'sku', 'empty' => 'Nothing here.', 'filters' => Grid::filters($r, '/admin/inventory', ['q' => ['SKU, barcode or name', 'search']], ['tab' => $tab]),
        'cols' => ['sku' => ['l' => 'SKU', 's' => 'v.sku', 'h' => fn ($x) => '<a href="/admin/inventory/' . $x['id'] . '">' . Ui::e($x['sku']) . '</a>'], 'name' => ['l' => 'Product', 's' => 'p.name', 'h' => fn ($x) => Ui::e($x['name']) . '<br><small class="muted">' . Ui::e(Cart::variantLabel($x)) . '</small>'], 'on' => ['l' => 'On hand', 'n' => 1, 's' => 'i.on_hand', 't' => 'SUM(i.on_hand)', 'h' => 'on_hand'], 'held' => ['l' => 'Held', 'n' => 1, 's' => 'i.reserved', 't' => 'SUM(i.reserved)', 'h' => 'reserved'], 'av' => ['l' => 'Available', 'n' => 1, 's' => 'i.on_hand-i.reserved', 't' => 'SUM(i.on_hand-i.reserved)', 'h' => fn ($x) => (string) ((int) $x['on_hand'] - (int) $x['reserved'])], 'in' => ['l' => 'Coming in', 'n' => 1, 's' => 'i.incoming', 't' => 'SUM(i.incoming)', 'h' => 'incoming'],
            'sold' => ['l' => 'Sold', 'n' => 1, 's' => 'i.sold', 't' => 'SUM(i.sold)', 'h' => 'sold'], 'ret' => ['l' => 'Returned', 'n' => 1, 'off' => 1, 's' => 'i.returned', 'h' => 'returned'], 'dam' => ['l' => 'Damaged', 'n' => 1, 's' => 'i.damaged', 't' => 'SUM(i.damaged)', 'h' => 'damaged'], 'low' => ['l' => 'Warn at', 'n' => 1, 'off' => 1, 's' => 'i.low_stock_threshold', 'h' => 'low_stock_threshold'], 'val' => ['l' => 'Value at selling price', 'n' => 1, 's' => 'i.on_hand*COALESCE(v.price_paise,0)', 't' => 'SUM(i.on_hand*COALESCE(v.price_paise,0))', 'tf' => Grid::money(), 'h' => fn ($x) => $x['price_paise'] === null ? 'no price' : Ui::m((int) $x['on_hand'] * (int) $x['price_paise'])], 'online' => ['l' => 'Sold online', 'h' => fn ($x) => $x['listing_verified'] && $x['status'] === 'published' ? 'Yes' : '—']]]) . '<p><a href="/admin/reports?tab=exports&set=stock">Download stock list</a></p>', $u);
});

$router->get('/admin/inventory/{id}', function (Request $r, array $a) {
    $u = Ui::staff('inventory.view'); $id = (int) $a['id']; $v = Db::one('SELECT v.*, p.code, p.name, p.id pid, i.* FROM variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id WHERE v.id=?', [$id]) ?? throw HttpException::notFound(); $forms = '';
    if (Perm::can($u, 'inventory.adjust')) {
        $f = fn ($k, $l, $field, $help) => '<form method="post" action="/admin/inventory/' . $id . '" class="stack panel">' . Ui::csrf() . '<input type="hidden" name="kind" value="' . $k . '"><h2>' . $l . '</h2><p class="small muted">' . $help . '</p>' . Ui::input('qty', $field, '', 'number', 'required' . ($k === 'adjust' ? '' : ' min="0"')) . Ui::input('reason', 'Reason or reference', '', 'text', 'required maxlength="200"') . '<button class="btn sm">' . $l . '</button></form>';
        $forms = '<div class="grid3">' . $f('receive', 'Receive stock', 'Pieces received', 'New pieces from a supplier or the showroom.') . $f('count', 'Stock count', 'Pieces counted on the shelf', 'Sets the shelf to this number. The difference is recorded.') . $f('adjust', 'Correct', 'Change (+ or −)', 'For example a lost or found piece.') . $f('damage', 'Damaged', 'Pieces damaged', 'Takes them off the shelf and counts them as damaged.') . $f('expect', 'Expected from a supplier', 'Pieces coming in', 'Shown to staff only. They are not for sale until received.')
            . '<form method="post" action="/admin/inventory/' . $id . '/threshold" class="stack panel">' . Ui::csrf() . '<h2>Limits</h2>' . Ui::input('threshold', 'Warn when this many are left', $v['low_stock_threshold'], 'number', 'min="0"') . Ui::input('capacity', 'Most pieces you keep (empty = no limit)', $v['capacity'], 'number', 'min="1"') . '<button class="btn sm ghost">Save</button></form></div>';
    }
    $res = Db::all("SELECT r.*, o.number, o.public_id FROM reservations r JOIN orders o ON o.id=r.order_id WHERE r.variant_id=? AND r.status='active'", [$id]); $mov = Db::all('SELECT m.*, s.name FROM inventory_movements m LEFT JOIN staff_users s ON s.id=m.staff_id WHERE m.variant_id=? ORDER BY m.id DESC LIMIT 100', [$id]); $free = (int) $v['on_hand'] - (int) $v['reserved'];
    return Ui::page('inventory', $v['sku'] . ' · ' . $v['name'], '<p>' . Ui::e(Cart::variantLabel($v)) . ' <a href="/admin/products/' . $v['pid'] . '">Open product</a> · <a href="/admin/labels?q=' . rawurlencode($v['sku']) . '">Print labels</a></p><div class="kpis">' . admin_kpi('On hand', (string) $v['on_hand'], $v['capacity'] ? 'room for ' . max(0, (int) $v['capacity'] - (int) $v['on_hand']) . ' more' : '') . admin_kpi('Held for unpaid orders', (string) $v['reserved']) . admin_kpi('Available', (string) $free, $free <= (int) $v['low_stock_threshold'] ? '<span class="warnc">low</span>' : '') . admin_kpi('Coming in', (string) $v['incoming']) . admin_kpi('Sold', (string) $v['sold']) . admin_kpi('Returned', (string) $v['returned']) . admin_kpi('Damaged', (string) $v['damaged']) . '</div>' . $forms
        . '<section class="panel"><h2>Active holds</h2>' . Ui::table($res, ['Order' => fn ($x) => admin_order_link($x), 'Pieces' => 'qty', 'Until' => fn ($x) => Ui::ist($x['expires_at'])], 'No holds.') . '</section><section class="panel"><h2>History</h2><p class="small muted">Every change is written here and cannot be edited. The last 100 are shown; <a href="/admin/inventory?tab=moves&q=' . rawurlencode($v['sku']) . '">see all</a>.</p>' . Ui::table($mov, ['When' => fn ($x) => Ui::ist(substr($x['created_at'], 0, 19)), 'Type' => 'kind', 'Shelf' => fn ($x) => sprintf('%+d', $x['on_hand_delta']), 'Held' => fn ($x) => sprintf('%+d', $x['reserved_delta']), 'Shelf after' => 'on_hand_after', 'Reason' => 'reason', 'Reference' => fn ($x) => Ui::e(trim($x['ref_type'] . ' ' . $x['ref_id'])), 'By' => fn ($x) => Ui::e($x['name'] ?? 'system')]) . '</section>', $u);
});

$router->post('/admin/inventory/{id}', function (Request $r, array $a) {
    $u = Ui::act($r, 'inventory.adjust'); $id = (int) $a['id']; $q = $r->int('qty'); $why = mb_substr($r->p('reason'), 0, 200); $me = (int) $u['id']; $go = "/admin/inventory/$id"; if (!Db::val('SELECT 1 FROM inventory WHERE variant_id=?', [$id])) throw HttpException::notFound();
    if ($why === '') return Ui::back($go, 'Give a reason.', 'bad'); if (abs($q) > 99999 || !preg_match('/^-?\d+$/', $r->p('qty'))) return Ui::back($go, 'Enter a whole number.', 'bad');
    try { match ($r->p('kind')) { 'receive' => Inventory::receive($id, $q, $why, $me), 'count' => Inventory::count($id, $q, $why, $me), 'adjust' => Inventory::adjust($id, $q, $why, $me), 'damage' => $q > 0 ? Inventory::adjust($id, -$q, $why, $me, 'damage') : throw new DomainException('Enter how many are damaged.'), 'expect' => Inventory::expect($id, $q, $why, $me), default => throw HttpException::notFound() }; }
    catch (DomainException | InvalidArgumentException $e) { return Ui::back($go, $e->getMessage(), 'bad'); }
    Audit::log('inventory.' . $r->p('kind'), 'variant', $id, ['qty' => $q], $why); Catalog::flush(); return Ui::back($go, 'Stock updated.');
});
$router->post('/admin/inventory/{id}/threshold', function (Request $r, array $a) {
    Ui::act($r, 'inventory.adjust'); $id = (int) $a['id']; $set = ['low_stock_threshold' => max(0, $r->int('threshold'))]; if (isset($r->post['capacity'])) $set['capacity'] = $r->int('capacity') > 0 ? $r->int('capacity') : null;
    Db::update('inventory', $set, 'variant_id=?', [$id]); Audit::log('inventory.threshold', 'variant', $id, $set); return Ui::back("/admin/inventory/$id", 'Saved.');
});

/* ------------------------------ labels ------------------------------ */
$router->get('/admin/labels', function (Request $r) {
    $u = Ui::staff('inventory.view'); $none = (int) Db::val('SELECT COUNT(*) FROM variants WHERE barcode IS NULL'); $w = ["p.status<>'archived'", 'v.active=1']; $a = []; if (($q = $r->q('q')) !== '') { $w[] = '(v.sku LIKE ? OR v.barcode=? OR p.code=? OR p.name LIKE ?)'; array_push($a, Grid::like($q), $q, $q, Grid::like($q)); }
    return Ui::page('labels', 'Barcodes & labels', '<p>These are internal codes for your own shelves and packing. Labels carry only the item, never a customer’s details.</p>' . ($none ? '<p class="flash">' . $none . ' items have no barcode yet. ' . (Perm::can($u, 'products.edit') ? Ui::button('/admin/labels/make', 'Make the missing barcodes') : '') . '</p>' : '')
        . Grid::render($r, ['screen' => 'labels', 'path' => '/admin/labels', 'id' => 'v.id', 'select' => 'v.*, p.name, i.on_hand', 'from' => 'variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id', 'where' => $w, 'args' => $a, 'sort' => 'sku', 'filters' => Grid::filters($r, '/admin/labels', ['q' => ['SKU, barcode or name', 'search']]), 'bulk' => '<form id="lab" method="post" action="/admin/labels/print" target="_blank" class="row wrap bulkbar">' . Ui::csrf() . Ui::input('price', 'Print the price', 1, 'checkbox') . '<button class="btn sm">Print labels</button><span class="small muted">Type how many labels each item needs.</span></form>',
            'cols' => ['n' => ['l' => 'Labels', 'h' => fn ($v) => $v['barcode'] ? '<input form="lab" type="number" name="n[' . $v['id'] . ']" min="0" max="200" value="0" style="width:80px" aria-label="Labels for ' . Ui::e($v['sku']) . '">' : 'no barcode'], 'sku' => ['l' => 'SKU', 's' => 'v.sku', 'h' => 'sku'], 'name' => ['l' => 'Item', 's' => 'p.name', 'h' => fn ($v) => Ui::e($v['name'] . ' ' . Cart::variantLabel($v))], 'bc' => ['l' => 'Barcode', 's' => 'v.barcode', 'h' => fn ($v) => $v['barcode'] ? Barcode::svg($v['barcode'], 34) . '<br><code>' . Ui::e($v['barcode']) . '</code>' : '—'], 'on' => ['l' => 'On hand', 'n' => 1, 's' => 'i.on_hand', 'h' => 'on_hand']]]), $u);
});
$router->post('/admin/labels/make', function (Request $r) { Ui::act($r, 'products.edit'); $n = 0; foreach (Db::all('SELECT id FROM variants WHERE barcode IS NULL') as $v) { Db::update('variants', ['barcode' => Barcode::forVariant((int) $v['id'])], 'id=?', [$v['id']]); $n++; } Audit::log('variant.barcodes', 'variants', (string) $n); return Ui::back('/admin/labels', "$n barcodes made."); });
$router->post('/admin/labels/print', function (Request $r) {
    Ui::act($r, 'inventory.view'); $n = array_filter(array_map('intval', $r->arr('n')), fn ($x) => $x > 0); if (!$n) return Ui::back('/admin/labels', 'Type how many labels you need.', 'bad'); $h = ''; $c = 0;
    foreach (Db::all('SELECT v.*, p.name FROM variants v JOIN products p ON p.id=v.product_id WHERE v.barcode IS NOT NULL AND v.id IN (' . implode(',', array_map('intval', array_keys($n))) . ') ORDER BY v.sku') as $v) for ($i = 0; $i < min(200, $n[$v['id']]) && $c < 1000; $i++, $c++)
        $h .= '<div class="tag"><div><b>' . Ui::e(mb_substr($v['name'], 0, 42)) . '</b><br>' . Ui::e(Cart::variantLabel($v)) . ($r->p('price') && $v['price_paise'] ? ' <b>' . Ui::m((int) $v['price_paise']) . '</b>' : '') . '</div>' . Barcode::svg($v['barcode']) . '<code>' . Ui::e($v['barcode']) . ' · ' . Ui::e($v['sku']) . '</code></div>';
    return admin_print('Labels', '<div class="sheet">' . $h . '</div>');
});
