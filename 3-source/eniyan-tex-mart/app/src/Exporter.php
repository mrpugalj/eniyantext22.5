<?php
declare(strict_types=1);
namespace App;

/* Every downloadable list: fixed columns with a plain meaning, rows streamed to a private file, personal columns masked unless the person may see them.
   Money is written in rupees with two decimals. Phone numbers, PIN codes and barcodes stay text. */
final class Exporter
{
    public const SETS = [
        'orders' => ['Orders', 'finance.view'], 'lines' => ['Purchase lines', 'finance.view'], 'products' => ['Product totals', 'reports.view'], 'stock' => ['Stock', 'inventory.view'], 'movements' => ['Stock movements', 'inventory.view'],
        'money' => ['Payments and refunds', 'finance.view'], 'shipments' => ['Shipments', 'shipping.view'], 'customers' => ['Customer summary', 'customers.view'], 'consent' => ['Marketing consent', 'customers.view'], 'enquiries' => ['Enquiries', 'leads.manage'], 'exceptions' => ['Finance exceptions', 'finance.view'],
    ];
    /** set => column => [meaning, personal?] */
    public const COLS = [
        'orders' => ['order' => ['Order number', 0], 'placed_ist' => ['When it was placed, Indian time', 0], 'confirmed_ist' => ['First payment, or COD order placed', 0], 'customer_ref' => ['Stable customer reference', 0], 'name' => ['Name on the order', 1], 'email' => ['Email', 1], 'phone' => ['Mobile number (text)', 1], 'city' => ['Delivery town', 0], 'state' => ['Delivery state', 0], 'pin' => ['PIN code (text)', 0], 'method' => ['prepaid or cod', 0], 'status' => ['Order status', 0], 'payment_status' => ['Payment status', 0],
            'items' => ['Goods after offers', 0], 'coupon_discount' => ['Coupon reduction', 0], 'delivery' => ['Delivery charged', 0], 'cod_fee' => ['COD fee charged', 0], 'gst_included' => ['GST inside the total', 0], 'total' => ['Order total', 0], 'refunded' => ['Refunds completed', 0], 'freight_estimate' => ['Freight quoted at checkout', 0], 'shop_paid_delivery' => ['Part of the freight the shop planned to pay', 0], 'freight_billed' => ['Freight billed by couriers; empty = no bill yet', 0], 'invoice' => ['Invoice number', 0]],
        'lines' => ['customer_ref' => ['Stable customer reference', 0], 'order' => ['Order number', 0], 'date_ist' => ['Confirmation date, Indian time', 0], 'sku' => ['SKU', 0], 'product' => ['Product name when sold', 0], 'variant' => ['Size / colour', 0], 'qty_ordered' => ['Pieces ordered', 0], 'qty_cancelled' => ['Pieces cancelled or returned to us undelivered', 0], 'qty_delivered' => ['Pieces delivered', 0], 'qty_returned' => ['Pieces returned and inspected', 0],
            'unit_price' => ['Price of one piece after offers, before coupon', 0], 'coupon_discount' => ['Coupon share of this line', 0], 'gst_included' => ['GST inside the line total', 0], 'line_total' => ['Paid or due for the line', 0], 'refund' => ['Value of returned pieces already refunded', 0], 'net' => ['Line total − cancelled − returned pieces', 0], 'status' => ['Order status', 0]],
        'products' => ['code' => ['Product code', 0], 'product' => ['Name', 0], 'category' => ['Category', 0], 'state' => ['draft, enquiry, scheduled, published or archived', 0], 'units_ordered' => ['Pieces ordered, all time', 0], 'units_cancelled' => ['Pieces cancelled', 0], 'units_delivered' => ['Pieces delivered', 0], 'units_returned' => ['Pieces returned', 0], 'units_net' => ['Ordered − cancelled − returned', 0], 'buyers' => ['Different buyers', 0], 'discounts' => ['Offers + coupons', 0], 'realized' => ['Net value of delivered pieces, GST included', 0], 'last_sale_ist' => ['Last confirmed order', 0]],
        'stock' => ['sku' => ['SKU', 0], 'barcode' => ['Internal barcode (text)', 0], 'product' => ['Product', 0], 'variant' => ['Size / colour', 0], 'on_hand' => ['On the shelf', 0], 'reserved' => ['Held for unpaid checkouts', 0], 'available' => ['On hand − reserved', 0], 'incoming' => ['Ordered from suppliers', 0], 'low_at' => ['Low-stock warning at', 0], 'sold' => ['Pieces sold', 0], 'returned' => ['Pieces that came back', 0], 'damaged' => ['Damaged', 0], 'price' => ['Regular price', 0]],
        'movements' => ['when_ist' => ['Indian time', 0], 'sku' => ['SKU', 0], 'kind' => ['Type of movement', 0], 'shelf_change' => ['Change on the shelf', 0], 'held_change' => ['Change in holds', 0], 'shelf_after' => ['On the shelf afterwards', 0], 'reason' => ['Reason', 0], 'reference' => ['Order, return or staff', 0], 'by' => ['Staff name or system', 0]],
        'money' => ['type' => ['payment, refund, cod_collected', 0], 'when_ist' => ['Indian time', 0], 'order' => ['Order number', 0], 'amount' => ['Amount; refunds are negative', 0], 'status' => ['Status', 0], 'channel' => ['Gateway, bank, UPI, cash or courier', 0], 'reference' => ['Gateway or bank reference', 0], 'fee' => ['Gateway fee, when settled', 0], 'fee_gst' => ['GST on the fee', 0], 'settlement' => ['Settlement id', 0], 'bank_reference' => ['UTR', 0]],
        'shipments' => ['order' => ['Order number', 0], 'parcel' => ['Parcel number', 0], 'kind' => ['forward or reverse', 0], 'status' => ['Status', 0], 'courier' => ['Courier', 0], 'awb' => ['Tracking number (text)', 0], 'pin' => ['Destination PIN (text)', 0], 'planned_g' => ['Weight agreed at checkout', 0], 'measured_g' => ['Weight measured when packed', 0], 'billed_g' => ['Weight billed', 0], 'size_mm' => ['Outer size', 0], 'freight_estimate' => ['Quoted freight', 0], 'freight_booked' => ['Price when the AWB was made', 0], 'freight_billed' => ['Billed freight', 0], 'cod_amount' => ['Amount to collect', 0], 'cod_remitted' => ['Amount received', 0], 'cod_utr' => ['Bank reference', 0], 'delivered_ist' => ['Delivery time', 0]],
        'customers' => ['customer_ref' => ['Stable customer reference', 0], 'type' => ['account or guest', 0], 'email_checked' => ['yes when the mailbox was confirmed', 0], 'name' => ['Name', 1], 'email' => ['Email', 1], 'phone' => ['Mobile (text, not verified)', 1], 'first_order_ist' => ['First confirmed order', 0], 'last_order_ist' => ['Last confirmed order', 0], 'orders' => ['Confirmed orders', 0], 'spend_net' => ['Net merchandise value', 0], 'favourite' => ['Product bought most (pieces)', 0], 'returns' => ['Return requests', 0], 'offers' => ['Marketing permission by email', 0]],
        'consent' => ['channel' => ['email or whatsapp', 0], 'address' => ['Address', 1], 'status' => ['pending, active or withdrawn', 0], 'source' => ['Where it was given', 0], 'asked_ist' => ['First asked', 0], 'confirmed_ist' => ['Confirmed', 0], 'withdrawn_ist' => ['Withdrawn', 0]],
        'enquiries' => ['reference' => ['Reference', 0], 'received_ist' => ['Received', 0], 'type' => ['Type', 0], 'name' => ['Name', 1], 'phone' => ['Mobile (text)', 1], 'email' => ['Email', 1], 'subject' => ['Subject', 0], 'category' => ['Category', 0], 'quantity' => ['Quantity', 0], 'status' => ['Status', 0], 'priority' => ['Priority', 0], 'owner' => ['Assigned to', 0]],
        'exceptions' => ['found_ist' => ['Found', 0], 'kind' => ['What does not match', 0], 'reference' => ['Payment, AWB or parcel', 0], 'expected' => ['Expected', 0], 'actual' => ['Actual', 0], 'difference' => ['Actual − expected', 0], 'detail' => ['Detail', 0], 'status' => ['open or resolved', 0], 'resolution' => ['How it was settled', 0]],
    ];

    public static function ref(?int $id): string { return $id ? 'C' . str_pad((string) $id, 6, '0', STR_PAD_LEFT) : ''; }
    private static function rs(mixed $p): string { return $p === null ? '' : (((int) $p < 0 ? '-' : '') . Money::plain(abs((int) $p))); }
    private static function ist(?string $t): string { return $t ? gmdate('Y-m-d H:i', strtotime($t . ' UTC') + 19800) : ''; }

    /** Rows of a set, read in pages so a large shop does not run out of memory. @return \Generator<array<string,mixed>> */
    public static function rows(string $set, string $from, string $to): \Generator
    {
        $page = function (string $sql, array $a, string $key) { for ($last = 0; ;) { $r = Db::all("$sql AND $key > ? ORDER BY $key LIMIT 500", [...$a, $last]); foreach ($r as $x) { $last = (int) $x['_k']; yield $x; } if (count($r) < 500) return; } };
        $conf = "o.kind='sale' AND o.confirmed_at >= ? AND o.confirmed_at < ?";
        switch ($set) {
            case 'orders':
                foreach ($page("SELECT o.id _k, o.*, i.number inv, f.billed FROM orders o LEFT JOIN invoices i ON i.order_id=o.id LEFT JOIN (SELECT order_id, SUM(freight_billed_paise) billed FROM shipments WHERE kind='forward' GROUP BY order_id) f ON f.order_id=o.id WHERE $conf", [$from, $to], 'o.id') as $o)
                    yield ['order' => $o['number'], 'placed_ist' => self::ist($o['placed_at']), 'confirmed_ist' => self::ist($o['confirmed_at']), 'customer_ref' => self::ref((int) $o['customer_id']), 'name' => $o['name'], 'email' => $o['email'], 'phone' => $o['phone'], 'city' => $o['ship_city'], 'state' => $o['ship_state'], 'pin' => $o['ship_pin'], 'method' => $o['payment_method'], 'status' => $o['status'], 'payment_status' => $o['payment_status'],
                        'items' => self::rs($o['subtotal_paise']), 'coupon_discount' => self::rs($o['discount_paise']), 'delivery' => self::rs($o['shipping_paise']), 'cod_fee' => self::rs($o['cod_fee_paise']), 'gst_included' => self::rs($o['tax_paise']), 'total' => self::rs($o['total_paise']), 'refunded' => self::rs($o['refunded_paise']), 'freight_estimate' => self::rs($o['freight_est_paise']), 'shop_paid_delivery' => self::rs($o['subsidy_paise']), 'freight_billed' => self::rs($o['billed']), 'invoice' => $o['inv']];
                return;
            case 'lines': case 'history':
                $w = $set === 'history' ? 'o.kind=\'sale\' AND o.confirmed_at IS NOT NULL AND o.customer_id=? AND (o.placed_signed_in=1 OR ?=1)' : $conf;
                foreach ($page("SELECT oi.id _k, oi.*, o.number, o.customer_id, o.confirmed_at, o.status ostatus, COALESCE(d.n,0) delivered, COALESCE(r.v,0) refunded FROM order_items oi JOIN orders o ON o.id=oi.order_id
                        LEFT JOIN (SELECT si.order_item_id, SUM(si.qty) n FROM shipment_items si JOIN shipments s ON s.id=si.shipment_id AND s.kind='forward' AND s.status='delivered' GROUP BY si.order_item_id) d ON d.order_item_id=oi.id
                        LEFT JOIN (SELECT ri.order_item_id, SUM(ri.value_paise) v FROM return_items ri JOIN return_requests q ON q.id=ri.return_id JOIN refunds f ON f.id=q.refund_id AND f.status='processed' GROUP BY ri.order_item_id) r ON r.order_item_id=oi.id WHERE $w", [$from, $to], 'oi.id') as $l) {
                    $gone = (int) $l['cancelled_qty'] + (int) $l['returned_qty'];
                    yield ['customer_ref' => self::ref((int) $l['customer_id']), 'order' => $l['number'], 'date_ist' => self::ist($l['confirmed_at']), 'sku' => $l['sku'], 'product' => $l['name'], 'variant' => json_decode($l['snapshot'], true)['variant'] ?? '', 'qty_ordered' => $l['qty'], 'qty_cancelled' => $l['cancelled_qty'], 'qty_delivered' => $l['delivered'], 'qty_returned' => $l['returned_qty'],
                        'unit_price' => self::rs($l['unit_price_paise']), 'coupon_discount' => self::rs($l['discount_paise']), 'gst_included' => self::rs($l['tax_paise']), 'line_total' => self::rs($l['line_total_paise']), 'refund' => self::rs($l['refunded']), 'net' => self::rs((int) $l['line_total_paise'] - Orders::piecesValue($l, 0, $gone)), 'status' => $l['ostatus']];
                }
                return;
            case 'products':
                $s = Sales::products();
                foreach ($page('SELECT p.id _k, p.*, c.name cat FROM products p JOIN categories c ON c.id=p.category_id WHERE 1=1', [], 'p.id') as $p) { $x = $s[$p['id']] ?? null; yield ['code' => $p['code'], 'product' => $p['name'], 'category' => $p['cat'], 'state' => Catalog::state($p), 'units_ordered' => $x['ordered'] ?? 0, 'units_cancelled' => $x['cancelled'] ?? 0, 'units_delivered' => $x['delivered'] ?? 0, 'units_returned' => $x['returned'] ?? 0, 'units_net' => $x['net'] ?? 0, 'buyers' => $x['buyers'] ?? 0, 'discounts' => self::rs($x['discounts'] ?? 0), 'realized' => self::rs($x['realized'] ?? 0), 'last_sale_ist' => self::ist($x['last_sale'] ?? null)]; }
                return;
            case 'stock':
                foreach ($page('SELECT v.id _k, v.*, p.name, i.* FROM variants v JOIN products p ON p.id=v.product_id JOIN inventory i ON i.variant_id=v.id WHERE 1=1', [], 'v.id') as $v) yield ['sku' => $v['sku'], 'barcode' => $v['barcode'], 'product' => $v['name'], 'variant' => Cart::variantLabel($v), 'on_hand' => $v['on_hand'], 'reserved' => $v['reserved'], 'available' => (int) $v['on_hand'] - (int) $v['reserved'], 'incoming' => $v['incoming'], 'low_at' => $v['low_stock_threshold'], 'sold' => $v['sold'], 'returned' => $v['returned'], 'damaged' => $v['damaged'], 'price' => self::rs($v['price_paise'])];
                return;
            case 'movements':
                foreach ($page('SELECT m.id _k, m.*, v.sku, s.name staff FROM inventory_movements m JOIN variants v ON v.id=m.variant_id LEFT JOIN staff_users s ON s.id=m.staff_id WHERE m.created_at >= ? AND m.created_at < ?', [$from, $to], 'm.id') as $m) yield ['when_ist' => self::ist(substr($m['created_at'], 0, 19)), 'sku' => $m['sku'], 'kind' => $m['kind'], 'shelf_change' => $m['on_hand_delta'], 'held_change' => $m['reserved_delta'], 'shelf_after' => $m['on_hand_after'], 'reason' => $m['reason'], 'reference' => trim($m['ref_type'] . ' ' . $m['ref_id']), 'by' => $m['staff'] ?? 'system'];
                return;
            case 'money':
                foreach ($page('SELECT p.id _k, p.*, o.number, s.fee_paise fee, s.tax_paise ftax, s.provider_settlement_id sid, s.utr FROM payments p JOIN orders o ON o.id=p.order_id LEFT JOIN (SELECT provider_payment_id, SUM(fee_paise) fee_paise, SUM(tax_paise) tax_paise, MIN(provider_settlement_id) provider_settlement_id, MIN(utr) utr FROM settlements GROUP BY provider_payment_id) s ON s.provider_payment_id=p.provider_payment_id WHERE p.status=\'captured\' AND p.captured_at >= ? AND p.captured_at < ?', [$from, $to], 'p.id') as $p) yield ['type' => 'payment', 'when_ist' => self::ist($p['captured_at']), 'order' => $p['number'], 'amount' => self::rs($p['amount_paise']), 'status' => $p['status'], 'channel' => $p['provider'], 'reference' => $p['provider_payment_id'], 'fee' => self::rs($p['fee']), 'fee_gst' => self::rs($p['ftax']), 'settlement' => $p['sid'], 'bank_reference' => $p['utr']];
                foreach ($page("SELECT r.id _k, r.*, o.number FROM refunds r JOIN orders o ON o.id=r.order_id WHERE r.status='processed' AND r.processed_at >= ? AND r.processed_at < ?", [$from, $to], 'r.id') as $r) yield ['type' => 'refund', 'when_ist' => self::ist($r['processed_at']), 'order' => $r['number'], 'amount' => self::rs(-(int) $r['amount_paise']), 'status' => $r['status'], 'channel' => $r['channel'], 'reference' => $r['provider_refund_id'] ?? $r['reference']];
                foreach ($page('SELECT s.id _k, s.*, o.number FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.cod_collected_at >= ? AND s.cod_collected_at < ? AND s.cod_amount_paise > 0', [$from, $to], 's.id') as $s) yield ['type' => 'cod_collected', 'when_ist' => self::ist($s['cod_collected_at']), 'order' => $s['number'], 'amount' => self::rs($s['cod_amount_paise']), 'status' => $s['cod_disputed'] ? 'disputed' : ($s['cod_remitted_at'] ? 'remitted' : 'with courier'), 'channel' => $s['courier'], 'reference' => $s['awb'], 'bank_reference' => $s['cod_utr']];
                return;
            case 'shipments':
                foreach ($page('SELECT s.id _k, s.*, o.number, o.ship_pin FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.created_at >= ? AND s.created_at < ?', [$from, $to], 's.id') as $s) yield ['order' => $s['number'], 'parcel' => $s['parcel_no'], 'kind' => $s['kind'], 'status' => $s['status'], 'courier' => $s['courier'], 'awb' => $s['awb'], 'pin' => $s['ship_pin'], 'planned_g' => $s['weight_g'], 'measured_g' => $s['measured_weight_g'], 'billed_g' => $s['billed_weight_g'], 'size_mm' => "{$s['length_mm']}x{$s['width_mm']}x{$s['height_mm']}", 'freight_estimate' => self::rs($s['freight_est_paise']), 'freight_booked' => self::rs($s['rate_paise']), 'freight_billed' => self::rs($s['freight_billed_paise']), 'cod_amount' => self::rs($s['cod_amount_paise']), 'cod_remitted' => self::rs($s['cod_remitted_paise']), 'cod_utr' => $s['cod_utr'], 'delivered_ist' => self::ist($s['delivered_at'])];
                return;
            case 'customers':
                $fav = []; foreach (Db::all("SELECT o.customer_id, oi.name, SUM(oi.qty-oi.cancelled_qty-oi.returned_qty) n FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.kind='sale' AND o.confirmed_at IS NOT NULL GROUP BY o.customer_id, oi.name ORDER BY n DESC, oi.name") as $f) $fav[$f['customer_id']] ??= $f['name'] . ' (' . $f['n'] . ')';
                foreach ($page('SELECT c.id _k, c.*, a.n, a.f, a.l, b.net, r.rn, u.status sub FROM customers c LEFT JOIN ' . self::CUST . ' LEFT JOIN (SELECT o.customer_id, COUNT(*) rn FROM return_requests q JOIN orders o ON o.id=q.order_id GROUP BY o.customer_id) r ON r.customer_id=c.id LEFT JOIN subscriptions u ON u.channel=\'email\' AND u.address=c.email WHERE 1=1', [], 'c.id') as $c) yield ['customer_ref' => self::ref((int) $c['id']), 'type' => $c['password_hash'] ? 'account' : 'guest', 'email_checked' => $c['email_verified_at'] ? 'yes' : 'no', 'name' => $c['name'], 'email' => $c['email'], 'phone' => $c['phone'], 'first_order_ist' => self::ist($c['f']), 'last_order_ist' => self::ist($c['l']), 'orders' => (int) $c['n'], 'spend_net' => self::rs($c['net'] ?? 0), 'favourite' => $fav[$c['id']] ?? '', 'returns' => (int) $c['rn'], 'offers' => $c['sub'] ?? 'never asked'];
                return;
            case 'consent':
                foreach ($page('SELECT s.id _k, s.* FROM subscriptions s WHERE 1=1', [], 's.id') as $s) yield ['channel' => $s['channel'], 'address' => $s['address'], 'status' => $s['status'], 'source' => $s['source'], 'asked_ist' => self::ist($s['created_at']), 'confirmed_ist' => self::ist($s['confirmed_at']), 'withdrawn_ist' => self::ist($s['withdrawn_at'])];
                return;
            case 'enquiries':
                foreach ($page('SELECT e.id _k, e.*, s.name staff FROM enquiries e LEFT JOIN staff_users s ON s.id=e.assignee_id WHERE e.created_at >= ? AND e.created_at < ?', [$from, $to], 'e.id') as $e) yield ['reference' => $e['public_id'] ?? $e['id'], 'received_ist' => self::ist($e['created_at']), 'type' => $e['kind'], 'name' => $e['name'], 'phone' => $e['phone'], 'email' => $e['email'], 'subject' => $e['subject'], 'category' => $e['category'], 'quantity' => $e['quantity'], 'status' => $e['status'], 'priority' => $e['priority'], 'owner' => $e['staff']];
                return;
            case 'exceptions':
                foreach ($page('SELECT m.id _k, m.* FROM recon_mismatches m WHERE m.created_at >= ? AND m.created_at < ?', [$from, $to], 'm.id') as $m) yield ['found_ist' => self::ist($m['created_at']), 'kind' => $m['kind'], 'reference' => $m['ref'], 'expected' => self::rs($m['expected_paise']), 'actual' => self::rs($m['actual_paise']), 'difference' => $m['expected_paise'] === null || $m['actual_paise'] === null ? '' : self::rs((int) $m['actual_paise'] - (int) $m['expected_paise']), 'detail' => $m['detail'], 'status' => $m['status'], 'resolution' => $m['resolution_note']];
        }
    }

    /** Per-customer sums, each aggregated before joining so nothing is counted twice. */
    public const CUST = "(SELECT customer_id, COUNT(*) n, MIN(confirmed_at) f, MAX(confirmed_at) l FROM orders WHERE kind='sale' AND confirmed_at IS NOT NULL GROUP BY customer_id) a ON a.customer_id=c.id
        LEFT JOIN (SELECT o.customer_id, SUM(oi.line_total_paise-((oi.line_total_paise*(oi.cancelled_qty+oi.returned_qty)) DIV oi.qty)) net FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.kind='sale' AND o.confirmed_at IS NOT NULL GROUP BY o.customer_id) b ON b.customer_id=c.id";

    /** Write the file and return its one-time link. @param string[] $cols */
    public static function make(string $set, array $cols, string $from, string $to, string $fmt, bool $reveal, string $reason, array $staff): array
    {
        $all = self::COLS[$set]; $cols = array_values(array_intersect(array_keys($all), $cols)) ?: array_keys($all);
        $rows = (function () use ($set, $cols, $from, $to, $reveal, $all) {
            foreach (self::rows($set, $from, $to) as $r) { $o = []; foreach ($cols as $c) { $v = $r[$c] ?? ''; if ($all[$c][1] && !$reveal && $v !== '' && $v !== null) $v = self::mask($c, (string) $v); $o[] = $v; } yield $o; }
        })();
        return Csv::exportStream($set, $cols, $rows, $staff, $fmt, $reason . ($reveal ? ' [personal details included]' : ''));
    }

    private static function mask(string $c, string $v): string { return match (true) { str_contains($v, '@') => Security::maskEmail($v), $c === 'phone' || preg_match('/^\d{8,}$/', $v) => Security::maskPhone($v), default => mb_substr($v, 0, 1) . '***' }; }

    /** A customer's own purchases. $verified = may also see guest orders that share the confirmed email. */
    public static function customerHistory(int $customerId, bool $verified): string
    {
        $cols = array_values(array_diff(array_keys(self::COLS['lines']), ['customer_ref'])); $t = implode("\t", $cols) . "\r\n";
        foreach (self::rows('history', (string) $customerId, $verified ? '1' : '0') as $r) $t .= implode("\t", array_map(fn ($c) => Csv::tsv($r[$c] ?? ''), $cols)) . "\r\n";
        return "\xEF\xBB\xBF" . $t;
    }
}
