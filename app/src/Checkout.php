<?php
declare(strict_types=1);
namespace App;

use App\Shipping\Quotes;

/* Turns the bag and an ACCEPTED quote into an order: validate → match the quote → (one transaction) order + items + coupon and offer use + stock hold.
   No courier call happens here: the price was agreed in the quote step. The same idempotency key always returns the same order. */
final class Checkout
{
    public static function validate(array $f): array
    {
        $e = [];
        $phone = substr(preg_replace('/\D/', '', $f['phone'] ?? ''), -10);
        if (trim($f['name'] ?? '') === '' || mb_strlen($f['name']) > 120) $e['name'] = 'Enter your full name.';
        if (!filter_var($f['email'] ?? '', FILTER_VALIDATE_EMAIL)) $e['email'] = 'Enter a valid email so we can send your receipt.';
        if (!preg_match('/^[6-9]\d{9}$/', $phone)) $e['phone'] = 'Enter a 10-digit mobile number.';
        if (mb_strlen(trim($f['line1'] ?? '')) < 5) $e['line1'] = 'Enter your house number and street.';
        if (trim($f['city'] ?? '') === '') $e['city'] = 'Enter your town or city.';
        if (!isset(Tax::STATES[$f['state'] ?? ''])) $e['state'] = 'Choose your state.';
        if (!preg_match('/^[1-9]\d{5}$/', $f['pin'] ?? '')) $e['pin'] = 'Enter a 6-digit PIN code.';
        if (($f['terms'] ?? '') !== '1') $e['terms'] = 'Please accept the terms, shipping and returns policy.';
        if (!in_array($f['method'] ?? 'prepaid', ['prepaid', 'cod'], true)) $e['method'] = 'Choose a payment method.';
        return $e;
    }

    /** @return array{order:array,token:?string} token is the secret order link (null when the key was replayed) */
    public static function place(array $f, string $idempotencyKey): array
    {
        if (Settings::bool('checkout_disabled')) throw new HttpException(503, 'Online checkout is paused for a short while. Please order on WhatsApp.');
        if (!preg_match('/^[A-Za-z0-9_-]{20,64}$/', $idempotencyKey)) throw new HttpException(400, 'Bad checkout token. Reload the page.');
        $keyHash = hash('sha256', $idempotencyKey);
        if ($existing = Db::one('SELECT * FROM orders WHERE idempotency_key=?', [$keyHash])) return ['order' => $existing, 'token' => null];

        $errors = self::validate($f);
        if ($errors) throw HttpException::invalid($errors);
        $cod = ($f['method'] ?? 'prepaid') === 'cod';
        if (!$cod && Env::paymentsMode() === 'off') throw new HttpException(503, 'Online payment is not switched on yet. Please order on WhatsApp.');
        $lines = Cart::lines();
        if (!$lines) throw HttpException::invalid(['cart' => 'Your bag is empty.']);
        if ($bad = array_filter($lines, fn ($l) => $l['issue'])) throw HttpException::invalid(['cart' => 'Some items changed: ' . implode(', ', array_map(fn ($l) => $l['name'] . ' — ' . $l['issue'], $bad))]);
        $a = Quotes::accept((string) ($f['quote'] ?? ''), $f);
        $q = $a['q']; $svc = $a['service'];

        $token = Security::token(24);
        $email = strtolower(trim($f['email']));
        $phone = substr(preg_replace('/\D/', '', $f['phone']), -10);
        $order = Db::tx(function () use ($f, $q, $a, $svc, $keyHash, $token, $email, $phone, $cod) {
            $signedIn = $cid = CustomerAuth::id();
            if (!$cid) {
                $cid = (int) (Db::val('SELECT id FROM customers WHERE email=?', [$email]) ?: Db::insert('customers', ['email' => $email, 'name' => trim($f['name']), 'phone' => $phone]));
            }
            if (!Db::run('UPDATE checkout_quotes SET order_id=0 WHERE token_hash=? AND order_id IS NULL', [$a['hash']])->rowCount()) throw HttpException::invalid(['quote' => 'This order was already sent. Check your email or start again from the bag.']);
            $number = Db::nextSeq('order', 1001);
            $oid = Db::insert('orders', [
                'public_id' => strtoupper(substr(bin2hex(random_bytes(8)), 0, 12)), 'number' => $number, 'customer_id' => $cid,
                'name' => trim($f['name']), 'email' => $email, 'phone' => $phone,
                'ship_line1' => trim($f['line1']), 'ship_line2' => trim($f['line2'] ?? ''), 'ship_city' => trim($f['city']), 'ship_state' => Tax::STATES[$f['state']], 'ship_state_code' => $f['state'], 'ship_pin' => $f['pin'],
                'status' => $cod ? 'confirmed' : 'pending_payment', 'payment_method' => $cod ? 'cod' : 'prepaid', 'payment_status' => $cod ? 'cod_pending' : 'unpaid',
                'subtotal_paise' => $q['subtotal'], 'list_paise' => $q['list'], 'promo_paise' => $q['promo'], 'discount_paise' => $q['discount'], 'shipping_paise' => $q['shipping'], 'cod_fee_paise' => $q['cod_fee'], 'tax_paise' => $q['tax'], 'total_paise' => $q['total'],
                'coupon_codes' => implode(',', array_column($q['coupons'], 'code')), 'access_token_hash' => Security::hash('order:' . $token), 'idempotency_key' => $keyHash,
                'notes' => mb_substr(trim($f['notes'] ?? ''), 0, 500) ?: null, 'marketing_consent' => ($f['marketing'] ?? '') === '1' ? 1 : 0, 'placed_signed_in' => $signedIn ? 1 : 0,
                'freight_est_paise' => $svc['cost'], 'subsidy_paise' => $svc['subsidy'], 'charge_tax_paise' => $q['charge_tax'], 'charge_tax_bp' => $q['charge_tax_bp'], 'ship_service' => $svc['key'], 'courier_id' => $svc['courier_id'] ?: null, 'courier_name' => $svc['courier'] ?: null, 'etd_days' => $svc['etd'],
                'confirmed_at' => $cod ? Db::now() : null, 'rule_version' => Settings::ruleVersion(), 'cod_check' => $cod && Settings::bool('cod_verify') ? 'to_verify' : 'none',
                'hold_expires_at' => $cod ? null : gmdate('Y-m-d H:i:s', time() + Settings::int('hold_minutes') * 60),
            ]);
            $holds = []; $itemIds = []; $promoUse = [];
            foreach (array_values($q['lines']) as $i => $l) {
                $itemIds[$i] = Db::insert('order_items', ['order_id' => $oid, 'variant_id' => $l['variant_id'], 'product_id' => $l['product_id'], 'sku' => $l['sku'], 'name' => $l['name'],
                    'snapshot' => json_encode(['code' => $l['code'], 'variant' => $l['variant'], 'img' => $l['img'], 'slug' => $l['slug'], 'unit_paise' => $l['unit_paise'], 'offer' => $l['promo_label']], JSON_UNESCAPED_UNICODE),
                    'qty' => $l['qty'], 'unit_price_paise' => $l['unit_paise'], 'list_price_paise' => $l['list_paise'], 'promo_paise' => $l['list_gross'] - $l['gross'], 'promotion_id' => $l['promo_id'], 'discount_paise' => $l['discount'],
                    'tax_rate_bp' => $l['rate_bp'], 'tax_paise' => $l['tax_paise'], 'line_total_paise' => $l['net'], 'hsn' => $l['hsn'], 'unit_weight_g' => $l['weight_g'], 'length_mm' => $l['length_mm'], 'width_mm' => $l['width_mm'], 'height_mm' => $l['height_mm'],
                    'free_shipping' => $l['free'] ? 1 : 0, 'cost_paise' => $l['cost_paise']]);
                $holds[$l['variant_id']] = ($holds[$l['variant_id']] ?? 0) + $l['qty'];
                if ($l['promo_id']) $promoUse[$l['promo_id']] = true;
            }
            // parcels as agreed: later catalogue edits cannot change what is booked
            $parcels = array_map(fn ($p) => ['items' => array_combine(array_map(fn ($i) => $itemIds[$i], array_keys($p['lines'])), array_values($p['lines']))] + array_intersect_key($p, array_flip(['preset', 'length_mm', 'width_mm', 'height_mm', 'weight_g', 'goods_g', 'tare_g', 'declared', 'chargeable_g'])), $a['parcels']);
            Db::update('orders', ['parcels' => json_encode($parcels)], 'id=?', [$oid]);
            Db::update('checkout_quotes', ['order_id' => $oid], 'token_hash=?', [$a['hash']]);
            foreach (array_keys($promoUse) as $pid) if (!Db::run('UPDATE promotions SET used_count=used_count+1 WHERE id=? AND (usage_cap IS NULL OR used_count < usage_cap)', [$pid])->rowCount()) throw HttpException::invalid(['quote' => 'An offer in your bag has just ended. Please check the new total.']);
            foreach ($q['coupons'] as $c) {
                $ok = Db::run('UPDATE coupons SET used_count=used_count+1 WHERE id=? AND (usage_cap IS NULL OR used_count < usage_cap)', [$c['id']])->rowCount();
                if (!$ok) throw HttpException::invalid(['coupon' => "Coupon {$c['code']} was just used up."]);
                Db::insert('coupon_redemptions', ['coupon_id' => $c['id'], 'order_id' => $oid, 'customer_key' => Security::hash('cust:' . $email), 'amount_paise' => $c['amount']]);
            }
            Inventory::reserve($oid, $holds, $cod ? 60 * 24 * 365 : Settings::int('hold_minutes'));
            if ($cod) Inventory::consume($oid);
            if (($f['marketing'] ?? '') === '1') Consent::request('email', $email, 'checkout', $cid, $signedIn !== null && CustomerAuth::emailVerified());
            Orders::event($oid, 'placed', $cod ? 'Cash on delivery order placed' : 'Order placed, waiting for payment', 'customer', $cid);
            if ($cod) Fulfilment::afterConfirmed($oid); // invoice, email and booking jobs commit together with the order
            return Db::one('SELECT * FROM orders WHERE id=?', [$oid]);
        });
        Cart::clear();
        return ['order' => $order, 'token' => $token];
    }
}
