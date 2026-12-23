<?php
declare(strict_types=1);
namespace App;

/* Order state machine. Only the transitions listed here can happen; each one writes a timeline event. */
final class Orders
{
    /** from => [to => who may trigger it] */
    public const TRANSITIONS = [
        'pending_payment' => ['paid' => ['system'], 'expired' => ['system'], 'cancelled' => ['system', 'staff', 'customer']],
        'expired'         => ['paid' => ['system']],                       // payment captured after the hold ran out
        'confirmed'       => ['packing' => ['staff', 'system'], 'cancelled' => ['staff', 'customer']], // cash on delivery
        'paid'            => ['packing' => ['staff', 'system'], 'cancelled' => ['staff']],
        'packing'         => ['shipped' => ['system', 'staff'], 'cancelled' => ['staff']],
        'shipped'         => ['delivered' => ['system', 'staff'], 'rto' => ['system', 'staff']],
        'delivered'       => ['closed' => ['system', 'staff']],
        'rto'             => ['closed' => ['system', 'staff'], 'delivered' => ['staff']],  // delivered: the courier marked it wrongly
        'cancelled'       => [],
        'closed'          => [],
    ];

    public static function canTransition(string $from, string $to, string $actor): bool
    {
        return in_array($actor, self::TRANSITIONS[$from][$to] ?? [], true);
    }

    /** Locks the order, checks the transition, updates and records it. Returns the updated order. */
    public static function transition(int $orderId, string $to, string $actorType, ?int $actorId = null, string $note = ''): array
    {
        return Db::tx(function () use ($orderId, $to, $actorType, $actorId, $note) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]) ?? throw HttpException::notFound('Order not found');
            if ($o['status'] === $to) return $o;
            if (!self::canTransition($o['status'], $to, $actorType)) throw new \DomainException("Order #{$o['number']} cannot move from {$o['status']} to $to");
            if ($to === 'cancelled' && $o['payment_status'] === 'paid' && $actorType === 'staff' && $o['refunded_paise'] < $o['total_paise'] && !str_contains($note, '[refund-issued]')) {
                // cancelling a paid order requires the refund to be issued (Payments::refund adds the marker)
                throw new \DomainException('Refund the payment before cancelling a paid order.');
            }
            Db::update('orders', ['status' => $to], 'id=?', [$orderId]);
            self::event($orderId, 'status', $note, $actorType, $actorId, $o['status'], $to);
            if ($to === 'cancelled' && in_array($o['status'], ['paid', 'confirmed', 'packing'], true)) {
                if (Db::val("SELECT 1 FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled' AND (provider_shipment_id IS NOT NULL OR awb IS NOT NULL OR booking_state<>'idle')", [$orderId])) throw new \DomainException('Cancel the courier booking first.');
                Db::run("UPDATE shipments SET status='cancelled' WHERE order_id=? AND kind='forward' AND status IN ('pending','failed')", [$orderId]);
                Inventory::unsell($orderId, null, 'Order cancelled');
                Db::run('UPDATE order_items SET cancelled_qty=qty-returned_qty WHERE order_id=?', [$orderId]);
                Db::update('orders', ['hold_reason' => null] + ($o['payment_method'] === 'cod' ? ['payment_status' => 'void'] : []), 'id=?', [$orderId]);
                if ($o['payment_method'] === 'cod') Invoices::creditForCancelled($orderId, 'Order cancelled');
            }
            if (in_array($to, ['cancelled', 'expired'], true)) Inventory::release($orderId, $to === 'expired' ? 'Hold expired' : 'Order cancelled');
            if ($to === 'cancelled' && $o['coupon_codes'] !== '') self::returnCoupons($orderId);
            if ($actorType === 'staff') Audit::log('order.transition', 'order', $o['number'], ['status' => ['from' => $o['status'], 'to' => $to]], $note);
            return Db::one('SELECT * FROM orders WHERE id=?', [$orderId]);
        });
    }

    /** Cancel with everything around it: the courier booking first (network), then status, stock, coupon and credit note in one transaction. */
    public static function cancel(int $orderId, string $actorType, ?int $actorId, string $note): array
    {
        Shipping\Shipping::cancelForOrder($orderId);
        return self::transition($orderId, 'cancelled', $actorType, $actorId, $note);
    }

    /** Paid value of $n pieces of a line when $before pieces were already taken out. Repeated partial steps always add up to the line total. */
    public static function piecesValue(array $item, int $before, int $n): int
    {
        $t = (int) $item['line_total_paise']; $q = max(1, (int) $item['qty']);
        return intdiv($t * ($before + $n), $q) - intdiv($t * $before, $q);
    }

    /**
     * Take some pieces out of an order that is not booked with a courier yet.
     * @param array<int,int> $qty order_item_id => pieces @return int paise that no longer have to be paid (refund for prepaid, less to collect for COD)
     */
    public static function cancelItems(int $orderId, array $qty, string $reason, int $staffId): int
    {
        if (trim($reason) === '') throw new \DomainException('Give a reason.');
        return Db::tx(function () use ($orderId, $qty, $reason, $staffId) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if (!in_array($o['status'], ['paid', 'confirmed', 'packing'], true)) throw new \DomainException('Items can be cancelled only before dispatch.');
            if (Db::val("SELECT 1 FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled' AND (provider_shipment_id IS NOT NULL OR awb IS NOT NULL OR booking_state<>'idle' OR packed_at IS NOT NULL)", [$orderId])) throw new \DomainException('A parcel is already packed or booked. Cancel the whole order, or take the item back as a return.');
            $value = 0; $stock = []; $left = 0; $names = [];
            foreach (self::items($orderId) as $it) {
                $gone = (int) $it['cancelled_qty'] + (int) $it['returned_qty']; $n = max(0, (int) ($qty[$it['id']] ?? 0));
                if ($n > (int) $it['qty'] - $gone) throw new \DomainException("Only " . ((int) $it['qty'] - $gone) . " of {$it['name']} can be cancelled.");
                $left += (int) $it['qty'] - $gone - $n;
                if (!$n) continue;
                $value += self::piecesValue($it, $gone, $n); $stock[(int) $it['variant_id']] = ($stock[(int) $it['variant_id']] ?? 0) + $n; $names[] = "{$it['name']} × $n";
                Db::run('UPDATE order_items SET cancelled_qty=cancelled_qty+? WHERE id=?', [$n, $it['id']]);
                foreach (Db::all("SELECT si.*, s.id sid FROM shipment_items si JOIN shipments s ON s.id=si.shipment_id WHERE si.order_item_id=? AND s.status<>'cancelled' ORDER BY s.parcel_no DESC FOR UPDATE", [$it['id']]) as $si) {
                    $t = min($n, (int) $si['qty']); if ($t <= 0) continue; $n -= $t;
                    if ($t === (int) $si['qty']) Db::run('DELETE FROM shipment_items WHERE shipment_id=? AND order_item_id=?', [$si['sid'], $it['id']]); else Db::run('UPDATE shipment_items SET qty=qty-? WHERE shipment_id=? AND order_item_id=?', [$t, $si['sid'], $it['id']]);
                    Db::run('UPDATE shipments SET weight_g=GREATEST(weight_g-?, 50) WHERE id=?', [(int) $it['unit_weight_g'] * $t, $si['sid']]);
                }
            }
            if (!$names) throw new \DomainException('Choose at least one piece.');
            if ($left === 0) throw new \DomainException('That is every piece. Use “Cancel order” instead.');
            Inventory::unsell($orderId, $stock, 'Item cancelled');
            Db::run("UPDATE shipments s SET s.status='cancelled' WHERE s.order_id=? AND s.kind='forward' AND NOT EXISTS (SELECT 1 FROM shipment_items si WHERE si.shipment_id=s.id)", [$orderId]);
            // the remaining parcels carry the remaining goods value and, for COD, the remaining amount to collect
            $sh = Db::all("SELECT * FROM shipments WHERE order_id=? AND kind='forward' AND status<>'cancelled' ORDER BY parcel_no FOR UPDATE", [$orderId]);
            $goods = (int) $o['subtotal_paise'] - (int) $o['discount_paise'] - (int) array_sum(array_map(fn ($i) => self::piecesValue($i, 0, (int) $i['cancelled_qty']), self::items($orderId)));
            $w = array_map(fn ($s) => max(1, (int) $s['weight_g']), $sh); $parts = Money::allocate($goods, $w); $charges = Money::allocate((int) $o['shipping_paise'] + (int) $o['cod_fee_paise'], $w);
            foreach ($sh as $k => $s) Db::update('shipments', ['declared_paise' => $parts[$k], 'cod_amount_paise' => $o['payment_method'] === 'cod' ? $parts[$k] + $charges[$k] : 0], 'id=?', [$s['id']]);
            if ($o['payment_method'] === 'cod') Invoices::creditAmount($orderId, $value, 'Items cancelled: ' . $reason, 'part:' . $orderId . ':' . bin2hex(random_bytes(6)));
            self::event($orderId, 'items_cancelled', implode(', ', $names) . ' — ' . $reason, 'staff', $staffId);
            Audit::log('order.items_cancelled', 'order', $o['number'], ['items' => $names, 'value_paise' => $value], $reason);
            return $value;
        });
    }

    /** Paid order whose stock was sold meanwhile: try again after new stock arrived. */
    public static function releaseStockHold(int $orderId, int $staffId): void
    {
        Db::tx(function () use ($orderId, $staffId) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if ($o['hold_reason'] !== 'out_of_stock') throw new \DomainException('This order is not waiting for stock.');
            $q = []; foreach (self::items($orderId) as $i) $q[(int) $i['variant_id']] = ($q[(int) $i['variant_id']] ?? 0) + (int) $i['qty'] - (int) $i['cancelled_qty'];
            if (!Inventory::sellWithoutHold($orderId, $q)) throw new \DomainException('There is still not enough free stock for this order. Receive stock first, or cancel and refund.');
            Db::update('orders', ['hold_reason' => null], 'id=?', [$orderId]);
            self::event($orderId, 'stock_found', 'Stock allocated, order continues', 'staff', $staffId);
            Fulfilment::afterConfirmed($orderId);
        });
    }

    /** Phone check of a COD order. Refused orders are cancelled and their stock released. */
    public static function codCheck(int $orderId, bool $ok, string $note, int $staffId): void
    {
        $o = Db::one('SELECT * FROM orders WHERE id=?', [$orderId]);
        if ($o['cod_check'] !== 'to_verify') throw new \DomainException('This order does not need a COD check.');
        Db::update('orders', ['cod_check' => $ok ? 'verified' : 'refused'], "id=? AND cod_check='to_verify'", [$orderId]);
        self::event($orderId, $ok ? 'cod_verified' : 'cod_refused', $note, 'staff', $staffId);
        Audit::log($ok ? 'order.cod_verified' : 'order.cod_refused', 'order', $o['number'], [], $note);
        if ($ok) Fulfilment::queueBooking(Db::one('SELECT * FROM orders WHERE id=?', [$orderId]));
        else self::cancel($orderId, 'staff', $staffId, 'Customer did not confirm the COD order: ' . $note);
    }

    public static function event(int $orderId, string $kind, string $note = '', string $actorType = 'system', ?int $actorId = null, ?string $from = null, ?string $to = null): void
    {
        Db::insert('order_events', ['order_id' => $orderId, 'kind' => $kind, 'from_status' => $from, 'to_status' => $to, 'note' => $note ?: null, 'actor_type' => $actorType, 'actor_id' => $actorId]);
    }

    private static function returnCoupons(int $orderId): void
    {
        foreach (Db::all('SELECT coupon_id FROM coupon_redemptions WHERE order_id=?', [$orderId]) as $r) Db::run('UPDATE coupons SET used_count=GREATEST(used_count-1,0) WHERE id=?', [$r['coupon_id']]);
        Db::run('DELETE FROM coupon_redemptions WHERE order_id=?', [$orderId]);
    }

    /** Release holds of unpaid orders whose hold time is over. */
    public static function expireHolds(): int
    {
        $n = 0;
        foreach (Db::all("SELECT id FROM orders WHERE status='pending_payment' AND hold_expires_at < UTC_TIMESTAMP() ORDER BY hold_expires_at LIMIT 50") as $o) {
            // ask the gateway first: the money may have arrived while the webhook is late
            try { if (Payments\Payments::sync((int) $o['id'])) continue; } catch (\Throwable) {}
            try { self::transition((int) $o['id'], 'expired', 'system', null, 'Payment not completed in time'); $n++; } catch (\DomainException) {}
        }
        return $n;
    }

    public static function byPublicId(string $pid): ?array { return Db::one('SELECT * FROM orders WHERE public_id=?', [$pid]); }

    /** Who may read an order: its signed-in customer, or anyone holding the secret link token. Staff use the admin. */
    public static function canView(array $o, ?string $token): bool
    {
        if ($token && (hash_equals($o['access_token_hash'], Security::hash('order:' . $token)) || hash_equals(self::linkToken($o), $token))) return true;
        // an account sees orders it placed while signed in; orders that only share its email need a verified mailbox
        $cid = CustomerAuth::id();
        return $cid !== null && (int) $o['customer_id'] === $cid && ((int) $o['placed_signed_in'] === 1 || CustomerAuth::emailVerified());
    }

    /** Secret for the link in order emails: 256-bit, tied to this order's access hash. Changing that hash (Order → "Cancel old links") ends every link at once. */
    private static function linkToken(array $o): string { return rtrim(strtr(base64_encode(hex2bin(Security::hash('mail-link:' . $o['public_id'] . ':' . $o['access_token_hash']))), '+/', '-_'), '='); }
    public static function linkFor(array $o): string { return Storefront::url('order/' . $o['public_id'] . '?t=' . self::linkToken($o)); }
    public static function revokeLinks(int $orderId): void { Db::update('orders', ['access_token_hash' => Security::hash('order:' . Security::token())], 'id=?', [$orderId]); }

    public static function items(int $orderId): array { return Db::all('SELECT * FROM order_items WHERE order_id=? ORDER BY id', [$orderId]); }
    public static function events(int $orderId): array { return Db::all('SELECT * FROM order_events WHERE order_id=? ORDER BY id', [$orderId]); }

    public const LABELS = ['pending_payment' => 'Awaiting payment', 'paid' => 'Paid', 'confirmed' => 'Confirmed (cash on delivery)', 'packing' => 'Being packed', 'shipped' => 'Shipped',
        'delivered' => 'Delivered', 'cancelled' => 'Cancelled', 'expired' => 'Payment not completed', 'rto' => 'Returned to us by courier', 'closed' => 'Completed'];
    public const HOLDS = ['out_of_stock' => 'Paid, but the stock was sold', 'partly_delivered' => 'Partly delivered, rest coming back', 'review' => 'Needs a check'];
}
