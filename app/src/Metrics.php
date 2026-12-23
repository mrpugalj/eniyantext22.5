<?php
declare(strict_types=1);
namespace App;

/* Shared metric definitions — the dashboard, reports, exports and tests all call these, so numbers always agree.
   Ranges are [from, to) in UTC datetimes. A metric with no denominator returns null (shown as "—", never as 0 or a guess). */
final class Metrics
{
    /** Prepaid captures by capture date (gross, before gateway fees). */
    public static function captures(string $from, string $to): int
    {
        return (int) Db::val("SELECT COALESCE(SUM(amount_paise),0) FROM payments WHERE status='captured' AND captured_at >= ? AND captured_at < ?", [$from, $to]);
    }

    /** Refunds processed by processed date. */
    public static function refunds(string $from, string $to): int
    {
        return (int) Db::val("SELECT COALESCE(SUM(amount_paise),0) FROM refunds WHERE status='processed' AND processed_at >= ? AND processed_at < ?", [$from, $to]);
    }

    /** Net prepaid receipts = captures − processed refunds, each by its own event date, before fees. */
    public static function netReceipts(string $from, string $to): int { return self::captures($from, $to) - self::refunds($from, $to); }

    /** Distinct orders whose FIRST payment fell in range. */
    public static function paidOrders(string $from, string $to): int
    {
        return (int) Db::val('SELECT COUNT(*) FROM orders WHERE first_paid_at >= ? AND first_paid_at < ?', [$from, $to]);
    }

    /** Paid AOV = original totals of orders first paid in range ÷ number of those orders. Null when there are none. */
    public static function paidAov(string $from, string $to): ?int
    {
        $r = Db::one('SELECT COUNT(*) n, COALESCE(SUM(total_paise),0) s FROM orders WHERE first_paid_at >= ? AND first_paid_at < ?', [$from, $to]);
        return (int) $r['n'] === 0 ? null : intdiv((int) $r['s'], (int) $r['n']);
    }

    /** Cash-on-delivery, reported separately: orders confirmed, value, collected (delivered) value. */
    public static function cod(string $from, string $to): array
    {
        $r = Db::one("SELECT COUNT(*) n, COALESCE(SUM(total_paise),0) v, COALESCE(SUM(IF(payment_status='cod_collected', total_paise, 0)),0) c
                      FROM orders WHERE payment_method='cod' AND placed_at >= ? AND placed_at < ? AND status NOT IN ('cancelled')", [$from, $to]);
        return ['orders' => (int) $r['n'], 'value' => (int) $r['v'], 'collected' => (int) $r['c']];
    }

    public static function pendingDispatch(): int
    {
        return (int) Db::val("SELECT COUNT(*) FROM orders WHERE status IN ('paid','confirmed','packing')");
    }

    public static function lowStock(): int
    {
        return (int) Db::val("SELECT COUNT(*) FROM inventory i JOIN variants v ON v.id=i.variant_id JOIN products p ON p.id=v.product_id
                              WHERE p.status='published' AND p.listing_verified=1 AND v.active=1 AND i.on_hand - i.reserved <= i.low_stock_threshold");
    }

    public static function deliveryExceptions(): int
    {
        return (int) Db::val("SELECT COUNT(*) FROM shipments WHERE status IN ('ndr','failed','rto_initiated')");
    }

    public static function openLeads(): int { return (int) Db::val("SELECT COUNT(*) FROM enquiries WHERE status IN ('new','in_progress')"); }

    /**
     * Delivery cohort: forward shipments that got an AWB in range. Delivered % and RTO % are over shipments that reached
     * a final state (delivered / rto_delivered / rto_initiated); in-flight ones are excluded and reported. Null if none final.
     */
    public static function deliveryCohort(string $from, string $to): array
    {
        $r = Db::one("SELECT COUNT(*) total, SUM(status='delivered') delivered, SUM(status IN ('rto_initiated','rto_delivered')) rto,
                      SUM(status NOT IN ('delivered','rto_initiated','rto_delivered','cancelled')) in_flight
                      FROM shipments WHERE kind='forward' AND awb IS NOT NULL AND created_at >= ? AND created_at < ?", [$from, $to]);
        $final = (int) $r['delivered'] + (int) $r['rto'];
        return ['shipments' => (int) $r['total'], 'final' => $final, 'in_flight' => (int) $r['in_flight'],
            'delivered_pct' => $final ? round(100 * (int) $r['delivered'] / $final, 1) : null, 'rto_pct' => $final ? round(100 * (int) $r['rto'] / $final, 1) : null];
    }

    /** All overview cards for a range plus the same-length previous period. */
    public static function overview(string $from, string $to): array
    {
        $len = strtotime($to . ' UTC') - strtotime($from . ' UTC');
        $pf = gmdate('Y-m-d H:i:s', strtotime($from . ' UTC') - $len);
        $card = fn (callable $f) => ['now' => $f($from, $to), 'prev' => $f($pf, $from)];
        return [
            'captures' => $card([self::class, 'captures']), 'refunds' => $card([self::class, 'refunds']), 'net' => $card([self::class, 'netReceipts']),
            'paid_orders' => $card([self::class, 'paidOrders']), 'aov' => $card([self::class, 'paidAov']), 'cod' => self::cod($from, $to),
            'pending_dispatch' => self::pendingDispatch(), 'low_stock' => self::lowStock(), 'exceptions' => self::deliveryExceptions(), 'open_leads' => self::openLeads(),
            'cohort' => self::deliveryCohort($from, $to), 'range' => [$from, $to, $pf],
        ];
    }

    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days', 'month' => 'This month', 'lastmonth' => 'Last month', 'fy' => 'This financial year', 'custom' => 'Custom'];

    /** Resolve "today|7d|30d|custom" into a UTC range using Indian business days (IST). */
    public static function range(string $preset, string $f = '', string $t = ''): array
    {
        $ist = new \DateTimeZone('Asia/Kolkata'); $utc = new \DateTimeZone('UTC');
        $today = new \DateTimeImmutable('today', $ist);
        $m1 = $today->modify('first day of this month');
        [$a, $b] = match ($preset) {
            'yesterday' => [$today->modify('-1 day'), $today],
            '90d' => [$today->modify('-89 days'), $today->modify('+1 day')],
            'month' => [$m1, $today->modify('+1 day')],
            'lastmonth' => [$m1->modify('-1 month'), $m1],
            'fy' => [new \DateTimeImmutable(((int) $today->format('n') >= 4 ? $today->format('Y') : (int) $today->format('Y') - 1) . '-04-01', $ist), $today->modify('+1 day')],
            '7d' => [$today->modify('-6 days'), $today->modify('+1 day')],
            '30d' => [$today->modify('-29 days'), $today->modify('+1 day')],
            'custom' => [new \DateTimeImmutable(preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? $f : 'today', $ist), (new \DateTimeImmutable(preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) ? $t : 'today', $ist))->modify('+1 day')],
            default => [$today, $today->modify('+1 day')],
        };
        if ($b <= $a) $b = $a->modify('+1 day');
        return [$a->setTimezone($utc)->format('Y-m-d H:i:s'), $b->setTimezone($utc)->format('Y-m-d H:i:s')];
    }
}
