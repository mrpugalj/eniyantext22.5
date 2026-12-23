<?php
declare(strict_types=1);
namespace App\Shipping;

use App\{Cart, Db, Env, HttpException, Money, Promotions, Security, Settings, Tax};
use App\Payments\ProviderError;

/* The one delivery-price service. Product page estimate, bag, checkout, staff calculator and booking all use it.
   estimate() answers "what does delivery cost"; issue()/accept() turn that into a short-lived quote the customer agrees to. */
final class Quotes
{
    private const MSG = [
        'invalid' => 'Enter a valid 6-digit PIN code.',
        'blocked' => 'We do not deliver online orders to this PIN code. Message us on WhatsApp for options.',
        'unavailable' => 'Couriers do not deliver to this PIN code. Message us on WhatsApp for options.',
        'temporary' => 'We could not get a delivery price just now. Please try again in a few minutes, or ask us on WhatsApp.',
        'off' => 'Online delivery prices are not switched on yet. Ask us on WhatsApp for delivery to your place.',
        'manual' => 'This order needs a hand-made delivery quote. Send us your bag on WhatsApp and we will reply with the price.',
        'data' => 'One of these items is missing its delivery details. Ask us on WhatsApp.',
        'nocod' => 'Cash on delivery is not available for this PIN code or these items. Please choose online payment.',
    ];

    public static function presets(): array
    {
        return array_map(fn ($p) => array_map('intval', array_diff_key($p, ['name' => 0])) + ['name' => $p['name']], Db::all('SELECT id, name, length_mm, width_mm, height_mm, wall_mm, tare_g, max_weight_g FROM package_presets WHERE active=1 ORDER BY sort, id'));
    }

    /** @return array<string,true> rules that apply to a PIN */
    public static function pinRules(string $pin): array
    {
        return array_fill_keys(array_column(Db::all('SELECT DISTINCT rule FROM pin_rules WHERE active=1 AND ? LIKE CONCAT(prefix, "%")', [$pin]), 'rule'), true);
    }

    private static function fail(string $status, array $extra = []): array
    {
        return $extra + ['status' => $status, 'ok' => false, 'message' => self::MSG[$status], 'services' => [], 'parcels' => [], 'notes' => []];
    }

    /**
     * @param array $lines priced lines (Cart::lines + Pricing::goods, i.e. with 'net')
     * @param int $goodsNet goods value after sale prices and coupons
     */
    public static function estimate(array $lines, int $goodsNet, string $pin, bool $cod): array
    {
        if (!preg_match('/^[1-9]\d{5}$/', $pin)) return self::fail('invalid');
        $rules = self::pinRules($pin);
        if (isset($rules['block'])) return self::fail('blocked');
        if ($cod && (!Settings::bool('cod_enabled') || isset($rules['no_cod']) || array_filter($lines, fn ($l) => !$l['cod']))) return self::fail('nocod');
        foreach ($lines as $l) if ($l['weight_g'] <= 0 || min($l['length_mm'], $l['width_mm'], $l['height_mm']) <= 0) return self::fail('data');

        $presets = self::presets(); $max = Settings::int('max_parcels');
        $parcels = Packer::pack($lines, $presets, $max);
        if (!$parcels) return self::fail('manual');
        $parcels = self::declare($parcels, $lines);

        // who qualifies for free standard delivery
        $threshold = Policy::thresholdReached(Settings::bool('free_threshold_enabled'), Settings::int('free_shipping_above_paise'), $goodsNet);
        $noFree = isset($rules['no_free']); $notes = [];
        $flagged = array_filter($lines, fn ($l) => $l['free']);
        if ($noFree && ($threshold || $flagged)) $notes[] = 'Free delivery does not cover this PIN code, so delivery is charged.';
        $free = !$noFree && ($threshold || count($flagged) === count($lines));
        $chargeable = $free ? [] : ($noFree ? $lines : array_filter($lines, fn ($l) => !$l['free']));
        if (!$free && !$noFree && $flagged) $notes[] = 'Free delivery applies to ' . implode(', ', array_unique(array_column($flagged, 'name'))) . '. You pay only for the other items.';

        $from = Settings::get('pickup_pin'); $source = Env::shippingMode();
        try {
            $full = self::freight($parcels, $from, $pin, $cod);
            $subset = null;
            if ($chargeable && count($chargeable) < count($lines)) {
                $sub = Packer::pack(array_values($chargeable), $presets, $max);
                $subset = $sub ? self::freight(self::declare($sub, array_values($chargeable)), $from, $pin, false) : $full; // the subset is priced without COD: only the delivery part matters
            }
        } catch (ProviderError $e) {
            return self::fallback($parcels, $pin, $cod, $free, $goodsNet, $notes) ?? self::fail($source === 'off' ? 'off' : 'temporary');
        }
        $block = array_filter(array_map('intval', explode(',', Settings::get('courier_block'))));
        $full = array_filter($full, fn ($r) => !in_array($r['id'], $block, true));
        if (!$full) return self::fail('unavailable');
        if ($cod) { $full = array_filter($full, fn ($r) => $r['cod']); if (!$full) return self::fail('nocod'); }
        // deterministic: cheapest total cost, then faster, then lower courier id
        usort($full, fn ($a, $b) => [$a['freight'] + $a['cod_cost'], $a['etd'] ?? 99, $a['id']] <=> [$b['freight'] + $b['cod_cost'], $b['etd'] ?? 99, $b['id']]);
        $std = $full[0];
        $subFreight = null;
        if ($chargeable) {
            if ($subset === null) $subFreight = $std['freight'];
            else { $same = array_values(array_filter($subset, fn ($r) => $r['id'] === $std['id'])); $any = array_column($subset, 'freight'); $subFreight = $same ? $same[0]['freight'] : ($any ? min($any) : $std['freight']); }
        }
        [$pay, $shop] = Policy::split($std['freight'], $subFreight, $free);
        $services = [self::service('standard', 'Standard delivery', $std, $pay, $shop, $free || $pay === 0)];
        if (Settings::bool('express_enabled')) {
            $fast = array_values(array_filter($full, fn ($r) => $r['etd'] !== null && $std['etd'] !== null && $r['etd'] < $std['etd']));
            usort($fast, fn ($a, $b) => [$a['etd'], $a['freight'], $a['id']] <=> [$b['etd'], $b['freight'], $b['id']]);
            if ($fast) { [$p, $s] = Policy::express($fast[0]['freight'], $std['freight'], $pay); $services[] = self::service('express', 'Express delivery', $fast[0], $p, $s, false); }
        }
        return ['status' => 'ok', 'ok' => true, 'message' => self::etaText($std['etd']), 'services' => $services, 'parcels' => $parcels, 'notes' => $notes, 'free' => $free, 'threshold' => $threshold, 'source' => $source, 'rates' => $full];
    }

    public static function etaText(?int $etd): string { return $etd === null ? 'Delivery available. The courier gives the date after pickup.' : "Usually delivered {$etd}–" . ($etd + 2) . ' days after dispatch.'; }

    private static function service(string $key, string $label, array $r, int $pay, int $shop, bool $free): array
    {
        return ['key' => $key, 'label' => $label, 'courier_id' => $r['id'], 'courier' => $r['name'], 'etd' => $r['etd'], 'eta' => self::etaText($r['etd']), 'price' => $pay, 'freight' => $r['freight'], 'cost' => $r['cost'] + $r['cod_cost'], 'cod_cost' => $r['cod_cost'], 'subsidy' => $shop, 'free' => $free];
    }

    /** Value of each parcel's goods, split to the paisa: the parcels always add up to the goods total. */
    private static function declare(array $parcels, array $lines): array
    {
        $lines = array_values($lines); $left = [];
        foreach ($lines as $i => $l) $left[$i] = Money::allocate($l['net'] ?? $l['unit_paise'] * $l['qty'], array_fill(0, $l['qty'], 1));
        foreach ($parcels as &$p) {
            $p['declared'] = 0;
            foreach ($p['lines'] as $i => $n) $p['declared'] += array_sum(array_splice($left[$i], 0, $n));
            $p['volumetric_g'] = Packer::volumetricG($p['length_mm'], $p['width_mm'], $p['height_mm'], Settings::int('volumetric_divisor'));
            $p['chargeable_g'] = Packer::chargeableG($p['weight_g'], $p['volumetric_g'], Settings::int('slab_g'), Settings::int('min_chargeable_g'));
        }
        return $parcels;
    }

    /** Freight per courier for all parcels together. A courier must serve every parcel. The courier works out volumetric weight itself from the box size. */
    private static function freight(array $parcels, string $from, string $to, bool $cod): array
    {
        $sum = null;
        foreach ($parcels as $p) {
            $by = [];
            foreach (self::ratesCached($from, $to, $p, $cod) as $r) {
                $f = $r['rate_paise'] - $r['cod_paise'];
                if (!Settings::bool('rate_tax_included')) { $bp = Settings::int('rate_tax_bp'); $f += intdiv($f * $bp + 5000, 10000); $r['cod_paise'] += intdiv($r['cod_paise'] * $bp + 5000, 10000); }
                $by[$r['id']] = ['id' => $r['id'], 'name' => $r['name'], 'cost' => $f, 'freight' => $f + Settings::int('ship_markup_paise'), 'cod_cost' => $r['cod_paise'], 'etd' => $r['etd_days'], 'cod' => $r['cod']];
            }
            if ($sum === null) { $sum = $by; continue; }
            $sum = array_intersect_key($sum, $by);
            foreach ($sum as $id => &$s) { $s['cost'] += $by[$id]['cost']; $s['freight'] += $by[$id]['freight']; $s['cod_cost'] += $by[$id]['cod_cost']; $s['etd'] = $s['etd'] === null || $by[$id]['etd'] === null ? null : max($s['etd'], $by[$id]['etd']); $s['cod'] = $s['cod'] && $by[$id]['cod']; }
            unset($s);
        }
        return array_values($sum ?? []);
    }

    private static function ratesCached(string $from, string $to, array $p, bool $cod): array
    {
        $c = Shipping::courier();
        $f = BASE_ROOT . '/storage/cache/rate-' . md5(json_encode([$c->name(), $from, $to, $p['weight_g'], $p['length_mm'], $p['width_mm'], $p['height_mm'], $p['declared'], $cod])) . '.json';
        if ($c->name() === 'shiprocket' && is_file($f) && filemtime($f) > time() - 600) return json_decode((string) file_get_contents($f), true) ?: [];
        $r = $c->rates($from, $to, $p['weight_g'], $cod, $p['declared'], [$p['length_mm'], $p['width_mm'], $p['height_mm']]);
        if ($c->name() === 'shiprocket') @file_put_contents($f, json_encode($r), LOCK_EX);
        return $r;
    }

    /** Flat tariff, used only when the merchant switched it on and this order is inside its limits. */
    private static function fallback(array $parcels, string $pin, bool $cod, bool $free, int $goodsNet, array $notes): ?array
    {
        if (!Settings::bool('fallback_enabled') || ($cod && !Settings::bool('fallback_cod')) || array_sum(array_column($parcels, 'weight_g')) > Settings::int('fallback_max_g')) return null;
        $flat = Settings::int('shipping_flat_paise') * count($parcels);
        $r = ['id' => 0, 'name' => '', 'cost' => $flat, 'freight' => $flat, 'cod_cost' => 0, 'etd' => null];
        $notes[] = 'Standard delivery charge. We confirm the courier and date after you order.';
        return ['status' => 'ok', 'ok' => true, 'message' => self::etaText(null), 'services' => [self::service('standard', 'Standard delivery', $r, $free ? 0 : $flat, $free ? $flat : 0, $free)], 'parcels' => $parcels, 'notes' => $notes, 'free' => $free, 'threshold' => false, 'source' => 'fallback', 'rates' => []];
    }

    /** Short answer for the product page and the bag. */
    public static function forPin(array $lines, string $pin): array
    {
        $g = \App\Pricing::goods($lines, [], ['now' => Db::now(), 'usage' => []]);
        $e = self::estimate($g['lines'], $g['net'], $pin, false);
        if (!$e['ok']) return ['ok' => false, 'status' => $e['status'], 'message' => $e['message']];
        $s = $e['services'][0];
        $codOk = Settings::bool('cod_enabled') && self::estimate($g['lines'], $g['net'], $pin, true)['ok'];
        return ['ok' => true, 'status' => 'ok', 'price' => $s['price'], 'free' => $s['price'] === 0, 'etd' => $s['etd'], 'cod' => $codOk,
            'message' => ($s['price'] === 0 ? 'Free delivery. ' : 'Delivery ' . Money::format($s['price']) . '. ') . $s['eta'] . ($codOk ? ' Cash on delivery available.' : '')];
    }

    /* ---------------- accepted quotes ---------------- */

    /** Everything that can change the amount. If any of it changes the customer must agree again. */
    private static function basis(array $lines, array $f, array $codes): string
    {
        return hash('sha256', json_encode([array_map(fn ($l) => [$l['variant_id'], $l['qty'], $l['unit_paise'], $l['list_paise'], $l['weight_g'], $l['length_mm'], $l['width_mm'], $l['height_mm'], $l['free'], $l['cod'], $l['tax']], $lines),
            $f['pin'], $f['state'], $f['method'], $f['service'], strtolower($f['email']), $codes, Settings::ruleVersion()]));
    }

    public static function fields(array $f): array
    {
        return ['pin' => trim((string) ($f['pin'] ?? '')), 'state' => (string) ($f['state'] ?? ''), 'email' => trim((string) ($f['email'] ?? '')), 'method' => ($f['method'] ?? '') === 'cod' ? 'cod' : 'prepaid', 'service' => ($f['service'] ?? '') === 'express' ? 'express' : 'standard'];
    }

    /**
     * Price the bag for this address and remember the offer for a few minutes.
     * @return array{ok:bool,errors:array,q:array,est:array,token:?string,service:?array,expires:?string}
     */
    public static function issue(array $form): array
    {
        $f = self::fields($form); $lines = Cart::lines(); $cart = Cart::row(); $cod = $f['method'] === 'cod';
        $codes = array_values(array_filter([$cart['coupon_code'] ?? null]));
        $g = Cart::goods($lines, $codes, $f['email']);
        $out = ['ok' => false, 'errors' => [], 'q' => Cart::totals($g, 0, $f['state'], false), 'est' => [], 'token' => null, 'service' => null, 'expires' => null];
        if (!$g['lines']) { $out['errors']['cart'] = 'Your bag is empty.'; return $out; }
        if ($bad = array_filter($lines, fn ($l) => $l['issue'])) { $out['errors']['cart'] = 'Some items changed: ' . implode(', ', array_map(fn ($l) => $l['name'] . ' — ' . $l['issue'], $bad)); return $out; }
        if ($g['errors']) { $out['errors']['coupon'] = implode(' ', $g['errors']); return $out; }
        if (!isset(Tax::STATES[$f['state']])) { $out['errors']['state'] = 'Choose your state.'; return $out; }
        if (preg_match('/^[1-9]\d{5}$/', $f['pin']) && !Policy::pinMatchesState($f['pin'], $f['state'])) { $out['errors']['pin'] = 'This PIN code is not in ' . Tax::STATES[$f['state']] . '. Check the PIN or the state.'; return $out; }
        $est = $out['est'] = self::estimate($g['lines'], $g['net'], $f['pin'], $cod);
        if (!$est['ok']) { $out['errors'][$est['status'] === 'nocod' ? 'method' : ($est['status'] === 'manual' || $est['status'] === 'data' ? 'cart' : 'pin')] = $est['message']; return $out; }
        $s = $est['services'][0];
        foreach ($est['services'] as $x) if ($x['key'] === $f['service']) $s = $x;
        $q = $out['q'] = Cart::totals($g, $s['price'], $f['state'], $cod);
        if ($q['errors']) { $out['errors']['method'] = implode(' ', $q['errors']); return $out; }
        $token = Security::token(24); $exp = gmdate('Y-m-d H:i:s', time() + 60 * max(2, Settings::int('quote_minutes')));
        $f['service'] = $s['key'];
        Db::insert('checkout_quotes', ['token_hash' => hash('sha256', $token), 'cart_id' => (string) Cart::id(), 'basis_hash' => self::basis($lines, $f, $codes), 'total_paise' => $q['total'], 'rule_version' => Settings::ruleVersion(), 'expires_at' => $exp,
            'payload' => json_encode(['f' => $f, 'q' => $q, 'service' => $s, 'parcels' => $est['parcels'], 'source' => $est['source']], JSON_UNESCAPED_UNICODE)]);
        return ['ok' => true, 'token' => $token, 'service' => $s, 'expires' => $exp] + $out;
    }

    /** The stored offer behind a token, if it still matches the bag, the address and the rules. Otherwise a message that asks the customer to look again. */
    public static function accept(string $token, array $form): array
    {
        $f = self::fields($form);
        $r = $token === '' ? null : Db::one('SELECT * FROM checkout_quotes WHERE token_hash=? AND cart_id=? AND order_id IS NULL', [hash('sha256', $token), (string) Cart::id()]);
        if (!$r) throw HttpException::invalid(['quote' => 'Please check the delivery price and total below, then confirm.']);
        $codes = array_values(array_filter([Cart::row()['coupon_code'] ?? null])); $lines = Cart::lines();
        $p = json_decode($r['payload'], true);
        // promotions and coupons are re-checked now: a sale may have ended since the page was opened
        $g = Cart::goods($lines, $codes, $f['email']);
        $same = hash_equals($r['basis_hash'], self::basis($lines, $f, $codes)) && !$g['errors'] && $g['net'] === $p['q']['net'];
        if (!$same || strtotime($r['expires_at'] . ' UTC') < time()) throw HttpException::invalid(['quote' => $same ? 'The delivery price expired. Here is a fresh one — please confirm it.' : 'Your bag, address or prices changed. Please check the new total and confirm.']);
        return ['hash' => $r['token_hash']] + $p;
    }

    public static function cleanup(): int { return Db::run('DELETE FROM checkout_quotes WHERE order_id IS NULL AND expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY LIMIT 2000')->rowCount(); }
}
