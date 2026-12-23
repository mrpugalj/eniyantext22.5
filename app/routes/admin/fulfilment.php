<?php
declare(strict_types=1);
/* Packing and shipping: queues, scan & pack, booking, tracking, failed deliveries, parcels that come back, freight bills, rules and calculator. Then returns. */

use App\Admin\{Grid, Ui};
use App\{Audit, Barcode, Db, Env, HttpException, Money, Orders, Perm, Request, Response, Returns, Session, Settings, Uploads};
use App\Payments\ProviderError;
use App\Shipping\{Packer, Policy, Quotes, Shipping, Simulator};

const ADMIN_SHIP_DELAYED = "((s.status IN ('awb_assigned','pickup_scheduled') AND COALESCE(s.pickup_at, s.updated_at) < UTC_TIMESTAMP() - INTERVAL 24 HOUR) OR (s.status IN ('in_transit','out_for_delivery') AND s.pickup_at < UTC_TIMESTAMP() - INTERVAL (COALESCE(o.etd_days,7)+2) DAY))";
/** tab => [label, SQL] */
const ADMIN_SHIP_TABS = [
    'packing' => ['To pack or book', "s.kind='forward' AND s.awb IS NULL AND s.status IN ('pending','booked') AND o.status IN ('paid','confirmed','packing') AND o.cod_check<>'to_verify' AND o.hold_reason IS NULL"],
    'packed' => ['Packed, no tracking yet', "s.kind='forward' AND s.packed_at IS NOT NULL AND s.awb IS NULL AND s.status<>'cancelled'"],
    'failed' => ['Booking failed', "s.status='failed'"], 'awb' => ['Tracking number ready', "s.kind='forward' AND s.status='awb_assigned'"], 'pickup' => ['Pickup arranged', "s.kind='forward' AND s.status='pickup_scheduled'"],
    'moving' => ['On the way', "s.kind='forward' AND s.status IN ('in_transit','out_for_delivery')"], 'delayed' => ['Late', "s.kind='forward' AND " . ADMIN_SHIP_DELAYED], 'exceptions' => ['Delivery failed', "s.status='ndr'"], 'done' => ['Delivered', "s.kind='forward' AND s.status='delivered'"],
    'rto' => ['Coming back / returned', "s.status IN ('rto_initiated','rto_delivered')"], 'reverse' => ['Return pickups', "s.kind='reverse'"], 'freight' => ['Freight costs', "s.awb IS NOT NULL"],
];

$router->get('/admin/shipping', function (Request $r) {
    $u = Ui::staff('shipping.view'); if ($r->q('tab') === 'cod') return Response::redirect('/admin/finance?tab=cod');
    $tab = isset(ADMIN_SHIP_TABS[$r->q('tab')]) ? $r->q('tab') : 'packing'; $manage = Perm::can($u, 'shipping.manage'); $m = fn ($p) => Ui::m($p === null ? null : (int) $p);
    $n = Db::one('SELECT ' . implode(', ', array_map(fn ($k, $t) => "COALESCE(SUM({$t[1]}),0) `$k`", array_keys(ADMIN_SHIP_TABS), ADMIN_SHIP_TABS)) . ' FROM shipments s JOIN orders o ON o.id=s.order_id'); $tabs = [];
    foreach (ADMIN_SHIP_TABS as $k => [$l]) $tabs[$k] = $l . (!in_array($k, ['done', 'freight'], true) && $n[$k] ? " ({$n[$k]})" : '');
    $w = [ADMIN_SHIP_TABS[$tab][1]]; $a = [];
    if (($q = $r->q('q')) !== '') { $w[] = '(s.awb=? OR o.number=? OR o.ship_pin=?)'; array_push($a, $q, (int) ltrim($q, '#'), $q); }
    if ($r->q('courier') !== '') { $w[] = 's.courier=?'; $a[] = $r->q('courier'); } if ($r->q('method') !== '') $w[] = $r->q('method') === 'cod' ? 's.cod_amount_paise > 0' : 's.cod_amount_paise = 0';
    if ($r->q('over') === '1') $w[] = 's.freight_billed_paise > COALESCE(s.rate_paise, s.freight_est_paise)'; if ($r->q('nodata') === '1') $w[] = '(s.weight_g IS NULL OR s.length_mm IS NULL OR s.width_mm IS NULL OR s.height_mm IS NULL)';
    Grid::dates($r, 's.created_at', $w, $a); $res = '';
    if ($x = Session::get('bulk_results')) { Session::forget('bulk_results'); $res = '<section class="panel"><h2>Result, row by row</h2>' . Ui::table($x, ['Parcel' => fn ($x) => is_int($x['id']) ? '<a href="/admin/shipping/' . $x['id'] . '">' . $x['id'] . '</a>' : Ui::e($x['id']), 'Result' => fn ($x) => $x['ok'] ? '✓ ' . Ui::e($x['message']) : '<b class="warnc">✗ ' . Ui::e($x['message']) . '</b>']) . '</section>'; }
    $missing = $tab === 'packing' ? (int) Db::val("SELECT COUNT(*) FROM shipments s JOIN orders o ON o.id=s.order_id WHERE {$w[0]} AND (s.weight_g IS NULL OR s.length_mm IS NULL OR s.width_mm IS NULL OR s.height_mm IS NULL)") : 0;
    if ($missing) $res .= '<p class="flash bad">' . $missing . ' parcel(s) have no weight or box size. <a href="/admin/shipping?tab=packing&nodata=1">Show them</a>. They cannot be sent before that is filled in.</p>';
    if (Env::shippingMode() === 'off') $res .= '<p class="flash">Courier booking is switched off. Pack parcels here, hand them to any courier and type its name and tracking number on the parcel page.</p>';
    if ($tab === 'freight') $res .= ($manage ? '<form method="post" enctype="multipart/form-data" action="/admin/shipping/freight" class="panel row wrap">' . Ui::csrf() . '<label class="f"><span>Courier bill, CSV with the columns awb, amount, weight_kg</span><input type="file" name="csv" accept=".csv" required></label><button class="btn sm">Import and compare</button></form>' : '') . '<p class="small muted">The customer is never charged for a difference. Parcels billed above the booked price are listed under Finance → Mismatches.</p>';
    $bulk = $manage && in_array($tab, ['packing', 'packed', 'failed', 'awb', 'pickup', 'moving', 'delayed', 'exceptions', 'rto'], true) ? '<form id="bulk" method="post" action="/admin/shipping/bulk" class="row wrap bulkbar">' . Ui::csrf() . '<label class="f"><span>With the ticked parcels</span><select name="action">' . implode('', array_map(fn ($k, $l) => "<option value=\"$k\">$l</option>", ['book', 'assign', 'pickup', 'label', 'manifest', 'track', 'slips'], ['Book with the courier', 'Get tracking numbers (quoted or cheapest courier)', 'Arrange pickup', 'Make labels', 'Make pickup manifest', 'Refresh tracking', 'Print packing slips'])) . '</select></label><button class="btn sm">Check first…</button></form>' : '';
    $couriers = ['' => 'Any']; foreach (Db::all('SELECT DISTINCT courier FROM shipments WHERE courier IS NOT NULL ORDER BY courier') as $c) $couriers[$c['courier']] = $c['courier'];
    $fr = $tab === 'freight'; $h = ['off' => 1];
    $grid = Grid::render($r, ['screen' => 'shipping', 'path' => '/admin/shipping', 'reset' => 'tab=' . $tab, 'id' => 's.id', 'select' => 's.*, o.number, o.public_id, o.ship_city, o.ship_pin, o.etd_days, o.confirmed_at', 'from' => 'shipments s JOIN orders o ON o.id=s.order_id', 'where' => $w, 'args' => $a, 'sort' => in_array($tab, ['done', 'freight', 'reverse'], true) ? '-id' : 'id', 'empty' => 'Nothing in this queue.', 'bulk' => $bulk,
        'filters' => Grid::filters($r, '/admin/shipping', ['q' => ['Order, AWB or PIN', 'search'], 'courier' => ['Courier', $couriers], 'method' => ['Payment', ['' => 'Any', 'cod' => 'Cash on delivery', 'prepaid' => 'Paid']]] + ($fr ? ['over' => ['Billed', ['' => 'All', '1' => 'Above the booked price']]] : []) + ['from' => ['From', 'date'], 'to' => ['To', 'date']], ['tab' => $tab]),
        'cols' => ['pick' => ['l' => '', 'th' => $bulk ? '<input type="checkbox" data-all="ids[]" aria-label="Tick all parcels on this page">' : '', 'h' => fn ($s) => $bulk ? '<input type="checkbox" name="ids[]" value="' . $s['id'] . '" form="bulk" aria-label="Tick parcel ' . $s['id'] . '">' : ''],
            'id' => ['l' => 'Parcel', 's' => 's.id', 'h' => fn ($s) => '<a href="/admin/shipping/' . $s['id'] . '">' . $s['id'] . '</a>' . ($s['parcel_count'] > 1 ? ' <small>' . $s['parcel_no'] . ' of ' . $s['parcel_count'] . '</small>' : '') . ($s['kind'] === 'reverse' ? ' <small>return</small>' : '')], 'order' => ['l' => 'Order', 's' => 'o.number', 'h' => fn ($s) => admin_order_link($s)],
            'to' => ['l' => 'To', 's' => 'o.ship_pin', 'h' => fn ($s) => Ui::e($s['ship_city'] . ' ' . $s['ship_pin'])], 'box' => ['l' => 'Box and weight', 'n' => 1, 's' => 's.weight_g', 'h' => fn ($s) => $s['weight_g'] && $s['length_mm'] ? (int) $s['weight_g'] . ' g<br><small>' . Ui::e($s['preset_name'] ?: "{$s['length_mm']}×{$s['width_mm']}×{$s['height_mm']} mm") . '</small>' : '<b class="warnc">missing</b>'],
            'packed' => ['l' => 'Packed', 's' => 's.packed_at', 'h' => fn ($s) => $s['packed_at'] ? '✓ ' . Ui::ist($s['packed_at'], 'd M, H:i') : ($s['kind'] === 'forward' && !$s['awb'] ? '<a class="btn sm" href="/admin/shipping/' . $s['id'] . '/pack">Scan & pack</a>' : '—')] + ($fr ? $h : []), 'status' => ['l' => 'Status', 's' => 's.status', 'h' => fn ($s) => Ui::pill($s['status'])], 'awb' => ['l' => 'Courier and tracking', 's' => 's.courier', 'h' => fn ($s) => Ui::e(trim($s['courier'] . ' ' . $s['awb'])) ?: '—'],
            'cod' => ['l' => 'COD', 'n' => 1, 's' => 's.cod_amount_paise', 't' => 'SUM(s.cod_amount_paise)', 'tf' => Grid::money(), 'h' => fn ($s) => $s['cod_amount_paise'] ? $m($s['cod_amount_paise']) : '—'],
            'fresh' => ['l' => 'Tracking checked', 's' => 's.last_tracking_at', 'h' => fn ($s) => $s['last_tracking_at'] ? '<span class="' . (strtotime($s['last_tracking_at'] . ' UTC') < time() - 21600 && in_array($tab, ['moving', 'delayed', 'exceptions'], true) ? 'warnc' : '') . '">' . Ui::age($s['last_tracking_at']) . ' ago</span>' : '—'] + (in_array($tab, ['moving', 'delayed', 'exceptions', 'rto'], true) ? [] : $h),
            'est' => ['l' => 'Quoted', 'n' => 1, 's' => 's.freight_est_paise', 't' => 'SUM(s.freight_est_paise)', 'tf' => Grid::money(), 'h' => fn ($s) => $m($s['freight_est_paise'])] + ($fr ? [] : $h), 'booked' => ['l' => 'Booked', 'n' => 1, 's' => 's.rate_paise', 't' => 'SUM(s.rate_paise)', 'tf' => Grid::money(), 'h' => fn ($s) => $m($s['rate_paise'])] + ($fr ? [] : $h),
            'billed' => ['l' => 'Billed', 'n' => 1, 's' => 's.freight_billed_paise', 't' => 'SUM(s.freight_billed_paise)', 'tf' => Grid::money(), 'h' => fn ($s) => $s['freight_billed_paise'] === null ? 'no bill' : $m($s['freight_billed_paise']) . ($s['billed_weight_g'] ? '<br><small>' . $s['billed_weight_g'] . ' g</small>' : '')] + ($fr ? [] : $h), 'disp' => ['l' => 'Dispute', 'h' => 'dispute_ref'] + ($fr ? [] : $h),
            'problem' => ['l' => 'Problem', 'h' => fn ($s) => $s['last_error'] ? '<span class="warnc">' . Ui::e($s['last_error']) . '</span>' : ($s['status'] === 'ndr' ? Ui::e($s['ndr_reason']) . '<br>Act by ' . Ui::ist($s['ndr_deadline'], 'd M, H:i') : ($s['status'] === 'rto_delivered' && !$s['rto_inspected_at'] ? 'Check the items' : ''))]]]);
    return Ui::page('shipping', 'Packing & shipping', '<p class="row wrap"><a class="btn sm ghost" href="/admin/shipping/rules">Boxes and delivery rules</a><a class="btn sm ghost" href="/admin/shipping/calculator">Weight and price calculator</a></p>' . Ui::tabs('/admin/shipping', $tabs, $tab) . $res . $grid, $u);
});

/** Why a parcel would be skipped by a bulk action; '' = it will run. */
function admin_ship_skip(array $s, string $act): string
{
    $size = $s['weight_g'] && $s['length_mm'] && $s['width_mm'] && $s['height_mm'];
    return match ($act) {
        'book' => $s['provider_shipment_id'] || $s['awb'] ? 'Already booked' : (!$size ? 'Weight or box size is missing' : ($s['hold_reason'] ? 'Order is on hold' : ($s['cod_check'] === 'to_verify' ? 'COD order is not confirmed' : (in_array($s['status'], ['pending', 'failed'], true) ? '' : 'Status is ' . $s['status'])))),
        'assign' => $s['awb'] ? 'Already has a tracking number' : (!$s['provider_shipment_id'] ? 'Not booked yet' : ''),
        'pickup' => !$s['awb'] ? 'No tracking number yet' : ($s['status'] !== 'awb_assigned' ? 'Pickup already arranged' : ''),
        'label', 'manifest' => !$s['awb'] ? 'No tracking number yet' : ($s['provider'] === 'manual' ? 'Use the courier’s own papers' : ''),
        'track' => !$s['awb'] ? 'No tracking number yet' : ($s['provider'] === 'manual' ? 'Entered by hand' : ''), 'slips' => $s['kind'] === 'forward' ? '' : 'Return pickup', default => 'Unknown action',
    };
}

$router->post('/admin/shipping/bulk', function (Request $r) {
    $u = Ui::act($r, 'shipping.manage'); $act = $r->p('action'); $back = Ui::last('shipping', 'shipping');
    $ids = array_slice(array_unique(array_filter(array_map('intval', $r->arr('ids') ?: explode(',', $r->p('list'))))), 0, 100);
    if (!$ids) return Ui::back($back, 'Tick at least one parcel first.', 'bad');
    $rows = Db::all('SELECT s.*, o.number, o.public_id, o.hold_reason, o.cod_check FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.id IN (' . implode(',', $ids) . ') ORDER BY s.id'); $go = [];
    foreach ($rows as &$s) { $s['skip'] = admin_ship_skip($s, $act); if ($s['skip'] === '') $go[] = (int) $s['id']; } unset($s);
    if ($act === 'slips' && $go) return Response::redirect('/admin/orders/slips?ids=' . implode(',', $go));
    if ($r->p('go') !== '1') {
        $names = ['book' => 'Book with the courier', 'assign' => 'Get tracking numbers', 'pickup' => 'Arrange pickup', 'label' => 'Make labels', 'manifest' => 'Make pickup manifest', 'track' => 'Refresh tracking'];
        $paid = Env::shippingMode() === 'live' && in_array($act, ['assign', 'pickup'], true) ? '<p class="flash bad"><b>This books real, chargeable courier services.</b></p>' : '';
        return Ui::page('shipping', $names[$act] ?? 'Bulk action', '<section class="panel">' . $paid . '<p><b>' . count($go) . '</b> of ' . count($rows) . ' parcels will be processed. Nothing has happened yet.</p>' . ($go ? '<form method="post" action="/admin/shipping/bulk">' . Ui::csrf() . '<input type="hidden" name="go" value="1"><input type="hidden" name="action" value="' . Ui::e($act) . '"><input type="hidden" name="list" value="' . implode(',', $go) . '"><button class="btn">' . ($names[$act] ?? 'Run') . ' (' . count($go) . ')</button></form>' : '') . '</section>'
            . Ui::table($rows, ['Parcel' => 'id', 'Order' => fn ($s) => admin_order_link($s), 'Status' => fn ($s) => Ui::pill($s['status']), 'What happens' => fn ($s) => $s['skip'] === '' ? '✓ Will run' : '<span class="warnc">Skipped: ' . Ui::e($s['skip']) . '</span>']), $u);
    }
    Session::set('bulk_results', Shipping::bulk($act, $go));
    return Response::redirect($back);
});

$router->get('/admin/shipping/document', function (Request $r) {
    Ui::staff('shipping.view');
    $refs = array_filter(explode(',', $r->q('ids')));
    $type = $r->q('type') === 'manifest' ? 'manifest' : 'label';
    if (!$refs) throw HttpException::notFound();
    $in = implode(',', array_fill(0, count($refs), '?'));
    $rows = Db::all("SELECT s.*, o.number, o.name, o.ship_line1, o.ship_line2, o.ship_city, o.ship_state, o.ship_pin, o.phone, o.payment_method, o.total_paise FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.provider_shipment_id IN ($in)", $refs);
    $from = \App\Settings::all();
    $h = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $type . '</title><link rel="stylesheet" href="/' . \App\View::asset('assets/css/admin.css') . '"></head><body class="doc"><p class="noprint"><b>Simulated courier document</b>, for testing only. Real labels come from the courier when shipping is live.</p>';
    if ($type === 'label') foreach ($rows as $s) {
        $h .= '<article class="label"><h2>' . Ui::e($s['courier'] ?? '') . '</h2><p class="awb">AWB ' . Ui::e($s['awb'] ?? '') . '</p><p><b>To:</b> ' . Ui::e($s['name']) . '<br>' . Ui::e($s['ship_line1'] . ' ' . $s['ship_line2']) . '<br>' . Ui::e($s['ship_city'] . ', ' . $s['ship_state'] . ' ' . $s['ship_pin']) . '<br>' . Ui::e($s['phone']) . '</p>'
            . '<p><b>From:</b> ' . Ui::e($from['pickup_name'] . ', ' . $from['pickup_address'] . ', ' . $from['pickup_city'] . ' ' . $from['pickup_pin']) . '</p><p>Order #' . $s['number'] . ' · ' . (int) $s['weight_g'] . ' g · ' . ($s['cod_amount_paise'] ? '<b>COD ' . Money::format((int) $s['cod_amount_paise']) . '</b>' : 'Prepaid') . '</p></article>';
    } else $h .= '<h1>Pickup manifest · ' . gmdate('d M Y') . '</h1>' . Ui::table($rows, ['AWB' => 'awb', 'Order' => 'number', 'Courier' => 'courier', 'Weight g' => 'weight_g', 'COD' => fn ($s) => $s['cod_amount_paise'] ? Money::format((int) $s['cod_amount_paise']) : '—']) . '<p>Handed over by: ____________ &nbsp; Courier signature: ____________</p>';
    return Response::html($h . '</body></html>', 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
});


$router->post('/admin/shipping/cod', function (Request $r) {
    $u = Ui::act($r, 'finance.view'); if (!Perm::can($u, 'shipping.manage')) Perm::require($u, 'payments.reconcile');
    try { $res = Shipping::importCodRemittance(admin_csv($r, ['awb', 'amount', 'utr'])); } catch (InvalidArgumentException $e) { return Ui::back('/admin/finance?tab=cod', $e->getMessage(), 'bad'); }
    Audit::log('cod.import', 'shipments', 'csv', ['rows' => count($res)]); admin_results($res);
    return Response::redirect('/admin/finance?tab=cod');
});
$router->post('/admin/shipping/freight', function (Request $r) {
    Ui::act($r, 'shipping.manage');
    try { $res = Shipping::importFreightBill(admin_csv($r, ['awb', 'amount'])); } catch (InvalidArgumentException $e) { return Ui::back('/admin/shipping?tab=freight', $e->getMessage(), 'bad'); }
    Audit::log('freight.import', 'shipments', 'csv', ['rows' => count($res)]); admin_results($res);
    return Response::redirect('/admin/shipping?tab=freight');
});

/* ------------------------------ rules and calculator ------------------------------ */
$router->get('/admin/shipping/calculator', function (Request $r) {
    $u = Ui::staff('shipping.view'); $v = fn (string $k, string $d = '') => $r->q($k) !== '' ? $r->q($k) : $d; $out = '';
    [$l, $w, $h, $g] = [(int) $r->q('l'), (int) $r->q('w'), (int) $r->q('h'), (int) $r->q('g')]; $div = max(1, Settings::int('volumetric_divisor'));
    if ($l > 0 && $w > 0 && $h > 0 && $g > 0) {
        $vol = Packer::volumetricG($l, $w, $h, $div); $ch = Packer::chargeableG($g, $vol, Settings::int('slab_g'), Settings::int('min_chargeable_g'));
        $out = '<div class="cards">' . Ui::card('Real weight', $g . ' g') . Ui::card('Volume weight', $vol . ' g', "$l × $w × $h mm ÷ $div") . Ui::card('Billed as', $ch . ' g', $vol > $g ? 'The box size decides: a smaller box is cheaper' : 'The real weight decides') . '</div>';
        if (preg_match('/^[1-9]\d{5}$/', $r->q('pin'))) {
            $cod = $r->q('cod') === '1';
            try { $rates = Shipping::courier()->rates(Settings::get('pickup_pin'), $r->q('pin'), $g, $cod, (int) Money::fromRupees($r->q('value') ?: '1000'), [$l, $w, $h]); usort($rates, fn ($a, $b) => $a['rate_paise'] <=> $b['rate_paise']);
                $out .= '<section class="panel"><h2>Couriers from ' . Ui::e(Settings::get('pickup_pin')) . ' to ' . Ui::e($r->q('pin')) . '</h2>' . (Env::shippingMode() === 'simulate' ? '<p class="small warnc">These are made-up test prices, not courier prices.</p>' : '') . Ui::table($rates, ['Courier' => 'name', 'Id' => 'id', 'Price' => fn ($x) => Ui::m($x['rate_paise']), 'COD part' => fn ($x) => Ui::m($x['cod_paise']), 'Days' => fn ($x) => $x['etd_days'] ?? '—', 'COD' => fn ($x) => $x['cod'] ? 'Yes' : 'No'], 'No courier serves this PIN.') . '</section>';
            } catch (Throwable $t) { $out .= '<p class="flash bad">Courier prices are not available: ' . Ui::e($t->getMessage()) . '</p>'; }
        }
    }
    return Ui::page('shipping', 'Weight and price calculator', '<form method="get" class="panel grid3">' . Ui::input('l', 'Length, mm', $v('l', '350'), 'number', 'min="1" required') . Ui::input('w', 'Width, mm', $v('w', '250'), 'number', 'min="1" required') . Ui::input('h', 'Height, mm', $v('h', '60'), 'number', 'min="1" required') . Ui::input('g', 'Packed weight, g', $v('g', '800'), 'number', 'min="1" required') . Ui::input('pin', 'To PIN (for prices)', $r->q('pin'), 'text', 'pattern="[1-9][0-9]{5}"') . Ui::input('value', 'Parcel value ₹', $v('value', '1000'), 'text', 'inputmode="decimal"') . Ui::input('cod', 'Cash on delivery', $r->q('cod'), 'checkbox') . '<div class="span"><button class="btn">Calculate</button></div></form>' . $out, $u);
});

/** Settings that may be changed on the rules page: key => [label, type]. Money keys are typed in rupees. */
const ADMIN_SHIP_SETTINGS = [
    'Free delivery' => ['free_threshold_enabled' => ['Free standard delivery above a goods value', 'check'], 'free_shipping_above_paise' => ['That value, ₹ (after offers and coupons)', 'money']],
    'Cash on delivery' => ['cod_enabled' => ['Offer cash on delivery', 'check'], 'cod_max_paise' => ['Highest order value for COD, ₹', 'money'], 'cod_fee_paise' => ['COD fee the customer pays, ₹', 'money'], 'cod_verify' => ['Phone the customer before a COD order is booked', 'check']],
    'Courier prices' => ['ship_markup_paise' => ['Packing charge added to the courier price, ₹', 'money'], 'rate_tax_included' => ['Courier prices already include GST (check a courier bill)', 'check'], 'rate_tax_bp' => ['GST on courier prices, %', 'pct'], 'express_enabled' => ['Offer express delivery', 'check'], 'courier_block' => ['Courier ids never used, separated by commas', 'text'], 'quote_minutes' => ['A quoted price stays valid for, minutes', 'int']],
    'Weight' => ['volumetric_divisor' => ['Volume divisor (cm³ per kg)', 'int'], 'slab_g' => ['Weight step, g', 'int'], 'min_chargeable_g' => ['Smallest billed weight, g', 'int'], 'max_parcels' => ['Most parcels per order', 'int']],
    'When no courier price can be read' => ['fallback_enabled' => ['Use the flat charge below (otherwise customers are asked to contact you)', 'check'], 'shipping_flat_paise' => ['Flat delivery charge, ₹', 'money'], 'fallback_max_g' => ['Only up to this weight, g', 'int'], 'fallback_cod' => ['Allow COD with the flat charge', 'check']],
    'Pickup' => ['pickup_location_code' => ['Pickup location name in Shiprocket (exactly as written there)', 'text'], 'pickup_name' => ['Contact name', 'text'], 'pickup_phone' => ['Contact mobile', 'text'], 'pickup_address' => ['Address', 'text'], 'pickup_city' => ['Town', 'text'], 'pickup_pin' => ['PIN', 'text']],
];

/** Input fields for a group of settings. */
function admin_setting_fields(array $keys): string
{
    $h = ''; foreach ($keys as $k => [$l, $t]) { $v = Settings::get($k); $h .= match ($t) { 'check' => '<input type="hidden" name="s[' . $k . ']" value="0">' . Ui::input("s[$k]", $l, $v === '1', 'checkbox'), 'money' => Ui::input("s[$k]", $l, $v === '' ? '' : Money::plain((int) $v), 'text', 'inputmode="decimal"'), 'pct' => Ui::input("s[$k]", $l, (int) $v / 100, 'number', 'step="0.01" min="0"'), 'int' => Ui::input("s[$k]", $l, $v, 'number', 'min="0"'), 'area' => Ui::input("s[$k]", $l, $v, 'textarea', 'rows="2"'), default => Ui::input("s[$k]", $l, $v) }; }
    return $h;
}
/** Check and save posted settings that belong to $defs. @return string message; throws DomainException on a bad value */
function admin_save_settings(array $post, array $defs, int $staffId, string $what): string
{
    $set = [];
    foreach ($defs as $k => [$l, $t]) {
        if (!array_key_exists($k, $post)) continue; $v = trim((string) $post[$k]);
        $set[$k] = match ($t) { 'check' => $v === '1' ? '1' : '0', 'money' => $v === '' ? '0' : (preg_match('/^\d{1,7}(\.\d{1,2})?$/', str_replace(',', '', $v)) ? (string) (int) round((float) str_replace(',', '', $v) * 100) : throw new DomainException("“{$l}”: enter rupees, like 99 or 99.50.")), 'pct' => is_numeric($v) && $v >= 0 && $v <= 100 ? (string) (int) round((float) $v * 100) : throw new DomainException("“{$l}”: enter a percentage."), 'int' => $v === '' || preg_match('/^\d{1,8}$/', $v) ? $v : throw new DomainException("“{$l}”: enter a whole number."), default => mb_substr($v, 0, 500) };
        if (in_array($k, ['volumetric_divisor', 'slab_g', 'max_parcels', 'quote_minutes', 'hold_minutes'], true) && (int) $set[$k] < 1) throw new DomainException("“{$l}” must be at least 1.");
        if ($k === 'pickup_pin' && !preg_match('/^[1-9]\d{5}$/', $set[$k])) throw new DomainException('The pickup PIN has 6 digits.');
        if ($k === 'seller_gstin' && ($set[$k] = strtoupper($set[$k])) !== '' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $set[$k])) throw new DomainException('That GSTIN does not look right (15 characters, like 33ABCDE1234F1Z5).');
        if ($k === 'courier_block' && !preg_match('/^[\d, ]*$/', $set[$k])) throw new DomainException('Courier ids are numbers separated by commas.');
    }
    $ch = []; foreach ($set as $k => $v) if (Settings::get($k) !== $v) { $ch[$k] = ['from' => Settings::get($k), 'to' => $v]; Settings::set($k, $v, $staffId); }
    if ($ch) Audit::log('settings.update', 'settings', $what, $ch);
    return $ch ? 'Saved.' : 'Nothing changed.';
}

$router->get('/admin/shipping/rules', function () {
    $u = Ui::staff('shipping.view'); $edit = Perm::can($u, 'shipping.rules'); $dis = $edit ? '' : ' disabled'; $h = '';
    $f = fn (array $p) => Ui::input('name', 'Name', $p['name'] ?? '', 'text', 'required maxlength="80"') . Ui::input('length_mm', 'Length mm', $p['length_mm'] ?? '', 'number', 'required min="10"') . Ui::input('width_mm', 'Width mm', $p['width_mm'] ?? '', 'number', 'required min="10"') . Ui::input('height_mm', 'Height mm', $p['height_mm'] ?? '', 'number', 'required min="5"') . Ui::input('wall_mm', 'Wall mm', $p['wall_mm'] ?? 3, 'number', 'min="0"') . Ui::input('tare_g', 'Empty box and packing, g', $p['tare_g'] ?? '', 'number', 'required min="0"') . Ui::input('max_weight_g', 'Holds up to, g', $p['max_weight_g'] ?? '', 'number', 'required min="50"') . Ui::input('active', 'In use', $p['active'] ?? 1, 'checkbox');
    $h .= '<section class="panel"><h2>Boxes and bags</h2><p class="small">Outer size, as the courier measures it. Delivery prices are worked out with these boxes, so measure your real ones. A size marked “starter size” is only an example.</p>';
    foreach (Db::all('SELECT * FROM package_presets ORDER BY sort, id') as $p) $h .= $edit ? '<form method="post" action="/admin/shipping/rules/preset" class="row wrap line">' . Ui::csrf() . '<input type="hidden" name="id" value="' . $p['id'] . '">' . $f($p) . '<button class="btn sm">Save</button></form>' : '<p>' . Ui::e("{$p['name']}: {$p['length_mm']} × {$p['width_mm']} × {$p['height_mm']} mm, {$p['tare_g']} g empty, up to {$p['max_weight_g']} g") . '</p>';
    if ($edit) $h .= '<details><summary>Add a box</summary><form method="post" action="/admin/shipping/rules/preset" class="row wrap">' . Ui::csrf() . $f([]) . '<button class="btn sm">Add</button></form></details>';
    $h .= '</section><section class="panel"><h2>PIN code rules</h2><p class="small">Write a full PIN or its first digits. 19 covers every PIN that starts with 19.</p>' . Ui::table(Db::all('SELECT * FROM pin_rules ORDER BY prefix'), ['PIN starts with' => 'prefix', 'Rule' => fn ($x) => ['block' => 'No delivery', 'no_cod' => 'No cash on delivery', 'no_free' => 'No free delivery'][$x['rule']], 'Why' => 'note', '' => fn ($x) => $edit ? Ui::button('/admin/shipping/rules/pin/' . $x['id'] . '/delete', 'Remove', [], 'ghost') : ''], 'No PIN rules.')
        . ($edit ? '<form method="post" action="/admin/shipping/rules/pin" class="row wrap">' . Ui::csrf() . Ui::input('prefix', 'PIN starts with', '', 'text', 'required pattern="[1-9][0-9]{0,5}" maxlength="6"') . Ui::select('rule', 'Rule', ['block' => 'No delivery', 'no_cod' => 'No cash on delivery', 'no_free' => 'No free delivery']) . Ui::input('note', 'Why', '', 'text', 'maxlength="190"') . '<button class="btn sm">Add rule</button></form>' : '') . '</section>';
    if ($edit) { $h .= '<form method="post" action="/admin/shipping/rules/settings" class="guard">' . Ui::csrf(); foreach (ADMIN_SHIP_SETTINGS as $g => $keys) $h .= '<section class="panel"><h2>' . $g . '</h2><div class="grid2">' . admin_setting_fields($keys) . '</div></section>'; $h .= '<p><button class="btn">Save rules</button></p></form>'; }
    $h .= '<section class="panel"><h2>How the price is decided</h2><ol class="rules">' . implode('', array_map(fn ($x) => '<li>' . Ui::e($x) . '</li>', Policy::RULES)) . '</ol></section>';
    return Ui::page('shipping', 'Boxes and delivery rules', $h, $u);
});
$router->post('/admin/shipping/rules/settings', function (Request $r) { $u = Ui::act($r, 'shipping.rules'); try { $m = admin_save_settings($r->arr('s'), array_merge(...array_values(ADMIN_SHIP_SETTINGS)), (int) $u['id'], 'shipping'); } catch (DomainException $e) { return Ui::back('/admin/shipping/rules', $e->getMessage(), 'bad'); } return Ui::back('/admin/shipping/rules', $m); });
$router->post('/admin/shipping/rules/preset', function (Request $r) {
    Ui::act($r, 'shipping.rules'); $id = $r->int('id'); $x = ['name' => mb_substr($r->p('name'), 0, 80), 'wall_mm' => max(0, $r->int('wall_mm')), 'tare_g' => max(0, $r->int('tare_g')), 'active' => $r->p('active') ? 1 : 0];
    foreach (['length_mm', 'width_mm', 'height_mm', 'max_weight_g'] as $k) $x[$k] = $r->int($k);
    if ($x['name'] === '' || min($x['length_mm'], $x['width_mm'], $x['height_mm']) <= 2 * $x['wall_mm'] || $x['max_weight_g'] <= $x['tare_g'] || max($x['length_mm'], $x['width_mm'], $x['height_mm']) > 2000 || $x['max_weight_g'] > 50000) return Ui::back('/admin/shipping/rules', 'Check the numbers: the box must be bigger than its walls and hold more than its own weight.', 'bad');
    if (Db::val('SELECT 1 FROM package_presets WHERE name=? AND id<>?', [$x['name'], $id])) return Ui::back('/admin/shipping/rules', 'Another box already has that name.', 'bad');
    $old = $id ? Db::one('SELECT * FROM package_presets WHERE id=?', [$id]) : null; if ($id && !$old) throw HttpException::notFound();
    $id ? Db::update('package_presets', $x, 'id=?', [$id]) : $id = Db::insert('package_presets', $x + ['sort' => 1 + (int) Db::val('SELECT MAX(sort) FROM package_presets')]);
    Audit::log('shiprule.preset', 'preset', $id, Audit::diff($old ?? [], $x));
    return Ui::back('/admin/shipping/rules', 'Box saved. New quotes use it; orders already placed keep their box.');
});
$router->post('/admin/shipping/rules/pin', function (Request $r) {
    Ui::act($r, 'shipping.rules'); if (!preg_match('/^[1-9]\d{0,5}$/', $r->p('prefix')) || !in_array($r->p('rule'), ['block', 'no_cod', 'no_free'], true)) return Ui::back('/admin/shipping/rules', 'Write 1 to 6 digits of the PIN.', 'bad');
    Db::run('INSERT INTO pin_rules (prefix, rule, note) VALUES (?,?,?) ON DUPLICATE KEY UPDATE note=VALUES(note), active=1', [$r->p('prefix'), $r->p('rule'), mb_substr($r->p('note'), 0, 190)]); Audit::log('shiprule.pin_add', 'pin_rule', $r->p('prefix'), ['rule' => $r->p('rule')], $r->p('note'));
    return Ui::back('/admin/shipping/rules', 'Rule added.');
});
$router->post('/admin/shipping/rules/pin/{id}/delete', function (Request $r, array $a) { Ui::act($r, 'shipping.rules'); $x = Db::one('SELECT * FROM pin_rules WHERE id=?', [(int) $a['id']]) ?? throw HttpException::notFound(); Db::run('DELETE FROM pin_rules WHERE id=?', [$x['id']]); Audit::log('shiprule.pin_remove', 'pin_rule', $x['prefix'], ['rule' => $x['rule']]); return Ui::back('/admin/shipping/rules', 'Rule removed.'); });

/* ------------------------------ one parcel ------------------------------ */
function admin_parcel(int $id): array { return Db::one('SELECT s.*, o.number, o.public_id, o.status ostatus, o.ship_city, o.ship_pin, o.payment_method, o.hold_reason, o.cod_check, o.etd_days, o.courier_name FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.id=?', [$id]) ?? throw HttpException::notFound(); }

$router->get('/admin/shipping/{id}/pack', function (Request $r, array $a) {
    $u = Ui::staff('shipping.manage'); $s = admin_parcel((int) $a['id']); $id = (int) $s['id']; if ($s['kind'] !== 'forward') throw HttpException::notFound();
    $done = Shipping::scanned($id); $items = Shipping::items($s); $need = array_sum(array_column($items, 'qty')); $have = array_sum($done); $f = '';
    if ($s['hold_reason'] || $s['cod_check'] === 'to_verify') $f = '<p class="flash bad">' . ($s['hold_reason'] ? 'This order is on hold. Do not pack it.' : 'Confirm this cash-on-delivery order with the customer first.') . '</p>';
    elseif ($s['packed_at']) $f = '<p class="flash">Packed ' . Ui::ist($s['packed_at']) . ', ' . $s['measured_weight_g'] . ' g. <a href="/admin/shipping/' . $id . '">Continue with booking</a></p>';
    elseif ($s['status'] !== 'cancelled') $f = '<form method="post" action="/admin/shipping/' . $id . '/scan" class="panel scan">' . Ui::csrf() . '<label for="code"><b>Scan or type the barcode or SKU of one piece</b></label><input id="code" name="code" required autocomplete="off" maxlength="64" data-autofocus><button class="btn">Add piece</button></form>'
        . '<form method="post" action="/admin/shipping/' . $id . '/packed" class="panel stack">' . Ui::csrf() . '<h2>Close the parcel</h2>' . Ui::input('grams', 'Weight of the closed parcel on the scale, g', '', 'number', 'required min="50" max="50000"') . ($have < $need ? Ui::input('override', 'Not everything is scanned. To close it anyway, write why', '', 'text', 'maxlength="190"') : '') . '<button class="btn">Parcel is packed</button></form>';
    return Ui::page('shipping', 'Pack order #' . $s['number'] . ($s['parcel_count'] > 1 ? ", parcel {$s['parcel_no']} of {$s['parcel_count']}" : ''), '<p class="scanok">' . $have . ' of ' . $need . ' pieces scanned. Box: ' . Ui::e($s['preset_name'] ?: 'not chosen') . ', planned ' . (int) $s['weight_g'] . ' g.</p>' . $f
        . Ui::table($items, ['Scanned' => fn ($i) => ($n = $done[$i['id']] ?? 0) >= $i['qty'] ? '✓ ' . $n : "$n of {$i['qty']}", 'SKU' => 'sku', 'Item' => fn ($i) => Ui::e($i['name'] . ' ' . (json_decode((string) $i['snapshot'], true)['variant'] ?? '')), 'Barcode' => fn ($i) => Ui::e((string) Db::val('SELECT barcode FROM variants WHERE id=?', [$i['variant_id']])) ?: '<span class="muted">none, use the SKU</span>']) . '<p><a href="/admin/orders/slips?ids=' . $id . '" target="_blank" rel="noopener">Print packing slip</a></p>', $u);
});
$router->post('/admin/shipping/{id}/scan', function (Request $r, array $a) { $u = Ui::act($r, 'shipping.manage'); $s = admin_parcel((int) $a['id']); $x = Shipping::scan((int) $s['id'], $r->p('code'), (int) $u['id']); return Ui::back('/admin/shipping/' . $s['id'] . '/pack', $x['message'], $x['ok'] ? 'ok' : 'bad'); });
$router->post('/admin/shipping/{id}/packed', function (Request $r, array $a) {
    $u = Ui::act($r, 'shipping.manage'); $s = admin_parcel((int) $a['id']);
    try { if ($s['hold_reason'] || $s['cod_check'] === 'to_verify' || !in_array($s['ostatus'], ['paid', 'confirmed', 'packing'], true)) throw new DomainException('This order cannot be packed now.'); Shipping::markPacked((int) $s['id'], $r->int('grams'), (int) $u['id'], $r->p('override')); }
    catch (DomainException $e) { return Ui::back('/admin/shipping/' . $s['id'] . '/pack', $e->getMessage(), 'bad'); }
    return Ui::back('/admin/shipping/' . $s['id'], 'Parcel is packed.');
});

$router->get('/admin/shipping/{id}', function (Request $r, array $a) {
    $u = Ui::staff('shipping.view'); $s = admin_parcel((int) $a['id']); $id = (int) $s['id']; $go = "/admin/shipping/$id"; $m = Perm::can($u, 'shipping.manage'); $rs = fn ($p) => Ui::m($p === null ? null : (int) $p); $manual = $s['provider'] === 'manual'; $open = !in_array($s['status'], ['cancelled', 'delivered', 'rto_delivered'], true);
    $btn = fn ($act, $label, $cls = 'ghost') => Ui::button("$go/do", $label, ['action' => $act], $cls);
    $info = '<div class="cards">' . Ui::card('Status', Ui::pill($s['status']), $s['last_error'] ? '<span class="warnc">' . Ui::e($s['last_error']) . '</span>' : '') . Ui::card('Order', admin_order_link($s), $s['kind'] === 'reverse' ? 'Return pickup' : Ui::e($s['ship_city'] . ' ' . $s['ship_pin'])) . Ui::card('Courier', Ui::e($s['courier'] ?? '—'), Ui::e($s['awb'] ?? 'No tracking number yet')) . Ui::card('To collect', $s['cod_amount_paise'] ? $rs($s['cod_amount_paise']) : 'Nothing', $s['cod_amount_paise'] ? 'Cash on delivery' : 'Paid online') . '</div>';
    $act = '';
    if ($m && $open) {
        $b = ''; $size = $s['weight_g'] && $s['length_mm'] && $s['width_mm'] && $s['height_mm'];
        if (!$size) $b .= '<p class="flash bad">Fill in the packed weight and box size below. The parcel cannot be sent without them.</p>';
        if ($s['kind'] === 'forward' && !$s['packed_at'] && !$s['awb']) $b .= '<a class="btn sm" href="' . $go . '/pack">Scan & pack</a>';
        if (!$s['provider_shipment_id'] && !$s['awb'] && Env::shippingMode() !== 'off') $b .= $btn('book', $s['status'] === 'failed' ? 'Try booking again' : 'Book with the courier', '');
        if ($s['awb'] && !$manual) { if ($s['status'] === 'awb_assigned') $b .= $btn('pickup', 'Arrange pickup', ''); $b .= $btn('label', 'Make label') . $btn('manifest', 'Make manifest') . $btn('track', 'Refresh tracking'); }
        elseif ($manual && $s['status'] === 'awb_assigned') $b .= $btn('pickup', 'Handed to the courier', '');
        foreach (['label' => 'Open label', 'manifest' => 'Open manifest'] as $k => $l) if ($s[$k . '_url']) $b .= '<a class="btn sm ghost" target="_blank" rel="noopener" href="' . Ui::e(preg_match('#^https://#', $s[$k . '_url']) ? $s[$k . '_url'] : '/' . ltrim($s[$k . '_url'], '/')) . '">' . $l . '</a>';
        $act .= '<section class="panel stack"><h2>Next step</h2><div class="row wrap">' . $b . '</div>';
        if ($s['provider_shipment_id'] && !$s['awb']) {
            try { $rates = Shipping::rates($s); } catch (Throwable $t) { $rates = []; $act .= '<p class="warnc">Courier prices are not available: ' . Ui::e($t->getMessage()) . '</p>'; }
            $act .= '<form method="post" action="' . $go . '/assign" class="stack">' . Ui::csrf() . '<fieldset><legend>Choose the courier. The customer was quoted ' . $rs($s['freight_est_paise']) . ($s['courier_name'] ? ' with ' . Ui::e($s['courier_name']) : '') . '.</legend>'; $pre = null; foreach ($rates as $x) if ($x['id'] === (int) $s['wanted_courier_id']) $pre = $x['id'];
            foreach ($rates as $i => $x) $act .= '<label class="opt"><input type="radio" name="courier" value="' . (int) $x['id'] . '"' . (($pre ?? $rates[0]['id']) === $x['id'] ? ' checked' : '') . '> ' . Ui::e($x['name']) . ' · ' . $rs($x['rate_paise']) . ' · ' . ($x['etd_days'] ?? '?') . ' days' . ($x['id'] === (int) $s['wanted_courier_id'] ? ' <b>(quoted)</b>' : '') . ($s['cod_amount_paise'] && !$x['cod'] ? ' <b class="warnc">(no COD)</b>' : '') . '</label>';
            $act .= '</fieldset><button class="btn sm">Get tracking number</button></form>';
        }
        if (!$s['provider_shipment_id'] && !$s['awb']) $act .= '<details' . (Env::shippingMode() === 'off' ? ' open' : '') . '><summary>Sent with another courier: type its tracking number</summary><form method="post" action="' . $go . '/manual" class="row wrap">' . Ui::csrf() . Ui::input('courier', 'Courier', '', 'text', 'required maxlength="80"') . Ui::input('awb', 'Tracking number', '', 'text', 'required maxlength="40"') . Ui::input('cost', 'Price paid ₹ (optional)', '', 'text', 'inputmode="decimal"') . '<button class="btn sm">Save</button></form></details>';
        if ($manual && $s['awb']) $act .= '<form method="post" action="' . $go . '/status" class="row wrap">' . Ui::csrf() . Ui::select('status', 'The courier says', ['in_transit' => 'On the way', 'out_for_delivery' => 'Out for delivery', 'delivered' => 'Delivered', 'ndr' => 'Delivery failed', 'rto_initiated' => 'Coming back', 'rto_delivered' => 'Back at the shop']) . Ui::input('note', 'Proof or note', '', 'text', 'required maxlength="190"') . '<button class="btn sm">Update</button></form>';
        if ($s['status'] === 'ndr') $act .= '<form method="post" action="' . $go . '/ndr" class="stack">' . Ui::csrf() . '<h3>Delivery failed: ' . Ui::e($s['ndr_reason'] ?? '') . '</h3><p class="small">Act before ' . Ui::ist($s['ndr_deadline']) . ', or the courier returns it.</p>' . Ui::select('do', 'Action', ['re-attempt' => 'Try delivery again', 'return' => 'Return to us']) . Ui::input('comment', 'Note for the courier (new landmark or time)', '', 'text', 'required maxlength="200"') . '<button class="btn sm">Send</button></form>';
        $act .= '</section>';
        if (!$s['provider_shipment_id'] && !$s['awb']) { $ps = ['' => 'Own size']; foreach (Quotes::presets() as $p) $ps[$p['id']] = $p['name']; $act .= '<form method="post" action="' . $go . '/parcel" class="panel grid2">' . Ui::csrf() . '<h2 class="span">Weight and box</h2>' . Ui::select('preset', 'Box', $ps) . Ui::input('weight_g', 'Packed weight, g', $s['weight_g'], 'number', 'required min="50" max="50000"') . Ui::input('length_mm', 'Length, mm', $s['length_mm'], 'number', 'min="1"') . Ui::input('width_mm', 'Width, mm', $s['width_mm'], 'number', 'min="1"') . Ui::input('height_mm', 'Height, mm', $s['height_mm'], 'number', 'min="1"') . Ui::input('reason', 'Why it changes', '', 'text', 'required maxlength="190"') . '<div class="span"><button class="btn sm">Save parcel</button></div></form>'; }
        if (Env::shippingMode() === 'simulate' && $s['awb'] && !$manual) { $act .= '<section class="panel sim"><h2>Simulator (testing only)</h2><div class="row wrap">'; foreach (['in_transit' => 'Picked up', 'out_for_delivery' => 'Out for delivery', 'delivered' => 'Delivered', 'ndr' => 'Delivery failed', 'rto_initiated' => 'Coming back', 'rto_delivered' => 'Back at the shop'] as $st => $l) $act .= Ui::button("$go/simulate", $l, ['status' => $st], 'ghost'); $act .= '</div></section>'; }
    }
    if ($m && $s['status'] === 'rto_delivered' && $s['kind'] === 'forward' && !$s['rto_inspected_at']) $act .= '<form method="post" action="' . $go . '/rto" class="panel stack">' . Ui::csrf() . '<h2>Parcel is back: check the items</h2>' . implode('', array_map(fn ($i) => Ui::select('o[' . $i['id'] . ']', $i['sku'] . ' × ' . $i['qty'], ['' => 'Choose', 'restock' => 'Good: put back in stock', 'damaged' => 'Damaged: do not resell'], '', 'required'), Shipping::items($s))) . '<button class="btn">Save</button></form>';
    $cost = '<section class="panel"><h2>Weight and cost</h2><dl class="totals">' . implode('', array_map(fn ($x) => '<dt>' . $x[0] . '</dt><dd>' . $x[1] . '</dd>', [['Planned weight', $s['weight_g'] ? $s['weight_g'] . ' g' : 'missing'], ['Measured when packed', $s['measured_weight_g'] ? $s['measured_weight_g'] . ' g' : '—'], ['Billed weight', $s['billed_weight_g'] ? $s['billed_weight_g'] . ' g' : '—'], ['Box', Ui::e(trim($s['preset_name'] . ' ' . ($s['length_mm'] ? "{$s['length_mm']} × {$s['width_mm']} × {$s['height_mm']} mm" : '')))], ['Quoted at checkout', $rs($s['freight_est_paise'])], ['Booked price', $rs($s['rate_paise'])], ['Billed by the courier', $s['freight_billed_paise'] === null ? 'no bill imported' : $rs($s['freight_billed_paise'])]])) . '</dl>'
        . ($m && $s['awb'] ? '<form method="post" action="' . $go . '/dispute" class="row wrap">' . Ui::csrf() . Ui::input('ref', 'Weight or price dispute number', $s['dispute_ref'], 'text', 'maxlength="64"') . '<button class="btn sm ghost">Save</button></form>' : '') . '</section>';
    $ev = Db::all('SELECT * FROM shipment_events WHERE shipment_id=? ORDER BY at DESC, id DESC', [$id]); $log = Db::all("SELECT a.*, x.name FROM audit_log a LEFT JOIN staff_users x ON x.id=a.actor_id WHERE a.target_type='shipment' AND a.target_id=? ORDER BY a.id DESC LIMIT 30", [(string) $id]);
    return Ui::page('shipping', 'Parcel ' . $id, $info . $act . '<section class="panel"><h2>In this parcel</h2>' . Ui::table(Shipping::items($s), ['SKU' => 'sku', 'Item' => 'name', 'Qty' => 'qty', 'Value' => fn ($i) => $rs($i['net_paise'])], 'Not recorded.') . '</section><div class="grid2">' . $cost . '<section class="panel"><h2>Tracking</h2>' . ($s['last_tracking_at'] ? '<p class="small muted">Checked ' . Ui::age($s['last_tracking_at']) . ' ago.</p>' : '') . Ui::table($ev, ['When' => fn ($e) => Ui::ist($e['at']), 'Status' => 'status', 'Where' => 'location', 'Note' => 'note'], 'No scans yet.') . '</section></div>'
        . '<details class="panel"><summary>Staff changes to this parcel</summary>' . Ui::table($log, ['When' => fn ($x) => Ui::ist($x['created_at']), 'Who' => fn ($x) => Ui::e($x['name'] ?? 'system'), 'What' => 'action', 'Change' => fn ($x) => $x['changes'] ? '<code>' . Ui::e($x['changes']) . '</code>' : '', 'Why' => 'reason']) . '</details>' . Ui::notes('shipment', $id, $m), $u);
});

/** One action on one parcel; problems come back as a message on the parcel page. */
function admin_ship_do(Request $r, array $a, callable $fn): Response
{
    $u = Ui::act($r, 'shipping.manage'); $s = admin_parcel((int) $a['id']); $to = '/admin/shipping/' . $s['id'];
    try { return Ui::back($to, $fn($s, $u)); } catch (DomainException | ProviderError $e) { return Ui::back($to, $e->getMessage(), 'bad'); }
}
$router->post('/admin/shipping/{id}/parcel', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s, $u) use ($r) {
    if ($s['provider_shipment_id'] || $s['awb'] || $s['booking_state'] !== 'idle') throw new DomainException('The courier already has this parcel’s data.');
    $set = ['weight_g' => $r->int('weight_g'), 'length_mm' => $r->int('length_mm') ?: null, 'width_mm' => $r->int('width_mm') ?: null, 'height_mm' => $r->int('height_mm') ?: null];
    foreach (Quotes::presets() as $p) if ($p['id'] === $r->int('preset')) $set = ['preset_name' => $p['name'], 'length_mm' => $p['length_mm'], 'width_mm' => $p['width_mm'], 'height_mm' => $p['height_mm']] + $set;
    if ($set['weight_g'] < 50 || $set['weight_g'] > 50000) throw new DomainException('Weight must be between 50 g and 50 kg.');
    Db::update('shipments', $set, 'id=?', [$s['id']]); Audit::log('shipment.parcel', 'shipment', (int) $s['id'], Audit::diff($s, $set), $r->p('reason'));
    Orders::event((int) $s['order_id'], 'parcel_changed', "Parcel {$s['parcel_no']}: {$set['weight_g']} g" . ($r->p('reason') ? ' — ' . $r->p('reason') : ''), 'staff', (int) $u['id']);
    return 'Parcel saved. The customer’s price does not change.';
}));
$router->post('/admin/shipping/{id}/do', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) { $x = Shipping::bulk($r->p('action'), [(int) $s['id']])[0]; return $x['ok'] ? $x['message'] . '.' : throw new DomainException($x['message']); }));
$router->post('/admin/shipping/{id}/assign', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) { $x = Shipping::assign((int) $s['id'], $r->int('courier') ?: null); Audit::log('shipment.assign', 'shipment', (int) $s['id'], ['courier_id' => $r->int('courier'), 'rate_paise' => $x['rate_paise']]); return 'Tracking number ' . $x['awb'] . '.'; }));
$router->post('/admin/shipping/{id}/manual', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) { Shipping::manual((int) $s['id'], $r->p('courier'), $r->p('awb'), $r->p('cost') === '' ? null : Money::fromRupees($r->p('cost'))); Audit::log('shipment.manual', 'shipment', (int) $s['id'], ['courier' => $r->p('courier'), 'awb' => $r->p('awb')]); return 'Tracking number saved.'; }));
$router->post('/admin/shipping/{id}/status', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) {
    $to = $r->p('status'); if ($s['provider'] !== 'manual' || !$s['awb']) throw new DomainException('Only parcels entered by hand are updated here. The courier updates the others.');
    if (!in_array($to, ['in_transit', 'out_for_delivery', 'delivered', 'ndr', 'rto_initiated', 'rto_delivered'], true) || $r->p('note') === '') throw new DomainException('Choose what the courier says and write a note.');
    $n = Shipping::apply($s, $to, [['status' => $to, 'location' => '', 'note' => mb_substr($r->p('note'), 0, 190), 'at' => Db::now()]]); Audit::log('shipment.status', 'shipment', (int) $s['id'], ['status' => ['from' => $s['status'], 'to' => $n['status']]], $r->p('note'));
    return $n['status'] === $to ? 'Updated.' : throw new DomainException("A parcel that is “{$s['status']}” cannot become “{$to}”.");
}));
$router->post('/admin/shipping/{id}/ndr', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) { Shipping::ndrAction((int) $s['id'], $r->p('do'), $r->p('comment')); Audit::log('shipment.ndr', 'shipment', (int) $s['id'], ['action' => $r->p('do')], $r->p('comment')); return 'Sent to the courier.'; }));
$router->post('/admin/shipping/{id}/rto', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s, $u) use ($r) { Shipping::inspectRto((int) $s['id'], array_map('strval', $r->arr('o')), (int) $u['id']); Audit::log('shipment.rto_inspected', 'shipment', (int) $s['id'], $r->arr('o')); return 'Saved. Stock is updated.'; }));
$router->post('/admin/shipping/{id}/dispute', fn (Request $r, array $a) => admin_ship_do($r, $a, function ($s) use ($r) { Db::update('shipments', ['dispute_ref' => mb_substr($r->p('ref'), 0, 64) ?: null], 'id=?', [$s['id']]); Audit::log('shipment.dispute', 'shipment', (int) $s['id'], ['dispute_ref' => ['from' => $s['dispute_ref'], 'to' => $r->p('ref')]]); return 'Saved.'; }));
$router->post('/admin/shipping/{id}/simulate', function (Request $r, array $a) {
    Ui::act($r, 'shipping.manage');
    if (Env::shippingMode() !== 'simulate') throw HttpException::forbidden('The simulator is only available in simulate mode.');
    $s = Db::one('SELECT * FROM shipments WHERE id=?', [(int) $a['id']]) ?? throw HttpException::notFound();
    $st = $r->p('status');
    if (!in_array($st, ['in_transit', 'out_for_delivery', 'delivered', 'ndr', 'rto_initiated', 'rto_delivered'], true) || !$s['awb']) throw HttpException::notFound();
    Simulator::advance($s['awb'], $st);
    Shipping::refresh((int) $s['id']);
    Audit::log('shipment.simulate', 'shipment', (int) $s['id'], ['status' => $st]);
    return Ui::back('/admin/shipping/' . (int) $s['id'], 'Simulated scan applied.');
});


/* ------------------------------ returns ------------------------------ */
$router->get('/admin/returns', function (Request $r) {
    $u = Ui::staff('returns.view'); $st = $r->q('status'); $w = []; $a = []; $names = ['' => 'Open', 'requested' => 'To approve', 'approved' => 'Approved', 'pickup_scheduled' => 'Pickup arranged', 'received' => 'To inspect', 'inspected' => 'To refund', 'refunded' => 'Refunded', 'closed' => 'Closed', 'rejected' => 'Rejected', 'all' => 'All'];
    if ($st === '') $w[] = "r.status NOT IN ('closed','rejected','refunded')"; elseif ($st !== 'all') { $w[] = 'r.status=?'; $a[] = $st; }
    if (($q = $r->q('q')) !== '') { $w[] = '(r.public_id=? OR o.number=?)'; array_push($a, strtoupper($q), (int) ltrim($q, '#')); } if (isset(Returns::REASONS[$r->q('reason')])) { $w[] = 'r.reason=?'; $a[] = $r->q('reason'); } Grid::dates($r, 'r.created_at', $w, $a);
    $g = Grid::render($r, ['screen' => 'returns', 'path' => '/admin/returns', 'reset' => 'status=' . $st, 'id' => 'r.id', 'select' => 'r.*, o.number, o.public_id opid, o.payment_method, (SELECT SUM(qty) FROM return_items i WHERE i.return_id=r.id) pcs', 'from' => 'return_requests r JOIN orders o ON o.id=r.order_id', 'where' => $w, 'args' => $a, 'sort' => $st === '' ? 'at' : '-at', 'empty' => 'No returns here.',
        'filters' => Grid::filters($r, '/admin/returns', ['q' => ['Return or order number', 'search'], 'reason' => ['Reason', ['' => 'Any'] + Returns::REASONS], 'from' => ['From', 'date'], 'to' => ['To', 'date']], ['status' => $st]),
        'cols' => ['id' => ['l' => 'Return', 's' => 'r.id', 'h' => fn ($x) => '<a href="/admin/returns/' . $x['id'] . '">' . Ui::e($x['public_id']) . '</a>'], 'order' => ['l' => 'Order', 's' => 'o.number', 'h' => fn ($x) => admin_order_link(['public_id' => $x['opid'], 'number' => $x['number']])], 'at' => ['l' => 'Asked', 's' => 'r.created_at', 'h' => fn ($x) => Ui::ist($x['created_at']) . '<br><small>' . Ui::age($x['created_at']) . ' ago</small>'], 'reason' => ['l' => 'Reason', 's' => 'r.reason', 'h' => fn ($x) => Ui::e(Returns::REASONS[$x['reason']] ?? $x['reason'])], 'wants' => ['l' => 'Wants', 's' => 'r.wants', 'h' => 'wants'], 'pcs' => ['l' => 'Pieces', 'n' => 1, 'h' => 'pcs'], 'pay' => ['l' => 'Paid by', 'h' => fn ($x) => $x['payment_method'] === 'cod' ? 'Cash' : 'Online'], 'status' => ['l' => 'Status', 's' => 'r.status', 'h' => fn ($x) => Ui::pill($x['status'])]]]);
    return Ui::page('returns', 'Returns', Ui::tabs('/admin/returns', $names, $st, 'status') . $g, $u);
});

$router->get('/admin/returns/{id}', function (Request $r, array $a) {
    $u = Ui::staff('returns.view'); $x = Db::one('SELECT r.*, o.number, o.public_id opid, o.payment_method, o.shipping_paise, o.cod_fee_paise FROM return_requests r JOIN orders o ON o.id=r.order_id WHERE r.id=?', [(int) $a['id']]) ?? throw HttpException::notFound(); $id = (int) $x['id']; $go = "/admin/returns/$id";
    $items = Db::all('SELECT ri.*, oi.sku, oi.name, oi.product_id, oi.variant_id FROM return_items ri JOIN order_items oi ON oi.id=ri.order_item_id WHERE ri.return_id=?', [$id]); $ev = Db::all('SELECT * FROM return_evidence WHERE return_id=?', [$id]); $m = Perm::can($u, 'returns.manage'); $pay = Perm::can($u, 'payments.refund'); $due = Returns::refundDue($id);
    $photos = $ev ? '<ul class="medias">' . implode('', array_map(fn ($e) => '<li class="media"><a href="/admin/returns/evidence/' . $e['id'] . '" target="_blank" rel="noopener"><img src="/admin/returns/evidence/' . $e['id'] . '" alt="Customer photo" loading="lazy" width="160"></a></li>', $ev)) . '</ul>' : '<p class="empty">No photos.</p>';
    $ship = Db::one("SELECT * FROM shipments WHERE return_id=? AND kind='reverse'", [$id]); $act = '';
    if ($m) $act = match ($x['status']) {
        'requested' => '<div class="row wrap">' . Ui::button("$go/do", Env::shippingMode() === 'off' ? 'Approve' : 'Approve and book pickup', ['do' => 'approve']) . Ui::button("$go/do", 'Reject', ['do' => 'reject'], 'danger', true) . '</div>',
        'approved', 'pickup_scheduled' => ($ship ? '<p>Pickup: ' . Ui::pill($ship['status']) . ' <a href="/admin/shipping/' . $ship['id'] . '">Open parcel</a>' . ($ship['last_error'] ? ' <span class="warnc">' . Ui::e($ship['last_error']) . '</span>' : '') . '</p>' : '') . Ui::button("$go/do", 'The parcel is at the shop', ['do' => 'received']),
        'received' => '<form method="post" action="' . $go . '/inspect" class="stack">' . Ui::csrf() . implode('', array_map(fn ($i) => Ui::select('o[' . $i['id'] . ']', $i['sku'] . ' × ' . $i['qty'], ['' => 'Choose', 'restock' => 'Good: put back in stock', 'damaged' => 'Damaged: do not resell'], '', 'required'), $items)) . Ui::input('note', 'Inspection note', '', 'text', 'maxlength="200"') . '<button class="btn sm">Save inspection</button></form>',
        default => '',
    };
    if ($x['status'] === 'inspected') {
        if ($m && count($items) === 1) { $vs = []; foreach (Db::all('SELECT v.id, v.sku, v.option1, v.option2, i.on_hand-i.reserved a FROM variants v JOIN inventory i ON i.variant_id=v.id WHERE v.product_id=? AND v.active=1', [$items[0]['product_id']]) as $v) $vs[$v['id']] = trim("{$v['sku']} {$v['option1']} {$v['option2']}") . " ({$v['a']} in stock)";
            $act .= '<form method="post" action="' . $go . '/exchange" class="stack" data-confirm="Send the replacement? It becomes a new order for ₹0.">' . Ui::csrf() . '<h3>Send a replacement</h3>' . Ui::select('variant', 'Item', $vs, (string) ($x['exchange_variant_id'] ?: $items[0]['variant_id'])) . '<button class="btn sm' . ($x['wants'] === 'exchange' ? '' : ' ghost') . '">Send replacement</button></form>'; }
        if ($pay) $act .= '<form method="post" action="' . $go . '/refund" class="stack" data-confirm="Send this refund?">' . Ui::csrf() . '<h3>Refund</h3>' . Ui::input('amount', 'Amount ₹ (items paid)', Money::plain($due), 'text', 'required inputmode="decimal"') . (((int) $x['shipping_paise'] + (int) $x['cod_fee_paise']) ? '<p class="small">Delivery ' . Ui::m((int) $x['shipping_paise']) . ($x['cod_fee_paise'] ? ' and COD fee ' . Ui::m((int) $x['cod_fee_paise']) : '') . ' are not included. Add them when the item was wrong or damaged.</p>' : '')
            . Ui::select('channel', 'How', ($x['payment_method'] === 'prepaid' ? ['gateway' => 'Back to the original payment method'] : []) + ['bank' => 'Bank transfer, already sent', 'upi' => 'UPI, already sent', 'cash' => 'Cash, already given']) . Ui::input('reference', 'Bank or UPI reference (not for the original method)', '', 'text', 'maxlength="64"') . Ui::input('reason', 'Reason', 'Return ' . $x['public_id'], 'text', 'required maxlength="200"') . '<button class="btn sm danger">Refund</button></form>';
        elseif ($x['wants'] === 'refund') $act .= '<p class="small">A finance or owner account must issue the refund of ' . Ui::m($due) . '.</p>';
    }
    if ($m && isset(array_flip(Returns::TRANSITIONS[$x['status']] ?? [])['closed'])) $act .= '<form method="post" action="' . $go . '/do" class="row wrap">' . Ui::csrf() . '<input type="hidden" name="do" value="close">' . Ui::input('reason', 'Close with a note', '', 'text', 'required maxlength="200"') . '<button class="btn sm ghost">Close</button></form>';
    if ($x['exchange_order_id'] && ($e = Db::one('SELECT number, public_id FROM orders WHERE id=?', [$x['exchange_order_id']]))) $act .= '<p>Replacement order ' . admin_order_link($e) . '.</p>';
    $body = '<div class="cards">' . Ui::card('Status', Ui::pill($x['status']), Ui::age($x['created_at']) . ' since the request') . Ui::card('Order', admin_order_link(['public_id' => $x['opid'], 'number' => $x['number']]), $x['payment_method'] === 'cod' ? 'Cash on delivery' : 'Paid online') . Ui::card('Customer wants', Ui::e($x['wants']), Ui::e(Returns::REASONS[$x['reason']] ?? $x['reason'])) . Ui::card('Value of the items', Ui::m($due)) . '</div>'
        . ($act ? '<section class="panel stack"><h2>Next step</h2>' . $act . '</section>' : '') . '<section class="panel"><h2>Customer says</h2><p>' . nl2br(Ui::e((string) $x['customer_note'])) . '</p>' . $photos . '</section>'
        . '<section class="panel"><h2>Items</h2>' . Ui::table($items, ['SKU' => 'sku', 'Item' => 'name', 'Qty' => 'qty', 'Outcome' => fn ($i) => $i['outcome'] ? Ui::pill($i['outcome']) : '—', 'Value' => fn ($i) => $i['value_paise'] === null ? '—' : Ui::m((int) $i['value_paise'])]) . '</section>' . ($x['staff_note'] ? '<section class="panel"><h2>History</h2><pre class="wrap">' . Ui::e($x['staff_note']) . '</pre></section>' : '') . Ui::notes('return', $id, $m);
    return Ui::page('returns', 'Return ' . $x['public_id'], $body, $u);
});

$router->get('/admin/returns/evidence/{id}', function (Request $r, array $a) {
    $u = Ui::staff('returns.view');
    $e = Db::one('SELECT * FROM return_evidence WHERE id=?', [(int) $a['id']]) ?? throw HttpException::notFound();
    $path = Uploads::privatePath($e['path']);
    return new Response(200, (string) file_get_contents($path), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline']);
});

/** One step of a return; problems come back as a message. */
function admin_return_do(Request $r, array $a, string $perm, callable $fn): Response
{
    Ui::act($r, $perm); $id = (int) $a['id']; if (!Db::val('SELECT 1 FROM return_requests WHERE id=?', [$id])) throw HttpException::notFound();
    try { return Ui::back("/admin/returns/$id", $fn($id)); } catch (DomainException | InvalidArgumentException $e) { return Ui::back("/admin/returns/$id", $e->getMessage(), 'bad'); }
}
$router->post('/admin/returns/{id}/do', fn (Request $r, array $a) => admin_return_do($r, $a, 'returns.manage', function ($id) use ($r) {
    match ($r->p('do')) { 'approve' => Returns::approve($id, $r->p('reason')), 'reject' => Returns::reject($id, $r->p('reason')), 'received' => Returns::received($id), 'close' => $r->p('reason') !== '' ? Returns::close($id, $r->p('reason')) : throw new DomainException('Write a closing note.'), default => throw HttpException::notFound() };
    return 'Saved.';
}));
$router->post('/admin/returns/{id}/inspect', fn (Request $r, array $a) => admin_return_do($r, $a, 'returns.manage', function ($id) use ($r) { Returns::inspect($id, array_map('strval', $r->arr('o')), $r->p('note')); return 'Inspection saved. Stock updated.'; }));
$router->post('/admin/returns/{id}/exchange', fn (Request $r, array $a) => admin_return_do($r, $a, 'returns.manage', function ($id) use ($r) { $o = Returns::exchange($id, $r->int('variant')); return 'Replacement order #' . $o['number'] . ' is ready to pack.'; }));
$router->post('/admin/returns/{id}/refund', fn (Request $r, array $a) => admin_return_do($r, $a, 'payments.refund', function ($id) use ($r) { Returns::refund($id, Money::fromRupees($r->p('amount')) ?? throw new DomainException('Enter the amount in rupees.'), $r->p('reason'), $r->p('channel') ?: 'gateway', $r->p('reference')); return 'Refund recorded.'; }));
