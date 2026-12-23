<?php
declare(strict_types=1);
namespace App\Shipping;

use App\{Alerts, Audit, Db, Env, Inventory, Invoices, Jobs, Money, Orders, Settings, StaffAuth};
use App\Payments\ProviderError;

/* Shipment lifecycle: book → AWB → pickup → label/manifest → tracking → delivered | NDR → RTO → inspection. One row per parcel.
   Reverse pickups for returns use the same booking code. While shipping is off, staff enter courier and AWB by hand. */
final class Shipping
{
    private static ?Courier $courier = null;

    public static function courier(): Courier
    {
        return self::$courier ?? match (Env::shippingMode()) { 'live' => new Shiprocket(), 'simulate' => new Simulator(), default => new Disabled() };
    }
    public static function useCourier(?Courier $c): void { self::$courier = $c; }
    public static function providerName(): string { return self::courier()->name(); }

    private const RANK = ['pending' => 0, 'failed' => 0, 'booked' => 1, 'awb_assigned' => 2, 'pickup_scheduled' => 3, 'in_transit' => 4, 'out_for_delivery' => 5, 'ndr' => 5, 'rto_initiated' => 7, 'rto_delivered' => 9, 'delivered' => 9, 'cancelled' => 9];

    /* ---------------- booking ---------------- */

    /** Our own reference for a parcel. It never changes, so a repeated booking can always be recognised. */
    public static function ref(array $s, int $orderNumber): string
    {
        return $s['kind'] === 'reverse' ? "ETM-R-$orderNumber-{$s['return_id']}" : 'ETM-' . $orderNumber . ((int) $s['parcel_no'] > 1 ? '-P' . $s['parcel_no'] : '');
    }

    /** Items in one parcel with their quantity and the value actually paid for them. */
    public static function items(array $s): array
    {
        $rows = $s['kind'] === 'reverse'
            ? Db::all('SELECT oi.*, oi.qty AS line_qty, ri.qty FROM return_items ri JOIN order_items oi ON oi.id=ri.order_item_id WHERE ri.return_id=? ORDER BY oi.id', [$s['return_id']])
            : Db::all('SELECT oi.*, oi.qty AS line_qty, si.qty FROM shipment_items si JOIN order_items oi ON oi.id=si.order_item_id WHERE si.shipment_id=? ORDER BY oi.id', [$s['id']]);
        foreach ($rows as &$r) $r['net_paise'] = intdiv((int) $r['line_total_paise'] * (int) $r['qty'], max(1, (int) $r['line_qty']));
        return $rows;
    }

    /** What this parcel is worth: goods + its share of delivery and COD fee. The shares of all parcels add up to the order total exactly. */
    public static function money(array $o, array $s): array
    {
        $all = Db::all("SELECT id, declared_paise FROM shipments WHERE order_id=? AND kind='forward' ORDER BY parcel_no, id", [$o['id']]);
        $w = array_map(fn ($x) => max(1, (int) $x['declared_paise']), $all); $i = (int) array_search((int) $s['id'], array_map('intval', array_column($all, 'id')), true);
        $goods = count($all) === 1 ? (int) $o['subtotal_paise'] - (int) $o['discount_paise'] : (int) $s['declared_paise'];
        return ['goods' => $goods, 'shipping' => Money::allocate((int) $o['shipping_paise'], $w)[$i] ?? 0, 'cod_fee' => Money::allocate((int) $o['cod_fee_paise'], $w)[$i] ?? 0];
    }

    public static function bookOrder(int $orderId): void { foreach (Db::all("SELECT id FROM shipments WHERE order_id=? AND kind='forward' AND provider_shipment_id IS NULL AND status IN ('pending','failed')", [$orderId]) as $s) self::book((int) $s['id']); }

    /**
     * Book one parcel exactly once. The row is claimed first; when an earlier attempt may have reached the courier (timeout, crash)
     * the courier is asked for our reference before anything is sent again.
     */
    public static function book(int $shipmentId): void
    {
        $claim = Db::tx(function () use ($shipmentId) {
            $s = Db::one('SELECT * FROM shipments WHERE id=? FOR UPDATE', [$shipmentId]) ?? throw new \DomainException('Shipment not found');
            if ($s['provider_shipment_id'] || $s['awb'] || in_array($s['status'], ['cancelled', 'delivered'], true)) return null;
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$s['order_id']]);
            if ($s['kind'] === 'forward') {
                if (!in_array($o['status'], ['paid', 'confirmed', 'packing'], true)) return null;
                if ($o['hold_reason']) throw new \DomainException('This order is on hold: ' . $o['hold_reason']);
                if ($o['cod_check'] === 'to_verify') throw new \DomainException('Confirm the cash-on-delivery order with the customer first.');
            }
            if ($s['booking_state'] === 'sending' && strtotime($s['booking_at'] . ' UTC') > time() - 300) throw new \DomainException('Another booking attempt is still running. Try again in a few minutes.');
            Db::update('shipments', ['booking_state' => 'sending', 'booking_at' => Db::now()], 'id=?', [$shipmentId]);
            return [$s, $o];
        });
        if (!$claim) return;
        [$s, $o] = $claim; $c = self::courier();
        $s['ref'] = self::ref($s, (int) $o['number']); $items = self::items($s);
        try {
            $r = $s['booking_state'] !== 'idle' ? $c->findOrder($s['ref']) : null;
            $found = $r !== null;
            if (!$r) $r = $s['kind'] === 'reverse' ? $c->createReturn($o, $items, $s) : $c->createOrder($o, $items, $s + ['money' => self::money($o, $s)]);
        } catch (ProviderError $e) {
            $unsure = $e->getCode() === 0 || $e->getCode() >= 500;
            Db::update('shipments', ['status' => 'failed', 'booking_state' => $unsure ? 'unknown' : 'idle', 'failed_step' => $s['kind'] === 'reverse' ? 'reverse_book' : 'book', 'last_error' => mb_substr($e->getMessage(), 0, 255)], 'id=?', [$shipmentId]);
            Orders::event((int) $o['id'], 'shipping_failed', 'Courier booking failed: ' . $e->getMessage());
            throw $e; // the job retries with backoff
        }
        Db::tx(function () use ($shipmentId, $r, $o, $s, $found) {
            Db::update('shipments', ['status' => 'booked', 'booking_state' => 'idle', 'provider' => self::providerName(), 'provider_order_id' => $r['order_id'], 'provider_shipment_id' => $r['shipment_id'], 'failed_step' => null, 'last_error' => null], 'id=? AND provider_shipment_id IS NULL', [$shipmentId]);
            Orders::event((int) $o['id'], $s['kind'] === 'reverse' ? 'return_booked' : 'shipping_booked', $found ? 'Courier order found from an earlier attempt' : 'Courier order created' . ($s['parcel_count'] > 1 ? " (parcel {$s['parcel_no']} of {$s['parcel_count']})" : ''));
            if ($s['kind'] === 'forward' && in_array(Db::val('SELECT status FROM orders WHERE id=?', [$o['id']]), ['paid', 'confirmed'], true)) Orders::transition((int) $o['id'], 'packing', 'system', null, 'Sent to packing');
        });
    }

    /** Shipping switched off or a local courier: staff type the courier and tracking number. */
    public static function manual(int $shipmentId, string $courier, string $awb, ?int $costPaise): void
    {
        $courier = mb_substr(trim($courier), 0, 80); $awb = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $awb));
        if ($courier === '' || strlen($awb) < 5) throw new \DomainException('Enter the courier name and its tracking number (5 or more characters).');
        if (Db::val('SELECT 1 FROM shipments WHERE awb=? AND id<>?', [$awb, $shipmentId])) throw new \DomainException('That tracking number is already on another shipment.');
        Db::tx(function () use ($shipmentId, $courier, $awb, $costPaise) {
            $s = Db::one('SELECT * FROM shipments WHERE id=? FOR UPDATE', [$shipmentId]);
            if ($s['provider_shipment_id'] || $s['awb']) throw new \DomainException('This parcel already has a courier booking.');
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$s['order_id']]);
            if ($o['hold_reason'] || $o['cod_check'] === 'to_verify') throw new \DomainException('Clear the hold or confirm the COD order first.');
            Db::update('shipments', ['provider' => 'manual', 'courier' => $courier, 'awb' => $awb, 'status' => 'awb_assigned', 'rate_paise' => $costPaise, 'failed_step' => null, 'last_error' => null], 'id=?', [$shipmentId]);
            Orders::event((int) $s['order_id'], 'awb', "Tracking $awb with $courier (entered by staff)", 'staff', StaffAuth::user()['id'] ?? null);
            if ($s['kind'] === 'forward' && in_array($o['status'], ['paid', 'confirmed'], true)) Orders::transition((int) $s['order_id'], 'packing', 'staff', StaffAuth::user()['id'] ?? null, 'Courier entered by hand');
        });
    }

    /** Before an order is cancelled: tell the courier. Refuses once a parcel is moving. */
    public static function cancelForOrder(int $orderId): void
    {
        foreach (Db::all("SELECT * FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled'", [$orderId]) as $s) {
            if (self::RANK[$s['status']] >= 4) throw new \DomainException('A parcel is already with the courier. Wait for delivery or ask the courier to return it.');
            if ($s['booking_state'] === 'sending' && strtotime($s['booking_at'] . ' UTC') > time() - 300) throw new \DomainException('A courier booking is running right now. Try again in a few minutes.');
            if ($s['provider'] !== 'manual' && ($s['provider_order_id'] || $s['booking_state'] !== 'idle')) {
                try {
                    $pid = $s['provider_order_id'] ?: (self::courier()->findOrder(self::ref($s, (int) Db::val('SELECT number FROM orders WHERE id=?', [$orderId])))['order_id'] ?? null);
                    if ($pid) self::courier()->cancelOrder($pid);
                } catch (ProviderError $e) { throw new \DomainException('The courier booking could not be cancelled: ' . $e->getMessage()); }
            }
            Db::update('shipments', ['status' => 'cancelled', 'booking_state' => 'idle'], 'id=?', [$s['id']]);
        }
    }

    public static function rates(array $s): array
    {
        $o = Db::one('SELECT * FROM orders WHERE id=?', [$s['order_id']]);
        $r = self::courier()->rates(Settings::get('pickup_pin'), $o['ship_pin'], (int) $s['weight_g'], (int) $s['cod_amount_paise'] > 0, (int) $s['declared_paise'], [(int) $s['length_mm'], (int) $s['width_mm'], (int) $s['height_mm']]);
        usort($r, fn ($a, $b) => [$a['rate_paise'], $a['etd_days'] ?? 99, $a['id']] <=> [$b['rate_paise'], $b['etd_days'] ?? 99, $b['id']]);
        return $r;
    }

    /** Courier to use when nobody picks one: the one the customer was quoted, else the cheapest that can do this parcel. */
    public static function defaultCourier(array $s): int
    {
        $rates = array_values(array_filter(self::rates($s), fn ($r) => (int) $s['cod_amount_paise'] === 0 || $r['cod']));
        if (!$rates) throw new \DomainException('No courier serves this PIN for this parcel.');
        foreach ($rates as $r) if ($r['id'] === (int) $s['wanted_courier_id']) return $r['id'];
        return $rates[0]['id'];
    }

    public static function assign(int $shipmentId, ?int $courierId): array
    {
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]) ?? throw new \DomainException('Not found');
        if (!$s['provider_shipment_id']) throw new \DomainException('Book the shipment with the courier first.');
        if ($s['awb']) return $s;
        if (!$s['weight_g'] || !$s['length_mm'] || !$s['width_mm'] || !$s['height_mm']) throw new \DomainException('Enter the packed weight and box size first.');
        $courierId ??= self::defaultCourier($s); $rate = null;
        foreach (self::rates($s) as $r) if ($r['id'] === $courierId) { $rate = $r['rate_paise']; if ((int) $s['cod_amount_paise'] > 0 && !$r['cod']) throw new \DomainException($r['name'] . ' does not offer cash on delivery here.'); }
        try { $a = self::courier()->assignAwb($s['provider_shipment_id'], $courierId); }
        catch (ProviderError $e) { Db::update('shipments', ['failed_step' => 'awb', 'last_error' => mb_substr($e->getMessage(), 0, 255)], 'id=?', [$shipmentId]); throw new \DomainException($e->getMessage()); }
        Db::update('shipments', ['awb' => $a['awb'], 'courier' => $a['courier'], 'courier_id' => $a['courier_id'], 'rate_paise' => $rate, 'status' => 'awb_assigned', 'failed_step' => null, 'last_error' => null], 'id=?', [$shipmentId]);
        Orders::event((int) $s['order_id'], 'awb', "AWB {$a['awb']} with {$a['courier']}");
        // dearer than what the customer's price was based on: staff look at it, the customer is never charged more
        if ($rate !== null && $s['freight_est_paise'] !== null && $rate > (int) $s['freight_est_paise']) self::freightException($s, 'freight_repriced', $rate, 'Courier price is higher than quoted at checkout');
        return Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
    }

    private static function freightException(array $s, string $kind, int $actual, string $why): void
    {
        Db::run('INSERT INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE actual_paise=VALUES(actual_paise), detail=VALUES(detail)', [$kind, 'shipment:' . $s['id'], $s['freight_est_paise'], $actual, $why]);
    }

    /** Bulk actions return a per-row result so the admin can show exactly which rows failed. */
    public static function bulk(string $action, array $shipmentIds, ?int $courierId = null): array
    {
        $out = [];
        foreach ($shipmentIds as $id) {
            $id = (int) $id;
            try {
                $s = Db::one('SELECT * FROM shipments WHERE id=?', [$id]) ?? throw new \DomainException('Not found');
                $msg = 'Done';
                switch ($action) {
                    case 'book': if ($s['provider_shipment_id'] || $s['awb']) { $msg = 'Skipped: already booked'; break; } self::book($id); break;
                    case 'assign': if ($s['awb']) { $msg = 'Skipped: already has an AWB'; break; } $msg = 'AWB assigned (' . self::assign($id, $courierId)['courier'] . ')'; break;
                    case 'pickup':
                        if (!$s['awb']) throw new \DomainException('No AWB yet');
                        if (self::RANK[$s['status']] >= 3) { $msg = 'Skipped: pickup already arranged'; break; }
                        if ($s['provider'] !== 'manual') self::courier()->schedulePickup([$s['provider_shipment_id']]);
                        Db::update('shipments', ['status' => 'pickup_scheduled', 'pickup_at' => Db::now()], 'id=?', [$id]);
                        Orders::event((int) $s['order_id'], 'pickup', 'Pickup scheduled');
                        break;
                    case 'label': case 'manifest':
                        if (!$s['awb'] || $s['provider'] === 'manual') throw new \DomainException($s['awb'] ? 'Use the courier’s own label for a hand-entered shipment' : 'No AWB yet');
                        $u = $action === 'label' ? self::courier()->label([$s['provider_shipment_id']]) : self::courier()->manifest([$s['provider_shipment_id']]);
                        if ($u === '') throw new \DomainException('The courier did not send the document yet. Try again in a minute.');
                        Db::update('shipments', [$action . '_url' => $u], 'id=?', [$id]);
                        break;
                    case 'track': if ($s['provider'] === 'manual') { $msg = 'Skipped: hand-entered shipment'; break; } self::refresh($id); break;
                    default: throw new \DomainException('Unknown action');
                }
                $out[] = ['id' => $id, 'ok' => true, 'message' => $msg];
            } catch (\Throwable $t) {
                $out[] = ['id' => $id, 'ok' => false, 'message' => $t instanceof \PDOException ? 'Database error' : $t->getMessage()];
            }
        }
        Audit::log('shipping.bulk_' . $action, 'shipments', mb_substr(implode(',', $shipmentIds), 0, 64), ['results' => $out]);
        return $out;
    }

    /* ---------------- packing ---------------- */

    /** Scan one piece into the parcel. Accepts the variant barcode or SKU. @return array{ok:bool,message:string} */
    public static function scan(int $shipmentId, string $code, int $staffId): array
    {
        $code = trim($code);
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
        if ($s['packed_at']) return ['ok' => false, 'message' => 'This parcel is already packed.'];
        $row = Db::one('SELECT si.order_item_id, si.qty, oi.name FROM shipment_items si JOIN order_items oi ON oi.id=si.order_item_id JOIN variants v ON v.id=oi.variant_id WHERE si.shipment_id=? AND (oi.sku=? OR v.barcode=?)', [$shipmentId, $code, $code]);
        $done = $row ? (int) Db::val('SELECT COUNT(*) FROM shipment_scans WHERE shipment_id=? AND order_item_id=? AND ok=1', [$shipmentId, $row['order_item_id']]) : 0;
        $ok = $row && $done < (int) $row['qty'];
        Db::insert('shipment_scans', ['shipment_id' => $shipmentId, 'order_item_id' => $row['order_item_id'] ?? null, 'code' => mb_substr($code, 0, 64), 'ok' => $ok ? 1 : 0, 'staff_id' => $staffId]);
        if (!$row) return ['ok' => false, 'message' => "“{$code}” does not belong in this parcel."];
        if (!$ok) return ['ok' => false, 'message' => "All {$row['qty']} of {$row['name']} are already in the parcel."];
        return ['ok' => true, 'message' => $row['name'] . ': ' . ($done + 1) . ' of ' . $row['qty']];
    }

    public static function scanned(int $shipmentId): array { return array_map('intval', array_column(Db::all('SELECT order_item_id, COUNT(*) n FROM shipment_scans WHERE shipment_id=? AND ok=1 GROUP BY order_item_id', [$shipmentId]), 'n', 'order_item_id')); }

    public static function markPacked(int $shipmentId, int $measuredG, int $staffId, string $overrideReason = ''): void
    {
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
        if ($s['packed_at']) throw new \DomainException('Already packed.');
        if ($measuredG < 50 || $measuredG > 50000) throw new \DomainException('Weigh the packed parcel and enter grams.');
        $scan = self::scanned($shipmentId); $missing = 0;
        foreach (Db::all('SELECT * FROM shipment_items WHERE shipment_id=?', [$shipmentId]) as $i) $missing += max(0, (int) $i['qty'] - ($scan[$i['order_item_id']] ?? 0));
        if ($missing && $overrideReason === '') throw new \DomainException("$missing piece(s) are not scanned yet. Scan them, or write why you are packing without scanning.");
        Db::update('shipments', ['packed_at' => Db::now(), 'packed_by' => $staffId, 'measured_weight_g' => $measuredG], 'id=?', [$shipmentId]);
        Orders::event((int) $s['order_id'], 'packed', "Parcel {$s['parcel_no']} packed: $measuredG g measured, {$s['weight_g']} g planned" . ($missing ? " — without scanning: $overrideReason" : ''), 'staff', $staffId);
        Audit::log('shipment.packed', 'shipment', $shipmentId, ['measured_weight_g' => $measuredG, 'planned_weight_g' => (int) $s['weight_g'], 'unscanned' => $missing], $overrideReason);
        $slab = max(1, Settings::int('slab_g'));
        if (intdiv($measuredG - 1, $slab) > intdiv(max(1, (int) $s['weight_g']) - 1, $slab)) self::freightException($s, 'weight_higher', (int) ($s['rate_paise'] ?? $s['freight_est_paise'] ?? 0), "Measured $measuredG g, quoted {$s['weight_g']} g: the courier may charge a higher slab");
    }

    /* ---------------- tracking ---------------- */

    /** Courier words → our states. Words we do not know return 'unknown': the scan is stored, the state does not move. */
    public static function mapStatus(string $s): string
    {
        $s = strtolower(trim($s));
        return match (true) {
            $s === '' => 'unknown',
            str_contains($s, 'lost') || str_contains($s, 'damage') || str_contains($s, 'destroy') => 'unknown',
            str_contains($s, 'rto') && str_contains($s, 'deliver') => 'rto_delivered',
            str_contains($s, 'rto') => 'rto_initiated',
            str_contains($s, 'out for delivery') || $s === 'out_for_delivery' => 'out_for_delivery',
            str_contains($s, 'undelivered') || str_contains($s, 'ndr') || str_contains($s, 'failed delivery') => 'ndr',
            str_contains($s, 'delivered') => 'delivered',
            str_contains($s, 'picked') || str_contains($s, 'transit') || str_contains($s, 'shipped') || str_contains($s, 'reached') || $s === 'in_transit' => 'in_transit',
            str_contains($s, 'out for pickup') || str_contains($s, 'pickup') => 'pickup_scheduled',
            str_contains($s, 'cancel') => 'cancelled',
            in_array($s, ['awb_assigned', 'booked', 'pending'], true) => $s,
            default => 'unknown',
        };
    }

    /** Pull tracking and apply it. Order status follows the forward shipments. Also used by the courier webhook. */
    public static function refresh(int $shipmentId): array
    {
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
        if (!$s['awb'] || $s['provider'] === 'manual') return $s;
        $t = self::courier()->track($s['awb']);
        return self::apply($s, $t['status'], $t['events']);
    }

    /** Late or repeated scans are stored but can never move a parcel backwards (for example "in transit" arriving after "delivered"). */
    public static function apply(array $s, string $status, array $events): array
    {
        return Db::tx(function () use ($s, $status, $events) {
            $s = Db::one('SELECT * FROM shipments WHERE id=? FOR UPDATE', [$s['id']]);
            foreach ($events as $e) Db::run('INSERT IGNORE INTO shipment_events (shipment_id, status, location, note, at) VALUES (?,?,?,?,?)', [$s['id'], $e['status'], mb_substr($e['location'], 0, 120), mb_substr($e['note'], 0, 255), $e['at']]);
            $set = ['last_tracking_at' => Db::now()];
            $now = self::RANK[$s['status']] ?? 0; $new = self::RANK[$status] ?? null;
            if ($new === null) {
                $note = mb_strtolower(implode(' ', array_column($events, 'note')));
                if (preg_match('/lost|damage|destroy/', $note)) { $set['last_error'] = 'Courier reports a problem: ' . mb_substr($events[0]['note'] ?? '', 0, 200); Alerts::raise('courier_problem', 'A courier reports a lost or damaged parcel'); }
                Db::update('shipments', $set, 'id=?', [$s['id']]);
                return Db::one('SELECT * FROM shipments WHERE id=?', [$s['id']]);
            }
            $ignore = $status === $s['status'] || $now === 9 || ($now >= 4 && $new < 4) || ($now === 7 && $new !== 9) || ($now === 7 && $status === 'delivered');
            if ($now === 9 && $new === 9 && $status !== $s['status']) Orders::event((int) $s['order_id'], 'tracking_conflict', "Courier says $status but the parcel is already {$s['status']}");
            if (!$ignore) {
                $set['status'] = $status;
                if ($status === 'delivered') { $set['delivered_at'] = $s['delivered_at'] ?? Db::now(); if ((int) $s['cod_amount_paise'] > 0) $set['cod_collected_at'] = Db::now(); }
                if ($status === 'ndr') { $set['ndr_deadline'] = gmdate('Y-m-d H:i:s', time() + 48 * 3600); $set['ndr_reason'] = mb_substr($events[0]['note'] ?? 'Delivery attempt failed', 0, 190); }
                elseif ($s['status'] === 'ndr') $set['ndr_deadline'] = null;
            }
            Db::update('shipments', $set, 'id=?', [$s['id']]);
            if (!$ignore) {
                if ($s['kind'] === 'forward') self::orderFollows((int) $s['order_id'], $status);
                elseif ($status === 'delivered' && $s['return_id']) Db::run("UPDATE return_requests SET status='received' WHERE id=? AND status IN ('approved','pickup_scheduled')", [$s['return_id']]);
            }
            return Db::one('SELECT * FROM shipments WHERE id=?', [$s['id']]);
        });
    }

    /** Move the order when its parcels moved. With several parcels it is delivered only when the last one is. */
    private static function orderFollows(int $oid, string $latest): void
    {
        $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$oid]);
        $st = array_column(Db::all("SELECT status FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled'", [$oid]), 'status');
        try {
            if (in_array($latest, ['in_transit', 'out_for_delivery', 'ndr', 'delivered', 'rto_initiated', 'rto_delivered'], true) && $o['status'] === 'packing') { Orders::transition($oid, 'shipped', 'system', null, 'Picked up by courier'); Jobs::push('notify.shipped', ['order_id' => $oid], 'notify.shipped:' . $oid); $o['status'] = 'shipped'; }
            $done = array_filter($st, fn ($x) => $x === 'delivered'); $back = array_filter($st, fn ($x) => in_array($x, ['rto_initiated', 'rto_delivered'], true));
            if ($o['status'] === 'shipped') {
                if (count($done) === count($st)) self::delivered($oid, $o);
                elseif (count($back) === count($st)) Orders::transition($oid, 'rto', 'system', null, 'Courier returning parcel to us');
                elseif ($done && count($done) + count($back) === count($st) && !$o['hold_reason']) { Db::update('orders', ['hold_reason' => 'partly_delivered'], 'id=?', [$oid]); Orders::event($oid, 'partly_delivered', count($done) . ' of ' . count($st) . ' parcels delivered, the rest are coming back'); }
            }
        } catch (\DomainException $e) { Orders::event($oid, 'tracking_conflict', $e->getMessage()); }
        if ($latest === 'ndr') { Orders::event($oid, 'ndr', 'Delivery attempt failed — action needed within 48 h'); Alerts::raise('ndr', 'A delivery failed and needs action'); }
    }

    private static function delivered(int $oid, array $o): void
    {
        Orders::transition($oid, 'delivered', 'system', null, 'Delivered');
        if ($o['payment_method'] === 'cod' && $o['payment_status'] === 'cod_pending') Db::update('orders', ['payment_status' => 'cod_collected'], 'id=?', [$oid]);
        Jobs::push('notify.delivered', ['order_id' => $oid], 'notify.delivered:' . $oid);
    }

    /** A parcel that came back: check every item, then stock, credit note and money follow. @param array<int,string> $outcomes order_item_id => restock|damaged */
    public static function inspectRto(int $shipmentId, array $outcomes, int $staffId): void
    {
        Db::tx(function () use ($shipmentId, $outcomes, $staffId) {
            $s = Db::one('SELECT * FROM shipments WHERE id=? FOR UPDATE', [$shipmentId]);
            if ($s['status'] !== 'rto_delivered' || $s['rto_inspected_at']) throw new \DomainException('Only a parcel that has arrived back, and was not checked yet, can be inspected.');
            $value = 0;
            foreach (self::items($s) as $i) {
                $r = $outcomes[$i['id']] ?? '';
                if (!in_array($r, ['restock', 'damaged'], true)) throw new \DomainException('Choose restock or damaged for every item.');
                Inventory::backFromCourier((int) $i['variant_id'], (int) $i['qty'], $r === 'restock', (int) $s['order_id'], $staffId);
                Db::run('UPDATE order_items SET cancelled_qty=cancelled_qty+? WHERE id=?', [$i['qty'], $i['id']]);
                $value += $i['net_paise'];
            }
            Db::update('shipments', ['rto_inspected_at' => Db::now()], 'id=?', [$shipmentId]);
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$s['order_id']]); $oid = (int) $o['id'];
            Orders::event($oid, 'rto_inspected', 'Returned parcel checked', 'staff', $staffId);
            if (Db::val("SELECT COUNT(*) FROM shipments WHERE order_id=? AND kind='forward' AND status IN ('rto_initiated','rto_delivered') AND rto_inspected_at IS NULL", [$oid])) return;
            if ($o['status'] === 'rto') {
                if ($o['payment_method'] === 'cod') { Db::update('orders', ['payment_status' => 'void'], 'id=?', [$oid]); Invoices::creditForCancelled($oid, 'Parcel returned undelivered'); Orders::transition($oid, 'closed', 'system', null, 'COD parcel returned and checked'); }
                else Orders::event($oid, 'refund_due', 'Prepaid parcel returned: finance must refund ' . Money::format((int) $o['total_paise'] - (int) $o['refunded_paise']), 'system');
            } elseif ($o['hold_reason'] === 'partly_delivered') {
                Db::update('orders', ['hold_reason' => null], 'id=?', [$oid]);
                self::delivered($oid, $o);
                Orders::event($oid, 'refund_due', 'Undelivered items worth ' . Money::format($value) . ($o['payment_method'] === 'cod' ? ' were not collected' : ' must be refunded'), 'system');
                if ($o['payment_method'] === 'cod') Invoices::creditAmount($oid, (int) $s['cod_amount_paise'], 'Undelivered parcel ' . $s['parcel_no'], "rto:$shipmentId");
            }
        });
    }

    /** Scheduled: refresh active shipments not checked in the last 3 hours. */
    public static function refreshDue(): int
    {
        if (Env::shippingMode() === 'off') return 0;
        $n = 0;
        foreach (Db::all("SELECT id FROM shipments WHERE awb IS NOT NULL AND provider<>'manual' AND status IN ('awb_assigned','pickup_scheduled','in_transit','out_for_delivery','ndr','rto_initiated')
                          AND (last_tracking_at IS NULL OR last_tracking_at < UTC_TIMESTAMP() - INTERVAL 3 HOUR) ORDER BY last_tracking_at LIMIT 40") as $r) {
            try { self::refresh((int) $r['id']); $n++; } catch (\Throwable $t) { Db::update('shipments', ['last_error' => mb_substr($t->getMessage(), 0, 255), 'last_tracking_at' => Db::now()], 'id=?', [$r['id']]); }
        }
        return $n;
    }

    public static function ndrAction(int $shipmentId, string $action, string $comment): void
    {
        if (!in_array($action, ['re-attempt', 'return'], true)) throw new \DomainException('Choose re-attempt or return');
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
        if ($s['status'] !== 'ndr') throw new \DomainException('This shipment has no open delivery exception.');
        if ($s['provider'] !== 'manual') { try { self::courier()->ndrAction($s['awb'], $action, $comment); } catch (ProviderError $e) { throw new \DomainException('The courier did not accept this: ' . $e->getMessage()); } }
        Orders::event((int) $s['order_id'], 'ndr_action', "NDR: $action — $comment", 'staff', StaffAuth::user()['id'] ?? null);
        self::apply($s, $action === 'return' ? 'rto_initiated' : 'out_for_delivery', []);
    }

    /* ---------------- money from and to the courier ---------------- */

    private static function csvDate(string $v): ?string { $t = $v === '' ? false : strtotime($v . ' Asia/Kolkata'); return $t === false ? null : gmdate('Y-m-d H:i:s', $t); }

    /** COD remittance CSV (awb, amount, utr, date) from the courier panel. Safe to import twice. Returns per-row results. */
    public static function importCodRemittance(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $line = $i + 2; $awb = trim($r['awb'] ?? ''); $amt = Money::fromRupees((string) ($r['amount'] ?? '')); $utr = mb_substr(trim($r['utr'] ?? ''), 0, 64);
            $s = Db::one("SELECT * FROM shipments WHERE awb=? AND kind='forward'", [$awb]);
            if (!$s) { $out[] = [$line, false, "Unknown AWB $awb"]; continue; }
            if ($amt === null || $utr === '') { $out[] = [$line, false, 'Amount and bank reference (utr) are both needed']; continue; }
            if ($s['cod_remitted_at']) { $out[] = [$line, $s['cod_utr'] === $utr, $s['cod_utr'] === $utr ? 'Already recorded' : 'Already remitted under ' . $s['cod_utr']]; continue; }
            if ($s['status'] !== 'delivered') { $out[] = [$line, false, 'This parcel is not delivered yet']; continue; }
            $same = $amt === (int) $s['cod_amount_paise'];
            Db::update('shipments', ['cod_remitted_at' => self::csvDate(trim($r['date'] ?? '')) ?? Db::now(), 'cod_utr' => $utr, 'cod_remitted_paise' => $amt, 'cod_disputed' => $same ? 0 : 1], 'id=?', [$s['id']]);
            if (!$same) Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?)', ['cod_remittance', $awb, $s['cod_amount_paise'], $amt, 'COD remittance differs']);
            $out[] = [$line, $same, $same ? 'Matched' : 'Amount differs — recorded as disputed, see Mismatches'];
        }
        return $out;
    }

    /** Courier bill CSV (awb, amount, weight_kg). Compares billed with estimated freight. The customer is never charged for a difference. */
    public static function importFreightBill(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $line = $i + 2; $s = Db::one('SELECT * FROM shipments WHERE awb=?', [trim($r['awb'] ?? '')]); $amt = Money::fromRupees((string) ($r['amount'] ?? ''));
            if (!$s || $amt === null) { $out[] = [$line, false, $s ? 'Bad amount' : 'Unknown AWB ' . trim($r['awb'] ?? '')]; continue; }
            $g = is_numeric($r['weight_kg'] ?? '') ? (int) round((float) $r['weight_kg'] * 1000) : null;
            Db::update('shipments', ['freight_billed_paise' => $amt, 'billed_weight_g' => $g], 'id=?', [$s['id']]);
            $exp = $s['rate_paise'] ?? $s['freight_est_paise'];
            if ($exp !== null && $amt > (int) $exp) { self::freightException($s, 'freight_billed', $amt, 'Billed above the booked price' . ($g ? ", billed weight $g g" : '')); $out[] = [$line, false, 'Billed ' . Money::format($amt - (int) $exp) . ' above the booked price — see Mismatches']; }
            else $out[] = [$line, true, 'Recorded'];
        }
        return $out;
    }
}
