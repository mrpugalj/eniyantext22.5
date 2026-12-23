<?php
declare(strict_types=1);
namespace App;

/* Business figures. One definition each, used by the dashboard, reports, exports and tests. Ranges are [from, to) in UTC, built from Indian days.
   A sale is counted on orders.confirmed_at: the first captured payment (online) or the moment a COD order was placed. Replacement orders are never sales. */
final class Sales
{
    public const DEFS = [
        'gmv' => ['Gross merchandise value', 'Regular price × pieces ordered, GST included, of orders confirmed in the period. Before every reduction, cancellation and return.'],
        'discounts' => ['Discounts', 'Offer reductions + coupons on the same orders.'],
        'taken_back' => ['Cancelled and returned goods', 'What was paid (or due) for pieces of these orders that were cancelled, came back undelivered or passed a return inspection, whenever that happened.'],
        'net_sales' => ['Net merchandise sales', 'Gross value − discounts − cancelled and returned goods. GST included. This is not profit.'],
        'tax' => ['GST in net sales', 'GST contained in the net pieces, from the rate stored on each order line. Rounded per line to the paisa.'],
        'shipping' => ['Delivery charged to customers', 'Delivery charges on confirmed orders that were not cancelled. GST included.'],
        'cod_fees' => ['COD fees charged', 'COD fees on confirmed orders that were not cancelled.'],
        'subsidy' => ['Delivery paid by the shop (planned)', 'Freight quoted at checkout − delivery charged, on orders that were not cancelled.'],
        'courier' => ['Courier cost', 'Billed freight from imported courier bills. Parcels without a bill are counted separately and never guessed.'],
        'captured' => ['Online payments captured', 'By capture date, before gateway fees.'],
        'cod_collected' => ['COD collected by couriers', 'By delivery date. Not yet in the bank.'],
        'cod_remitted' => ['COD received in the bank', 'By remittance date.'],
        'refunds' => ['Refunds paid', 'By the date the gateway or staff completed them, whatever period the order is from.'],
        'pending_settlement' => ['Waiting for settlement', 'All captured payments that are in no imported settlement yet, today.'],
        'orders' => ['Confirmed orders', 'Paid online, or COD orders placed. Unpaid and expired checkouts are excluded.'],
        'aov' => ['Average order value', 'Order totals (goods after discounts + delivery + COD fee) ÷ confirmed orders.'],
        'units' => ['Pieces sold (net)', 'Pieces ordered − cancelled − undelivered − returned.'],
        'buyers' => ['Different buyers', 'Different email addresses on confirmed orders. Guests are counted by the email they typed.'],
        'repeat' => ['Repeat buyers', 'Buyers of this period with two or more confirmed orders up to its end.'],
        'cancel_rate' => ['Cancellation rate', 'Cancelled ÷ confirmed orders of the period.'],
        'delivery_rate' => ['Delivery rate', 'Delivered ÷ finished parcels (delivered or returned to us) of the period’s orders. Parcels still moving are left out.'],
        'rto_rate' => ['RTO rate', 'Returned to origin ÷ finished parcels.'],
        'return_rate' => ['Return rate', 'Delivered orders with an inspected return ÷ delivered orders of the period.'],
        'margin' => ['Margin on known costs', 'Net sales without GST − cost, only for lines that had a cost price when sold. Shown with its coverage.'],
    ];

    /** Restrict to confirmed sales in the range. */
    private const W = "o.kind='sale' AND o.confirmed_at >= ? AND o.confirmed_at < ?";
    /** Pieces that stayed sold / their value, exact per line (same rounding as cancellations and refunds). */
    public const KEPT = '(oi.qty - oi.cancelled_qty - oi.returned_qty)';
    public const BACK = '((oi.line_total_paise * (oi.cancelled_qty + oi.returned_qty)) DIV oi.qty)';

    /** @param string $extra extra SQL on o/oi (already safe) */
    public static function summary(string $from, string $to): array
    {
        $o = Db::one("SELECT COUNT(*) orders, COALESCE(SUM(total_paise),0) total, COALESCE(SUM(IF(status='cancelled',0,shipping_paise)),0) shipping, COALESCE(SUM(IF(status='cancelled',0,cod_fee_paise)),0) cod_fees, COALESCE(SUM(IF(status='cancelled',0,subsidy_paise)),0) subsidy,
            COALESCE(SUM(status='cancelled'),0) cancelled, COALESCE(SUM(status IN ('delivered','closed')),0) delivered, COUNT(DISTINCT email) buyers FROM orders o WHERE " . self::W, [$from, $to]);
        $l = Db::one('SELECT COALESCE(SUM(COALESCE(oi.list_price_paise, oi.unit_price_paise)*oi.qty),0) gmv, COALESCE(SUM(oi.promo_paise+oi.discount_paise),0) discounts, COALESCE(SUM(' . self::BACK . '),0) back, COALESCE(SUM(' . self::KEPT . '),0) units,
            COALESCE(SUM((oi.tax_paise*' . self::KEPT . ') DIV oi.qty),0) tax, COALESCE(SUM(IF(oi.cost_paise IS NULL,0,oi.line_total_paise-' . self::BACK . '-(oi.tax_paise*' . self::KEPT . ') DIV oi.qty-oi.cost_paise*' . self::KEPT . ')),0) margin, SUM(oi.cost_paise IS NOT NULL) costed, COUNT(*) nlines
            FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE ' . self::W, [$from, $to]);
        $s = Db::one("SELECT SUM(s.status='delivered') d, SUM(s.status IN ('rto_initiated','rto_delivered')) r, COUNT(s.freight_billed_paise) billed_n, COALESCE(SUM(s.freight_billed_paise),0) billed, SUM(s.awb IS NOT NULL) booked FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.kind='forward' AND s.status<>'cancelled' AND " . self::W, [$from, $to]);
        $ret = (int) Db::val("SELECT COUNT(DISTINCT r.order_id) FROM return_requests r JOIN orders o ON o.id=r.order_id WHERE r.status IN ('inspected','refunded','closed') AND EXISTS (SELECT 1 FROM return_items ri WHERE ri.return_id=r.id AND ri.outcome<>'pending') AND " . self::W, [$from, $to]);
        $rep = (int) Db::val('SELECT COUNT(*) FROM (SELECT o.email FROM orders o WHERE ' . self::W . ' GROUP BY o.email) b WHERE (SELECT COUNT(*) FROM orders x WHERE x.email=b.email AND x.kind=\'sale\' AND x.confirmed_at < ?) >= 2', [$from, $to, $to]);
        $n = (int) $o['orders']; $fin = (int) $s['d'] + (int) $s['r']; $pct = fn (int $a, int $b) => $b ? round(100 * $a / $b, 1) : null;
        return ['gmv' => (int) $l['gmv'], 'discounts' => (int) $l['discounts'], 'taken_back' => (int) $l['back'], 'net_sales' => (int) $l['gmv'] - (int) $l['discounts'] - (int) $l['back'], 'tax' => (int) $l['tax'], 'shipping' => (int) $o['shipping'], 'cod_fees' => (int) $o['cod_fees'], 'subsidy' => (int) $o['subsidy'],
            'courier' => (int) $s['billed_n'] ? (int) $s['billed'] : null, 'courier_n' => [(int) $s['billed_n'], (int) $s['booked']], 'captured' => Metrics::captures($from, $to), 'refunds' => Metrics::refunds($from, $to),
            'cod_collected' => (int) Db::val('SELECT COALESCE(SUM(cod_amount_paise),0) FROM shipments WHERE cod_collected_at >= ? AND cod_collected_at < ?', [$from, $to]), 'cod_remitted' => (int) Db::val('SELECT COALESCE(SUM(COALESCE(cod_remitted_paise, cod_amount_paise)),0) FROM shipments WHERE cod_remitted_at >= ? AND cod_remitted_at < ?', [$from, $to]),
            'pending_settlement' => (int) Db::val("SELECT COALESCE(SUM(p.amount_paise),0) FROM payments p WHERE p.status='captured' AND NOT EXISTS (SELECT 1 FROM settlements s WHERE s.provider_payment_id=p.provider_payment_id)"),
            'orders' => $n, 'aov' => $n ? intdiv((int) $o['total'], $n) : null, 'units' => (int) $l['units'], 'buyers' => (int) $o['buyers'], 'repeat' => $rep,
            'cancel_rate' => $pct((int) $o['cancelled'], $n), 'cancel_n' => [(int) $o['cancelled'], $n], 'delivery_rate' => $pct((int) $s['d'], $fin), 'delivery_n' => [(int) $s['d'], $fin], 'rto_rate' => $pct((int) $s['r'], $fin), 'rto_n' => [(int) $s['r'], $fin], 'return_rate' => $pct($ret, (int) $o['delivered']), 'return_n' => [$ret, (int) $o['delivered']],
            'margin' => (int) $l['costed'] ? (int) $l['margin'] : null, 'margin_n' => [(int) $l['costed'], (int) $l['nlines']]];
    }

    /** One row per Indian day, including days without sales. */
    public static function daily(string $from, string $to): array
    {
        $day = fn (string $c) => "DATE($c + INTERVAL 330 MINUTE)"; // UTC → IST
        $n = array_column(Db::all("SELECT {$day('o.confirmed_at')} d, COUNT(*) n FROM orders o WHERE " . self::W . ' GROUP BY d', [$from, $to]), 'n', 'd');
        $v = array_column(Db::all("SELECT {$day('o.confirmed_at')} d, SUM(oi.line_total_paise-" . self::BACK . ') v FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE ' . self::W . ' GROUP BY d', [$from, $to]), 'v', 'd');
        $out = []; $t = strtotime($from . ' UTC') + 19800; $end = strtotime($to . ' UTC') + 19800;
        for (; $t < $end; $t += 86400) { $d = gmdate('Y-m-d', $t); $out[] = ['d' => $d, 'orders' => (int) ($n[$d] ?? 0), 'net' => (int) ($v[$d] ?? 0)]; }
        return $out;
    }

    /** Net sales split by one thing. @return array<int,array{k:string,units:int,net:int,orders:int}> */
    public static function by(string $what, string $from, string $to, int $limit = 10): array
    {
        [$k, $join] = match ($what) {
            'category' => ['c.name', 'LEFT JOIN products p ON p.id=oi.product_id LEFT JOIN categories c ON c.id=p.category_id'],
            'state' => ['o.ship_state', ''], 'city' => ["CONCAT(o.ship_city, ', ', o.ship_state)", ''],
            'method' => ["IF(o.payment_method='cod','Cash on delivery','Online')", ''], default => ["CONCAT(oi.sku, ' · ', oi.name)", ''] };
        return Db::all("SELECT COALESCE($k,'(none)') k, SUM(" . self::KEPT . ') units, SUM(oi.line_total_paise-' . self::BACK . ") net, COUNT(DISTINCT o.id) orders FROM order_items oi JOIN orders o ON o.id=oi.order_id $join WHERE " . self::W . ' GROUP BY k ORDER BY net DESC, k LIMIT ' . $limit, [$from, $to]);
    }

    /** Lifetime figures per product, including products that never sold. */
    public static function products(): array
    {
        return array_column(Db::all('SELECT oi.product_id, SUM(oi.qty) ordered, SUM(oi.cancelled_qty) cancelled, SUM(oi.returned_qty) returned, SUM(' . self::KEPT . ") net, SUM(IF(o.status IN ('delivered','closed'), oi.qty-oi.cancelled_qty, 0)) delivered,
            SUM(IF(o.status IN ('delivered','closed'), oi.line_total_paise-" . self::BACK . ", 0)) realized, SUM(oi.promo_paise+oi.discount_paise) discounts, COUNT(DISTINCT o.email) buyers, MAX(o.confirmed_at) last_sale
            FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.kind='sale' AND o.confirmed_at IS NOT NULL AND oi.product_id IS NOT NULL GROUP BY oi.product_id"), null, 'product_id');
    }
}
