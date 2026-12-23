<?php
declare(strict_types=1);
namespace App;

/* Stock levels per variant. Every change writes one immutable movement row in the same transaction.
   available = on_hand − reserved. Rows are locked in variant-id order so concurrent checkouts cannot oversell or deadlock. */
final class Inventory
{
    private static function lock(int $variantId): array
    {
        // lock first; only create the row when it is missing (INSERT IGNORE on an existing row takes a shared lock → deadlocks under load)
        $r = Db::one('SELECT * FROM inventory WHERE variant_id=? FOR UPDATE', [$variantId]);
        if ($r) return $r;
        Db::run('INSERT IGNORE INTO inventory (variant_id) VALUES (?)', [$variantId]);
        return Db::one('SELECT * FROM inventory WHERE variant_id=? FOR UPDATE', [$variantId]);
    }

    private static function move(int $variantId, string $kind, int $dOnHand, int $dReserved, int $onHandAfter, string $reason, ?string $refType = null, ?int $refId = null, ?int $staffId = null): void
    {
        Db::insert('inventory_movements', ['variant_id' => $variantId, 'kind' => $kind, 'on_hand_delta' => $dOnHand, 'reserved_delta' => $dReserved, 'on_hand_after' => $onHandAfter,
            'reason' => mb_substr($reason, 0, 255), 'ref_type' => $refType, 'ref_id' => $refId, 'staff_id' => $staffId]);
    }

    public static function receive(int $variantId, int $qty, string $reason, ?int $staffId): void
    {
        if ($qty <= 0) throw new \InvalidArgumentException('Quantity must be positive');
        Db::tx(function () use ($variantId, $qty, $reason, $staffId) {
            $r = self::lock($variantId);
            if ($r['capacity'] !== null && $r['on_hand'] + $qty > (int) $r['capacity']) throw new \InvalidArgumentException("That is more than the stock limit of {$r['capacity']} set for this item.");
            Db::run('UPDATE inventory SET on_hand=on_hand+?, incoming=GREATEST(incoming-?,0) WHERE variant_id=?', [$qty, $qty, $variantId]);
            self::move($variantId, 'receive', $qty, 0, $r['on_hand'] + $qty, $reason ?: 'Stock received', 'staff', $staffId, $staffId);
        });
    }

    /** Stock count: sets on-hand to what was physically counted (never below what is reserved). */
    public static function count(int $variantId, int $counted, string $reason, ?int $staffId): void
    {
        if ($reason === '') throw new \InvalidArgumentException('A reason is required');
        if ($counted < 0) throw new \InvalidArgumentException('A count cannot be negative');
        Db::tx(function () use ($variantId, $counted, $reason, $staffId) {
            $r = self::lock($variantId);
            if ($counted < $r['reserved']) throw new \InvalidArgumentException("Counted $counted is below the {$r['reserved']} reserved for open orders");
            $d = $counted - $r['on_hand'];
            Db::run('UPDATE inventory SET on_hand=? WHERE variant_id=?', [$counted, $variantId]);
            self::move($variantId, 'count', $d, 0, $counted, $reason, 'staff', $staffId, $staffId);
        });
    }

    public static function adjust(int $variantId, int $delta, string $reason, ?int $staffId, string $kind = 'adjust'): void
    {
        if ($reason === '' || $delta === 0) throw new \InvalidArgumentException('Adjustment needs a non-zero quantity and a reason');
        Db::tx(function () use ($variantId, $delta, $reason, $staffId, $kind) {
            $r = self::lock($variantId);
            $new = $r['on_hand'] + $delta;
            if ($new < $r['reserved']) throw new \InvalidArgumentException('Adjustment would leave less stock than is reserved');
            Db::run('UPDATE inventory SET on_hand=?' . ($kind === 'damage' ? ', damaged=damaged+' . abs($delta) : '') . ' WHERE variant_id=?', [$new, $variantId]);
            self::move($variantId, $kind, $delta, 0, $new, $reason, 'staff', $staffId, $staffId);
        });
    }

    /** Hold stock for an unpaid order. @param array<int,int> $items variant_id => qty */
    public static function reserve(int $orderId, array $items, int $minutes): void
    {
        ksort($items);
        Db::tx(function () use ($orderId, $items, $minutes) {
            foreach ($items as $vid => $qty) {
                $r = self::lock((int) $vid);
                if ($r['on_hand'] - $r['reserved'] < $qty) throw new OutOfStock("Only " . max(0, $r['on_hand'] - $r['reserved']) . " left of one item in your bag.");
                Db::run('UPDATE inventory SET reserved=reserved+? WHERE variant_id=?', [$qty, $vid]);
                Db::insert('reservations', ['variant_id' => $vid, 'order_id' => $orderId, 'qty' => $qty, 'expires_at' => gmdate('Y-m-d H:i:s', time() + $minutes * 60)]);
                self::move((int) $vid, 'reserve', 0, $qty, (int) $r['on_hand'], 'Checkout hold', 'order', $orderId);
            }
        });
    }

    /** Paid: turn the order's active holds into sales. Idempotent — returns false if nothing was active. */
    public static function consume(int $orderId): bool
    {
        return Db::tx(function () use ($orderId) {
            $res = Db::all("SELECT * FROM reservations WHERE order_id=? AND status='active' ORDER BY variant_id FOR UPDATE", [$orderId]);
            foreach ($res as $x) {
                $r = self::lock((int) $x['variant_id']);
                Db::run('UPDATE inventory SET on_hand=on_hand-?, reserved=reserved-?, sold=sold+? WHERE variant_id=?', [$x['qty'], $x['qty'], $x['qty'], $x['variant_id']]);
                Db::run("UPDATE reservations SET status='consumed' WHERE id=?", [$x['id']]);
                self::move((int) $x['variant_id'], 'sale', -$x['qty'], -$x['qty'], $r['on_hand'] - $x['qty'], 'Order paid', 'order', $orderId);
            }
            return (bool) $res;
        });
    }

    public static function release(int $orderId, string $why): int
    {
        return Db::tx(function () use ($orderId, $why) {
            $res = Db::all("SELECT * FROM reservations WHERE order_id=? AND status='active' ORDER BY variant_id FOR UPDATE", [$orderId]);
            foreach ($res as $x) {
                $r = self::lock((int) $x['variant_id']);
                Db::run('UPDATE inventory SET reserved=reserved-? WHERE variant_id=?', [$x['qty'], $x['variant_id']]);
                Db::run("UPDATE reservations SET status='released' WHERE id=?", [$x['id']]);
                self::move((int) $x['variant_id'], 'release', 0, -$x['qty'], (int) $r['on_hand'], $why, 'order', $orderId);
            }
            return count($res);
        });
    }

    /** Payment arrived after the hold expired: sell directly if stock is still free. */
    public static function sellWithoutHold(int $orderId, array $items): bool
    {
        ksort($items);
        try {
            Db::tx(function () use ($orderId, $items) {
                foreach ($items as $vid => $qty) {
                    $r = self::lock((int) $vid);
                    if ($r['on_hand'] - $r['reserved'] < $qty) throw new OutOfStock('late payment, stock gone');
                    Db::run('UPDATE inventory SET on_hand=on_hand-?, sold=sold+? WHERE variant_id=?', [$qty, $qty, $vid]);
                    Db::insert('reservations', ['variant_id' => $vid, 'order_id' => $orderId, 'qty' => $qty, 'status' => 'consumed', 'expires_at' => Db::now()]);
                    self::move((int) $vid, 'sale', -$qty, 0, $r['on_hand'] - $qty, 'Order paid after hold expired', 'order', $orderId);
                }
            });
            return true;
        } catch (OutOfStock) { return false; }
    }

    /**
     * Order (or some pieces of it) cancelled before dispatch: sold stock goes back on the shelf exactly once.
     * @param ?array<int,int> $only variant_id => qty; null = everything
     */
    public static function unsell(int $orderId, ?array $only, string $why): int
    {
        return Db::tx(function () use ($orderId, $only, $why) {
            $n = 0;
            foreach (Db::all("SELECT * FROM reservations WHERE order_id=? AND status='consumed' ORDER BY variant_id, id FOR UPDATE", [$orderId]) as $x) {
                $vid = (int) $x['variant_id'];
                $q = $only === null ? (int) $x['qty'] : min((int) $x['qty'], $only[$vid] ?? 0);
                if ($q <= 0) continue;
                $r = self::lock($vid);
                Db::run('UPDATE inventory SET on_hand=on_hand+?, sold=GREATEST(sold-?,0) WHERE variant_id=?', [$q, $q, $vid]);
                if ($q === (int) $x['qty']) Db::run("UPDATE reservations SET status='returned' WHERE id=?", [$x['id']]);
                else Db::run('UPDATE reservations SET qty=qty-? WHERE id=?', [$q, $x['id']]);
                if ($only !== null) $only[$vid] -= $q;
                self::move($vid, 'cancel', $q, 0, $r['on_hand'] + $q, $why, 'order', $orderId);
                $n += $q;
            }
            return $n;
        });
    }

    /** Undelivered parcel checked at the shop. */
    public static function backFromCourier(int $variantId, int $qty, bool $good, int $orderId, ?int $staffId): void
    {
        Db::tx(function () use ($variantId, $qty, $good, $orderId, $staffId) {
            $r = self::lock($variantId); $d = $good ? $qty : 0;
            Db::run('UPDATE inventory SET on_hand=on_hand+?, returned=returned+?, damaged=damaged+? WHERE variant_id=?', [$d, $qty, $good ? 0 : $qty, $variantId]);
            self::move($variantId, 'rto', $d, 0, $r['on_hand'] + $d, $good ? 'Undelivered parcel: back on the shelf' : 'Undelivered parcel: damaged', 'order', $orderId, $staffId);
        });
    }

    /** Pieces ordered from a supplier. They are shown to staff but cannot be sold until they are received. */
    public static function expect(int $variantId, int $qty, string $reason, ?int $staffId): void
    {
        Db::tx(function () use ($variantId, $qty, $reason, $staffId) {
            $r = self::lock($variantId);
            Db::run('UPDATE inventory SET incoming=? WHERE variant_id=?', [max(0, $qty), $variantId]);
            self::move($variantId, 'expected', 0, 0, (int) $r['on_hand'], "Incoming set to $qty. $reason", 'staff', $staffId, $staffId);
        });
    }

    /** Returned item passed inspection: back on the shelf. */
    public static function restock(int $variantId, int $qty, int $returnId, ?int $staffId): void
    {
        Db::tx(function () use ($variantId, $qty, $returnId, $staffId) {
            $r = self::lock($variantId);
            Db::run('UPDATE inventory SET on_hand=on_hand+?, returned=returned+? WHERE variant_id=?', [$qty, $qty, $variantId]);
            self::move($variantId, 'restock', $qty, 0, $r['on_hand'] + $qty, 'Return passed inspection', 'return', $returnId, $staffId);
        });
    }

    public static function returnedDamaged(int $variantId, int $qty, int $returnId, ?int $staffId): void
    {
        Db::tx(function () use ($variantId, $qty, $returnId, $staffId) {
            $r = self::lock($variantId);
            Db::run('UPDATE inventory SET returned=returned+?, damaged=damaged+? WHERE variant_id=?', [$qty, $qty, $variantId]);
            self::move($variantId, 'damage', 0, 0, (int) $r['on_hand'], 'Returned item failed inspection', 'return', $returnId, $staffId);
        });
    }

    public static function available(int $variantId): int
    {
        return (int) Db::val('SELECT on_hand - reserved FROM inventory WHERE variant_id=?', [$variantId]);
    }
}
