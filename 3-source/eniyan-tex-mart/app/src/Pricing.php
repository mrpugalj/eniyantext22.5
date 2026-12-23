<?php
declare(strict_types=1);
namespace App;

/* Pure price calculation (no I/O) so it can be unit-tested: lines → coupons → discount allocation → GST (goods), then delivery and COD charges → total.
   All prices are GST-inclusive integer paise. */
final class Pricing
{
    /**
     * Goods only: unit prices (already reduced by a sale price or promotion) → coupons → exact allocation → GST per line.
     * @param array $lines each: variant_id, sku, name, qty, unit_paise, tax(class row), hsn; optional list_paise, coupon_ok
     * @param array $ctx now (Y-m-d H:i:s), usage(coupon_id => customer uses)
     */
    public static function goods(array $lines, array $coupons, array $ctx): array
    {
        $errors = []; $subtotal = 0; $list = 0; $eligible = 0;
        foreach ($lines as &$l) {
            $l['gross'] = $l['unit_paise'] * $l['qty']; $l['list_gross'] = ($l['list_paise'] ?? $l['unit_paise']) * $l['qty'];
            $subtotal += $l['gross']; $list += $l['list_gross'];
            if ($l['coupon_ok'] ?? true) $eligible += $l['gross'];
        }
        unset($l);

        $applied = []; $discount = 0;
        if (count($coupons) > 1 && array_filter($coupons, fn ($c) => !$c['stackable'])) {
            $errors[] = 'These coupons cannot be combined. Only the first one was applied.';
            $coupons = [reset($coupons)];
        }
        foreach ($coupons as $c) {
            $why = self::couponProblem($c, $subtotal, $ctx);
            if (!$why && $eligible === 0 && $subtotal > 0) $why = "Coupon {$c['code']} cannot be used with the current offer prices.";
            if ($why) { $errors[] = $why; continue; }
            $d = $c['kind'] === 'percent' ? intdiv($eligible * (int) $c['value'], 10000) : (int) $c['value'];
            if ($c['max_discount_paise'] !== null) $d = min($d, (int) $c['max_discount_paise']);
            $d = min($d, $eligible - $discount);
            if ($d <= 0) continue;
            $discount += $d; $applied[] = ['code' => $c['code'], 'id' => (int) $c['id'], 'amount' => $d];
        }

        $alloc = Money::allocate($discount, array_map(fn ($l) => ($l['coupon_ok'] ?? true) ? $l['gross'] : 0, $lines));
        $tax = 0; $maxRate = 0;
        foreach ($lines as $i => &$l) {
            $l['discount'] = $alloc[$i] ?? 0;
            $l['net'] = $l['gross'] - $l['discount'];
            $l['rate_bp'] = Tax::rateFor($l['tax'], intdiv($l['net'], max(1, $l['qty'])));
            $l['tax_paise'] = Tax::includedTax($l['net'], $l['rate_bp']);
            $tax += $l['tax_paise']; $maxRate = max($maxRate, $l['rate_bp']);
        }
        unset($l);
        return ['lines' => $lines, 'list' => $list, 'promo' => $list - $subtotal, 'subtotal' => $subtotal, 'discount' => $discount, 'net' => $subtotal - $discount, 'coupons' => $applied, 'goods_tax' => $tax, 'max_rate_bp' => $maxRate, 'errors' => $errors];
    }

    /** Add delivery and COD charges. They are taxed inside the price at the highest item rate (one supply); the accountant confirms this in Settings. */
    public static function total(array $g, int $shipping, array $ctx): array
    {
        $codFee = 0;
        if (!empty($ctx['cod'])) {
            if (empty($ctx['cod_enabled'])) $g['errors'][] = 'Cash on delivery is not available.';
            elseif ($g['net'] + $shipping + $ctx['cod_fee'] > $ctx['cod_max']) $g['errors'][] = 'Cash on delivery is available only up to ' . Money::format($ctx['cod_max']) . '.';
            else $codFee = $ctx['cod_fee'];
        }
        $chargeTax = Tax::includedTax($shipping + $codFee, $g['max_rate_bp']);
        $tax = $g['goods_tax'] + $chargeTax;
        return $g + ['shipping' => $shipping, 'cod_fee' => $codFee, 'charge_tax' => $chargeTax, 'charge_tax_bp' => $shipping + $codFee ? $g['max_rate_bp'] : 0, 'tax' => $tax,
            'tax_split' => Tax::split($tax, $ctx['ship_state'] ?? $ctx['seller_state'], $ctx['seller_state']), 'total' => $g['net'] + $shipping + $codFee];
    }

    public static function couponProblem(array $c, int $subtotal, array $ctx): string
    {
        $now = $ctx['now'];
        if (!$c['active']) return "Coupon {$c['code']} is not active.";
        if ($c['starts_at'] && $now < $c['starts_at']) return "Coupon {$c['code']} has not started yet.";
        if ($c['ends_at'] && $now > $c['ends_at']) return "Coupon {$c['code']} has expired.";
        if ($subtotal < (int) $c['min_spend_paise']) return "Coupon {$c['code']} needs a minimum spend of " . Money::format((int) $c['min_spend_paise']) . '.';
        if ($c['usage_cap'] !== null && (int) $c['used_count'] >= (int) $c['usage_cap']) return "Coupon {$c['code']} has been fully used.";
        if ($c['per_customer_cap'] !== null && ($ctx['usage'][$c['id']] ?? 0) >= (int) $c['per_customer_cap']) return "You have already used coupon {$c['code']}.";
        return '';
    }

    /**
     * "Was" prices must be real: a compare-at price is allowed only if the variant actually sold at that price
     * (or higher) for at least 28 of the last 90 days. Returns '' when allowed.
     */
    public static function compareAtProblem(?int $compareAt, int $price, array $history, string $now): string
    {
        if ($compareAt === null) return '';
        if ($compareAt <= $price) return 'The "was" price must be higher than the selling price.';
        $from = strtotime($now) - 90 * 86400; $days = 0;
        foreach ($history as $h) {
            if ((int) $h['price_paise'] < $compareAt) continue;
            $s = max(strtotime($h['started_at']), $from); $e = $h['ended_at'] ? strtotime($h['ended_at']) : strtotime($now);
            if ($e > $s) $days += ($e - $s) / 86400;
        }
        return $days >= 28 ? '' : 'A "was" price can only be shown if the item really sold at that price for 28 of the last 90 days (found ' . (int) $days . ' days).';
    }
}
