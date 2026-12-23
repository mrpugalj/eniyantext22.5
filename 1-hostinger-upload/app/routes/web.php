<?php
declare(strict_types=1);
/* Public storefront, bag/checkout/payment, customer orders and returns, provider webhooks. */

use App\{Audit, Cart, Catalog, Checkout, Cms, Consent, CustomerAuth, Db, Env, HttpException, Invoices, Money, Orders, Request, Response, Returns, Reviews, Security, Session, Settings, Storefront, Support, Tax, View, Webhooks};
use App\Payments\{Payments, Simulator};
use App\Shipping\Quotes;
use App\Web\Pages as P;

/** @var App\Router $router */

/* ---------- public catalogue (cacheable, same HTML for everyone) ---------- */
$public = function (Request $r, string $key, callable $render): Response {
    $etag = '"' . Catalog::version() . '-' . md5($key . '|' . $r->path) . '"';
    if (($r->header('if-none-match')) === $etag) return new Response(304, '', ['ETag' => $etag]);
    $dir = BASE_ROOT . '/storage/cache';
    $file = $dir . '/' . md5($etag) . '.html';
    if (is_file($file)) $html = (string) file_get_contents($file);
    else { $html = $render(); if (!is_dir($dir)) @mkdir($dir, 0700, true); @file_put_contents($file, $html, LOCK_EX); }
    return Response::html($html, 200, ['ETag' => $etag, 'Cache-Control' => 'public, max-age=0, must-revalidate']);
};

$router->get('/', fn (Request $r) => $public($r, 'home', fn () => Storefront::staticPage('home')));
$router->get('/index.html', fn () => Response::redirect('/', 301));
$pageMap = ['products' => 'shop', 'new-arrivals' => 'new', 'collections' => 'collections', 'gallery' => 'gallery', 'about' => 'about', 'wholesale' => 'bulk', 'contact' => 'contact', 'privacy' => 'privacy'];
foreach ($pageMap as $file => $key) {
    $router->get("/$file.html", function (Request $r) use ($public, $key) {
        $res = $public($r, $key, fn () => Storefront::staticPage($key));
        if ($r->query) $res->headers['X-Robots-Tag'] = 'noindex, follow'; // filtered / searched lists stay out of the index
        return $res;
    });
}
$router->get('/policies/{kind}', fn (Request $r, array $a) => $public($r, 'policy', fn () => Storefront::policyPage($a['kind'])));

/* single product page for every product: /product/<code> */
$router->get('/product/{slug}', function (Request $r, array $a) use ($public) {
    if ($a['slug'] !== strtolower($a['slug'])) return Response::redirect('/product/' . strtolower($a['slug']), 301);
    $p = Catalog::bySlug($a['slug']) ?? throw HttpException::notFound();
    $v = null; foreach ($p['variants'] as $x) if ((string) $x['id'] === $r->q('v')) $v = $x; // ?v=<variant>: unknown numbers show the default choice
    return $public($r, 'product' . ($v ? ':' . $v['id'] : ''), fn () => Storefront::product($v ? Catalog::select($p, $v) : $p));
});
/* services & packages, blog, questions, information pages */
$router->get('/services', fn (Request $r) => $public($r, 'services', fn () => Cms::servicesPage()));
$router->get('/blog', fn (Request $r) => $public($r, 'blog', fn () => Cms::blog()));
$router->get('/faq', fn (Request $r) => $public($r, 'faq', fn () => Cms::faq()));
foreach (['service' => 'services', 'post' => 'blog', 'page' => 'page'] as $kind => $dir) $router->get("/$dir/{slug}", function (Request $r, array $a) use ($public, $kind) {
    $p = Cms::one($kind, strtolower($a['slug'])) ?? throw HttpException::notFound();
    return $public($r, 'cms', fn () => Cms::page($p));
});
/* legacy URLs → one permanent hop; unknown ids → real 404 */
$legacy = function (string $slug): Response {
    $p = Catalog::bySlug(strtolower(trim($slug))) ?? throw HttpException::notFound();
    return Response::redirect('/product/' . $p['slug'], 301);
};
$router->get('/product.html', fn (Request $r) => $legacy($r->q('p') ?: throw HttpException::notFound()));
$router->get('/product-{slug}', fn (Request $r, array $a) => str_ends_with($a['slug'], '.html') ? $legacy(substr($a['slug'], 0, -5)) : throw HttpException::notFound());

$router->get('/catalog.js', function (Request $r) {
    $v = Catalog::version();
    $js = 'window.ETM=' . json_encode(Catalog::clientData(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ";\nwindow.ETM_STATIC=true;\nwindow.ETM_IMG=" . json_encode(View::images()) . ";\n";
    return Response::text($js, 'application/javascript; charset=utf-8', 200, ['Cache-Control' => $r->q('v') === $v ? 'public, max-age=31536000, immutable' : 'public, max-age=60', 'ETag' => '"' . $v . '"']);
});
$router->get('/sitemap.xml', fn () => Response::text(Storefront::sitemap(), 'application/xml; charset=utf-8', 200, ['Cache-Control' => 'public, max-age=3600']));
$router->get('/robots.txt', fn () => Response::text(Storefront::robots()));
$router->get('/healthz', fn () => Response::json(['ok' => (bool) Db::val('SELECT 1'), 'payments' => Env::paymentsMode(), 'shipping' => Env::shippingMode()]));

/* ---------- enquiries (contact / bulk / product) → leads inbox ---------- */
$router->post('/api/enquiry', function (Request $r) {
    Security::checkCsrf($r);
    if (!Security::throttle('enquiry:' . $r->ip, 10, 3600)) throw new HttpException(429, 'Too many enquiries from this connection. Please message us on WhatsApp.');
    if ($r->p('website') !== '') return Response::json(['ok' => true]); // honeypot
    $phone = substr(preg_replace('/\D/', '', $r->p('phone')), -10);
    if ($r->p('name') === '' || !preg_match('/^[6-9]\d{9}$/', $phone)) throw HttpException::invalid(['phone' => 'Name and a valid mobile number are required.']);
    $kind = in_array($r->p('type'), ['bulk', 'product', 'service'], true) ? $r->p('type') : 'contact';
    $e = Support::open(['kind' => $kind, 'name' => mb_substr($r->p('name'), 0, 120), 'phone' => $phone, 'email' => filter_var($r->p('email'), FILTER_VALIDATE_EMAIL) ? mb_substr($r->p('email'), 0, 190) : '', 'business' => mb_substr($r->p('business'), 0, 190),
        'category' => mb_substr($r->p('category'), 0, 120), 'quantity' => mb_substr($r->p('quantity'), 0, 64), 'needed_by' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $r->p('date')) && strtotime($r->p('date')) ? $r->p('date') : null, 'subject' => mb_substr($r->p('service'), 0, 190),
        'message' => $r->p('message'), 'page' => mb_substr(parse_url($r->p('page'), PHP_URL_PATH) ?: '', 0, 255), 'customer_id' => CustomerAuth::id(), 'consent' => 0]); // an enquiry is not permission for marketing
    return Response::json(['ok' => true, 'reference' => $e['public_id']]);
});
/* offers: confirm, stop, back-in-stock */
$router->post('/api/offers', function (Request $r) {
    Security::checkCsrf($r);
    if (!Security::throttle('offers:' . $r->ip, 8, 3600)) throw new HttpException(429, 'Please try again later.');
    $u = CustomerAuth::user();
    $id = Consent::request('email', $r->p('email'), $r->int('variant') ? 'restock' : 'footer', $u['id'] ?? null, $u && CustomerAuth::emailVerified() && strtolower($r->p('email')) === $u['email']);
    if (($v = $r->int('variant')) && Db::val('SELECT 1 FROM variants WHERE id=? AND active=1', [$v])) Db::run("INSERT INTO restock_requests (variant_id, subscription_id) VALUES (?,?) ON DUPLICATE KEY UPDATE status='waiting'", [$v, $id]);
    return Response::json(['ok' => true, 'message' => Db::val('SELECT status FROM subscriptions WHERE id=?', [$id]) === 'active' ? 'Done. We will email you.' : 'Almost done: open the link in the email we just sent to confirm.']);
});
$router->get('/offers/confirm', function (Request $r) {
    $s = Db::one('SELECT * FROM subscriptions WHERE token=?', [$r->q('t')]);
    if (!$s) return P::private(P::message('Link not valid', 'This link is not complete. Copy the whole address from the email.'), 404);
    return P::private(P::shell('Confirm offers', '<div class="panel narrow"><h1>Get offers by email?</h1><p>New arrivals, festival offers and back-in-stock messages. You can stop at any time.</p><form method="post" action="offers/confirm">' . Security::csrfField() . '<input type="hidden" name="t" value="' . View::e($r->q('t')) . '"><button class="btn btn-primary">Yes, send me offers</button></form></div>'));
});
$router->post('/offers/confirm', function (Request $r) { Security::checkCsrf($r); $ok = Consent::confirm($r->p('t')); return P::private(P::message($ok ? 'Thank you' : 'Link not valid', $ok ? 'You will get our offers by email. Every message has a link to stop.' : 'Please use the link from the email.')); });
$router->get('/offers/stop', fn (Request $r) => P::private(P::shell('Stop offers', '<div class="panel narrow"><h1>Stop offers?</h1><p>Order and delivery messages still reach you.</p><form method="post" action="offers/stop?t=' . rawurlencode($r->q('t')) . '"><button class="btn btn-primary">Stop offers</button></form></div>')));
$router->post('/offers/stop', function (Request $r) { // no CSRF token on purpose: mail programs send the one-click unsubscribe from outside; the secret link is the proof
    return P::private(P::message(Consent::withdraw($r->q('t')) ? 'Offers stopped' : 'Link not valid', 'You will not get marketing messages at this address. Order messages still arrive.'));
});
$router->post('/api/reviews/report', function (Request $r) { Security::checkCsrf($r); if (Security::throttle('report:' . $r->ip, 10, 3600)) Reviews::report($r->int('id'), $r->p('reason')); return Response::json(['ok' => true]); });
$router->get('/api/csrf', fn () => Response::json(['token' => Security::csrfToken()]));

$router->get('/api/pincode', function (Request $r) {
    if (!Security::throttle('pin:' . $r->ip, 60, 600)) throw new HttpException(429, 'Please wait a moment.');
    $lines = ($v = (int) $r->q('variant')) ? Cart::linesFor([$v => max(1, min(20, (int) $r->q('qty', '1')))]) : array_values(array_filter(Cart::lines(), fn ($l) => !$l['issue']));
    if (!$lines) return Response::json(['ok' => false, 'status' => 'empty', 'message' => 'Open a product or add it to your bag to see its delivery price.']);
    $res = Quotes::forPin($lines, $r->q('pin'));
    if ($res['ok']) Cart::id() && Cart::setPin($r->q('pin'));
    return Response::json($res);
});
$router->get('/api/bag', fn () => Response::json(['count' => Cart::count(), 'open' => Catalog::shopOpen()]));

/* ---------- bag ---------- */
$codesNow = fn (?array $cart) => array_values(array_filter([$cart['coupon_code'] ?? null]));
$cartView = function (array $errors = []) use ($codesNow) {
    $lines = Cart::lines(); $cart = Cart::row();
    $g = Cart::goods($lines, $codesNow($cart)); $est = null; $ship = 0;
    if ($g['lines'] && ($cart['pin'] ?? '')) { $est = Quotes::estimate($g['lines'], $g['net'], $cart['pin'], false); $ship = $est['services'][0]['price'] ?? 0; }
    $need = Settings::bool('free_threshold_enabled') && $g['net'] > 0 ? max(0, Settings::int('free_shipping_above_paise') - $g['net']) : null;
    return View::render('shop/cart', ['lines' => $lines, 'q' => Cart::totals($g, $ship, '', false), 'cart' => $cart, 'errors' => $errors, 'est' => $est, 'need' => $need]);
};
$router->get('/cart', fn () => P::private(P::shell('Your bag', $cartView())));
$router->post('/cart/add', function (Request $r) {
    Security::checkCsrf($r);
    $err = Cart::add($r->int('variant'), max(1, $r->int('qty', 1)));
    if ($r->wantsJson()) return Response::json(['ok' => $err === '', 'message' => $err ?: 'Added to bag', 'count' => Cart::count()], $err ? 422 : 200);
    Session::flash($err ?: 'Added to your bag.', $err ? 'err' : 'ok');
    return Response::redirect('/cart');
});
/* the browser bag (localStorage) sends its buyable items here when the customer taps Checkout */
$router->post('/cart/import', function (Request $r) {
    Security::checkCsrf($r);
    $msgs = [];
    foreach (array_slice($r->arr('items'), 0, 30) as $it) {
        $v = (int) ($it['variant'] ?? 0); $q = max(1, min(20, (int) ($it['qty'] ?? 1)));
        $has = $v ? (int) Db::val('SELECT COALESCE(SUM(qty),0) FROM cart_items WHERE cart_id=? AND variant_id=?', [Cart::id(true), $v]) : 0;
        if ($v && $q > $has && ($e = Cart::add($v, $q - $has))) $msgs[] = $e;
    }
    return Response::json(['ok' => true, 'messages' => $msgs, 'count' => Cart::count()]);
});
$router->post('/cart/update', function (Request $r) {
    Security::checkCsrf($r);
    foreach ($r->arr('qty') as $vid => $q) Cart::set((int) $vid, (int) $q);
    if (preg_match('/^[1-9]\d{5}$/', $r->p('pin'))) Cart::setPin($r->p('pin'));
    if ($r->p('remove')) Cart::set((int) $r->p('remove'), 0);
    return Response::redirect('/cart');
});
$router->post('/cart/coupon', function (Request $r) {
    Security::checkCsrf($r);
    $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $r->p('code')));
    if ($r->p('remove')) { Cart::setCoupon(null); return Response::redirect('/cart'); }
    $lines = Cart::lines();
    $q = Cart::goods($lines, [$code]);
    if ($q['errors'] || !$q['coupons']) { Session::flash($q['errors'][0] ?? 'That coupon does not apply.', 'err'); return Response::redirect('/cart'); }
    Cart::setCoupon($code);
    Session::flash("Coupon $code applied: you save " . Money::format($q['discount']) . '.');
    return Response::redirect('/cart');
});

/* ---------- checkout ---------- */
$summary = fn (array $x, array $lines) => View::render('shop/summary', $x + ['lines' => $lines]);
$checkoutView = function (array $f = [], array $errors = [], bool $price = true) use ($summary, $codesNow) {
    $lines = Cart::lines();
    if (!$lines) throw HttpException::redirect('/cart');
    $cart = Cart::row(); $u = CustomerAuth::user();
    $book = $u ? Db::all('SELECT * FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC, id DESC', [$u['id']]) : [];
    $d = $book[0] ?? [];
    $f += ['name' => $d['name'] ?? $u['name'] ?? '', 'email' => $u['email'] ?? '', 'phone' => $d['phone'] ?? $u['phone'] ?? '', 'line1' => $d['line1'] ?? '', 'line2' => $d['line2'] ?? '', 'city' => $d['city'] ?? '', 'pin' => $d['pin'] ?? $cart['pin'] ?? '', 'state' => $d['state_code'] ?? '33', 'method' => Env::paymentsMode() === 'off' ? 'cod' : 'prepaid', 'service' => 'standard'];
    // a fresh offer whenever the address is complete enough; its token goes back with the form
    $x = $price && $f['pin'] !== '' ? Quotes::issue($f) : null;
    if ($x && !$x['ok'] && !$errors) $errors = $x['errors'];
    if (!$x) { $g = Cart::goods($lines, $codesNow($cart), $f['email']); $x = ['ok' => false, 'q' => Cart::totals($g, 0, $f['state'], false), 'est' => [], 'token' => null, 'service' => null]; }
    return P::private(P::shell('Checkout', View::render('shop/checkout', ['lines' => $lines, 'x' => $x, 'f' => $f, 'errors' => $errors, 'key' => ($f['idempotency_key'] ?? '') ?: Security::token(24), 'book' => $book, 'summary' => $summary($x, $lines),
        'codEnabled' => Settings::bool('cod_enabled'), 'payOn' => Env::paymentsMode() !== 'off', 'states' => Tax::STATES])), $errors && $f['_posted'] ?? false ? 422 : 200);
};
$router->get('/checkout', fn () => $checkoutView());
/* live price while the customer types the address (the page works without it too) */
$router->post('/checkout/quote', function (Request $r) use ($summary) {
    Security::checkCsrf($r);
    if (!Security::throttle('quote:' . $r->ip, 60, 600)) throw new HttpException(429, 'Please wait a moment.');
    $x = Quotes::issue($r->post);
    return Response::json(['ok' => $x['ok'], 'token' => $x['token'], 'errors' => $x['errors'], 'total' => $x['ok'] ? Money::format($x['q']['total']) : null, 'html' => $summary($x, Cart::lines())]);
});
$router->post('/checkout', function (Request $r) use ($checkoutView) {
    Security::checkCsrf($r);
    if (!Security::throttle('checkout:' . $r->ip, 30, 3600)) throw new HttpException(429, 'Too many checkout attempts. Please wait a few minutes.');
    $f = array_map(fn ($v) => is_string($v) ? trim($v) : '', $r->post) + ['_posted' => true];
    try {
        $res = Checkout::place($f, $r->p('idempotency_key'));
    } catch (HttpException $e) {
        if ($e->status === 422) return $checkoutView($f, $e->errors);
        throw $e;
    } catch (App\OutOfStock $e) {
        return $checkoutView($f, ['cart' => $e->getMessage()]);
    }
    $o = $res['order'];
    if ($res['token']) {
        Session::set('order_tokens', array_slice([$o['public_id'] => $res['token']] + (Session::get('order_tokens') ?? []), 0, 20, true));
        if (($cid = CustomerAuth::id()) && $r->p('save_address') === '1' && !Db::val('SELECT 1 FROM customer_addresses WHERE customer_id=? AND line1=? AND pin=?', [$cid, $o['ship_line1'], $o['ship_pin']]))
            Db::insert('customer_addresses', ['customer_id' => $cid, 'name' => $o['name'], 'phone' => $o['phone'], 'line1' => $o['ship_line1'], 'line2' => $o['ship_line2'], 'city' => $o['ship_city'], 'state_code' => $o['ship_state_code'], 'pin' => $o['ship_pin']]);
    }
    return Response::redirect($o['status'] === 'pending_payment' ? '/pay/' . $o['public_id'] : '/order/' . $o['public_id']);
});

/* order access: signed-in owner, or the secret link (moved from the URL into the session on first use) */
$orderFor = function (Request $r, string $pid): array {
    $o = Orders::byPublicId(strtoupper($pid)) ?? throw HttpException::notFound();
    $t = $r->q('t');
    if ($t !== '') {
        if (!Orders::canView($o, $t)) throw HttpException::notFound();
        Session::set('order_tokens', [$o['public_id'] => $t] + (Session::get('order_tokens') ?? []));
        throw HttpException::redirect($r->path);
    }
    if (!Orders::canView($o, (Session::get('order_tokens') ?? [])[$o['public_id']] ?? null)) throw HttpException::notFound(); // 404, not 403: don't confirm it exists
    return $o;
};

/* ---------- payment ---------- */
$router->get('/pay/{pid}', function (Request $r, array $a) use ($orderFor) {
    $o = $orderFor($r, $a['pid']);
    if ($o['status'] === 'expired') { Session::flash('The time to pay ran out and the items were released. Add them to your bag again to order.', 'err'); return Response::redirect('/order/' . $o['public_id']); }
    if ($o['status'] !== 'pending_payment') return Response::redirect('/order/' . $o['public_id']);
    try { $pay = Payments::start($o); } catch (\Throwable $t) {
        error_log('payment start failed: ' . $t->getMessage());
        return P::private(P::message('Payment is unavailable', 'We could not open the payment page just now. Your items are held for ' . Settings::int('hold_minutes') . ' minutes — please try again shortly.'), 503);
    }
    $cfg = Payments::provider()->publicConfig();
    return P::private(P::shell('Pay for order #' . $o['number'], View::render('shop/pay', ['o' => $o, 'pay' => $pay, 'cfg' => $cfg, 'sim' => Simulator::enabled()]),
        ['scripts' => array_filter([$cfg['script'], View::asset('assets/js/pay.js')])]));
});
$router->post('/pay/{pid}/verify', function (Request $r, array $a) use ($orderFor) {
    Security::checkCsrf($r);
    $o = $orderFor($r, $a['pid']);
    $res = Payments::verifyCheckout($r->p('razorpay_order_id'), $r->p('razorpay_payment_id'), $r->p('razorpay_signature'), (int) $o['id']);
    if (!empty($res['pending'])) { Session::flash($res['message']); return Response::redirect('/order/' . $o['public_id']); }
    Session::flash($res['ok'] ? 'Payment received. Thank you!' : $res['message'], $res['ok'] ? 'ok' : 'err');
    return Response::redirect($res['ok'] ? '/order/' . $o['public_id'] : '/pay/' . $o['public_id']);
});
/* the order page asks this while a payment is being confirmed */
$router->get('/order/{pid}/status', function (Request $r, array $a) use ($orderFor) {
    $o = $orderFor($r, $a['pid']);
    if ($o['status'] === 'pending_payment' && Security::throttle('sync:' . $o['id'], 6, 120)) { try { Payments::sync((int) $o['id']); } catch (\Throwable) {} }
    return Response::json(['status' => Db::val('SELECT status FROM orders WHERE id=?', [$o['id']])]);
});
/* staging only: the simulator stands in for Razorpay's popup and also fires the signed webhook, like the real gateway */
$router->post('/pay/{pid}/simulate', function (Request $r, array $a) use ($orderFor) {
    if (!Simulator::enabled()) throw HttpException::notFound();
    Security::checkCsrf($r);
    $o = $orderFor($r, $a['pid']);
    $pay = Db::one("SELECT * FROM payments WHERE order_id=? AND status='created' ORDER BY id DESC LIMIT 1", [$o['id']]) ?? throw HttpException::notFound();
    $sim = new Simulator();
    $cb = $sim->pay($pay['provider_order_id'], $r->p('outcome') === 'success');
    if ($r->p('outcome') === 'success' && $r->p('webhook_first') === '1') {
        [$body, $sig, $evt] = Simulator::webhook('payment.captured', ['id' => $cb['razorpay_payment_id'], 'order_id' => $cb['razorpay_order_id'], 'amount' => $cb['amount'], 'status' => 'captured', 'method' => 'upi']);
        Payments::handleWebhook($body, $sig, $evt);
    }
    $res = Payments::verifyCheckout($cb['razorpay_order_id'], $cb['razorpay_payment_id'], $cb['razorpay_signature'], (int) $o['id']);
    Session::flash($res['ok'] ? 'Payment received (simulated). Thank you!' : $res['message'], $res['ok'] ? 'ok' : 'err');
    return Response::redirect($res['ok'] ? '/order/' . $o['public_id'] : '/pay/' . $o['public_id']);
});

/* ---------- order page, invoice, returns ---------- */
$router->get('/order/{pid}', function (Request $r, array $a) use ($orderFor) {
    $o = $orderFor($r, $a['pid']);
    return P::private(P::shell('Order #' . $o['number'], View::render('shop/order', ['o' => $o, 'items' => Orders::items((int) $o['id']), 'events' => Orders::events((int) $o['id']),
        'ships' => Db::all("SELECT * FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled' ORDER BY parcel_no", [$o['id']]), 'refunds' => Db::all('SELECT * FROM refunds WHERE order_id=? ORDER BY id', [$o['id']]),
        'confirming' => $o['status'] === 'pending_payment' && Db::val("SELECT 1 FROM payments WHERE order_id=? AND signature_ok=1 AND status IN ('created','authorized')", [$o['id']]), 'reviews' => Settings::bool('reviews_enabled') ? Reviews::lines($o) : [], 'orderReview' => Reviews::forOrder((int) $o['id']),
        'tracking' => Db::all("SELECT e.*, s.parcel_no FROM shipment_events e JOIN shipments s ON s.id=e.shipment_id WHERE s.order_id=? AND s.kind='forward' ORDER BY e.at DESC", [$o['id']]),
        'invoice' => Db::one('SELECT * FROM invoices WHERE order_id=?', [$o['id']]), 'returns' => Db::all('SELECT * FROM return_requests WHERE order_id=? ORDER BY id DESC', [$o['id']]),
        'el' => Returns::eligibility($o)])));
});
$router->post('/order/{pid}/review', function (Request $r, array $a) use ($orderFor) {
    Security::checkCsrf($r); $o = $orderFor($r, $a['pid']);
    try { Reviews::save($o, $r->int('item') ?: null, $r->int('rating'), $r->p('title'), $r->p('body'), $r->p('name')); Session::flash('Thank you. Your review appears after a quick check.'); }
    catch (HttpException $e) { if ($e->status !== 422) throw $e; Session::flash(implode(' ', $e->errors), 'err'); }
    return Response::redirect('/order/' . $o['public_id'] . '#reviews');
});
/* buy again: puts what is still sold into the bag at today's price */
$router->post('/order/{pid}/again', function (Request $r, array $a) use ($orderFor) {
    Security::checkCsrf($r); $o = $orderFor($r, $a['pid']); $msg = [];
    foreach (Orders::items((int) $o['id']) as $i) if ($e = Cart::add((int) $i['variant_id'], (int) $i['qty'])) $msg[] = $i['name'] . ': ' . $e;
    Session::flash($msg ? implode(' ', $msg) : 'Added to your bag at today’s prices.', $msg ? 'err' : 'ok');
    return Response::redirect('/cart');
});
$router->post('/order/{pid}/help', function (Request $r, array $a) use ($orderFor) {
    Security::checkCsrf($r); $o = $orderFor($r, $a['pid']);
    if ($r->p('message') === '') { Session::flash('Write your question first.', 'err'); return Response::redirect('/order/' . $o['public_id']); }
    if (!Security::throttle('help:' . $o['id'], 5, 3600)) throw new HttpException(429, 'We have your messages and will reply soon.');
    $e = Support::open(['kind' => 'support', 'name' => $o['name'], 'phone' => $o['phone'], 'email' => $o['email'], 'subject' => 'Order #' . $o['number'], 'message' => $r->p('message'), 'order_id' => $o['id'], 'customer_id' => $o['customer_id'], 'priority' => 'high']);
    Session::flash('Message sent. Your reference is ' . $e['public_id'] . '. We reply by email.');
    return Response::redirect('/order/' . $o['public_id']);
});
$router->get('/order/{pid}/invoice', function (Request $r, array $a) use ($orderFor) {
    $o = $orderFor($r, $a['pid']);
    $inv = Db::one('SELECT * FROM invoices WHERE order_id=?', [$o['id']]) ?? throw HttpException::notFound();
    return P::private(Invoices::html($o, $inv));
});
$swap = fn (array $o) => Db::all('SELECT DISTINCT v.id, v.option1, v.option2, p.name FROM order_items oi JOIN variants v ON v.product_id=oi.product_id AND v.active=1 JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id AND i.on_hand>i.reserved WHERE oi.order_id=? ORDER BY p.name, v.sort, v.id', [$o['id']]);
$router->get('/order/{pid}/return', function (Request $r, array $a) use ($orderFor, $swap) {
    $o = $orderFor($r, $a['pid']);
    return P::private(P::shell('Return items', View::render('shop/return', ['o' => $o, 'el' => Returns::eligibility($o), 'errors' => [], 'swap' => $swap($o)])));
});
$router->post('/order/{pid}/return', function (Request $r, array $a) use ($orderFor, $swap) {
    Security::checkCsrf($r);
    $o = $orderFor($r, $a['pid']);
    try { Returns::request($o, $r->arr('qty'), $r->p('reason'), $r->p('note'), $r->files['evidence'] ?? [], $r->p('wants'), $r->int('exchange_variant')); }
    catch (HttpException $e) { if ($e->status !== 422) throw $e; return P::private(P::shell('Return items', View::render('shop/return', ['o' => $o, 'el' => Returns::eligibility($o), 'errors' => $e->errors, 'swap' => $swap($o)])), 422); }
    Session::flash('Return requested. We will reply within 2 working days.');
    return Response::redirect('/order/' . $o['public_id']);
});
$router->post('/order/{pid}/cancel', function (Request $r, array $a) use ($orderFor) {
    Security::checkCsrf($r);
    $o = $orderFor($r, $a['pid']);
    if (!in_array($o['status'], ['pending_payment', 'confirmed'], true)) throw new HttpException(409, 'This order can no longer be cancelled online. Please contact us.');
    if ($o['status'] === 'pending_payment' && Payments::provider()->name() !== '' && Db::val("SELECT 1 FROM payments WHERE order_id=? AND signature_ok=1 AND status<>'captured'", [$o['id']])) throw new HttpException(409, 'A payment for this order is being confirmed. Please wait a few minutes.');
    try { Orders::cancel((int) $o['id'], 'customer', $o['customer_id'] ? (int) $o['customer_id'] : null, 'Cancelled by customer'); } catch (\DomainException $e) { throw new HttpException(409, 'This order can no longer be cancelled online. Please contact us.'); }
    Session::flash('Order cancelled.');
    return Response::redirect('/order/' . $o['public_id']);
});

/* ---------- customer account ---------- */
$router->get('/account', function () {
    $u = CustomerAuth::user();
    if (!$u) return P::private(P::shell('Sign in', View::render('shop/login', ['errors' => [], 'f' => []])));
    $seen = CustomerAuth::emailVerified() ? '' : ' AND placed_signed_in=1';
    return P::private(P::shell('My account', View::render('shop/account', ['u' => $u, 'orders' => Db::all("SELECT * FROM orders WHERE customer_id=?$seen ORDER BY id DESC LIMIT 100", [$u['id']]), 'hidden' => $seen ? (int) Db::val('SELECT COUNT(*) FROM orders WHERE customer_id=? AND placed_signed_in=0', [$u['id']]) : 0,
        'book' => Db::all('SELECT * FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC, id DESC', [$u['id']]), 'offers' => Consent::forEmail((string) $u['email']), 'tickets' => Db::all('SELECT * FROM enquiries WHERE customer_id=? ORDER BY id DESC LIMIT 30', [$u['id']])])));
});
$me = function (Request $r): array { Security::checkCsrf($r); return CustomerAuth::user() ?? throw HttpException::redirect('/account'); };
$router->post('/account/profile', function (Request $r) use ($me) {
    $u = $me($r); $ph = substr(preg_replace('/\D/', '', $r->p('phone')), -10);
    if ($r->p('name') === '' || ($ph !== '' && !preg_match('/^[6-9]\d{9}$/', $ph))) { Session::flash('Enter your name and a 10-digit mobile number.', 'err'); return Response::redirect('/account'); }
    Db::update('customers', ['name' => mb_substr($r->p('name'), 0, 120), 'phone' => $ph ?: null], 'id=?', [$u['id']]);
    Session::flash('Saved.'); return Response::redirect('/account');
});
$router->post('/account/address', function (Request $r) use ($me) {
    $u = $me($r); $id = $r->int('id');
    if ($r->p('do') === 'delete') { Db::run('DELETE FROM customer_addresses WHERE id=? AND customer_id=?', [$id, $u['id']]); Session::flash('Address removed.'); return Response::redirect('/account#addresses'); }
    if ($r->p('do') === 'default') { Db::run('UPDATE customer_addresses SET is_default=(id=?) WHERE customer_id=?', [$id, $u['id']]); return Response::redirect('/account#addresses'); }
    $e = Checkout::validate(['email' => 'a@b.co', 'terms' => '1', 'method' => 'prepaid'] + array_map('strval', $r->post)) ?: (App\Shipping\Policy::pinMatchesState($r->p('pin'), $r->p('state')) ? [] : ['pin' => 'The PIN code is not in that state.']);
    if ($e) { Session::flash(implode(' ', $e), 'err'); return Response::redirect('/account#addresses'); }
    Db::insert('customer_addresses', ['customer_id' => $u['id'], 'label' => mb_substr($r->p('label') ?: 'Home', 0, 40), 'name' => $r->p('name'), 'phone' => substr(preg_replace('/\D/', '', $r->p('phone')), -10), 'line1' => mb_substr($r->p('line1'), 0, 190), 'line2' => mb_substr($r->p('line2'), 0, 190), 'city' => mb_substr($r->p('city'), 0, 80), 'state_code' => $r->p('state'), 'pin' => $r->p('pin')]);
    Session::flash('Address saved.'); return Response::redirect('/account#addresses');
});
$router->post('/account/offers', function (Request $r) use ($me) {
    $u = $me($r); $s = Consent::forEmail($u['email']);
    if ($r->p('on') === '1') { Consent::request('email', $u['email'], 'account', (int) $u['id'], CustomerAuth::emailVerified()); Session::flash(CustomerAuth::emailVerified() ? 'You will get our offers by email.' : 'Open the link we emailed to confirm.'); }
    elseif ($s) { Consent::withdraw($s['token'], 'account'); Session::flash('Offers stopped. Order messages still arrive.'); }
    return Response::redirect('/account#offers');
});
$router->post('/account/ticket', function (Request $r) use ($me) {
    $u = $me($r); if (!Security::throttle('ticket:' . $u['id'], 6, 3600)) throw new HttpException(429, 'We have your messages and will reply soon.');
    if ($t = $r->p('ticket')) { $e = Db::one('SELECT * FROM enquiries WHERE public_id=? AND customer_id=?', [$t, $u['id']]) ?? throw HttpException::notFound(); try { Support::customerSays($e, $r->p('message')); } catch (HttpException $x) { Session::flash('Write a message.', 'err'); } return Response::redirect('/account/ticket/' . $t); }
    if ($r->p('message') === '') { Session::flash('Write your question first.', 'err'); return Response::redirect('/account#help'); }
    $e = Support::open(['kind' => 'support', 'name' => $u['name'], 'phone' => (string) $u['phone'], 'email' => $u['email'], 'subject' => mb_substr($r->p('subject'), 0, 190) ?: 'Question', 'message' => $r->p('message'), 'customer_id' => $u['id']]);
    return Response::redirect('/account/ticket/' . $e['public_id']);
});
$router->get('/account/ticket/{id}', function (Request $r, array $a) {
    $u = CustomerAuth::user() ?? throw HttpException::redirect('/account');
    $e = Db::one('SELECT * FROM enquiries WHERE public_id=? AND customer_id=?', [$a['id'], $u['id']]) ?? throw HttpException::notFound();
    return P::private(P::shell('Your question', View::render('shop/ticket', ['e' => $e, 'msgs' => Support::messages((int) $e['id'])])));
});
$router->post('/account/verify-email', function (Request $r) use ($me) { $u = $me($r); if (Security::throttle('verify:' . $u['id'], 3, 3600)) CustomerAuth::sendVerification((int) $u['id']); Session::flash('We sent a new link to ' . $u['email'] . '.'); return Response::redirect('/account'); });
$router->get('/account/verify', function (Request $r) {
    return P::private(P::shell('Confirm your email', '<div class="panel narrow"><h1>Confirm your email</h1><form method="post" action="account/verify">' . Security::csrfField() . '<input type="hidden" name="t" value="' . View::e($r->q('t')) . '"><button class="btn btn-primary">Confirm my email</button></form></div>'));
});
$router->post('/account/verify', function (Request $r) {
    Security::checkCsrf($r);
    $id = App\StaffAuth::consumeReset('customer', $r->p('t'));
    if (!$id) { Session::flash('That link has expired. Ask for a new one from your account page.', 'err'); return Response::redirect('/account'); }
    CustomerAuth::markVerified($id); Session::flash('Email confirmed. Orders placed with this email are now in your account.');
    return Response::redirect('/account');
});
/* a customer's own purchase history: plain text, tab separated, only their orders */
$router->post('/account/history', function (Request $r) use ($me) {
    $u = $me($r); Security::throttle('hist:' . $u['id'], 10, 3600) || throw new HttpException(429, 'Please try again later.');
    $t = App\Exporter::customerHistory((int) $u['id'], CustomerAuth::emailVerified());
    return Response::text($t, 'text/tab-separated-values; charset=utf-8', 200, ['Content-Disposition' => 'attachment; filename="eniyan-purchases.txt"', 'Cache-Control' => 'private, no-store']);
});
$router->get('/account/login', fn () => Response::redirect('/account'));
$router->post('/account/login', function (Request $r) {
    Security::checkCsrf($r);
    if (CustomerAuth::attempt($r->p('email'), $r->p('password'), $r->ip)) return Response::redirect('/account');
    return P::private(P::shell('Sign in', View::render('shop/login', ['errors' => ['email' => 'Email or password is wrong.'], 'f' => ['email' => $r->p('email')]])), 422);
});
$router->post('/account/register', function (Request $r) {
    Security::checkCsrf($r);
    try { CustomerAuth::register($r->p('name'), $r->p('email'), $r->p('phone'), $r->p('password'), $r->p('marketing') === '1'); }
    catch (HttpException $e) { if ($e->status !== 422) throw $e; return P::private(P::shell('Create account', View::render('shop/login', ['errors' => $e->errors, 'f' => $r->post, 'register' => true])), 422); }
    // earlier guest orders with this email show up only after the mailbox is confirmed (Orders::canView)
    Db::run('UPDATE orders SET customer_id=? WHERE email=? AND customer_id IS NULL', [CustomerAuth::id(), strtolower($r->p('email'))]);
    return Response::redirect('/account');
});
$router->post('/account/logout', function (Request $r) { Security::checkCsrf($r); CustomerAuth::logout(); return Response::redirect('/'); });
$router->post('/account/forgot', function (Request $r) {
    Security::checkCsrf($r);
    if (Security::throttle('reset:' . strtolower($r->p('email')), 3, 3600) && ($c = Db::one('SELECT * FROM customers WHERE email=? AND password_hash IS NOT NULL', [strtolower($r->p('email'))]))) {
        $t = App\StaffAuth::issueReset('customer', (int) $c['id']);
        App\Mail::send($c['email'], 'Reset your password', "Use this link within 30 minutes to set a new password:\n" . Storefront::url('account/reset?t=' . $t) . "\n\nIf you did not ask for this, ignore this email.");
    }
    Session::flash('If an account exists for that email, we have sent a reset link.');
    return Response::redirect('/account');
});
$router->get('/account/reset', fn (Request $r) => P::private(P::shell('Set a new password', View::render('shop/reset', ['t' => $r->q('t'), 'errors' => []]))));
$router->post('/account/reset', function (Request $r) {
    Security::checkCsrf($r);
    if (strlen($r->p('password')) < 10) return P::private(P::shell('Set a new password', View::render('shop/reset', ['t' => $r->p('t'), 'errors' => ['password' => 'Use at least 10 characters.']])), 422);
    $id = App\StaffAuth::consumeReset('customer', $r->p('t'));
    if (!$id) { Session::flash('That link has expired. Request a new one.', 'err'); return Response::redirect('/account'); }
    Db::update('customers', ['password_hash' => password_hash($r->p('password'), PASSWORD_DEFAULT)], 'id=?', [$id]);
    CustomerAuth::signOutEverywhere($id); // every other device has to sign in again
    CustomerAuth::markVerified($id);      // the link came from the mailbox
    CustomerAuth::login($id);
    return Response::redirect('/account');
});

/* ---------- provider webhooks (CSRF-exempt by design; authenticated by signature / token) ---------- */
$router->post('/webhooks/razorpay', function (Request $r) {
    [$code, $msg] = Payments::handleWebhook($r->rawBody, $r->header('x-razorpay-signature'), $r->header('x-razorpay-event-id'));
    return Response::json(['status' => $msg], $code);
});
/* courier tracking webhook. Shiprocket refuses URLs containing its own name, so register /webhooks/courier there. */
$courierHook = function (Request $r) { [$code, $msg] = Webhooks::courier($r->rawBody, $r->header('x-api-key')); return Response::json(['status' => $msg], $code); };
$router->post('/webhooks/courier', $courierHook);
$router->post('/webhooks/shiprocket', $courierHook);
