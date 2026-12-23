<?php
declare(strict_types=1);
/* Orders: one list with work tabs, bulk actions that are previewed first, and an order page that offers only what the current state allows. */

use App\Admin\{Grid, Ui};
use App\{Audit, Barcode, Db, HttpException, Invoices, Jobs, Money, Orders, Perm, Request, Response, Security, Session};
use App\Payments\Payments;

const ADMIN_ORDER_TABS = ['all' => 'All', 'cod' => 'COD to confirm', 'pack' => 'To pack', 'hold' => 'On hold', 'shipped' => 'Shipped', 'done' => 'Delivered', 'unpaid' => 'Not paid', 'cancelled' => 'Cancelled', 'confirmed' => 'Counted as sales'];

/** order_id => bulk action => '' when allowed, otherwise the reason it is skipped. */
function admin_order_skip(array $o, string $act): string
{
    return match ($act) {
        'packing' => !in_array($o['status'], ['paid', 'confirmed'], true) ? 'Status is ' . $o['status'] : ($o['hold_reason'] ? 'On hold' : ($o['cod_check'] === 'to_verify' ? 'COD order is not confirmed yet' : '')),
        'resend' => $o['confirmed_at'] === null || in_array($o['status'], ['cancelled', 'expired'], true) ? 'Not a confirmed order' : '',
        'close' => $o['status'] !== 'delivered' ? 'Not delivered' : (Db::val("SELECT 1 FROM return_requests WHERE order_id=? AND status NOT IN ('closed','rejected')", [$o['id']]) ? 'A return is open' : ''),
        default => 'Unknown action',
    };
}
const ADMIN_ORDER_BULK = ['packing' => ['Mark as being packed', 'orders.transition'], 'resend' => ['Send the confirmation email again', 'orders.note'], 'close' => ['Close (completed)', 'orders.transition']];

function admin_order_link(array $o): string { return '<a href="/admin/orders/' . Ui::e($o['public_id']) . '">#' . (int) $o['number'] . '</a>'; }

$router->get('/admin/orders', function (Request $r) {
    $u = Ui::staff('orders.view');
    $tab = isset(ADMIN_ORDER_TABS[$r->q('tab')]) ? $r->q('tab') : 'all'; $w = []; $a = [];
    $cond = ['cod' => "o.cod_check='to_verify' AND o.status='confirmed'", 'pack' => "o.status IN ('paid','confirmed','packing') AND o.hold_reason IS NULL AND o.cod_check<>'to_verify'", 'hold' => 'o.hold_reason IS NOT NULL', 'shipped' => "o.status IN ('shipped','rto')",
        'done' => "o.status IN ('delivered','closed')", 'unpaid' => "o.status IN ('pending_payment','expired')", 'cancelled' => "o.status='cancelled'", 'confirmed' => "o.kind='sale' AND o.confirmed_at IS NOT NULL"];
    if (isset($cond[$tab])) $w[] = $cond[$tab];
    if (isset(Orders::TRANSITIONS[$r->q('status')])) { $w[] = 'o.status=?'; $a[] = $r->q('status'); }
    if (in_array($r->q('method'), ['prepaid', 'cod'], true)) { $w[] = 'o.payment_method=?'; $a[] = $r->q('method'); }
    if ($r->q('offer') === '1') $w[] = '(o.discount_paise > 0 OR o.promo_paise > 0)';
    if ($r->q('state') !== '') { $w[] = 'o.ship_state=?'; $a[] = $r->q('state'); }
    if ($r->q('sku') !== '') { $w[] = 'EXISTS (SELECT 1 FROM order_items x LEFT JOIN products xp ON xp.id=x.product_id WHERE x.order_id=o.id AND (x.sku=? OR xp.code=?))'; array_push($a, $r->q('sku'), $r->q('sku')); }
    if (($q = $r->q('q')) !== '') {
        $d = preg_replace('/\D/', '', $q); $w[] = '(o.number=? OR o.public_id=? OR o.email=? OR (?<>\'\' AND o.phone=?) OR o.name LIKE ? OR EXISTS (SELECT 1 FROM shipments s WHERE s.order_id=o.id AND s.awb=?))';
        array_push($a, strlen($d) < 10 ? (int) $d : -1, $q, strtolower($q), strlen($d) >= 10 ? '1' : '', substr($d, -10), Grid::like($q), $q);
    }
    if ($r->q('paid') === '1') $w[] = 'o.first_paid_at IS NOT NULL';
    Grid::dates($r, $r->q('paid') === '1' ? 'o.first_paid_at' : ($tab === 'confirmed' ? 'o.confirmed_at' : 'o.placed_at'), $w, $a);
    $st = ['' => 'Any']; foreach (Orders::TRANSITIONS as $s => $_) $st[$s] = Orders::LABELS[$s] ?? $s;
    $states = ['' => 'Any']; foreach (Db::all('SELECT DISTINCT ship_state s FROM orders ORDER BY s') as $s) $states[$s['s']] = $s['s'];
    $bulk = ''; foreach (ADMIN_ORDER_BULK as $k => [$l, $p]) if (Perm::can($u, $p)) $bulk .= '<option value="' . $k . '">' . $l . '</option>';
    $grid = Grid::render($r, ['screen' => 'orders', 'path' => '/admin/orders', 'reset' => 'tab=' . $tab, 'id' => 'o.id', 'from' => 'orders o', 'where' => $w, 'args' => $a, 'sort' => '-placed', 'empty' => 'No orders here.',
        'select' => "o.*, (SELECT SUM(qty) FROM order_items i WHERE i.order_id=o.id) pcs, (SELECT GROUP_CONCAT(DISTINCT s.awb SEPARATOR ', ') FROM shipments s WHERE s.order_id=o.id AND s.kind='forward') awbs",
        'filters' => Grid::filters($r, '/admin/orders', ['q' => ['Order, email, mobile, name or AWB', 'search'], 'status' => ['Status', $st], 'method' => ['Payment', ['' => 'Any', 'prepaid' => 'Online', 'cod' => 'Cash on delivery']], 'state' => ['State', $states], 'sku' => ['SKU or product code', 'text'], 'from' => ['From', 'date'], 'to' => ['To', 'date']], ['tab' => $tab]),
        'bulk' => $bulk ? '<form id="bulk" method="post" action="/admin/orders/bulk" class="row wrap bulkbar">' . Ui::csrf() . '<label class="f"><span>With the ticked orders</span><select name="action">' . $bulk . '</select></label><button class="btn sm">Check first…</button></form>' : '',
        'cols' => [
            'pick' => ['l' => '', 'th' => '<input type="checkbox" data-all="ids[]" aria-label="Tick all orders on this page">', 'h' => fn ($o) => '<input type="checkbox" name="ids[]" value="' . $o['id'] . '" form="bulk" aria-label="Tick order ' . $o['number'] . '">'],
            'number' => ['l' => 'Order', 's' => 'o.number', 'h' => fn ($o) => admin_order_link($o) . ($o['kind'] === 'exchange' ? ' <small>replacement</small>' : '')],
            'placed' => ['l' => 'Placed', 's' => 'o.placed_at', 'h' => fn ($o) => Ui::ist($o['placed_at'])],
            'name' => ['l' => 'Customer', 's' => 'o.name', 'h' => fn ($o) => Ui::e($o['name']) . '<br><small class="muted">' . Ui::e($o['ship_city']) . '</small>'],
            'pcs' => ['l' => 'Pieces', 'n' => 1, 'h' => 'pcs'],
            'total' => ['l' => 'Total', 'n' => 1, 's' => 'o.total_paise', 't' => 'SUM(o.total_paise)', 'tf' => Grid::money(), 'h' => fn ($o) => Ui::m((int) $o['total_paise'])],
            'refunded' => ['l' => 'Refunded', 'n' => 1, 'off' => 1, 's' => 'o.refunded_paise', 't' => 'SUM(o.refunded_paise)', 'tf' => Grid::money(), 'h' => fn ($o) => Ui::m((int) $o['refunded_paise'])],
            'pay' => ['l' => 'Payment', 's' => 'o.payment_status', 'h' => fn ($o) => Ui::pill($o['payment_status'])],
            'status' => ['l' => 'Status', 's' => 'o.status', 'h' => fn ($o) => Ui::pill($o['status']) . ($o['hold_reason'] ? '<br><small class="warnc">' . Ui::e(Orders::HOLDS[$o['hold_reason']] ?? $o['hold_reason']) . '</small>' : '')],
            'awb' => ['l' => 'Tracking', 'h' => 'awbs'], 'state' => ['l' => 'State', 'off' => 1, 's' => 'o.ship_state', 'h' => 'ship_state'], 'coupon' => ['l' => 'Coupon', 'off' => 1, 'h' => 'coupon_codes'],
            'ship' => ['l' => 'Delivery', 'n' => 1, 'off' => 1, 's' => 'o.shipping_paise', 't' => 'SUM(o.shipping_paise)', 'tf' => Grid::money(), 'h' => fn ($o) => Ui::m((int) $o['shipping_paise'])],
        ]]);
    return Ui::page('orders', 'Orders', Ui::tabs('/admin/orders', ADMIN_ORDER_TABS, $tab) . $grid . (Perm::can($u, 'finance.view') ? '<p><a href="/admin/reports?tab=exports&set=orders">Download orders</a></p>' : ''), $u);
});

/* bulk: check → confirm → result per order */
$router->post('/admin/orders/bulk', function (Request $r) {
    $act = $r->p('action'); $u = Ui::act($r, ADMIN_ORDER_BULK[$act][1] ?? 'settings.edit'); $ids = array_slice(array_map('intval', $r->arr('ids')), 0, 200);
    if (!$ids) return Ui::back(Ui::last('orders', 'orders'), 'Tick at least one order first.', 'bad');
    $rows = Db::all('SELECT * FROM orders WHERE id IN (' . implode(',', $ids) . ') ORDER BY number'); $ok = [];
    foreach ($rows as &$o) { $o['skip'] = admin_order_skip($o, $act); if ($o['skip'] === '') $ok[] = (int) $o['id']; } unset($o);
    $form = $ok ? '<form method="post" action="/admin/orders/bulk/run" class="row wrap">' . Ui::csrf() . '<input type="hidden" name="action" value="' . Ui::e($act) . '"><input type="hidden" name="ids" value="' . implode(',', $ok) . '">' . ($act === 'close' ? Ui::input('reason', 'Reason', '', 'text', 'required maxlength="200"') : '') . '<button class="btn">' . Ui::e(ADMIN_ORDER_BULK[$act][0]) . ' (' . count($ok) . ')</button></form>' : '<p>None of these orders can take this action.</p>';
    return Ui::page('orders', ADMIN_ORDER_BULK[$act][0], '<section class="panel"><p><b>' . count($ok) . '</b> of ' . count($rows) . ' orders will change. The others are skipped. Nothing has changed yet.</p>' . $form . '</section>'
        . Ui::table($rows, ['Order' => fn ($o) => admin_order_link($o), 'Customer' => 'name', 'Status' => fn ($o) => Ui::pill($o['status']), 'What happens' => fn ($o) => $o['skip'] === '' ? '✓ Will change' : '<span class="warnc">Skipped: ' . Ui::e($o['skip']) . '</span>']), $u);
});
$router->post('/admin/orders/bulk/run', function (Request $r) {
    $act = $r->p('action'); $u = Ui::act($r, ADMIN_ORDER_BULK[$act][1] ?? 'settings.edit'); $out = [];
    if ($act === 'close' && $r->p('reason') === '') return Ui::back(Ui::last('orders', 'orders'), 'Give a reason.', 'bad');
    foreach (array_slice(array_map('intval', explode(',', $r->p('ids'))), 0, 200) as $id) {
        $o = Db::one('SELECT * FROM orders WHERE id=?', [$id]); if (!$o) continue; $why = admin_order_skip($o, $act);
        try {
            if ($why !== '') throw new DomainException($why);
            match ($act) { 'packing' => Orders::transition($id, 'packing', 'staff', (int) $u['id'], 'Bulk: being packed'), 'close' => Orders::transition($id, 'closed', 'staff', (int) $u['id'], $r->p('reason')), 'resend' => admin_resend($o, (int) $u['id']) };
            $out[] = $o + ['res' => '✓ Done'];
        } catch (DomainException $e) { $out[] = $o + ['res' => 'Skipped: ' . $e->getMessage()]; }
    }
    Audit::log('order.bulk_' . $act, 'orders', (string) count($out), ['orders' => array_column($out, 'number')], $r->p('reason'));
    return Ui::page('orders', 'Result', Ui::table($out, ['Order' => fn ($o) => admin_order_link($o), 'Result' => 'res']) . '<p><a class="btn" href="' . Ui::e(Ui::last('orders', 'orders')) . '">Back to orders</a></p>', $u);
});

function admin_resend(array $o, int $staffId): void
{
    if (!Security::throttle('resend:' . $o['id'], 3, 86400)) throw new DomainException('The confirmation was already sent again 3 times today.');
    Jobs::push('notify.order_confirmed', ['order_id' => (int) $o['id']]); Orders::event((int) $o['id'], 'confirmation_resent', '', 'staff', $staffId);
}

/** Packing slips: items and codes only, no phone, email or price. */
$router->get('/admin/orders/slips', function (Request $r) {
    Ui::staff('orders.view'); $ids = array_slice(array_map('intval', explode(',', $r->q('ids'))), 0, 100); $h = '';
    foreach (Db::all("SELECT s.*, o.number, o.name, o.ship_city, o.ship_pin FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.id IN (" . implode(',', $ids) . ") AND s.kind='forward' ORDER BY s.id") as $s) {
        $h .= '<article class="label"><h2>Order #' . $s['number'] . ($s['parcel_count'] > 1 ? " · parcel {$s['parcel_no']} of {$s['parcel_count']}" : '') . '</h2>' . Barcode::svg(Barcode::forOrder((int) $s['number'], (int) $s['parcel_no'])) . '<p>' . Barcode::forOrder((int) $s['number'], (int) $s['parcel_no']) . '</p><p>' . Ui::e($s['name'] . ', ' . $s['ship_city'] . ' ' . $s['ship_pin']) . '<br>Box: ' . Ui::e($s['preset_name'] ?: 'choose') . ' · planned ' . (int) $s['weight_g'] . ' g</p>'
            . Ui::table(\App\Shipping\Shipping::items($s), ['✓' => fn () => '☐', 'SKU' => 'sku', 'Item' => fn ($i) => Ui::e($i['name'] . ' ' . (json_decode((string) $i['snapshot'], true)['variant'] ?? '')), 'Qty' => 'qty']) . '</article>';
    }
    return admin_print('Packing slips', $h ?: '<p>Nothing to print.</p>');
});

/** A bare page for the printer. */
function admin_print(string $title, string $body): Response
{
    return Response::html('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . Ui::e($title) . '</title><link rel="stylesheet" href="/' . \App\View::asset('assets/css/admin.css') . '"><script src="/' . \App\View::asset('assets/js/admin.js') . '" defer></script></head><body class="doc"><p class="noprint"><button class="btn" data-print>Print</button></p>' . $body . '</body></html>', 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
}

$router->get('/admin/orders/{pid}', function (Request $r, array $a) {
    $u = Ui::staff('orders.view'); $o = Orders::byPublicId($a['pid']) ?? throw HttpException::notFound();
    $id = (int) $o['id']; $url = '/admin/orders/' . $o['public_id']; $can = fn (string $p) => Perm::can($u, $p); $m = fn ($p) => Ui::m($p === null ? null : (int) $p); $cod = $o['payment_method'] === 'cod';
    $seen = Session::get('reveal:order:' . $id) === true; $items = Orders::items($id);
    $ships = Db::all('SELECT * FROM shipments WHERE order_id=? ORDER BY kind, parcel_no, id', [$id]); $moving = (bool) array_filter($ships, fn ($s) => $s['kind'] === 'forward' && $s['status'] !== 'cancelled' && ($s['provider_shipment_id'] || $s['awb'] || $s['packed_at'] || $s['booking_state'] !== 'idle'));
    $contact = $seen ? Ui::e($o['email']) . ' · ' . Ui::e($o['phone']) : Ui::e(Security::maskEmail($o['email'])) . ' · ' . Ui::e(Security::maskPhone($o['phone'])) . ($can('customers.reveal') ? ' ' . Ui::button("$url/reveal", 'Show full contact', [], 'ghost', true) : '');
    $addr = $seen ? Ui::e(implode(', ', array_filter([$o['ship_line1'], $o['ship_line2'], $o['ship_city'], $o['ship_state'], $o['ship_pin']]))) : Ui::e($o['ship_city'] . ', ' . $o['ship_state'] . ' ' . $o['ship_pin']) . ' <small class="muted">(street hidden)</small>';
    $hist = Db::one("SELECT COUNT(*) n, COALESCE(SUM(o.status IN ('rto')),0) rto, COALESCE(SUM(o.status='cancelled'),0) c, MIN(confirmed_at) f FROM orders o WHERE o.email=? AND o.confirmed_at IS NOT NULL AND o.id<>?", [$o['email'], $id]);

    $head = '<div class="cards">' . Ui::card('Status', Ui::pill($o['status']), $o['hold_reason'] ? '<span class="warnc">' . Ui::e(Orders::HOLDS[$o['hold_reason']] ?? $o['hold_reason']) . '</span>' : '') . Ui::card('Payment', Ui::pill($o['payment_status']), $cod ? 'Cash on delivery' . ($o['cod_check'] !== 'none' ? ' · ' . str_replace('_', ' ', $o['cod_check']) : '') : 'Online')
        . Ui::card('Total', $m($o['total_paise']), $o['refunded_paise'] ? 'Refunded ' . $m($o['refunded_paise']) : '') . Ui::card('Placed', Ui::ist($o['placed_at']), $o['confirmed_at'] ? 'Confirmed ' . Ui::ist($o['confirmed_at'], 'd M, H:i') : 'Not confirmed') . '</div>';
    if ($o['parent_order_id'] && ($p = Db::one('SELECT number, public_id FROM orders WHERE id=?', [$o['parent_order_id']]))) $head .= '<p>Replacement for order ' . admin_order_link($p) . '.</p>';

    // what can be done from here
    $act = '';
    if ($o['cod_check'] === 'to_verify' && $o['status'] === 'confirmed' && $can('orders.transition')) $act .= '<form method="post" action="' . $url . '/cod-check" class="stack">' . Ui::csrf() . '<p><b>Phone the customer to confirm this cash-on-delivery order.</b> It is not booked before that.</p>' . Ui::input('reason', 'What did they say?', '', 'text', 'required maxlength="200"') . '<div class="row"><button class="btn sm" name="ok" value="1">Confirmed</button>' . ($can('orders.cancel') ? '<button class="btn sm danger" name="ok" value="0">Refused: cancel order</button>' : '') . '</div></form>';
    if ($o['hold_reason'] === 'out_of_stock' && $can('orders.transition')) $act .= '<div class="stack"><p class="warnc"><b>Paid, but the stock was sold meanwhile.</b> Receive stock and allocate it, or cancel and refund.</p>' . Ui::button("$url/allocate", 'Allocate stock now') . '</div>';
    if ($can('orders.transition')) foreach (Orders::TRANSITIONS[$o['status']] ?? [] as $to => $who) if (in_array('staff', $who, true) && $to !== 'cancelled') $act .= Ui::button("$url/transition", 'Mark ' . strtolower(Orders::LABELS[$to] ?? $to), ['to' => $to], '', true);
    $act .= '<div class="row wrap">' . ($o['confirmed_at'] ? '<a class="btn sm ghost" href="' . $url . '/invoice" target="_blank" rel="noopener">Invoice</a>' : '') . ($ships ? '<a class="btn sm ghost" href="/admin/orders/slips?ids=' . implode(',', array_column($ships, 'id')) . '" target="_blank" rel="noopener">Packing slip</a>' : '')
        . ($can('orders.note') && $o['confirmed_at'] ? Ui::button("$url/resend", 'Email confirmation again', [], 'ghost') : '') . ($can('orders.cancel') ? Ui::button("$url/revoke-links", 'Cancel old order links', [], 'ghost', false, 'Links in earlier emails stop working. Use this when a link was shared by mistake.') : '')
        . (!$cod && in_array($o['status'], ['pending_payment', 'expired'], true) && $can('payments.reconcile') ? Ui::button("$url/sync", 'Ask the gateway again', [], 'ghost') : '') . '</div>';
    if (in_array('staff', Orders::TRANSITIONS[$o['status']]['cancelled'] ?? [], true) && $can('orders.cancel')) {
        $left = in_array($o['payment_status'], ['paid', 'partially_refunded'], true) && !$cod ? Payments::refundable($o) : 0;
        if ($left > 0) $act .= $can('payments.refund') ? Ui::button("$url/cancel-refund", 'Cancel and refund ' . Money::format($left), [], 'danger', true, 'Refund ' . Money::format($left) . ' and cancel the order?') : '<p class="small muted">Finance or the owner must cancel a paid order, because it needs a refund.</p>';
        else $act .= Ui::button("$url/transition", 'Cancel order', ['to' => 'cancelled'], 'danger', true, 'Cancel this order? Stock goes back on sale.');
    }
    $cust = '<section class="panel"><h2>Customer</h2><p><b>' . Ui::e($o['name']) . '</b><br>' . $contact . '</p><p>' . $addr . '</p><p class="small">' . ($hist['n'] ? "{$hist['n']} other confirmed orders with this email" . ($hist['rto'] ? ", {$hist['rto']} came back undelivered" : '') . ($hist['c'] ? ", {$hist['c']} cancelled" : '') : 'First confirmed order with this email') . '. ' . ($o['customer_id'] && $can('customers.view') ? '<a href="/admin/customers/' . (int) $o['customer_id'] . '">Customer record</a>' : '') . '</p>' . ($seen && !$moving && $can('orders.transition') && in_array($o['status'], ['paid', 'confirmed', 'packing'], true) ? '<details><summary>Correct the address</summary><form method="post" action="' . $url . '/address" class="stack">' . Ui::csrf() . '<p class="small">State and PIN cannot change here, because delivery price and GST depend on them.</p>' . Ui::input('name', 'Name', $o['name'], 'text', 'required') . Ui::input('phone', 'Mobile', $o['phone'], 'text', 'required') . Ui::input('line1', 'House and street', $o['ship_line1'], 'text', 'required') . Ui::input('line2', 'Area or landmark', $o['ship_line2']) . Ui::input('city', 'Town', $o['ship_city'], 'text', 'required') . Ui::input('reason', 'Why', '', 'text', 'required maxlength="200"') . '<button class="btn sm">Save address</button></form></details>' : '') . ($o['notes'] ? '<p class="small"><b>Order note:</b> ' . Ui::e($o['notes']) . '</p>' : '') . '</section>';

    $partial = $can('orders.cancel') && in_array($o['status'], ['paid', 'confirmed', 'packing'], true) && !$moving && array_sum(array_column($items, 'qty')) - array_sum(array_column($items, 'cancelled_qty')) > 1;
    $cols = ['SKU' => fn ($i) => $i['product_id'] && $can('products.view') ? '<a href="/admin/products/' . $i['product_id'] . '">' . Ui::e($i['sku']) . '</a>' : Ui::e($i['sku']), 'Item' => fn ($i) => Ui::e($i['name']) . (($v = json_decode((string) $i['snapshot'], true)['variant'] ?? '') ? '<br><small>' . Ui::e($v) . '</small>' : ''), 'Qty' => 'qty',
        'Price' => fn ($i) => $m($i['unit_price_paise']) . ($i['list_price_paise'] > $i['unit_price_paise'] ? '<br><small><s>' . $m($i['list_price_paise']) . '</s></small>' : ''), 'Coupon' => fn ($i) => $i['discount_paise'] ? '−' . $m($i['discount_paise']) : '—', 'GST' => fn ($i) => ((int) $i['tax_rate_bp'] / 100) . '% · ' . $m($i['tax_paise']), 'Line total' => fn ($i) => $m($i['line_total_paise']),
        'Cancelled / returned' => fn ($i) => $i['cancelled_qty'] . ' / ' . $i['returned_qty'], 'Weight' => fn ($i) => $i['unit_weight_g'] ? $i['unit_weight_g'] . ' g' : '—'];
    if ($partial) $cols['Cancel pieces'] = fn ($i) => '<input form="partial" type="number" name="c[' . $i['id'] . ']" min="0" max="' . ((int) $i['qty'] - (int) $i['cancelled_qty'] - (int) $i['returned_qty']) . '" value="0" aria-label="Pieces of ' . Ui::e($i['sku']) . ' to cancel">';
    $tot = '<dl class="totals"><dt>Items</dt><dd>' . $m($o['subtotal_paise']) . '</dd>' . ($o['promo_paise'] ? '<dt>Offers already taken off</dt><dd>' . $m($o['promo_paise']) . '</dd>' : '') . ($o['discount_paise'] ? '<dt>Coupon ' . Ui::e($o['coupon_codes']) . '</dt><dd>−' . $m($o['discount_paise']) . '</dd>' : '') . '<dt>Delivery' . ($o['courier_name'] ? ' (' . Ui::e($o['courier_name']) . ')' : '') . '</dt><dd>' . $m($o['shipping_paise']) . '</dd>'
        . ($o['cod_fee_paise'] ? '<dt>COD fee</dt><dd>' . $m($o['cod_fee_paise']) . '</dd>' : '') . '<dt>GST included</dt><dd>' . $m($o['tax_paise']) . '</dd><dt><b>Total</b></dt><dd><b>' . $m($o['total_paise']) . '</b></dd></dl>'
        . ($o['freight_est_paise'] !== null ? '<p class="small muted">Courier price at checkout ' . $m($o['freight_est_paise']) . ', of which the shop pays ' . $m($o['subsidy_paise']) . '.</p>' : '');
    $itemSec = '<section class="panel"><h2>Items</h2>' . Ui::table($items, $cols) . $tot . ($partial ? '<form id="partial" method="post" action="' . $url . '/cancel-items" class="row wrap" data-confirm="Cancel these pieces? Stock goes back on sale' . ($cod ? ' and the customer pays less' : ' and you refund their value') . '.">' . Ui::csrf() . Ui::input('reason', 'Cancel only some pieces: reason', '', 'text', 'required maxlength="200"') . '<button class="btn sm danger">Cancel the pieces entered above</button></form>' : '') . '</section>';

    $money = '';
    if ($can('payments.view') || $can('orders.view')) {
        $pays = Db::all('SELECT * FROM payments WHERE order_id=? ORDER BY id', [$id]); $refs = Db::all('SELECT r.*, s.name FROM refunds r LEFT JOIN staff_users s ON s.id=r.staff_id WHERE r.order_id=? ORDER BY r.id', [$id]);
        $money = '<section class="panel"><h2>Payments</h2>' . Ui::table($pays, ['Gateway order' => 'provider_order_id', 'Payment' => 'provider_payment_id', 'Amount' => fn ($p) => $m($p['amount_paise']), 'Method' => 'method', 'Status' => fn ($p) => Ui::pill($p['status']) . ($p['error_reason'] ? '<br><small>' . Ui::e($p['error_reason']) . '</small>' : ''), 'Captured' => fn ($p) => Ui::ist($p['captured_at']), 'Confirmed by' => 'confirmed_via'], 'No online payment.')
            . '<h3>Refunds</h3>' . Ui::table($refs, ['Amount' => fn ($x) => $m($x['amount_paise']), 'Reason' => 'reason', 'Status' => fn ($x) => Ui::pill($x['status']) . ($x['last_error'] ? '<br><small class="warnc">' . Ui::e($x['last_error']) . '</small>' : ''), 'Way' => 'channel', 'Reference' => fn ($x) => Ui::e($x['provider_refund_id'] ?? $x['reference'] ?? ''), 'By' => fn ($x) => Ui::e($x['name'] ?? 'system'), 'When' => fn ($x) => Ui::ist($x['created_at']),
                '' => fn ($x) => $x['status'] === 'pending' && $x['channel'] === 'gateway' && $can('payments.refund') ? Ui::button('/admin/finance/refund/' . $x['id'] . '/retry', 'Check and resend', [], 'ghost') : ''], 'No refunds.');
        $left = Payments::refundable($o);
        if ($can('payments.refund') && $left > 0) {
            $f = fn (string $to, string $title, string $extra, string $btn) => '<form method="post" action="' . $url . $to . '" class="stack" data-confirm="' . $btn . '?">' . Ui::csrf() . '<h3>' . $title . '</h3><input type="hidden" name="key" value="' . bin2hex(random_bytes(8)) . '">' . Ui::input('amount', 'Amount ₹ (up to ' . Money::plain($left) . ')', $cod ? '' : Money::plain($left), 'text', 'required inputmode="decimal"') . $extra . Ui::input('reason', 'Reason', '', 'text', 'required maxlength="200"') . '<button class="btn danger sm">' . $btn . '</button></form>';
            $money .= '<div class="grid2">' . ($cod ? '' : $f('/refund', 'Refund to the original payment method', '', 'Send refund')) . $f('/repay', 'Record money already paid back', Ui::select('channel', 'Paid by', ['bank' => 'Bank transfer', 'upi' => 'UPI', 'cash' => 'Cash']) . Ui::input('reference', 'Bank or UPI reference', '', 'text', 'required maxlength="64"'), 'Record repayment') . '</div>';
        }
        $money .= '</section>';
    }
    $shipSec = '<section class="panel"><h2>Parcels</h2>' . Ui::table($ships, ['Parcel' => fn ($s) => ($s['kind'] === 'reverse' ? 'Return pickup' : 'No. ' . $s['parcel_no']) . '<br><small>' . Ui::e($s['preset_name']) . '</small>', 'Status' => fn ($s) => Ui::pill($s['status']), 'Weight' => fn ($s) => (int) $s['weight_g'] . ' g' . ($s['measured_weight_g'] ? '<br><small>measured ' . $s['measured_weight_g'] . ' g</small>' : ''), 'Courier' => 'courier', 'Tracking' => 'awb', 'COD' => fn ($s) => $s['cod_amount_paise'] ? $m($s['cod_amount_paise']) : '—', 'Problem' => 'last_error',
        '' => fn ($s) => $can('shipping.view') ? '<a class="btn sm ghost" href="/admin/shipping/' . $s['id'] . '">Open</a>' . ($s['kind'] === 'forward' && !$s['packed_at'] && $s['status'] !== 'cancelled' ? ' <a class="btn sm" href="/admin/shipping/' . $s['id'] . '/pack">Scan & pack</a>' : '') : ''], 'No parcel yet: it is made when the order is confirmed.') . '</section>';
    $ret = Db::all('SELECT * FROM return_requests WHERE order_id=?', [$id]);
    $retSec = $ret ? '<section class="panel"><h2>Returns</h2>' . Ui::table($ret, ['Return' => fn ($x) => $can('returns.view') ? '<a href="/admin/returns/' . $x['id'] . '">' . Ui::e($x['public_id']) . '</a>' : Ui::e($x['public_id']), 'Status' => fn ($x) => Ui::pill($x['status']), 'Wants' => 'wants', 'Reason' => 'reason']) . '</section>' : '';
    $mails = Db::all("SELECT type, status, finished_at, last_error FROM jobs WHERE type LIKE 'notify.%' AND (JSON_EXTRACT(payload,'$.order_id')=? OR JSON_EXTRACT(payload,'$.refund_id') IN (SELECT id FROM refunds WHERE order_id=?) OR JSON_EXTRACT(payload,'$.return_id') IN (SELECT id FROM return_requests WHERE order_id=?)) ORDER BY id DESC LIMIT 30", [$id, $id, $id]);
    $talk = Db::all('SELECT id, public_id, subject, status, created_at FROM enquiries WHERE order_id=? ORDER BY id DESC', [$id]);
    $com = '<section class="panel"><h2>Messages</h2>' . Ui::table($mails, ['Email' => fn ($x) => Ui::e(ucfirst(str_replace(['notify.', '_'], ['', ' '], $x['type']))), 'Result' => fn ($x) => ($x['status'] === 'done' ? 'Handed to the mail server' : Ui::pill($x['status'])) . ($x['last_error'] && $x['status'] !== 'done' ? '<br><small class="warnc">' . Ui::e($x['last_error']) . '</small>' : ''), 'When' => fn ($x) => Ui::ist($x['finished_at'])], 'No emails yet.')
        . ($talk ? Ui::table($talk, ['Conversation' => fn ($x) => $can('leads.manage') ? '<a href="/admin/support/' . $x['id'] . '">' . Ui::e($x['subject'] ?: $x['public_id']) . '</a>' : Ui::e($x['subject']), 'Status' => fn ($x) => Ui::pill($x['status']), 'Opened' => fn ($x) => Ui::ist($x['created_at'])]) : '') . '</section>';
    $ev = '<section class="panel"><h2>Timeline</h2><ol class="timeline">' . implode('', array_map(fn ($e) => '<li><small>' . Ui::ist($e['created_at']) . ' · ' . Ui::e($e['staff'] ?? $e['actor_type']) . '</small> <b>' . Ui::e(ucfirst(str_replace('_', ' ', $e['kind']))) . '</b>' . ($e['to_status'] ? ' → ' . Ui::e($e['to_status']) : '') . ($e['note'] ? '<br>' . Ui::e($e['note']) : '') . '</li>',
        Db::all("SELECT e.*, s.name staff FROM order_events e LEFT JOIN staff_users s ON e.actor_type='staff' AND s.id=e.actor_id WHERE e.order_id=? ORDER BY e.id DESC", [$id]))) . '</ol></section>';
    return Ui::page('orders', 'Order #' . $o['number'], $head . '<div class="grid2">' . $cust . '<section class="panel stack"><h2>What to do now</h2>' . $act . '</section></div>' . $itemSec . $shipSec . $retSec . $money . '<div class="grid2">' . $ev . $com . '</div>' . Ui::notes('order', $id, $can('orders.note')), $u);
});

$router->get('/admin/orders/{pid}/invoice', function (Request $r, array $a) {
    Ui::staff('orders.view');
    $o = Orders::byPublicId($a['pid']) ?? throw HttpException::notFound(); $inv = Db::one('SELECT * FROM invoices WHERE order_id=?', [$o['id']]);
    if (!$inv) return Ui::back("/admin/orders/{$a['pid']}", 'No invoice yet: it is issued when the order is paid or confirmed.', 'bad');
    return Response::html(Invoices::html($o, $inv), 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
});

$router->post('/admin/orders/{pid}/reveal', function (Request $r, array $a) {
    Ui::act($r, 'customers.reveal'); $o = Orders::byPublicId($a['pid']) ?? throw HttpException::notFound();
    if ($r->p('reason') === '') return Ui::back("/admin/orders/{$a['pid']}", 'Give a reason to see full contact details.', 'bad');
    Session::set('reveal:order:' . $o['id'], true);
    Audit::log('customer.reveal', 'order', $o['number'], ['fields' => ['email', 'phone', 'address']], $r->p('reason'));
    return Response::redirect("/admin/orders/{$a['pid']}");
});

/** Run one order action and report the outcome on the order page. $fn(order, staff) returns the message. */
function admin_order_do(Request $r, array $a, string $perm, callable $fn, bool $needReason = false): Response
{
    $u = Ui::act($r, $perm); $o = Orders::byPublicId($a['pid']) ?? throw HttpException::notFound(); $url = '/admin/orders/' . $o['public_id'];
    if ($needReason && $r->p('reason') === '') return Ui::back($url, 'Give a reason.', 'bad');
    try { return Ui::back($url, $fn($o, $u)); } catch (DomainException | InvalidArgumentException $e) { return Ui::back($url, $e->getMessage(), 'bad'); }
}

$router->post('/admin/orders/{pid}/transition', fn (Request $r, array $a) => admin_order_do($r, $a, $r->p('to') === 'cancelled' ? 'orders.cancel' : 'orders.transition', function ($o, $u) use ($r) {
    if ($r->p('to') === 'cancelled') Orders::cancel((int) $o['id'], 'staff', (int) $u['id'], $r->p('reason')); else Orders::transition((int) $o['id'], $r->p('to'), 'staff', (int) $u['id'], $r->p('reason'));
    return $r->p('to') === 'cancelled' ? 'Order cancelled. Its stock is back on sale.' : 'Status changed.';
}, true));
$router->post('/admin/orders/{pid}/address', fn (Request $r, array $a) => admin_order_do($r, $a, 'orders.transition', function ($o, $u) use ($r) {
    Perm::require($u, 'customers.reveal'); $ph = substr(preg_replace('/\D/', '', $r->p('phone')), -10);
    if (Db::val("SELECT 1 FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled' AND (provider_shipment_id IS NOT NULL OR awb IS NOT NULL OR booking_state<>'idle')", [$o['id']]) || !in_array($o['status'], ['paid', 'confirmed', 'packing'], true)) throw new DomainException('The courier already has this address. Change it in the courier panel.');
    if ($r->p('name') === '' || $r->p('line1') === '' || $r->p('city') === '' || !preg_match('/^[6-9]\d{9}$/', $ph)) throw new DomainException('Fill in name, a 10-digit mobile number, street and town.');
    $set = ['name' => mb_substr($r->p('name'), 0, 120), 'phone' => $ph, 'ship_line1' => mb_substr($r->p('line1'), 0, 190), 'ship_line2' => mb_substr($r->p('line2'), 0, 190), 'ship_city' => mb_substr($r->p('city'), 0, 80)];
    Db::update('orders', $set, 'id=?', [$o['id']]); Orders::event((int) $o['id'], 'address_corrected', $r->p('reason'), 'staff', (int) $u['id']); Audit::log('order.address', 'order', $o['number'], ['fields' => array_keys(Audit::diff($o, $set))], $r->p('reason'));
    return 'Address corrected.';
}, true));
$router->post('/admin/orders/{pid}/cod-check', fn (Request $r, array $a) => admin_order_do($r, $a, $r->p('ok') === '1' ? 'orders.transition' : 'orders.cancel', function ($o, $u) use ($r) { Orders::codCheck((int) $o['id'], $r->p('ok') === '1', $r->p('reason'), (int) $u['id']); return $r->p('ok') === '1' ? 'Confirmed. The order can be packed.' : 'Order cancelled, stock released.'; }, true));
$router->post('/admin/orders/{pid}/allocate', fn (Request $r, array $a) => admin_order_do($r, $a, 'orders.transition', function ($o, $u) { Orders::releaseStockHold((int) $o['id'], (int) $u['id']); return 'Stock allocated. The order can be packed.'; }));
$router->post('/admin/orders/{pid}/resend', fn (Request $r, array $a) => admin_order_do($r, $a, 'orders.note', function ($o, $u) { if (admin_order_skip($o, 'resend')) throw new DomainException('This order is not confirmed.'); admin_resend($o, (int) $u['id']); return 'The confirmation email goes out within a minute.'; }));
$router->post('/admin/orders/{pid}/revoke-links', fn (Request $r, array $a) => admin_order_do($r, $a, 'orders.cancel', function ($o, $u) { Orders::revokeLinks((int) $o['id']); Orders::event((int) $o['id'], 'links_revoked', '', 'staff', (int) $u['id']); return 'Old links no longer work. Send the confirmation again to give the customer a new one.'; }));
$router->post('/admin/orders/{pid}/sync', fn (Request $r, array $a) => admin_order_do($r, $a, 'payments.reconcile', function ($o, $u) { Audit::log('payment.sync', 'order', $o['number']); try { return Payments::sync((int) $o['id']) ? 'The gateway confirmed the payment. The order is paid.' : 'The gateway has no captured payment for this order.'; } catch (\App\Payments\ProviderError $e) { throw new DomainException('The gateway did not answer: ' . $e->getMessage()); } }));
$router->post('/admin/orders/{pid}/cancel-items', fn (Request $r, array $a) => admin_order_do($r, $a, 'orders.cancel', function ($o, $u) use ($r) {
    $v = Orders::cancelItems((int) $o['id'], array_map('intval', $r->arr('c')), $r->p('reason'), (int) $u['id']);
    if ($o['payment_method'] === 'cod') return 'Pieces cancelled. The customer now pays ' . Money::format($v) . ' less on delivery.';
    if (!Perm::can($u, 'payments.refund')) return 'Pieces cancelled. Finance must refund ' . Money::format($v) . '.';
    Payments::refund((int) $o['id'], $v, 'Items cancelled: ' . $r->p('reason'), (int) $u['id'], null, 'items:' . $o['id'] . ':' . $r->p('csrf') . ':' . microtime(true));
    return 'Pieces cancelled and ' . Money::format($v) . ' sent back to the customer.';
}, true));
$router->post('/admin/orders/{pid}/refund', fn (Request $r, array $a) => admin_order_do($r, $a, 'payments.refund', function ($o, $u) use ($r) {
    $x = Payments::refund((int) $o['id'], Money::fromRupees($r->p('amount')) ?? throw new DomainException('Enter the refund amount in rupees.'), $r->p('reason'), (int) $u['id'], null, 'staff:' . $u['id'] . ':' . $r->p('key'));
    return $x['unsure'] ? 'The gateway did not answer. The refund stays pending and is checked again before anything is sent twice.' : 'Refund sent to the payment gateway. It shows as processed when the gateway confirms.';
}));
$router->post('/admin/orders/{pid}/repay', fn (Request $r, array $a) => admin_order_do($r, $a, 'payments.refund', function ($o, $u) use ($r) { Payments::recordRepayment((int) $o['id'], (int) Money::fromRupees($r->p('amount')), $r->p('channel'), $r->p('reference'), $r->p('reason'), (int) $u['id']); return 'Repayment recorded.'; }));
$router->post('/admin/orders/{pid}/cancel-refund', fn (Request $r, array $a) => admin_order_do($r, $a, 'payments.refund', function ($o, $u) use ($r) {
    Perm::require($u, 'orders.transition');
    if (!in_array('staff', Orders::TRANSITIONS[$o['status']]['cancelled'] ?? [], true)) throw new DomainException('This order can no longer be cancelled.');
    \App\Shipping\Shipping::cancelForOrder((int) $o['id']); // refuses once a parcel is moving, before any money leaves
    if (($left = Payments::refundable($o)) > 0) Payments::refund((int) $o['id'], $left, 'Order cancelled: ' . $r->p('reason'), (int) $u['id'], null, 'cancel:' . $o['id']);
    Orders::cancel((int) $o['id'], 'staff', (int) $u['id'], $r->p('reason') . ' [refund-issued]');
    return 'Refunded and cancelled. Stock was released.';
}, true));
