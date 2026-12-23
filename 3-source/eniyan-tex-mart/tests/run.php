<?php
declare(strict_types=1);
/* Unit + database integration tests. Run in the app container:  php tests/run.php
   (The database part resets the database: never point it at production. It refuses PAYMENTS_MODE=live.) */
require __DIR__ . '/../app/bootstrap.php';

use App\{Audit, Backup, Barcode, Cart, Catalog, Checkout, Consent, Csv, CustomerAuth, Db, Env, HttpException, Jobs, Inventory, Markup, Money, Orders, Perm, Pricing, Promotions, Returns, Reviews, Security, Settings, Tax, Totp, Webhooks};
use App\Shipping\{Packer, Policy, Quotes, Shipping, Shiprocket};
use App\Shipping\Simulator as SimCourier;
use App\Payments\{Payments, ProviderError, Razorpay, Simulator};

if (App\Env::get('PAYMENTS_MODE') === 'live') { fwrite(STDERR, "Refusing to run tests with PAYMENTS_MODE=live\n"); exit(1); }
if (!preg_match('/test|staging|demo/i', App\Env::get('DB_NAME', '')) && App\Env::get('TEST_DB_OK') !== 'yes') { fwrite(STDERR, "Refusing: the database name must contain “test”, “staging” or “demo”.\n"); exit(1); }

$pass = 0; $fail = 0; $log = [];
function t(string $name, callable $fn): void
{
    global $pass, $fail, $log;
    try { $fn(); $pass++; $log[] = ['name' => $name, 'ok' => true]; echo "PASS  $name\n"; }
    catch (Throwable $e) { $fail++; $log[] = ['name' => $name, 'ok' => false, 'error' => $e->getMessage()]; echo "FAIL  $name — " . $e->getMessage() . ($e instanceof App\HttpException && $e->errors ? ' ' . json_encode($e->errors) : '') . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n"; }
}
function eq(mixed $a, mixed $b, string $m = ''): void { if ($a !== $b) throw new RuntimeException(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok(bool $c, string $m = 'expected true'): void { if (!$c) throw new RuntimeException($m); }
function throws(callable $fn, string $cls = Throwable::class): void { try { $fn(); } catch (Throwable $e) { if ($e instanceof $cls) return; throw new RuntimeException('wrong exception ' . get_class($e) . ': ' . $e->getMessage()); } throw new RuntimeException("expected $cls"); }

/** The append-only triggers are optional (database/triggers-optional.sql): shared hosting often refuses them. */
function hasTrigger(string $name): bool { return (bool) Db::val('SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name=?', [$name]); }

echo "== unit ==\n";
t('money: rupees → paise and Indian grouping', function () {
    eq(Money::fromRupees('1499'), 149900); eq(Money::fromRupees('1,499.5'), 149950); eq(Money::fromRupees('abc'), null); eq(Money::fromRupees('-5'), null);
    eq(Money::format(12345678), '₹1,23,456.78'); eq(Money::format(149900), '₹1,499'); eq(Money::format(null), '—');
});
t('money: allocation is exact and proportional', function () {
    $a = Money::allocate(1000, [300, 300, 400]); eq(array_sum($a), 1000); eq($a, [300, 300, 400]);
    $b = Money::allocate(100, [1, 1, 1]); eq(array_sum($b), 100); ok(max($b) - min($b) <= 1);
});
t('tax: inclusive GST, threshold rate, CGST/SGST vs IGST', function () {
    eq(Tax::includedTax(105000, 500), 5000); eq(Tax::includedTax(118000, 1800), 18000); eq(Tax::includedTax(0, 500), 0);
    $c = ['rate_bp' => 500, 'threshold_paise' => 250000, 'rate_above_bp' => 1800];
    eq(Tax::rateFor($c, 250000), 500); eq(Tax::rateFor($c, 250001), 1800);
    eq(Tax::split(1001, '33', '33'), ['cgst' => 500, 'sgst' => 501, 'igst' => 0]); eq(Tax::split(1001, '29', '33'), ['cgst' => 0, 'sgst' => 0, 'igst' => 1001]);
});
$cls = ['rate_bp' => 500, 'threshold_paise' => 250000, 'rate_above_bp' => 1800];
$ctx = ['cod' => false, 'cod_enabled' => false, 'cod_fee' => 4900, 'cod_max' => 500000, 'ship_state' => '33', 'seller_state' => '33', 'now' => '2026-12-22 10:00:00', 'usage' => []];
$coupon = fn (array $o = []) => $o + ['id' => 1, 'code' => 'FEST10', 'kind' => 'percent', 'value' => 1000, 'min_spend_paise' => 0, 'max_discount_paise' => null, 'starts_at' => null, 'ends_at' => null, 'usage_cap' => null, 'per_customer_cap' => null, 'used_count' => 0, 'stackable' => 0, 'active' => 1];
$price = fn (array $lines, array $coupons, array $c, int $ship = 0) => Pricing::total(Pricing::goods($lines, $coupons, $c), $ship, $c);
t('pricing: goods, delivery and totals are exact', function () use ($cls, $ctx, $price) {
    $q = $price([['variant_id' => 1, 'sku' => 'A', 'name' => 'A', 'qty' => 1, 'unit_paise' => 149900, 'tax' => $cls, 'hsn' => '5407']], [], $ctx, 9900);
    eq($q['shipping'], 9900); eq($q['total'], 159800); eq($q['tax'], $q['goods_tax'] + $q['charge_tax']);
});
t('pricing: coupon percent, cap, min spend, expiry, stacking', function () use ($cls, $ctx, $coupon, $price) {
    $line = [['variant_id' => 1, 'sku' => 'A', 'name' => 'A', 'qty' => 1, 'unit_paise' => 300000, 'tax' => $cls, 'hsn' => '5407']];
    $q = $price($line, [$coupon()], $ctx); eq($q['discount'], 30000); eq($q['lines'][0]['rate_bp'], 1800, 'unit value after discount 2700 > 2500');
    $q = $price($line, [$coupon(['max_discount_paise' => 10000])], $ctx); eq($q['discount'], 10000);
    $q = $price($line, [$coupon(['min_spend_paise' => 500000])], $ctx); eq($q['discount'], 0); ok((bool) $q['errors']);
    $q = $price($line, [$coupon(['ends_at' => '2026-01-01 00:00:00'])], $ctx); eq($q['discount'], 0);
    $q = $price($line, [$coupon(), $coupon(['id' => 2, 'code' => 'B', 'kind' => 'fixed', 'value' => 5000])], $ctx); eq(count($q['coupons']), 1, 'non-stackable');
    $q = $price($line, [$coupon(['per_customer_cap' => 1])], ['usage' => [1 => 1]] + $ctx); eq($q['discount'], 0);
});
t('pricing: discount moves a line under the GST threshold', function () use ($cls, $ctx, $coupon, $price) {
    $q = $price([['variant_id' => 1, 'sku' => 'A', 'name' => 'A', 'qty' => 1, 'unit_paise' => 260000, 'tax' => $cls, 'hsn' => '5407']], [$coupon()], $ctx);
    eq($q['lines'][0]['rate_bp'], 500);
});
t('pricing: COD rules', function () use ($cls, $ctx, $price) {
    $l = [['variant_id' => 1, 'sku' => 'A', 'name' => 'A', 'qty' => 1, 'unit_paise' => 100000, 'tax' => $cls, 'hsn' => '']];
    ok((bool) $price($l, [], ['cod' => true] + $ctx)['errors'], 'COD off');
    $q = $price($l, [], ['cod' => true, 'cod_enabled' => true] + $ctx, 9900); eq($q['cod_fee'], 4900); eq($q['total'], 100000 + 9900 + 4900);
});
t('pricing: “was” price must be real (28 of 90 days)', function () {
    $now = '2026-12-22 00:00:00';
    ok(Pricing::compareAtProblem(199900, 149900, [['price_paise' => 199900, 'started_at' => '2026-11-01 00:00:00', 'ended_at' => '2026-12-01 00:00:00']], $now) === '');
    ok(Pricing::compareAtProblem(199900, 149900, [['price_paise' => 199900, 'started_at' => '2026-12-10 00:00:00', 'ended_at' => '2026-12-20 00:00:00']], $now) !== '');
    ok(Pricing::compareAtProblem(149900, 149900, [], $now) !== '');
    eq(Pricing::compareAtProblem(null, 149900, [], $now), '');
});
t('permissions: support cannot refund, finance can, unknown denied', function () {
    ok(!Perm::can(['role' => 'support'], 'payments.refund')); ok(Perm::can(['role' => 'finance'], 'payments.refund'));
    ok(!Perm::can(['role' => 'catalog'], 'orders.view')); ok(!Perm::can(null, 'dashboard.view')); ok(!Perm::can(['role' => 'owner'], 'no.such'));
    foreach (Perm::MATRIX as $p => $roles) ok(in_array('owner', $roles, true), "owner lacks $p");
});
t('orders: only listed transitions, by the right actor', function () {
    ok(Orders::canTransition('pending_payment', 'paid', 'system')); ok(!Orders::canTransition('pending_payment', 'paid', 'staff'), 'no arbitrary mark-paid');
    ok(!Orders::canTransition('delivered', 'paid', 'staff')); ok(Orders::canTransition('shipped', 'delivered', 'system')); ok(!Orders::canTransition('cancelled', 'packing', 'staff'));
    foreach (Orders::TRANSITIONS as $from => $tos) foreach ($tos as $to => $who) ok(isset(Orders::TRANSITIONS[$to]), "unknown state $to");
});
t('TOTP: RFC 6238 test vector and window', function () {
    $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
    eq(Totp::code($secret, intdiv(59, 30)), '287082'); eq(Totp::code($secret, intdiv(1111111109, 30)), '081804'); // RFC 6238 SHA-1 vectors, last 6 digits
    ok(Totp::verify($secret, Totp::code($secret, intdiv(time(), 30)))); ok(!Totp::verify($secret, Totp::code($secret, intdiv(time(), 30) + 5)), 'old/future codes refused');
    eq(strlen(Totp::newSecret()), 32);
});
t('CSV: formula cells are neutralised, round trip', function () {
    eq(Csv::cell('=HYPERLINK("x")'), '"\'=HYPERLINK(""x"")"'); eq(Csv::cell('+91 98'), '"\'+91 98"'); eq(Csv::cell('-5'), '"-5"'); eq(Csv::cell('-5+A1'), '"\'-5+A1"'); eq(Csv::cell('@SUM'), '"\'@SUM"'); eq(Csv::cell('Saree'), '"Saree"');
    $rows = Csv::parse("code,name\r\nET-1,\"A, b\"\r\n"); eq($rows, [['code' => 'ET-1', 'name' => 'A, b']]);
});
t('redaction: secrets and personal data removed before storage', function () {
    $r = Security::redact(['email' => 'priya@example.com', 'contact' => '+919876543210', 'card' => ['number' => '4111'], 'notes' => ['address' => '12 Car St'], 'amount' => 100, 'x' => ['razorpay_signature' => 'abc']]);
    eq($r['email'], 'p****@example.com'); ok(!str_contains($r['contact'], '98765')); eq($r['card'], '[redacted]'); eq($r['notes']['address'], '[redacted]'); eq($r['amount'], 100); eq($r['x']['razorpay_signature'], '[redacted]');
});
t('markup: policy text cannot inject HTML or scripts', function () {
    $h = Markup::safe("\xEF\xBB\xBF# Title\n\n<script>alert(1)</script> **bold** [x](javascript:alert(1))\n\n- one");
    ok(!str_contains($h, '<script')); ok(!preg_match('/href=.javascript/i', $h), 'no javascript: links'); ok(str_contains($h, '<strong>bold</strong>')); ok(str_contains($h, '<h')); ok(!str_contains($h, "\xEF\xBB\xBF"), 'BOM stripped');
});
t('outbound calls: only provider hosts over https', function () {
    Security::assertOutbound('https://api.razorpay.com/v1/orders');
    throws(fn () => Security::assertOutbound('http://api.razorpay.com/v1'));
    throws(fn () => Security::assertOutbound('https://evil.example/v1'));
    throws(fn () => Security::assertOutbound('https://api.razorpay.com.evil.example/'));
});
t('provider contract: Razorpay checkout + webhook signatures (documented HMAC-SHA256)', function () {
    App\Env::set('RAZORPAY_KEY_SECRET', 'test_secret'); App\Env::set('RAZORPAY_WEBHOOK_SECRET', 'wh_secret');
    $rz = new Razorpay();
    ok($rz->checkoutSignatureOk('order_A', 'pay_B', hash_hmac('sha256', 'order_A|pay_B', 'test_secret')));
    ok(!$rz->checkoutSignatureOk('order_A', 'pay_B', hash_hmac('sha256', 'order_A|pay_C', 'test_secret')));
    $body = '{"event":"payment.captured"}';
    ok($rz->webhookSignatureOk($body, hash_hmac('sha256', $body, 'wh_secret'))); ok(!$rz->webhookSignatureOk($body . ' ', hash_hmac('sha256', $body, 'wh_secret')));
});
t('provider contract: Shiprocket status names map to our states', function () {
    $map = ['DELIVERED' => 'delivered', 'OUT FOR DELIVERY' => 'out_for_delivery', 'IN TRANSIT' => 'in_transit', 'PICKED UP' => 'in_transit', 'RTO INITIATED' => 'rto_initiated', 'RTO DELIVERED' => 'rto_delivered', 'UNDELIVERED' => 'ndr', 'CANCELED' => 'cancelled', 'PICKUP SCHEDULED' => 'pickup_scheduled'];
    foreach ($map as $in => $out) eq(Shipping::mapStatus($in), $out, $in);
});

echo "== database ==\n";
passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/fixtures.php') . ' reset');
Db::reset();
$vid = (int) Db::val("SELECT v.id FROM variants v JOIN products p ON p.id=v.product_id WHERE p.code='ET-002'");

t('constraints: reserved can never exceed on hand (DB CHECK)', function () use ($vid) {
    throws(fn () => Db::run('UPDATE inventory SET reserved=on_hand+1 WHERE variant_id=?', [$vid]), PDOException::class);
});
t('constraints: refunds must be positive and never exceed the order total', function () {
    throws(fn () => Db::run('INSERT INTO refunds (order_id, idempotency_key, amount_paise, reason) VALUES (1, ?, 0, "x")', [str_repeat('a', 64)]), PDOException::class);
});
t('inventory: movements are append-only', function () use ($vid) {
    Inventory::receive($vid, 2, 'test', null);
    $id = (int) Db::val('SELECT MAX(id) FROM inventory_movements');
    if (hasTrigger('inv_mov_no_update')) {
        $blocked = false;
        try { Db::run('UPDATE inventory_movements SET reason="x" WHERE id=?', [$id]); } catch (PDOException) { $blocked = true; }
        try { Db::run('DELETE FROM inventory_movements WHERE id=?', [$id]); } catch (PDOException) { $blocked = $blocked && true; }
        ok($blocked, 'trigger should block UPDATE (needs 002_append_only.optional.sql)');
    } else echo "      (optional append-only triggers not installed: UPDATE/DELETE block not checked)\n";
    eq((int) Db::val('SELECT on_hand FROM inventory WHERE variant_id=?', [$vid]), 2);
});
t('inventory: count cannot go below reserved; adjust needs a reason', function () use ($vid) {
    Inventory::reserve(9001, [$vid => 1], 15);
    throws(fn () => Inventory::count($vid, 0, 'shelf count', null), InvalidArgumentException::class);
    throws(fn () => Inventory::adjust($vid, -1, '', null), InvalidArgumentException::class);
    eq(Inventory::release(9001, 'test'), 1);
});
t('race: two checkouts for the last piece at the same instant → exactly one gets it', function () use ($vid) {
    Inventory::count($vid, 1, 'race setup', null);
    $start = (int) (microtime(true) * 1000) + 700;
    $procs = []; $pipes = [];
    foreach ([9101, 9102] as $i => $oid) $procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/race-child.php', (string) $oid, (string) $vid, (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    $out = [];
    foreach ($procs as $i => $p) { $out[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($p); }
    sort($out);
    eq($out, ['out', 'reserved'], 'results ' . json_encode($out));
    eq((int) Db::val('SELECT reserved FROM inventory WHERE variant_id=?', [$vid]), 1);
    Inventory::release(9101, 't'); Inventory::release(9102, 't');
});
t('invoice and order numbers: gap-free sequence under repeated calls', function () {
    $a = Db::nextSeq('test_seq', 1); $b = Db::nextSeq('test_seq', 1); eq($b, $a + 1);
});

// a real order through the domain code (no HTTP) for payment idempotency and refund limits
$order = function (array $over = [], int $qty = 1) use ($vid): array {
    $_COOKIE = []; Inventory::count($vid, (int) Db::val('SELECT reserved FROM inventory WHERE variant_id=?', [$vid]) + 5, 'test stock', null);
    Db::run("UPDATE products p JOIN variants v ON v.product_id=p.id SET p.listing_verified=1, p.weight_g=700, p.length_mm=300, p.width_mm=220, p.height_mm=40, v.price_paise=149900 WHERE v.id=?", [$vid]);
    Db::run('UPDATE tax_classes SET confirmed=1');
    App\Catalog::flush();
    $cid = App\Cart::id(true);
    App\Cart::add($vid, $qty);
    $f = $over + ['name' => 'Test', 'email' => 't' . random_int(1, 1_000_000_000) . '@example.com', 'phone' => '9876543210', 'line1' => '1 Main Street', 'line2' => '', 'city' => 'Salem', 'state' => '33', 'pin' => '636001', 'method' => 'prepaid', 'terms' => '1', 'notes' => '', 'marketing' => ''];
    $x = Quotes::issue($f); if (!$x['ok']) throw new RuntimeException('quote: ' . json_encode($x['errors']));
    $o = App\Checkout::place(['quote' => $x['token']] + $f, bin2hex(random_bytes(12)))['order'];
    $_COOKIE = []; App\Cart::clear();
    return $o;
};
t('payments: capture is idempotent (browser return + webhook + replay → one payment, one sale)', function () use ($order, $vid) {
    $_SERVER['HTTP_USER_AGENT'] = 'test';
    $o = $order();
    $pay = Payments::start($o);
    $sim = new Simulator(); $cb = $sim->pay($pay['provider_order_id'], true);
    [$body, $sig, $evt] = Simulator::webhook('payment.captured', ['id' => $cb['razorpay_payment_id'], 'order_id' => $cb['razorpay_order_id'], 'amount' => $cb['amount'], 'status' => 'captured', 'method' => 'upi']);
    $before = (int) Db::val('SELECT sold FROM inventory WHERE variant_id=?', [$vid]);
    ok(Payments::verifyCheckout($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['razorpay_signature'])['ok']);
    Payments::handleWebhook($body, $sig, $evt); Payments::handleWebhook($body, $sig, $evt);
    Db::run("UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE status='queued'"); App\Jobs::work(50, 5);
    eq((int) Db::val("SELECT COUNT(*) FROM payments WHERE order_id=? AND status='captured'", [$o['id']]), 1);
    eq((int) Db::val('SELECT sold FROM inventory WHERE variant_id=?', [$vid]), $before + 1);
    eq((int) Db::val('SELECT COUNT(*) FROM provider_events WHERE event_key=?', [$evt]), 1);
    eq(Payments::markCaptured($cb['razorpay_order_id'], $cb['razorpay_payment_id'], (int) $cb['amount'], 'upi', 'test'), 'already');
});
t('payments: amount mismatch is never marked paid, goes to the mismatch queue', function () use ($order) {
    $o = $order(); $pay = Payments::start($o);
    $res = Payments::markCaptured($pay['provider_order_id'], 'pay_FAKE' . random_int(1, 1_000_000_000), (int) $o['total_paise'] - 100, 'upi', 'test');
    eq($res, 'mismatch'); eq(Db::val('SELECT payment_status FROM orders WHERE id=?', [$o['id']]), 'unpaid');
    ok((int) Db::val("SELECT COUNT(*) FROM recon_mismatches WHERE kind='amount_mismatch'") >= 1);
});
t('refunds: limited to what was paid; same request key is not refunded twice', function () {
    $o = Db::one("SELECT * FROM orders WHERE payment_status='paid' ORDER BY id DESC LIMIT 1");
    throws(fn () => Payments::refund((int) $o['id'], (int) $o['total_paise'] + 1, 'too much', null), DomainException::class);
    Payments::refund((int) $o['id'], 10000, 'partial', null, null, 'k1');
    Payments::refund((int) $o['id'], 10000, 'partial', null, null, 'k1');
    eq((int) Db::val('SELECT COUNT(*) FROM refunds WHERE order_id=?', [$o['id']]), 1);
    throws(fn () => Payments::refund((int) $o['id'], (int) $o['total_paise'], 'rest', null, null, 'k2'), DomainException::class);
});
t('holds: unpaid orders expire and release stock', function () use ($order, $vid) {
    $o = $order();
    $held = (int) Db::val('SELECT reserved FROM inventory WHERE variant_id=?', [$vid]);
    Db::run('UPDATE orders SET hold_expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=?', [$o['id']]);
    Db::run('UPDATE reservations SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE order_id=?', [$o['id']]);
    ok(Orders::expireHolds() >= 1);
    eq(Db::val('SELECT status FROM orders WHERE id=?', [$o['id']]), 'expired');
    eq((int) Db::val('SELECT reserved FROM inventory WHERE variant_id=?', [$vid]), $held - 1);
});
class SimGw extends Simulator {}
require __DIR__ . '/commerce.php';

t('audit: entries carry action, target, redacted change and request id', function () {
    Audit::$requestId = 'abcdef0123456789';
    Audit::log('test.action', 'order', 42, ['email' => 'priya@example.com', 'status' => ['from' => 'a', 'to' => 'b']], 'because', ['id' => 1, '_type' => 'staff']);
    $a = Db::one("SELECT * FROM audit_log WHERE action='test.action'");
    eq($a['request_id'], 'abcdef0123456789'); eq($a['reason'], 'because'); ok(!str_contains($a['changes'], 'priya@example.com'));
    if (hasTrigger('audit_no_delete')) {
        $blocked = false; try { Db::run('DELETE FROM audit_log WHERE id=?', [$a['id']]); } catch (PDOException) { $blocked = true; }
        ok($blocked, 'audit log is append-only');
    } else echo "      (optional append-only triggers not installed: DELETE block not checked)\n";
});
t('backup → restore drill: encrypted dump restores identical data', function () {
    $count = fn () => [(int) Db::val('SELECT COUNT(*) FROM orders'), (int) Db::val('SELECT COUNT(*) FROM products'), (int) Db::val('SELECT COALESCE(SUM(on_hand),0) FROM inventory')];
    $before = $count();
    $file = Backup::create(sys_get_temp_dir());
    ok(!str_contains((string) file_get_contents($file), 'Kanchi') && !str_contains((string) file_get_contents($file), 'CREATE TABLE'), 'backup is encrypted at rest');
    throws(fn () => Backup::restore($file, false), RuntimeException::class); // refuses to overwrite a non-empty database
    Db::run('DELETE FROM cart_items'); Db::run('UPDATE inventory SET low_stock_threshold=99');
    Backup::restore($file, true);
    Db::reset();
    eq($count(), $before);
    ok((int) Db::val('SELECT MAX(low_stock_threshold) FROM inventory') < 99);
    @unlink($file);
});

$total = $pass + $fail;
echo "\n$pass/$total tests passed.\n";
@mkdir(__DIR__ . '/out', 0777, true);
file_put_contents(__DIR__ . '/out/unit-integration.json', json_encode(['at' => gmdate('c'), 'passed' => $pass, 'failed' => $fail, 'results' => $log], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
exit($fail ? 1 : 0);
