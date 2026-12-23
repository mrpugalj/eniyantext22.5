<?php
declare(strict_types=1);
/* Home per role, business dashboard, work queue, global search, saved views, notes, one-time downloads. */

use App\Admin\{Grid, Ui};
use App\{Alerts, Audit, Barcode, Db, HttpException, Jobs, Metrics, Money, Orders, Perm, Queue, Request, Response, Sales, Security};

$router->get('/admin', fn () => Response::redirect('/admin/', 301));

/** Change against the previous period of the same length, in words. */
function admin_delta(int|float|null $now, int|float|null $prev, bool $goodUp = true): string
{
    if ($now === null || $prev === null) return 'No earlier figure';
    if ((float) $prev === 0.0) return $now == 0 ? 'Same as before' : 'Nothing in the period before';
    $p = round(100 * ($now - $prev) / abs($prev), 1);
    return $p == 0 ? 'Same as before' : '<span class="' . (($p > 0) === $goodUp ? 'up' : 'down') . '">' . ($p > 0 ? '▲ ' : '▼ ') . abs($p) . '%</span> vs period before';
}

function admin_kpi(string $label, string $value, string $sub = '', string $href = ''): string
{
    $in = '<span>' . Ui::e($label) . '</span><b>' . $value . '</b>' . ($sub !== '' ? '<small>' . $sub . '</small>' : '');
    return $href !== '' ? '<a class="kpi" href="' . Ui::e($href) . '">' . $in . '</a>' : '<div class="kpi">' . $in . '</div>';
}

$router->get('/admin/', function (Request $r) {
    $u = Ui::staff('dashboard.view');
    $items = Queue::items($u); $q = '';
    foreach (Queue::counts($items) as $k => $c) $q .= '<a class="q p' . $c['prio'] . '" href="/admin/queue?kind=' . $k . '"><b>' . $c['n'] . '</b><span>' . Ui::e(Queue::KINDS[$k][0]) . '</span><small>' . ($c['late'] ? '<span class="late">' . $c['late'] . ' overdue</span>' : 'on time') . ($c['oldest'] ? ' · oldest ' . Ui::age($c['oldest']) : '') . '</small></a>';

    // big shortcuts for the everyday jobs
    $nProd = (int) Db::val("SELECT COUNT(*) FROM products WHERE status<>'archived'"); $nCat = (int) Db::val('SELECT COUNT(*) FROM categories');
    $nNew = Perm::can($u, 'orders.view') ? (int) Db::val("SELECT COUNT(*) FROM orders WHERE placed_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY") : 0;
    $tiles = '';
    foreach ([
        ['products.edit', '/admin/products/new', 'plus', 'Add a product', 'Name, photos, price and sizes', 't-main'],
        ['orders.view', '/admin/orders', 'bag', 'Orders', $nNew ? "$nNew new in the last 24 hours" : 'See and manage every order', ''],
        ['products.view', '/admin/products', 'tag', 'Products', "$nProd products in the shop", ''],
        ['content.edit', '/admin/content?tab=departments', 'grid', 'Categories', "$nCat categories · add or rename", ''],
        ['content.edit', '/admin/content', 'brush', 'Edit website', 'Pages, menu, text and photos', ''],
        ['content.edit', '/admin/content?tab=blocks', 'layout', 'Home page', 'Banners and sections', ''],
        ['shipping.view', '/admin/shipping', 'truck', 'Pack & ship', 'Parcels waiting to go out', ''],
        ['shipping.rules', '/admin/shipping/rules', 'route', 'Delivery charges', 'Boxes, rates and PIN codes', ''],
        ['inventory.adjust', '/admin/inventory', 'box', 'Stock', 'Receive or correct stock', ''],
        ['coupons.edit', '/admin/promotions', 'gift', 'Offers & coupons', 'Discounts and sale prices', ''],
        ['leads.manage', '/admin/support', 'chat', 'Messages', 'Customer enquiries', ''],
        ['settings.edit', '/admin/settings?tab=store', 'store', 'Store settings', 'Shop name, GST, payment, COD', ''],
    ] as [$p, $h, $ic, $t, $d, $cls]) if (Perm::can($u, $p)) $tiles .= '<a class="tile ' . $cls . '" href="' . $h . '">' . Ui::icon($ic) . '<b>' . Ui::e($t) . '</b><small>' . Ui::e($d) . '</small></a>';
    $slide = '';
    if (Perm::can($u, 'products.view') && ($rows = Db::all("SELECT p.*, c.name cat, (SELECT m.file FROM product_media m WHERE m.product_id=p.id ORDER BY m.sort, m.id LIMIT 1) pic, (SELECT MIN(IF(v.active=1,v.price_paise,NULL)) FROM variants v WHERE v.product_id=p.id) price, (SELECT SUM(i.on_hand-i.reserved) FROM variants v JOIN inventory i ON i.variant_id=v.id WHERE v.product_id=p.id) avail FROM products p JOIN categories c ON c.id=p.category_id WHERE p.status<>'archived' ORDER BY p.id DESC LIMIT 12"))) {
        foreach ($rows as $x) $slide .= admin_product_card($x + ['price_to' => null, 'miss' => App\Catalog::missing($x)], false);
        $slide = '<section class="slider"><div class="slider-head"><h2>Latest products</h2><span><button type="button" class="iconb" data-slide="-1" aria-label="Previous">‹</button><button type="button" class="iconb" data-slide="1" aria-label="Next">›</button><a href="/admin/products">See all →</a></span></div><div class="slider-track">' . $slide . '</div></section>';
    }
    $body = ($tiles ? '<section class="tiles" aria-label="Shortcuts">' . $tiles . '</section>' : '') . $slide
        . '<h2>Needs your attention</h2>' . ($q ? '<div class="queues">' . $q . '</div>' : '<p class="empty big">All caught up. Nothing is waiting for you.</p>');

    if (Perm::can($u, 'reports.view')) {
        [$from, $to, $pick, $preset] = Ui::period($r, '/admin/', '7d'); $len = strtotime($to . ' UTC') - strtotime($from . ' UTC'); $pf = gmdate('Y-m-d H:i:s', strtotime($from . ' UTC') - $len);
        $n = Sales::summary($from, $to); $o = Sales::summary($pf, $from); $rq = 'from=' . Ui::ist($from, 'Y-m-d') . '&to=' . Ui::ist(gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') - 1), 'Y-m-d');
        $body .= '<h2>Sales</h2>' . $pick . '<div class="kpis">' . admin_kpi('Net merchandise sales', Ui::m($n['net_sales']), admin_delta($n['net_sales'], $o['net_sales']), '/admin/business?' . $rq) . admin_kpi('Confirmed orders', (string) $n['orders'], admin_delta($n['orders'], $o['orders']), "/admin/orders?tab=confirmed&$rq")
            . admin_kpi('Average order', Ui::m($n['aov']), admin_delta($n['aov'], $o['aov'])) . admin_kpi('Online payments captured', Ui::m($n['captured']), 'less refunds ' . Ui::m($n['refunds']) . ' = ' . Ui::m($n['captured'] - $n['refunds']), "/admin/finance?tab=payments&status=captured&$rq") . '</div><section class="panel"><h2>Net merchandise sales per day</h2>' . Ui::trend(Sales::daily($from, $to)) . '</section>';
    }
    if ($u['role'] === 'catalog') $body .= '<h2>Catalogue</h2><div class="kpis">' . implode('', array_map(fn ($x) => admin_kpi(ucfirst($x['s']), (string) $x['n'], '', '/admin/products?state=' . $x['s']), Db::all("SELECT IF(status='published' AND listing_verified=0,'enquiry',status) s, COUNT(*) n FROM products GROUP BY s ORDER BY n DESC"))) . '</div>';
    if (Perm::can($u, 'orders.view')) {
        $rows = Db::all('SELECT * FROM orders ORDER BY id DESC LIMIT 8');
        $body .= '<h2>Latest orders</h2>' . Ui::table($rows, ['Order' => fn ($x) => '<a href="/admin/orders/' . Ui::e($x['public_id']) . '">#' . $x['number'] . '</a>', 'Placed' => fn ($x) => Ui::ist($x['placed_at']), 'Customer' => fn ($x) => Ui::e($x['name']), 'Total' => fn ($x) => Ui::m((int) $x['total_paise']), 'Payment' => fn ($x) => Ui::pill($x['payment_status']), 'Status' => fn ($x) => Ui::pill($x['status'])], 'No orders yet.');
    }
    if (Perm::can($u, 'products.publish') && ($todo = array_filter(App\Readiness::items(), fn ($x) => !$x[1]))) $body .= '<section class="panel"><h2>Before you sell online</h2><ul class="ready">' . implode('', array_map(fn ($x) => '<li>' . Ui::e($x[0]) . ($x[2] ? ' <a href="' . $x[2] . '">Open</a>' : '') . '</li>', $todo)) . '</ul></section>';
    return Ui::page('overview', 'Hello, ' . explode(' ', $u['name'])[0] . ' 👋', Ui::stamp() . $body, $u);
});

$router->get('/admin/business', function (Request $r) {
    $u = Ui::staff('reports.view');
    [$from, $to, $pick] = Ui::period($r, '/admin/business'); $len = strtotime($to . ' UTC') - strtotime($from . ' UTC');
    $n = Sales::summary($from, $to); $o = Sales::summary(gmdate('Y-m-d H:i:s', strtotime($from . ' UTC') - $len), $from); $m = [Ui::class, 'm'];
    $rq = 'from=' . Ui::ist($from, 'Y-m-d') . '&to=' . Ui::ist(gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') - 1), 'Y-m-d'); $L = fn ($k) => Sales::DEFS[$k][0]; $ord = "/admin/orders?tab=confirmed&$rq"; $fin = "/admin/finance?$rq&tab=";
    $k = fn (string $key, string $href = '', bool $up = true) => admin_kpi($L($key), $m($n[$key]), admin_delta($n[$key], $o[$key], $up), $href);
    $rate = fn (string $key, string $c, string $href, bool $up) => admin_kpi($L($key), $n[$key] === null ? '—' : $n[$key] . '%', $n[$c][1] ? "{$n[$c][0]} of {$n[$c][1]} · " . admin_delta($n[$key], $o[$key], $up) : 'Nothing finished yet', $href);
    $b = '<h2>Goods sold</h2><div class="kpis">' . $k('gmv', $ord) . $k('discounts', $ord . '&offer=1', false) . $k('taken_back', $ord, false) . $k('net_sales', $ord) . $k('tax') . '</div>'
        . '<h2>Orders and buyers</h2><div class="kpis">' . admin_kpi($L('orders'), (string) $n['orders'], admin_delta($n['orders'], $o['orders']), $ord) . admin_kpi($L('aov'), $m($n['aov']), admin_delta($n['aov'], $o['aov'])) . admin_kpi($L('units'), (string) $n['units'], admin_delta($n['units'], $o['units']), "/admin/reports?kind=sku&$rq") . admin_kpi($L('buyers'), (string) $n['buyers'], admin_delta($n['buyers'], $o['buyers']), '/admin/customers?sort=-last') . admin_kpi($L('repeat'), (string) $n['repeat'], $n['buyers'] ? round(100 * $n['repeat'] / $n['buyers']) . '% of buyers' : '', '/admin/customers?min=2') . '</div>'
        . '<h2>Money received</h2><div class="kpis">' . $k('captured', $fin . 'payments&status=captured') . $k('refunds', $fin . 'refunds&status=processed', false) . $k('cod_collected', '/admin/finance?tab=cod') . $k('cod_remitted', '/admin/finance?tab=cod&cod=remitted') . admin_kpi($L('pending_settlement'), $m($n['pending_settlement']), 'Today, all periods', '/admin/finance?tab=payments&settled=no') . '</div>'
        . '<h2>Delivery money</h2><div class="kpis">' . $k('shipping', $ord) . $k('cod_fees', '/admin/orders?tab=confirmed&method=cod&' . $rq) . $k('subsidy', $ord, false) . admin_kpi($L('courier'), $n['courier'] === null ? 'No bills imported' : $m($n['courier']), "{$n['courier_n'][0]} of {$n['courier_n'][1]} booked parcels billed", '/admin/shipping?tab=freight') . '</div>'
        . '<h2>How orders ended</h2><div class="kpis">' . $rate('delivery_rate', 'delivery_n', '/admin/shipping?tab=done', true) . $rate('rto_rate', 'rto_n', '/admin/shipping?tab=rto', false) . $rate('cancel_rate', 'cancel_n', '/admin/orders?tab=confirmed&status=cancelled&' . $rq, false) . $rate('return_rate', 'return_n', '/admin/returns?status=all', false)
        . admin_kpi($L('margin'), $n['margin'] === null ? 'No cost prices recorded' : $m($n['margin']), "{$n['margin_n'][0]} of {$n['margin_n'][1]} order lines have a cost", '/admin/products') . admin_kpi('Conversion', 'Not measured', 'The shop has no visitor analytics') . '</div>'
        . '<section class="panel"><h2>Net merchandise sales per day</h2>' . Ui::trend(Sales::daily($from, $to)) . '</section><div class="grid2">';
    foreach (['sku' => 'Top products', 'category' => 'By category', 'state' => 'By state', 'method' => 'By payment method'] as $w => $t) $b .= '<section class="panel">' . Ui::bars($t, array_map(fn ($x) => [$x['k'], (int) $x['net'], Ui::m((int) $x['net']) . ' · ' . $x['units'] . ' pcs'], Sales::by($w, $from, $to, 8)), 'Net sales') . '</section>';
    $b .= '</div><details class="panel"><summary>What each figure means</summary><dl class="defs">' . implode('', array_map(fn ($d) => '<dt><b>' . Ui::e($d[0]) . '</b></dt><dd>' . Ui::e($d[1]) . '</dd>', Sales::DEFS)) . '</dl><p class="small">Days follow Indian time. Every comparison uses the period of the same length just before. A figure without a base shows “—”, never zero.</p></details>';
    return Ui::page('business', 'Business dashboard', Ui::stamp() . $pick . $b, $u);
});

/* one box for order number, order id, SKU, product code, barcode, AWB, payment / refund / invoice reference, and – with permission – email or phone */
$router->get('/admin/find', function (Request $r) {
    $u = Ui::staff('dashboard.view'); $q = trim($r->q('q')); $n = ltrim($q, '#'); $hits = [];
    if (mb_strlen($q) < 2) return Ui::back('/admin/', 'Type at least 2 characters to search.', 'bad');
    if (Perm::can($u, 'orders.view')) {
        if (preg_match('/^ETO(\d+)-(\d+)$/i', $q, $m) && ($s = Db::val('SELECT s.id FROM shipments s JOIN orders o ON o.id=s.order_id WHERE o.number=? AND s.parcel_no=? AND s.kind="forward"', [$m[1], $m[2]])) && Perm::can($u, 'shipping.view')) return Response::redirect('/admin/shipping/' . $s . '/pack');
        foreach (Db::all('SELECT DISTINCT o.number, o.public_id, o.name, o.status FROM orders o LEFT JOIN payments p ON p.order_id=o.id LEFT JOIN shipments s ON s.order_id=o.id LEFT JOIN refunds f ON f.order_id=o.id LEFT JOIN invoices i ON i.order_id=o.id
            WHERE o.number=? OR o.public_id=? OR p.provider_payment_id=? OR p.provider_order_id=? OR s.awb=? OR f.provider_refund_id=? OR i.number=? LIMIT 20', [ctype_digit($n) && strlen($n) < 10 ? $n : -1, $n, $q, $q, $q, $q, $q]) as $x) $hits[] = ['Order #' . $x['number'] . ' · ' . $x['name'] . ' · ' . $x['status'], '/admin/orders/' . $x['public_id']];
    }
    if (Perm::can($u, 'products.view')) foreach (Db::all('SELECT DISTINCT p.id, p.code, p.name FROM products p LEFT JOIN variants v ON v.product_id=p.id WHERE p.code=? OR v.sku=? OR v.barcode=? OR p.name LIKE ? LIMIT 20', [$q, $q, $q, Grid::like($q)]) as $x) $hits[] = [$x['code'] . ' · ' . $x['name'], '/admin/products/' . $x['id']];
    if (Perm::can($u, 'customers.view')) { $d = preg_replace('/\D/', '', $q); foreach (Db::all('SELECT id, name FROM customers WHERE email=? OR (? <> "" AND phone=?) OR name LIKE ? LIMIT 20', [strtolower($q), strlen($d) >= 10 ? substr($d, -10) : '', substr($d, -10), Grid::like($q)]) as $x) $hits[] = ['Customer · ' . $x['name'], '/admin/customers/' . $x['id']]; Audit::log('search.customer', 'search', substr(Security::hash($q), 0, 12)); }
    if (Perm::can($u, 'returns.view') && ($x = Db::one('SELECT id, public_id FROM return_requests WHERE public_id=?', [$q]))) $hits[] = ['Return ' . $x['public_id'], '/admin/returns/' . $x['id']];
    if (Perm::can($u, 'leads.manage') && ($x = Db::one('SELECT id, name FROM enquiries WHERE public_id=?', [$q]))) $hits[] = ['Conversation · ' . $x['name'], '/admin/support/' . $x['id']];
    if (count($hits) === 1) return Response::redirect($hits[0][1]);
    return Ui::page('', 'Search: ' . $q, $hits ? '<section class="panel"><ul class="hits">' . implode('', array_map(fn ($h) => '<li><a href="' . Ui::e($h[1]) . '">' . Ui::e($h[0]) . '</a></li>', $hits)) . '</ul></section>' : '<p class="empty big">Nothing found. Search uses exact order numbers, SKUs, barcodes, tracking and payment references, and full email addresses or phone numbers.</p>', $u);
});

$router->post('/admin/views', function (Request $r) {
    $u = Ui::act($r, 'dashboard.view'); $s = preg_replace('/[^a-z-]/', '', $r->p('screen')); parse_str($r->p('query'), $q);
    if ($r->p('name') !== '' && $s !== '') Db::run('INSERT INTO saved_views (staff_id, screen, name, query) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE query=VALUES(query)', [$u['id'], $s, mb_substr($r->p('name'), 0, 60), mb_substr(http_build_query($q), 0, 500)]);
    return Ui::back(admin_ref($r), 'View saved.');
});
$router->post('/admin/views/{id}/delete', function (Request $r, array $a) { $u = Ui::act($r, 'dashboard.view'); Db::run('DELETE FROM saved_views WHERE id=? AND staff_id=?', [(int) $a['id'], $u['id']]); return Ui::back(admin_ref($r), 'View removed.'); });

/** The admin page a form was sent from (path and filters), never an outside address. */
function admin_ref(Request $r, string $default = '/admin/'): string
{
    $p = parse_url($r->header('referer')); $path = $p['path'] ?? '';
    return str_starts_with($path, '/admin/') ? $path . (isset($p['query']) ? '?' . $p['query'] : '') : $default;
}

$router->get('/admin/queue', function (Request $r) {
    $u = Ui::staff('dashboard.view'); $kind = isset(Queue::KINDS[$r->q('kind')]) ? $r->q('kind') : '';
    $all = Queue::items($u); $items = array_values(array_filter($all, fn ($i) => ($kind === '' || $i['kind'] === $kind) && ($r->q('mine') !== '1' || (int) ($i['claim']['assignee_id'] ?? 0) === (int) $u['id'])));
    $opts = ['' => 'Everything (' . count($all) . ')']; foreach (Queue::counts($all) as $k => $c) $opts[$k] = Queue::KINDS[$k][0] . " ({$c['n']})";
    $f = Grid::filters($r, '/admin/queue', ['kind' => ['Kind', $opts], 'mine' => ['Owner', ['' => 'Anyone', '1' => 'Only mine']]]); $work = Perm::can($u, 'queue.work');
    $done = Db::all('SELECT q.*, s.name FROM queue_claims q LEFT JOIN staff_users s ON s.id=q.resolved_by WHERE q.resolved_at IS NOT NULL ORDER BY q.resolved_at DESC LIMIT 25');
    return Ui::page('queue', 'Work queue', $f . Ui::table($items, [
        'Priority' => fn ($i) => '<span class="pill ' . ['', 'p-failed', 'p-pending', ''][$i['prio']] . '">' . ['', 'urgent', 'normal', 'low'][$i['prio']] . '</span>',
        'What' => fn ($i) => '<b>' . Ui::e($i['label']) . '</b><br>' . Ui::e($i['what']) . '<br><small class="muted">Next: ' . Ui::e($i['next']) . '</small>', 'Waiting' => fn ($i) => $i['at'] ? Ui::age($i['at']) : '—',
        'Due' => fn ($i) => $i['due'] ? '<span class="' . ($i['late'] ? 'warnc' : '') . '">' . Ui::ist($i['due'], 'd M, H:i') . ($i['late'] ? ' (late)' : '') . '</span>' : '—', 'Owner' => fn ($i) => Ui::e($i['claim']['name'] ?? '—') . (!empty($i['claim']['note']) ? '<br><small>' . Ui::e($i['claim']['note']) . '</small>' : ''),
        '' => fn ($i) => '<a class="btn sm" href="' . Ui::e($i['href']) . '">Open</a> ' . (!$work ? '' : Ui::button('/admin/queue/claim', 'Take', ['key' => $i['key']], 'ghost') . (isset($i['job']) && Perm::can($u, 'system.view') ? Ui::button('/admin/queue/retry', 'Retry', ['job' => $i['job']], 'ghost') : '')
            . '<details><summary>Note, due date, done</summary><form method="post" action="/admin/queue/resolve" class="stack">' . Ui::csrf() . '<input type="hidden" name="key" value="' . Ui::e($i['key']) . '"><input name="note" required maxlength="500" placeholder="What happened?" aria-label="Note"><input type="date" name="due" aria-label="New due date"><div class="row"><button class="btn sm ghost" name="do" value="note">Save note</button><button class="btn sm" name="do" value="done">Mark done</button></div></form></details>')], 'Nothing is waiting.')
        . '<details class="panel"><summary>Finished lately</summary><p class="small muted">An item that is still wrong after a day comes back by itself.</p>' . Ui::table($done, ['When' => fn ($x) => Ui::ist($x['resolved_at']), 'Item' => 'item_key', 'By' => 'name', 'What fixed it' => 'note']) . '</details>', $u);
});

$router->post('/admin/queue/claim', function (Request $r) {
    $u = Ui::act($r, 'queue.work');
    $k = mb_substr($r->p('key'), 0, 80);
    Db::run('INSERT INTO queue_claims (item_key, assignee_id) VALUES (?,?) ON DUPLICATE KEY UPDATE assignee_id=VALUES(assignee_id), resolved_at=NULL', [$k, $u['id']]);
    Audit::log('queue.claim', 'queue', $k);
    return Ui::back(admin_ref($r, '/admin/queue'), 'You own this item now.');
});

$router->post('/admin/queue/resolve', function (Request $r) {
    $u = Ui::act($r, 'queue.work'); $k = mb_substr($r->p('key'), 0, 80); $note = mb_substr($r->p('note'), 0, 500);
    if ($note === '') return Ui::back(admin_ref($r, '/admin/queue'), 'Write what happened.', 'bad');
    $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', $r->p('due')) ? gmdate('Y-m-d H:i:s', strtotime($r->p('due') . ' 18:00 UTC') - 19800) : null; $done = $r->p('do') !== 'note';
    Db::run('INSERT INTO queue_claims (item_key, assignee_id, resolved_at, resolved_by, note, due_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE resolved_at=VALUES(resolved_at), resolved_by=VALUES(resolved_by), note=VALUES(note), due_at=COALESCE(VALUES(due_at), due_at)', [$k, $u['id'], $done ? Db::now() : null, $done ? $u['id'] : null, $note, $due]);
    if ($done && str_starts_with($k, 'mismatch:') && Perm::can($u, 'payments.reconcile')) Db::run("UPDATE recon_mismatches SET status='resolved', resolution_note=?, resolved_by=? WHERE id=?", [$note, $u['id'], (int) substr($k, 9)]);
    Audit::log($done ? 'queue.resolve' : 'queue.note', 'queue', $k, [], $note);
    return Ui::back(admin_ref($r, '/admin/queue'), $done ? 'Marked done.' : 'Note saved.');
});

$router->post('/admin/queue/retry', function (Request $r) {
    Ui::act($r, 'system.view');
    Jobs::retry($r->int('job'));
    Audit::log('job.retry', 'job', $r->int('job'));
    return Ui::back(admin_ref($r, '/admin/queue'), 'Task queued again. It runs within a minute.');
});

$router->post('/admin/notes', function (Request $r) {
    $types = ['order' => 'orders.note', 'customer' => 'customers.view', 'enquiry' => 'leads.manage', 'return' => 'returns.view', 'product' => 'products.edit', 'shipment' => 'shipping.manage'];
    $type = $r->p('type');
    if (!isset($types[$type])) throw HttpException::notFound();
    $u = Ui::act($r, $types[$type]);
    $body = mb_substr($r->p('body'), 0, 2000);
    if ($body !== '') {
        Db::insert('notes', ['target_type' => $type, 'target_id' => $r->int('id'), 'staff_id' => $u['id'], 'body' => $body]);
        Audit::log('note.add', $type, $r->int('id'));
    }
    return Ui::back(admin_ref($r), 'Note saved.');
});

/* single-use, 15-minute export download, only for the staff member who created it */
$router->get('/admin/download/{token}', function (Request $r, array $a) {
    $u = Ui::staff('dashboard.view');
    $f = Db::tx(function () use ($a, $u) {
        $f = Db::one('SELECT * FROM export_files WHERE token_hash=? FOR UPDATE', [hash('sha256', $a['token'])]);
        if (!$f || (int) $f['staff_id'] !== (int) $u['id'] || $f['downloaded_at'] || strtotime($f['expires_at'] . ' UTC') < time()) return null;
        Db::run('UPDATE export_files SET downloaded_at=UTC_TIMESTAMP() WHERE id=?', [$f['id']]);
        return $f;
    });
    if (!$f) return Ui::back('/admin/reports', 'That download link has expired or was already used. Create the export again.', 'bad');
    $path = BASE_ROOT . '/storage/exports/' . basename($f['file']);
    $body = is_file($path) ? (string) file_get_contents($path) : '';
    @unlink($path);
    if ($body === '') return Ui::back('/admin/reports', 'That file is no longer on the server. Create the export again.', 'bad');
    Audit::log('export.download', 'export', $f['label'], ['rows' => $f['rows_count']], $f['reason']);
    $ext = $f['fmt'] === 'tsv' ? 'txt' : 'csv';
    return Response::text($body, ($ext === 'txt' ? 'text/tab-separated-values' : 'text/csv') . '; charset=utf-8', 200, ['Content-Disposition' => 'attachment; filename="' . preg_replace('/[^a-z0-9_-]/i', '-', $f['label']) . '-' . gmdate('Ymd-His', time() + 19800) . '.' . $ext . '"', 'Cache-Control' => 'private, no-store']);
});

$router->post('/admin/alerts/check', function (Request $r) { Ui::act($r, 'system.view'); Alerts::check(); return Ui::back('/admin/settings?tab=system', 'Alert checks ran.'); });
