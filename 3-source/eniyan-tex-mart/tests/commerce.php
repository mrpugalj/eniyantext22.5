<?php
declare(strict_types=1);
/* Part 2 of tests/run.php: delivery quotes, promotions, multi-parcel orders, uncertain providers, COD, returns, consent, accounts.
   Included by run.php after the database was reset. Uses t(), eq(), ok(), throws(), $order. */

use App\{Barcode, Campaigns, Cart, Catalog, Checkout, Consent, CustomerAuth, Db, Env, Fulfilment, HttpException, Inventory, Invoices, Jobs, Money, Orders, Perm, Pricing, Promotions, Returns, Reviews, Security, Settings, StaffAuth, Tax, Webhooks};
use App\Payments\{Payments, ProviderError, Razorpay, Simulator};
use App\Shipping\{Packer, Policy, Quotes, Shipping, Shiprocket};
use App\Shipping\Simulator as SimCourier;

echo "== delivery price arithmetic ==\n";
$L = fn (int $g, int $q, array $o = []) => $o + ['qty' => $q, 'weight_g' => $g, 'length_mm' => 250, 'width_mm' => 180, 'height_mm' => 20, 'preset_id' => null, 'free' => false, 'cod' => true, 'unit_paise' => 100000, 'name' => 'X', 'variant_id' => $g];
$box = ['id' => 1, 'name' => 'Box', 'length_mm' => 300, 'width_mm' => 200, 'height_mm' => 100, 'wall_mm' => 3, 'tare_g' => 100, 'max_weight_g' => 5000];
t('fixture: two 350 g sarees + one 200 g item + 100 g box = 1,000 g; 30×20×10 cm = 1.2 kg volumetric; 0.5 kg slab → 1.5 kg', function () use ($L, $box) {
    $p = Packer::pack([$L(350, 2), $L(200, 1)], [$box], 3);
    eq(count($p), 1); eq($p[0]['goods_g'], 900); eq($p[0]['weight_g'], 1000);
    eq(Packer::volumetricG(300, 200, 100, 5000), 1200); eq(Packer::chargeableG(1000, 1200, 500, 500), 1500); eq(Packer::kg(1000), '1.000'); eq(Packer::cm(355), 36);
});
t('fixture: ₹120 full freight, ₹75 for the chargeable part → customer ₹75, shop ₹45; all free → ₹0 and ₹120', function () {
    eq(Policy::split(12000, 7500, false), [7500, 4500]); eq(Policy::split(12000, null, true), [0, 12000]); eq(Policy::split(12000, 13000, false), [12000, 0], 'never more than the whole parcel');
    eq(Policy::express(20000, 12000, 7500), [15500, 4500]);
});
t('threshold: exactly reached counts, one paisa below does not, disabled never triggers', function () {
    ok(Policy::thresholdReached(true, 199900, 199900)); ok(!Policy::thresholdReached(true, 199900, 199899)); ok(!Policy::thresholdReached(false, 199900, 999999)); ok(!Policy::thresholdReached(true, 0, 999999));
});
t('packing: splits by capacity, every piece exactly once; impossible items ask for a manual quote', function () use ($L, $box) {
    $p = Packer::pack([$L(350, 9)], [$box], 5); eq(array_sum(array_map(fn ($x) => array_sum($x['lines']), $p)), 9); eq(count($p), 3); // 94 mm inside height = 4 per box
    eq(Packer::pack([$L(350, 40)], [$box], 3), null, 'too many parcels'); eq(Packer::pack([$L(350, 1, ['length_mm' => 900])], [$box], 3), null, 'does not fit'); eq(Packer::pack([$L(0, 1)], [$box], 3), null, 'no weight');
});
t('PIN and state must agree', function () { ok(Policy::pinMatchesState('637408', '33')); ok(!Policy::pinMatchesState('637408', '29')); ok(Policy::pinMatchesState('605001', '34')); ok(Policy::pinMatchesState('110001', '07')); });
t('barcode: Code 128 B checksum and structure', function () {
    $w = Barcode::widths('ET-001'); eq(strlen($w), 6 * (1 + 6 + 1) + 7); eq(array_sum(str_split($w)), 11 * 8 + 13); // each symbol 11 modules, stop 13
    ok(str_starts_with(Barcode::forVariant(7), 'ETV000007')); throws(fn () => Barcode::widths("இ"));
});
t('modes: live without approval, unknown words and simulators on a public address are all OFF', function () {
    $keep = [Env::get('SITE_URL'), Env::get('PAYMENTS_MODE'), Env::get('SHIPPING_MODE')];
    Env::set('SITE_URL', 'https://shop.example.com'); eq(Env::paymentsMode(), 'off'); eq(Env::shippingMode(), 'off');
    Env::set('PAYMENTS_MODE', 'live'); Env::set('SHIPPING_MODE', 'banana'); eq(Env::paymentsMode(), 'off'); eq(Env::shippingMode(), 'off');
    foreach (['SITE_URL', 'PAYMENTS_MODE', 'SHIPPING_MODE'] as $i => $k) Env::set($k, $keep[$i]);
    eq(Env::paymentsMode(), 'simulate');
});
t('provider: a missing Razorpay secret can never validate a signature', function () {
    Env::set('RAZORPAY_KEY_SECRET', ''); Env::set('RAZORPAY_WEBHOOK_SECRET', '');
    ok(!(new Razorpay())->checkoutSignatureOk('o', 'p', hash_hmac('sha256', 'o|p', ''))); ok(!(new Razorpay())->webhookSignatureOk('x', hash_hmac('sha256', 'x', '')));
});

echo "== delivery quotes in the shop ==\n";
/* test catalogue: A 350 g, B 200 g (both sold online) */
$prod = function (string $code, int $price, int $g, array $o = []): int {
    $v = Db::one('SELECT v.id, v.product_id FROM variants v JOIN products p ON p.id=v.product_id WHERE p.code=? ORDER BY v.id LIMIT 1', [$code]);
    Db::update('products', $o + ['listing_verified' => 1, 'weight_g' => $g, 'length_mm' => 250, 'width_mm' => 180, 'height_mm' => 20, 'description' => 'x', 'free_shipping' => 0, 'cod_allowed' => 1], 'id=?', [$v['product_id']]);
    Db::update('variants', ['price_paise' => $price], 'id=?', [$v['id']]); $r = (int) Db::val('SELECT reserved FROM inventory WHERE variant_id=?', [$v['id']]); Inventory::count((int) $v['id'], $r + 40, 'test', null); Catalog::flush();
    return (int) $v['id'];
};
$A = $prod('ET-010', 90000, 350); $B = $prod('ET-011', 50000, 200);
Db::run('UPDATE package_presets SET active=0'); Db::insert('package_presets', ['name' => 'Test box', 'length_mm' => 300, 'width_mm' => 200, 'height_mm' => 100, 'wall_mm' => 3, 'tare_g' => 100, 'max_weight_g' => 5000]);
$form = fn (array $o = []) => $o + ['name' => 'Priya', 'email' => 'p' . random_int(1, 1_000_000_000) . '@example.com', 'phone' => '9876543210', 'line1' => '1 Main Street', 'line2' => '', 'city' => 'Salem', 'state' => '33', 'pin' => '636001', 'method' => 'prepaid', 'terms' => '1', 'notes' => '', 'marketing' => ''];
$bag = function (array $items, ?string $coupon = null) { $_COOKIE = []; Cart::id(true); foreach ($items as $v => $q) { $e = Cart::add($v, $q); if ($e) throw new RuntimeException($e); } if ($coupon) Cart::setCoupon($coupon); };
$buy = function (array $items, array $f = [], ?string $coupon = null) use ($bag, $form): array { $bag($items, $coupon); $f = $form($f); $x = Quotes::issue($f); if (!$x['ok']) throw new RuntimeException(json_encode($x['errors'])); $o = Checkout::place(['quote' => $x['token']] + $f, bin2hex(random_bytes(12)))['order']; $_COOKIE = []; return $o; };
$pay = function (array $o): array { $p = Payments::start($o); $cb = (new Simulator())->pay($p['provider_order_id'], true); ok(Payments::verifyCheckout($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['razorpay_signature'], (int) $o['id'])['ok'], 'payment'); return Db::one('SELECT * FROM orders WHERE id=?', [$o['id']]); };
$work = function () { for ($i = 0; $i < 3; $i++) { Db::run("UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE status='queued' AND type<>'x'"); Jobs::work(100, 10); } };
$fresh = fn (array $o) => Db::one('SELECT * FROM orders WHERE id=?', [$o['id']]);
$ships = fn (array $o) => Db::all("SELECT * FROM shipments WHERE order_id=? AND kind='forward' ORDER BY parcel_no", [$o['id']]);

t('mixed bag: free item + paid item → customer pays ₹75, shop pays ₹45, courier books the full 1,000 g parcel', function () use ($A, $B, $buy, $pay, $work, $ships, $prod, $fresh) {
    $prod('ET-010', 90000, 350, ['free_shipping' => 1]);
    SimCourier::$fixed = [1000 => 12000, 300 => 7500]; // full parcel 1,000 g → ₹120; the 200 g item alone + box = 300 g → ₹75
    $o = $buy([$A => 2, $B => 1]);
    eq((int) $o['shipping_paise'], 7500); eq((int) $o['subsidy_paise'], 4500); eq((int) $o['freight_est_paise'], 12000); eq((int) $o['total_paise'], 90000 * 2 + 50000 + 7500);
    $o = $pay($o); $work(); $s = $ships($o)[0]; eq((int) $s['weight_g'], 1000); eq((int) $s['declared_paise'], 230000); eq($s['status'], 'booked'); eq($fresh($o)['status'], 'packing');
});
t('all items free → ₹0 for the customer, ₹120 for the shop, full weight still booked', function () use ($A, $B, $buy, $prod) {
    $prod('ET-011', 50000, 200, ['free_shipping' => 1]); $o = $buy([$A => 2, $B => 1]); eq((int) $o['shipping_paise'], 0); eq((int) $o['subsidy_paise'], 12000);
    eq((int) json_decode($o['parcels'], true)[0]['weight_g'], 1000);
    $prod('ET-010', 90000, 350); $prod('ET-011', 50000, 200);
});
t('free-delivery limit: exact value free, one paisa less charged, coupon dropping below charges again', function () use ($A, $bag, $form, $prod) {
    Settings::set('free_threshold_enabled', '1'); Settings::set('free_shipping_above_paise', '180000');
    $bag([$A => 2]); eq(Quotes::issue($form())['q']['shipping'], 0, 'exactly ₹1,800');
    Settings::set('free_shipping_above_paise', '180001'); ok(Quotes::issue($form())['q']['shipping'] > 0, 'one paisa below');
    Settings::set('free_shipping_above_paise', '180000'); Db::insert('coupons', ['code' => 'TEN', 'kind' => 'percent', 'value' => 1000]); Cart::setCoupon('TEN');
    $x = Quotes::issue($form()); eq($x['q']['discount'], 18000); ok($x['q']['shipping'] > 0, 'coupon took it below the limit');
    Settings::set('free_threshold_enabled', '0'); Cart::setCoupon(null); ok(Quotes::issue($form())['q']['shipping'] > 0, 'switched off = never triggers');
});
t('invalid PIN, wrong state, unserved PIN, blocked PIN and remote PIN each say why', function () use ($A, $bag, $form, $prod) {
    $bag([$A => 1]);
    ok(isset(Quotes::issue($form(['pin' => '012345']))['errors']['pin'])); ok(str_contains(Quotes::issue($form(['pin' => '560001']))['errors']['pin'], 'not in Tamil Nadu'));
    $x = Quotes::issue($form(['pin' => '990001', 'state' => '33'])); eq($x['est']['status'], 'unavailable');
    Db::insert('pin_rules', ['prefix' => '6360', 'rule' => 'block']); eq(Quotes::issue($form())['est']['status'], 'blocked'); Db::run('DELETE FROM pin_rules');
    Db::insert('pin_rules', ['prefix' => '636', 'rule' => 'no_free']); $prod('ET-010', 90000, 350, ['free_shipping' => 1]); $bag([$A => 1]); $x = Quotes::issue($form()); ok($x['q']['shipping'] > 0); ok(str_contains($x['est']['notes'][0], 'does not cover this PIN'), 'the customer is told'); Db::run('DELETE FROM pin_rules'); $prod('ET-010', 90000, 350);
});
t('courier outage: no promise of delivery, no order; flat tariff only after the merchant allows it', function () use ($A, $bag, $form) {
    SimCourier::$fault = 'rates'; $bag([$A => 1]);
    $x = Quotes::issue($form()); eq($x['est']['status'], 'temporary'); ok(!$x['ok']); ok(!Quotes::forPin(Cart::linesFor([$A => 1]), '636001')['ok']);
    Settings::set('fallback_enabled', '1'); $x = Quotes::issue($form()); ok($x['ok']); eq($x['q']['shipping'], 9900); ok(!Quotes::issue($form(['method' => 'cod']))['ok'], 'fallback has no COD');
    Settings::set('fallback_enabled', '0'); SimCourier::$fault = '';
});
t('shipping off: honest message, no simulator, no booking, no tracking number; staff enter the courier by hand', function () use ($A, $bag, $form, $buy, $pay, $work, $ships, $fresh) {
    $o = $buy([$A => 1]); Env::set('SHIPPING_MODE', 'off');
    $bag([$A => 1]); $x = Quotes::issue($form()); eq($x['est']['status'], 'off'); $_COOKIE = [];
    $o = $pay($o); $work(); $s = $ships($o)[0]; eq($s['provider'], 'manual'); eq($s['provider_shipment_id'], null); eq($s['awb'], null); eq((int) Db::val("SELECT COUNT(*) FROM jobs WHERE type='ship.book' AND unique_key=?", ['ship.book:' . $s['id']]), 0);
    ok(!Shipping::bulk('book', [$s['id']])[0]['ok']);
    Shipping::manual((int) $s['id'], 'Local Express', 'LX 12345', 6000); eq($ships($o)[0]['awb'], 'LX12345'); eq($fresh($o)['status'], 'packing');
    Env::set('SHIPPING_MODE', 'simulate');
});
t('accepted quote: expired, changed bag, changed address or changed weight all need a new yes; the price never rises silently', function () use ($A, $B, $bag, $form, $prod) {
    $bag([$A => 1]); $f = $form(); $x = Quotes::issue($f); $place = fn (array $f) => Checkout::place($f, bin2hex(random_bytes(12)));
    $err = function (callable $fn): string { try { $fn(); } catch (HttpException $e) { return $e->errors['quote'] ?? json_encode($e->errors); } return ''; };
    ok($err(fn () => $place($f)) !== '', 'no quote'); ok(str_contains($err(fn () => $place(['quote' => $x['token'], 'pin' => '636002'] + $f)), 'changed'));
    Cart::add($B, 1); ok(str_contains($err(fn () => $place(['quote' => $x['token']] + $f)), 'changed')); Cart::set($B, 0);
    $prod('ET-010', 90000, 800); ok(str_contains($err(fn () => $place(['quote' => $x['token']] + $f)), 'changed'), 'weight changed'); $prod('ET-010', 90000, 350);
    Db::run('UPDATE checkout_quotes SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE token_hash=?', [hash('sha256', $x['token'])]); ok(str_contains($err(fn () => $place(['quote' => $x['token']] + $f)), 'expired'));
    $x = Quotes::issue($f); $o = $place(['quote' => $x['token']] + $f)['order']; eq((int) $o['total_paise'], $x['q']['total']); $_COOKIE = [];
});
t('after the sale: editing the catalogue changes neither the amounts nor the weight that is booked', function () use ($A, $buy, $pay, $work, $ships, $prod, $fresh) {
    SimCourier::$fixed = []; $o = $buy([$A => 2]); $before = [$o['total_paise'], $o['shipping_paise']];
    $prod('ET-010', 123400, 2000, ['length_mm' => 400, 'name' => 'Renamed']); $o = $pay($o); $work(); $s = $ships($o)[0];
    eq((int) $s['weight_g'], 800); eq((int) $s['length_mm'], 300); $o = $fresh($o); eq([$o['total_paise'], $o['shipping_paise']], $before); eq((int) Orders::items((int) $o['id'])[0]['unit_price_paise'], 90000);
    $prod('ET-010', 90000, 350);
});
t('totals agree to the paisa: summary = gateway = order = invoice', function () use ($A, $B, $buy, $pay, $work) {
    $o = $buy([$A => 1, $B => 3], [], 'TEN'); $p = Payments::start($o); eq((int) $p['amount_paise'], (int) $o['total_paise']); eq((int) Db::val('SELECT amount_paise FROM sim_gateway WHERE ref=?', [$p['provider_order_id']]), (int) $o['total_paise']);
    $o = $pay($o); $work(); $inv = json_decode(Db::val('SELECT totals FROM invoices WHERE order_id=?', [$o['id']]), true); eq($inv['total'], (int) $o['total_paise']); eq($inv['taxable'] + $inv['cgst'] + $inv['sgst'] + $inv['igst'], (int) $o['total_paise']);
    $sum = array_sum(array_column(Orders::items((int) $o['id']), 'line_total_paise')); eq($sum + (int) $o['shipping_paise'] + (int) $o['cod_fee_paise'], (int) $o['total_paise']); eq(array_sum(array_column(Orders::items((int) $o['id']), 'tax_paise')) + (int) $o['charge_tax_paise'], (int) $o['tax_paise']);
});

echo "== cash on delivery, split parcels ==\n";
Settings::set('cod_enabled', '1'); Settings::set('cod_max_paise', '2000000');
t('COD: item flag, PIN rule, courier and order limit are all checked', function () use ($A, $bag, $form, $prod) {
    $prod('ET-010', 90000, 350, ['cod_allowed' => 0]); $bag([$A => 1]); eq(Quotes::issue($form(['method' => 'cod']))['est']['status'], 'nocod'); $prod('ET-010', 90000, 350);
    Db::insert('pin_rules', ['prefix' => '636', 'rule' => 'no_cod']); eq(Quotes::issue($form(['method' => 'cod']))['est']['status'], 'nocod'); Db::run('DELETE FROM pin_rules');
    eq(Quotes::issue($form(['method' => 'cod', 'pin' => '882001', 'state' => '99']))['errors']['state'] ?? '', 'Choose your state.');
    Settings::set('cod_max_paise', '50000'); ok(str_contains(Quotes::issue($form(['method' => 'cod']))['errors']['method'], 'only up to')); Settings::set('cod_max_paise', '2000000');
});
t('COD money: fee charged once, courier cost kept apart, Shiprocket is told to collect exactly the order total', function () use ($A, $buy, $ships) {
    SimCourier::$fixed = [450 => 8000]; $o = $buy([$A => 1], ['method' => 'cod']);
    eq((int) $o['shipping_paise'], 8000, 'the courier’s own COD cost is not added to delivery'); eq((int) $o['cod_fee_paise'], 4900); eq((int) $o['freight_est_paise'], 11500); eq((int) $o['total_paise'], 90000 + 8000 + 4900);
    $cap = new class extends App\Http\Client { public array $sent = []; public function request(string $m, string $u, array $h = [], ?string $b = null, int $t = 20): array { if (str_contains($u, 'login')) return ['status' => 200, 'body' => '{"token":"t"}']; $this->sent[] = [$m, $u, json_decode((string) $b, true)]; return ['status' => 200, 'body' => '{"order_id":1,"shipment_id":2}']; } };
    Env::set('SHIPROCKET_EMAIL', 'a@b.c'); Env::set('SHIPROCKET_PASSWORD', 'x'); $s = $ships($o)[0]; $s['ref'] = Shipping::ref($s, (int) $o['number']);
    (new Shiprocket($cap))->createOrder($o, Shipping::items($s), $s + ['money' => Shipping::money($o, $s)]); $p = $cap->sent[0][2];
    eq(Money::fromRupees($p['sub_total']) + Money::fromRupees($p['shipping_charges']) + Money::fromRupees($p['transaction_charges']), (int) $o['total_paise']); eq($p['weight'], '0.450'); eq($p['length'], '30.0'); eq($p['payment_method'], 'COD');
    try { (new Shiprocket($cap))->rates('637408', '636001', 1000, true, 230050, [300, 200, 100]); } catch (ProviderError) {} parse_str(parse_url($cap->sent[1][1], PHP_URL_QUERY), $q); eq([$q['weight'], $q['length'], $q['breadth'], $q['height'], $q['declared_value'], $q['cod']], ['1.000', '30', '20', '10', '2301', '1']);
});
t('Shiprocket rates: prices exact, COD part separated, no price = not offered, no courier ≠ outage', function () {
    $fake = fn (string $body, int $st = 200) => new class($body, $st) extends App\Http\Client { public function __construct(private string $b, private int $s) {} public function request(string $m, string $u, array $h = [], ?string $b = null, int $t = 20): array { return str_contains($u, 'login') ? ['status' => 200, 'body' => '{"token":"t"}'] : ['status' => $this->s, 'body' => $this->b]; } };
    $r = (new Shiprocket($fake('{"status":200,"data":{"available_courier_companies":[{"courier_company_id":24,"courier_name":"X","rate":98.55,"cod_charges":36.1,"cod":1,"estimated_delivery_days":"4"},{"courier_company_id":25,"courier_name":"Y","rate":null,"cod":1}]}}')))->rates('637408', '636001', 500, true, 1000, [300, 200, 100]);
    eq($r, [['id' => 24, 'name' => 'X', 'rate_paise' => 9855, 'cod_paise' => 3610, 'etd_days' => 4, 'cod' => true]]);
    eq((new Shiprocket($fake('{"status":404,"message":"No courier"}')))->rates('637408', '636001', 500, false, 1000, [300, 200, 100]), []);
    throws(fn () => (new Shiprocket($fake('{"message":"down"}', 503)))->rates('637408', '636001', 500, false, 1000, [300, 200, 100]), ProviderError::class);
    throws(fn () => (new Shiprocket($fake('<html>')))->rates('637408', '636001', 500, false, 1000, [300, 200, 100]), ProviderError::class);
});
t('split parcels: items, declared value and COD amount are each allocated exactly once', function () use ($A, $B, $buy, $ships) {
    SimCourier::$fixed = []; $o = $buy([$A => 5, $B => 3], ['method' => 'cod']); $s = $ships($o); eq(count($s), 2);
    eq(array_sum(array_column($s, 'cod_amount_paise')), (int) $o['total_paise']); eq(array_sum(array_column($s, 'declared_paise')), 5 * 90000 + 3 * 50000); eq((int) Db::val('SELECT SUM(si.qty) FROM shipment_items si JOIN shipments s ON s.id=si.shipment_id WHERE s.order_id=?', [$o['id']]), 8);
    foreach ($s as $x) { $m = Shipping::money($o, $x); eq($m['goods'] + $m['shipping'] + $m['cod_fee'], (int) $x['cod_amount_paise']); }
    ok($s[0]['provider_shipment_id'] === null && $o['cod_check'] === 'to_verify', 'waits for the phone check');
    $GLOBALS['split'] = $o;
});
t('COD check → booking; partial delivery → inspection → stock, credit note and COD amounts follow', function () use ($A, $work, $ships, $fresh) {
    $o = $GLOBALS['split']; Orders::codCheck((int) $o['id'], true, 'Spoke to customer', 1); $work(); $s = $ships($o); eq(array_unique(array_column($s, 'status')), ['booked']); ok($s[0]['provider_order_id'] !== $s[1]['provider_order_id']);
    foreach ($s as $x) Shipping::assign((int) $x['id'], null);
    foreach (['in_transit', 'delivered'] as $st) Shipping::apply($ships($o)[0], $st, []);
    eq($fresh($o)['status'], 'shipped', 'not delivered until every parcel is');
    foreach (['in_transit', 'rto_initiated', 'rto_delivered'] as $st) Shipping::apply($ships($o)[1], $st, []);
    eq($fresh($o)['hold_reason'], 'partly_delivered'); $before = (int) Db::val('SELECT SUM(on_hand) FROM inventory'); $back = Shipping::items($ships($o)[1]);
    Shipping::inspectRto((int) $ships($o)[1]['id'], array_fill_keys(array_column($back, 'id'), 'restock'), 1); throws(fn () => Shipping::inspectRto((int) $ships($o)[1]['id'], array_fill_keys(array_column($back, 'id'), 'restock'), 1), DomainException::class);
    eq((int) Db::val('SELECT SUM(on_hand) FROM inventory'), $before + array_sum(array_column($back, 'qty')), 'restocked once'); $o = $fresh($o); eq([$o['status'], $o['payment_status'], $o['hold_reason']], ['delivered', 'cod_collected', null]);
    eq((int) Db::val('SELECT SUM(amount_paise) FROM credit_notes WHERE order_id=?', [$o['id']]), (int) $ships($o)[1]['cod_amount_paise']); eq(Payments::refundable($o), (int) $ships($o)[0]['cod_amount_paise'], 'only money really collected can go back');
});
t('COD remittance: matches once, a wrong amount is disputed, importing the file again changes nothing', function () use ($ships) {
    $s = $ships($GLOBALS['split'])[0]; $row = ['awb' => $s['awb'], 'amount' => Money::plain((int) $s['cod_amount_paise'] - 500), 'utr' => 'UTR1', 'date' => '2026-12-20'];
    $r = Shipping::importCodRemittance([$row, ['awb' => 'NOPE', 'amount' => '1', 'utr' => 'x']]); eq([$r[0][1], $r[1][1]], [false, false]); $x = $ships($GLOBALS['split'])[0]; eq((int) $x['cod_disputed'], 1); eq((int) $x['cod_remitted_paise'], (int) $s['cod_amount_paise'] - 500);
    ok(str_contains(Shipping::importCodRemittance([$row])[0][2], 'Already')); eq((int) Db::val("SELECT COUNT(*) FROM recon_mismatches WHERE kind='cod_remittance' AND ref=?", [$s['awb']]), 1);
});
t('COD refused on the phone: cancelled, stock back once, invoice reversed, nothing left to collect', function () use ($A, $buy, $work, $fresh) {
    $h = (int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]); $o = $buy([$A => 2], ['method' => 'cod']); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]), $h - 2); $work();
    Orders::codCheck((int) $o['id'], false, 'Did not order', 1); $o = $fresh($o); eq([$o['status'], $o['payment_status']], ['cancelled', 'void']); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]), $h); eq((int) Db::val('SELECT SUM(amount_paise) FROM credit_notes WHERE order_id=?', [$o['id']]), (int) $o['total_paise']);
    eq((int) Db::val("SELECT COUNT(*) FROM shipments WHERE order_id=? AND status<>'cancelled'", [$o['id']]), 0);
});

echo "== uncertain providers ==\n";
t('payments OFF: a webhook signed with the simulator’s public secret is refused', function () use ($A, $buy, $fresh) {
    $o = $buy([$A => 1]); $p = Payments::start($o); Env::set('PAYMENTS_MODE', 'off'); Payments::useProvider(null);
    [$b, $s, $e] = Simulator::webhook('payment.captured', ['id' => 'pay_FORGED', 'order_id' => $p['provider_order_id'], 'amount' => (int) $o['total_paise'], 'status' => 'captured']);
    eq(Payments::handleWebhook($b, $s, $e)[0], 401); eq($fresh($o)['status'], 'pending_payment'); Env::set('PAYMENTS_MODE', 'simulate'); Payments::useProvider(null);
});
t('a genuine payment for another order cannot be used here; “authorized” alone is not paid', function () use ($A, $buy, $fresh) {
    $a = $buy([$A => 1]); $b = $buy([$A => 1]); $pa = Payments::start($a); $pb = Payments::start($b); $cb = (new Simulator())->pay($pa['provider_order_id'], true);
    ok(!Payments::verifyCheckout($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['razorpay_signature'], (int) $b['id'])['ok']); eq($fresh($b)['status'], 'pending_payment');
    [$w, $s, $e] = Simulator::webhook('payment.captured', ['id' => 'pay_X9', 'order_id' => $pb['provider_order_id'], 'amount' => (int) $b['total_paise'], 'status' => 'authorized', 'currency' => 'INR']); Payments::handleWebhook($w, $s, $e); eq($fresh($b)['status'], 'pending_payment');
    [$w, $s, $e] = Simulator::webhook('payment.captured', ['id' => 'pay_X10', 'order_id' => $pb['provider_order_id'], 'amount' => (int) $b['total_paise'], 'status' => 'captured', 'currency' => 'USD']); Payments::handleWebhook($w, $s, $e); ok($fresh($b)['payment_status'] !== 'paid', 'wrong currency');
});
t('gateway silent after paying: “being confirmed”, then the background check finds the capture; failure then retry works', function () use ($A, $buy, $fresh) {
    $o = $buy([$A => 1]); $p = Payments::start($o); $sim = new Simulator(); $bad = $sim->pay($p['provider_order_id'], false); ok(!Payments::verifyCheckout($bad['razorpay_order_id'], $bad['razorpay_payment_id'], $bad['razorpay_signature'], (int) $o['id'])['ok']);
    $p = Payments::start($o); $cb = $sim->pay($p['provider_order_id'], true); Simulator::$down = true; $r = Payments::verifyCheckout($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['razorpay_signature'], (int) $o['id']); Simulator::$down = false;
    ok(!empty($r['pending'])); eq($fresh($o)['status'], 'pending_payment'); ok(Payments::sync((int) $o['id'])); eq($fresh($o)['status'], 'paid'); eq((int) Db::val("SELECT COUNT(*) FROM jobs WHERE unique_key=?", ['invoice:' . $o['id']]), 1);
});
t('hold ran out but the money arrived (webhook lost): the order is paid, not expired', function () use ($A, $buy, $fresh) {
    $o = $buy([$A => 1]); $p = Payments::start($o); (new Simulator())->pay($p['provider_order_id'], true); Db::run('UPDATE orders SET hold_expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=?', [$o['id']]); Orders::expireHolds(); eq($fresh($o)['status'], 'paid');
});
t('late payment and the stock is gone: kept on hold, no booking, continues when stock arrives', function () use ($prod, $buy, $fresh, $work, $ships) {
    $V = $prod('ET-012', 70000, 300); Inventory::count($V, 1, 'one', null); $o = $buy([$V => 1]); $p = Payments::start($o); Db::run('UPDATE orders SET hold_expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=?', [$o['id']]); Orders::expireHolds(); eq($fresh($o)['status'], 'expired');
    Inventory::count($V, 0, 'sold in shop', null); $cb = (new Simulator())->pay($p['provider_order_id'], true); eq(Payments::markCaptured($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['amount'], 'upi', 'test'), 'late_oversold'); eq($fresh($o)['hold_reason'], 'out_of_stock'); eq(count($ships($o)), 0);
    throws(fn () => Orders::releaseStockHold((int) $o['id'], 1), DomainException::class); Inventory::receive($V, 1, 'found', null); Orders::releaseStockHold((int) $o['id'], 1); $work(); eq($ships($o)[0]['status'], 'booked'); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$V]), 0);
});
t('courier accepted the booking, then timed out: the retry finds it, never books twice', function () use ($A, $buy, $pay, $work, $ships) {
    $o = $buy([$A => 1]); SimCourier::$fault = 'book_after'; $o = $pay($o); $s = $ships($o)[0]; try { Shipping::book((int) $s['id']); } catch (ProviderError) {} eq($ships($o)[0]['booking_state'], 'unknown'); Shipping::book((int) $s['id']);
    eq($ships($o)[0]['status'], 'booked'); eq((int) Db::val('SELECT COUNT(*) FROM sim_courier WHERE awb=?', ['REF:ETM-' . $o['number']]), 1); $work(); eq(count($ships($o)), 1);
});
t('refund timed out after the gateway accepted it: stays pending, blocks its amount, ends as ONE refund', function () use ($A, $buy, $pay, $fresh, $work) {
    $o = $pay($buy([$A => 1])); $gw = new class extends SimGw { public int $n = 0; public function refund(string $p, int $a, string $k, array $x): array { $this->n++; $r = parent::refund($p, $a, $k, $x); if ($this->n === 1) throw new ProviderError('timeout', 0); return $r; } }; Payments::useProvider($gw);
    $r = Payments::refund((int) $o['id'], (int) $o['total_paise'], 'x', null, null, 'slow'); eq([$r['status'], (int) $r['unsure']], ['pending', 1]); throws(fn () => Payments::refund((int) $o['id'], 100, 'again', null, null, 'slow2'), DomainException::class);
    $work(); Payments::useProvider(null); $o = $fresh($o); eq([$o['payment_status'], (int) $o['refunded_paise']], ['refunded', (int) $o['total_paise']]); eq((int) Db::val("SELECT COUNT(*) FROM sim_gateway WHERE kind='refund' AND data LIKE ?", ['%' . Db::val('SELECT provider_payment_id FROM payments WHERE order_id=?', [$o['id']]) . '%']), 1);
    eq((int) Db::val('SELECT COUNT(*) FROM credit_notes WHERE order_id=?', [$o['id']]), 1);
});
t('refund refused by the gateway: marked failed, amount free again, retry with the same request works', function () use ($A, $buy, $pay, $fresh) {
    $o = $pay($buy([$A => 1])); $gw = new class extends SimGw { public bool $no = true; public function refund(string $p, int $a, string $k, array $x): array { if ($this->no) throw new ProviderError('Razorpay 400: insufficient balance', 400); return parent::refund($p, $a, $k, $x); } }; Payments::useProvider($gw);
    throws(fn () => Payments::refund((int) $o['id'], 5000, 'x', null, null, 'rr'), DomainException::class); eq(Payments::refundable($fresh($o)), (int) $o['total_paise']); $gw->no = false; eq(Payments::refund((int) $o['id'], 5000, 'x', null, null, 'rr')['status'], 'processed'); Payments::useProvider(null); eq((int) $fresh($o)['refunded_paise'], 5000);
});
t('courier webhook: wrong token refused; late “in transit” after “delivered” is ignored; unknown words never move a parcel', function () use ($A, $buy, $pay, $work, $ships, $fresh) {
    Env::set('SHIPROCKET_WEBHOOK_TOKEN', 'test-courier-token'); $o = $pay($buy([$A => 1])); $work(); $s = Shipping::assign((int) $ships($o)[0]['id'], null); $hook = fn (string $st, string $tok = 'test-courier-token', string $d = '2026-12-20 10:00:00') => Webhooks::courier(json_encode(['awb' => $s['awb'], 'current_status' => $st, 'customer_phone' => '9876543210', 'scans' => [['date' => $d, 'activity' => $st, 'location' => 'Salem']]]), $tok)[0];
    eq($hook('DELIVERED', 'wrong'), 401); eq($hook('PICKED UP'), 200); eq($fresh($o)['status'], 'shipped'); $hook('SHIPMENT LOST'); eq($ships($o)[0]['status'], 'in_transit'); $hook('DELIVERED', 'test-courier-token', '2026-12-21 10:00:00'); $hook('IN TRANSIT', 'test-courier-token', '2026-12-19 09:00:00'); eq($ships($o)[0]['status'], 'delivered'); eq($fresh($o)['status'], 'delivered');
    eq((int) Db::val("SELECT COUNT(*) FROM provider_events WHERE payload_redacted LIKE '%9876543210%'"), 0, 'no phone stored'); $GLOBALS['delivered'] = $fresh($o);
    eq(Db::val("SELECT at FROM shipment_events WHERE shipment_id=? AND status='delivered'", [$s['id']]), '2026-12-21 04:30:00', 'IST scan time stored as UTC');
});

echo "== cancel, return, exchange, review ==\n";
t('cancelling some pieces: exact value, stock back, parcel lighter, courier value lower', function () use ($A, $B, $buy, $pay, $ships, $fresh) {
    Env::set('SHIPPING_MODE', 'off'); $h = (int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]); Env::set('SHIPPING_MODE', 'simulate'); $o = $buy([$A => 3, $B => 1], [], 'TEN'); $o = $pay($o); $i = Orders::items((int) $o['id']); $a = $i[0]['variant_id'] == $A ? $i[0] : $i[1];
    $w = (int) $ships($o)[0]['weight_g']; $v1 = Orders::cancelItems((int) $o['id'], [$a['id'] => 1], 'colour gone', 1); $v2 = Orders::cancelItems((int) $o['id'], [$a['id'] => 1], 'colour gone', 1); eq($v1 + $v2, intdiv((int) $a['line_total_paise'] * 2, 3)); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]), $h - 1);
    $s = $ships($o)[0]; eq((int) $s['weight_g'], $w - 700); eq((int) $s['declared_paise'], (int) $o['subtotal_paise'] - (int) $o['discount_paise'] - $v1 - $v2); throws(fn () => Orders::cancelItems((int) $o['id'], [$a['id'] => 2], 'x', 1), DomainException::class);
});
t('paid order cancelled before dispatch: courier told, stock back exactly once', function () use ($A, $buy, $pay, $work, $fresh) {
    $h = (int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]); $o = $pay($buy([$A => 2])); $work(); throws(fn () => Orders::cancel((int) $o['id'], 'staff', 1, 'x'), DomainException::class);
    $o = $pay($buy([$A => 1])); $work(); Payments::refund((int) $o['id'], (int) $o['total_paise'], 'x', 1, null, 'cc'); Orders::cancel((int) $o['id'], 'staff', 1, 'x [refund-issued]'); eq($fresh($o)['status'], 'cancelled'); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$A]), $h - 2); eq(Db::val('SELECT status FROM sim_courier WHERE awb=?', ['REF:ETM-' . $o['number']]), 'cancelled');
});
t('return by quantity: two half returns add up to the line value; refund total can never exceed what was paid', function () use ($A, $buy, $pay, $work, $ships, $fresh) {
    $o = $buy([$A => 3], [], 'TEN'); $o = $pay($o); $work(); Shipping::assign((int) $ships($o)[0]['id'], null); foreach (['in_transit', 'delivered'] as $st) Shipping::apply($ships($o)[0], $st, []); $o = $fresh($o); $it = Orders::items((int) $o['id'])[0]; $sum = 0;
    foreach ([1, 2] as $n) { $r = Returns::request($o, [$it['id'] => $n], 'colour', '', []); throws(fn () => Returns::request($o, [$it['id'] => 3], 'colour', '', [])); Returns::approve((int) $r['id']); $work(); eq(Db::val('SELECT status FROM return_requests WHERE id=?', [$r['id']]), 'pickup_scheduled'); Returns::received((int) $r['id']); $ri = Db::one('SELECT id FROM return_items WHERE return_id=?', [$r['id']]); Returns::inspect((int) $r['id'], [$ri['id'] => 'restock'], ''); $d = Returns::refundDue((int) $r['id']); Returns::refund((int) $r['id'], $d, ''); $sum += $d; }
    eq($sum, (int) $it['line_total_paise']); eq((int) $fresh($o)['refunded_paise'], $sum); throws(fn () => Payments::refund((int) $o['id'], (int) $o['shipping_paise'] + 1, 'x', 1, null, 'over'), DomainException::class);
    ok(str_contains(Db::val("SELECT COUNT(*) FROM shipments WHERE order_id=? AND kind='reverse'", [$o['id']]) . '', '2'));
});
t('exchange: a ₹0 replacement order, stock moved, booked at real weight, no second invoice', function () use ($A, $work, $ships, $fresh) {
    $o = $GLOBALS['delivered']; $pid = (int) Db::val('SELECT product_id FROM variants WHERE id=?', [$A]); $red = Db::insert('variants', ['product_id' => $pid, 'sku' => 'ET-010-RED', 'option1' => 'Standard', 'option2' => 'Red', 'price_paise' => 90000]); Inventory::receive($red, 2, 'x', null); $it = Orders::items((int) $o['id'])[0];
    $r = Returns::request($o, [$it['id'] => 1], 'colour', '', [], 'exchange', $red); Returns::approve((int) $r['id']); $work(); Returns::received((int) $r['id']); Returns::inspect((int) $r['id'], [Db::val('SELECT id FROM return_items WHERE return_id=?', [$r['id']]) => 'restock'], '');
    $x = Returns::exchange((int) $r['id'], $red); $work(); eq([$x['kind'], (int) $x['total_paise'], (int) $x['parent_order_id']], ['exchange', 0, (int) $o['id']]); eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$red]), 1); eq($ships($x)[0]['status'], 'booked'); eq((int) $ships($x)[0]['declared_paise'], 90000); eq((int) Db::val('SELECT COUNT(*) FROM invoices WHERE order_id=?', [$x['id']]), 0);
    Db::update('variants', ['active' => 0], 'id=?', [$red]);
});
t('COD repayment: needs a reference, limited to money collected, audited, credit note issued', function () use ($fresh) {
    $o = $fresh($GLOBALS['split']); $max = Payments::refundable($o); throws(fn () => Payments::recordRepayment((int) $o['id'], $max + 1, 'upi', 'UPI123', 'x', 1), DomainException::class); throws(fn () => Payments::recordRepayment((int) $o['id'], 100, 'upi', '', 'x', 1), DomainException::class);
    $r = Payments::recordRepayment((int) $o['id'], 10000, 'upi', 'UPI123', 'late delivery', 1); eq($r['status'], 'processed'); throws(fn () => Payments::recordRepayment((int) $o['id'], 10000, 'upi', 'UPI123', 'twice', 1), DomainException::class); eq((int) $fresh($o)['refunded_paise'], 10000); eq((int) Db::val('SELECT COUNT(*) FROM credit_notes WHERE refund_id=?', [$r['id']]), 1);
});
t('reviews: only delivered items, once per line, hidden until approved, average from approved ones only', function () use ($A, $buy, $pay) {
    $o = $GLOBALS['delivered']; $it = Orders::items((int) $o['id'])[0]; $p = (int) $it['product_id']; Reviews::save($o, (int) $it['id'], 4, 'Good', 'Nice fabric', 'Priya'); Reviews::save($o, (int) $it['id'], 5, 'Good', 'Nice fabric', 'Priya'); eq((int) Db::val('SELECT COUNT(*) FROM reviews WHERE order_item_id=?', [$it['id']]), 1); eq(Reviews::approved($p), []);
    $id = (int) Db::val('SELECT id FROM reviews WHERE order_item_id=?', [$it['id']]); throws(fn () => Reviews::moderate($id, 'rejected', '', 1), DomainException::class); Reviews::moderate($id, 'approved', '', 1); Catalog::flush(); eq(Catalog::bySlug('et-010')['rating'], ['n' => 1, 'avg' => 5.0]);
    $n = $pay($buy([$A => 1])); throws(fn () => Reviews::save($n, (int) Orders::items((int) $n['id'])[0]['id'], 5, '', '', 'x'), HttpException::class);
});

echo "== offers, variants, consent, accounts ==\n";
t('promotion: starts and ends by the clock, one reduction per piece, coupon blocked unless allowed, usage counted', function () use ($A, $bag, $form, $buy, $prod) {
    $mk = fn (array $o) => Db::insert('promotions', $o + ['name' => 'Diwali', 'kind' => 'percent', 'value' => 2000, 'scope' => 'product', 'scope_list' => '["ET-010"]', 'exclude_list' => '[]', 'starts_at' => gmdate('Y-m-d H:i:s', time() - 60), 'ends_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'active' => 1]); $v0 = Catalog::version(); $id = $mk([]); Promotions::flush(); ok(Catalog::version() !== $v0, 'pages refresh when a sale starts');
    $bag([$A => 1]); $l = Cart::lines()[0]; eq([$l['unit_paise'], $l['list_paise']], [72000, 90000]); Db::update('variants', ['sale_price_paise' => 80000], 'id=?', [$A]); eq(Cart::lines()[0]['unit_paise'], 72000, 'lower of the two, not both'); Db::update('variants', ['sale_price_paise' => 60000], 'id=?', [$A]); eq(Cart::lines()[0]['unit_paise'], 60000); Db::update('variants', ['sale_price_paise' => null], 'id=?', [$A]);
    Cart::setCoupon('TEN'); ok(isset(Quotes::issue($form())['errors']['coupon'])); Cart::setCoupon(null); $x = Quotes::issue($form()); Db::update('promotions', ['ends_at' => gmdate('Y-m-d H:i:s', time() - 1), 'starts_at' => gmdate('Y-m-d H:i:s', time() - 100)], 'id=?', [$id]); Promotions::flush(); eq(Cart::lines()[0]['unit_paise'], 90000); throws(fn () => Checkout::place(['quote' => $x['token']] + $form(), bin2hex(random_bytes(12))), HttpException::class);
    $id2 = $mk(['usage_cap' => 1]); Promotions::flush(); $o = $buy([$A => 1]); eq((int) $o['promo_paise'], 18000); Promotions::flush(); $bag([$A => 1]); eq(Cart::lines()[0]['unit_paise'], 90000, 'used up'); Db::run('UPDATE promotions SET active=0'); Promotions::flush();
});
t('variants: price, stock, photo and weight follow the chosen one; empty fields come from the product', function () use ($A) {
    $pid = (int) Db::val('SELECT product_id FROM variants WHERE id=?', [$A]); $big = Db::insert('variants', ['product_id' => $pid, 'sku' => 'ET-010-XL', 'option1' => 'XL', 'price_paise' => 110000, 'weight_g' => 500, 'media_file' => 'saree-02.jpg']); Inventory::receive($big, 1, 'x', null); Catalog::flush();
    $p = Catalog::bySlug('et-010'); $v = array_values(array_filter($p['variants'], fn ($x) => $x['id'] === $big))[0]; $s = Catalog::select($p, $v); eq([$s['shown_price'], $s['sku'], $s['available'], $s['img'] ?? '', $s['media'][0]['file']], [110000, 'ET-010-XL', 1, $s['img'], 'saree-02.jpg']); eq($v['weight_g'], 500); eq($p['price_from'], 90000); eq(Cart::linesFor([$big => 1])[0]['length_mm'], 250, 'inherited');
    $h = App\Storefront::product($s); ok(str_contains($h, '₹1,100') && str_contains($h, 'ET-010-XL') && str_contains($h, 'name="variant" value="' . $big . '"')); Db::update('variants', ['active' => 0], 'id=?', [$big]); Catalog::flush();
});
t('server gate: unconfirmed tax, missing weight, unverified or draft products can never enter a bag', function () use ($A, $prod) {
    Db::run('UPDATE tax_classes SET confirmed=0'); eq(Cart::sellable($A), null); Db::run('UPDATE tax_classes SET confirmed=1'); ok(Cart::sellable($A) !== null); $pid = (int) Db::val('SELECT product_id FROM variants WHERE id=?', [$A]);
    foreach ([['weight_g' => null], ['listing_verified' => 0], ['status' => 'draft'], ['height_mm' => null]] as $x) { $old = array_intersect_key(Db::one('SELECT * FROM products WHERE id=?', [$pid]), $x); Db::update('products', $x, 'id=?', [$pid]); eq(Cart::sellable($A), null, json_encode($x)); Db::update('products', $old, 'id=?', [$pid]); }
    eq(count(array_filter(Catalog::products(), fn ($p) => $p['shown_price'] !== null)) < 6, true, 'the imported catalogue stays enquiry-only');
});
t('consent: double opt-in, withdrawal removes queued mails, order mails unaffected', function () {
    Settings::set('campaigns_enabled', '1'); $ids = []; foreach (['a', 'b', 'c'] as $x) $ids[$x] = Consent::request('email', "$x@offers.test", 'footer', null, false); eq(Campaigns::count(['channel' => 'email', 'audience' => 'all', 'audience_arg' => '']), 0, 'pending is not permission'); $tok = fn ($x) => Db::val('SELECT token FROM subscriptions WHERE id=?', [$ids[$x]]); Consent::confirm($tok('a')); Consent::confirm($tok('b'));
    $c = Db::insert('campaigns', ['name' => 'T', 'kind' => 'offer', 'subject' => 'Hi', 'body' => 'Offer']); throws(fn () => Campaigns::schedule($c, null), DomainException::class); Db::update('campaigns', ['tested_at' => Db::now()], 'id=?', [$c]); Campaigns::schedule($c, null); Settings::set('campaign_per_minute', '1'); Campaigns::tick(); Consent::withdraw($tok('b')); Campaigns::tick(); Campaigns::tick();
    $st = array_column(Db::all('SELECT s.address, r.status FROM campaign_recipients r JOIN subscriptions s ON s.id=r.subscription_id WHERE campaign_id=?', [$c]), 'status', 'address'); eq($st, ['a@offers.test' => 'sent', 'b@offers.test' => 'suppressed']); eq(Db::val('SELECT status FROM campaigns WHERE id=?', [$c]), 'sent'); eq((int) Db::val('SELECT COUNT(*) FROM consent_log WHERE subscription_id=?', [$ids['b']]), 3); Settings::set('campaign_per_minute', '10');
    $w = Db::insert('campaigns', ['name' => 'W', 'kind' => 'offer', 'channel' => 'whatsapp', 'subject' => 'x', 'body' => 'x', 'tested_at' => Db::now()]); throws(fn () => Campaigns::schedule($w, null), DomainException::class);
});
t('accounts: using someone’s email does not open their guest orders; confirming the mailbox does; reset ends other sessions', function () use ($A, $buy) {
    $o = $buy([$A => 1], ['email' => 'victim@example.com']); $_COOKIE = ['etm' => 'x']; $_SESSION = []; $id = CustomerAuth::register('X', 'victim@example.com', '9999999999', 'long-password-1', false); $o = Db::one('SELECT * FROM orders WHERE id=?', [$o['id']]); ok(!Orders::canView($o, null)); CustomerAuth::markVerified($id); ok(Orders::canView($o, null)); CustomerAuth::signOutEverywhere($id); eq(CustomerAuth::id(), null); $_SESSION = []; $_COOKIE = [];
    $link = Orders::linkFor($o); parse_str(parse_url($link, PHP_URL_QUERY), $q); ok(Orders::canView($o, $q['t'])); ok(!Orders::canView($o, $q['t'] . 'x')); Orders::revokeLinks((int) $o['id']); ok(!Orders::canView(Db::one('SELECT * FROM orders WHERE id=?', [$o['id']]), $q['t']));
});
t('packing scan: wrong piece refused, every piece needed, heavier parcel goes to the exception queue', function () use ($A, $B, $buy, $pay, $ships) {
    $o = $pay($buy([$A => 2])); $s = $ships($o)[0]; Db::update('variants', ['barcode' => Barcode::forVariant($A)], 'id=?', [$A]); ok(!Shipping::scan((int) $s['id'], 'ET-011-STD', 1)['ok']); ok(Shipping::scan((int) $s['id'], Barcode::forVariant($A), 1)['ok']); throws(fn () => Shipping::markPacked((int) $s['id'], 1600, 1), DomainException::class); ok(Shipping::scan((int) $s['id'], 'ET-010-STD', 1)['ok']); ok(!Shipping::scan((int) $s['id'], 'ET-010-STD', 1)['ok'], 'one too many');
    Shipping::markPacked((int) $s['id'], 1600, 1); eq((int) Db::val("SELECT COUNT(*) FROM recon_mismatches WHERE kind='weight_higher' AND ref=?", ['shipment:' . $s['id']]), 1); eq((int) $ships($o)[0]['weight_g'], (int) $s['weight_g'], 'the quoted weight is kept beside the measured one');
});
t('stock ledger: movements always add up to the shelf, nothing negative, no double steps', function () {
    eq((int) Db::val('SELECT COUNT(*) FROM inventory WHERE on_hand<0 OR reserved<0 OR reserved>on_hand'), 0);
    $bad = Db::all('SELECT i.variant_id, i.on_hand, i.reserved, SUM(m.on_hand_delta) h, SUM(m.reserved_delta) r FROM inventory i JOIN inventory_movements m ON m.variant_id=i.variant_id GROUP BY i.variant_id, i.on_hand, i.reserved HAVING h<>i.on_hand OR r<>i.reserved'); eq($bad, []);
});
Db::run("UPDATE package_presets SET active=1 WHERE name<>'Test box'"); Db::run("DELETE FROM package_presets WHERE name='Test box'"); Settings::set('cod_enabled', '0'); SimCourier::$fixed = [];
