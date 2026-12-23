<?php
declare(strict_types=1);
namespace App;

use App\Payments\Payments;
use App\Payments\Razorpay;

/* Reconciliation: gateway captures ↔ our orders ↔ settlements. Every difference becomes one row in the mismatch queue. */
final class Reconcile
{
    public static function run(): array
    {
        $found = 0;
        // 1. captured payment but order not marked paid
        foreach (Db::all("SELECT p.provider_payment_id, p.amount_paise, o.number FROM payments p JOIN orders o ON o.id=p.order_id WHERE p.status='captured' AND o.payment_status='unpaid'") as $r)
            $found += self::flag('captured_order_unpaid', $r['provider_payment_id'], $r['amount_paise'], 0, 'Order #' . $r['number']);
        // 2. order marked paid without a captured payment
        foreach (Db::all("SELECT o.number, o.total_paise FROM orders o WHERE o.payment_method='prepaid' AND o.payment_status IN ('paid','partially_refunded','refunded')
                          AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id=o.id AND p.status='captured')") as $r)
            $found += self::flag('paid_without_capture', 'order:' . $r['number'], $r['total_paise'], 0, 'No captured payment');
        // 3. refunds stuck pending for 3+ days
        foreach (Db::all("SELECT id, amount_paise FROM refunds WHERE status='pending' AND created_at < UTC_TIMESTAMP() - INTERVAL 3 DAY") as $r)
            $found += self::flag('refund_overdue', 'refund:' . $r['id'], $r['amount_paise'], null, 'Refund pending more than 3 days');
        // 4. settlement amounts vs captures (settlements come from the API in test/live mode, or from CSV import)
        if (in_array(Env::paymentsMode(), ['test', 'live'], true)) {
            try { self::pullSettlements(new Razorpay(), time() - 86400); } catch (\Throwable $t) { Alerts::raise('settlement_pull', 'Could not fetch settlements: ' . $t->getMessage()); }
        }
        foreach (Db::all('SELECT s.*, p.amount_paise AS captured FROM settlements s LEFT JOIN payments p ON p.provider_payment_id=s.provider_payment_id') as $s) {
            if ($s['captured'] === null) $found += self::flag('settlement_unknown_payment', $s['provider_payment_id'], null, $s['amount_paise'], 'Settlement ' . $s['provider_settlement_id']);
            elseif ((int) $s['amount_paise'] + (int) $s['fee_paise'] + (int) $s['tax_paise'] !== (int) $s['captured'])
                $found += self::flag('settlement_amount', $s['provider_payment_id'], (int) $s['captured'], (int) $s['amount_paise'] + (int) $s['fee_paise'] + (int) $s['tax_paise'], 'Settled + fees ≠ captured');
        }
        // 5. captures older than 5 days without a settlement row (only once settlements are being imported)
        if ((int) Db::val('SELECT COUNT(*) FROM settlements') > 0) {
            foreach (Db::all("SELECT provider_payment_id, amount_paise FROM payments p WHERE status='captured' AND captured_at < UTC_TIMESTAMP() - INTERVAL 5 DAY
                              AND NOT EXISTS (SELECT 1 FROM settlements s WHERE s.provider_payment_id=p.provider_payment_id)") as $r)
                $found += self::flag('unsettled_capture', $r['provider_payment_id'], $r['amount_paise'], null, 'Captured more than 5 days ago, no settlement');
        }
        return ['new_mismatches' => $found];
    }

    private static function flag(string $kind, string $ref, ?int $exp, ?int $act, string $detail): int
    {
        return Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?)', [$kind, $ref, $exp, $act, $detail])->rowCount();
    }

    public static function pullSettlements(Razorpay $rz, int $day): int
    {
        $n = 0;
        foreach ($rz->settlementRecon((int) gmdate('Y', $day), (int) gmdate('n', $day), (int) gmdate('j', $day)) as $i) {
            if (($i['type'] ?? '') !== 'payment') continue;
            $n += Db::run('INSERT IGNORE INTO settlements (provider_settlement_id, provider_payment_id, amount_paise, fee_paise, tax_paise, utr, settled_at) VALUES (?,?,?,?,?,?,?)',
                [$i['settlement_id'], $i['entity_id'], (int) $i['credit'], (int) $i['fee'] - (int) $i['tax'], (int) $i['tax'], $i['settlement_utr'] ?? null, isset($i['settled_at']) ? gmdate('Y-m-d H:i:s', (int) $i['settled_at']) : null])->rowCount();
        }
        return $n;
    }

    /** CSV from the Razorpay dashboard: settlement_id, payment_id, amount, fee, tax, utr, settled_at (rupees). */
    public static function importSettlementCsv(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            try {
                $amt = Money::fromRupees((string) ($r['amount'] ?? '')); $fee = Money::fromRupees((string) ($r['fee'] ?? '0')) ?? 0; $tax = Money::fromRupees((string) ($r['tax'] ?? '0')) ?? 0;
                if (!($r['settlement_id'] ?? '') || !($r['payment_id'] ?? '') || $amt === null) throw new \InvalidArgumentException('settlement_id, payment_id and amount are required');
                $n = Db::run('INSERT IGNORE INTO settlements (provider_settlement_id, provider_payment_id, amount_paise, fee_paise, tax_paise, utr, settled_at) VALUES (?,?,?,?,?,?,?)',
                    [$r['settlement_id'], $r['payment_id'], $amt, $fee, $tax, $r['utr'] ?? null, ($r['settled_at'] ?? '') ?: null])->rowCount();
                $out[] = [$i + 2, true, $n ? 'Imported' : 'Already imported'];
            } catch (\Throwable $t) { $out[] = [$i + 2, false, $t->getMessage()]; }
        }
        self::run();
        return $out;
    }
}
