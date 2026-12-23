<?php
declare(strict_types=1);
namespace App;

use App\Payments\Payments;
use App\Shipping\Shipping;

/* Returns: request → approve (reverse pickup) → received → inspected (restock / damaged) → refunded → closed. */
final class Returns
{
    public const REASONS = ['damaged' => 'Arrived damaged', 'wrong_item' => 'Wrong item sent', 'not_as_described' => 'Not as described', 'colour' => 'Colour differs from photos', 'changed_mind' => 'Changed my mind'];
    public const TRANSITIONS = ['requested' => ['approved', 'rejected'], 'approved' => ['pickup_scheduled', 'received'], 'pickup_scheduled' => ['received'], 'received' => ['inspected'], 'inspected' => ['refunded', 'closed'], 'refunded' => ['closed'], 'rejected' => [], 'closed' => []];

    /** Which items (and how many) can still be returned, and why not if nothing can. */
    public static function eligibility(array $o): array
    {
        if ($o['status'] !== 'delivered') return ['ok' => false, 'why' => 'Returns open once the order is delivered.', 'items' => []];
        if ($o['kind'] === 'exchange') return ['ok' => false, 'why' => 'This is a replacement. Please contact us if something is wrong with it.', 'items' => []];
        $delivered = Db::val("SELECT MAX(delivered_at) FROM shipments WHERE order_id=? AND kind='forward'", [$o['id']]);
        $days = Settings::int('return_window_days');
        if ($delivered && strtotime($delivered . ' UTC') < time() - $days * 86400) return ['ok' => false, 'why' => "The $days-day return window has closed.", 'items' => []];
        $items = [];
        foreach (Orders::items((int) $o['id']) as $it) {
            $open = (int) Db::val("SELECT COALESCE(SUM(ri.qty),0) FROM return_items ri JOIN return_requests r ON r.id=ri.return_id WHERE ri.order_item_id=? AND r.status IN ('requested','approved','pickup_scheduled','received')", [$it['id']]);
            $left = (int) $it['qty'] - (int) $it['returned_qty'] - (int) $it['cancelled_qty'] - $open;
            if ($left > 0) $items[] = $it + ['returnable' => $left];
        }
        return ['ok' => (bool) $items, 'why' => $items ? '' : 'All items are already returned or in a return.', 'items' => $items, 'until' => $delivered ? gmdate('Y-m-d', strtotime($delivered . ' UTC') + $days * 86400) : null];
    }

    public static function request(array $o, array $qty, string $reason, string $note, array $files, string $wants = 'refund', int $exchangeVariant = 0): array
    {
        $el = self::eligibility($o);
        if (!$el['ok']) throw HttpException::invalid(['return' => $el['why']]);
        if (!isset(self::REASONS[$reason])) throw HttpException::invalid(['reason' => 'Choose a reason.']);
        $pick = [];
        foreach ($el['items'] as $it) { $n = (int) ($qty[$it['id']] ?? 0); if ($n > 0) { if ($n > $it['returnable']) throw HttpException::invalid(['qty' => "At most {$it['returnable']} of {$it['name']} can be returned."]); $pick[$it['id']] = $n; } }
        if (!$pick) throw HttpException::invalid(['qty' => 'Choose at least one item to return.']);
        if (in_array($reason, ['damaged', 'wrong_item'], true) && empty(array_filter($files['name'] ?? []))) throw HttpException::invalid(['evidence' => 'Please add a photo of the item.']);
        if ($wants === 'exchange') {
            if (count($pick) !== 1) throw HttpException::invalid(['wants' => 'Please send one exchange request per item.']);
            $pid = (int) Db::val('SELECT product_id FROM order_items WHERE id=?', [array_key_first($pick)]);
            if (!Db::val('SELECT 1 FROM variants WHERE id=? AND product_id=? AND active=1', [$exchangeVariant, $pid])) throw HttpException::invalid(['wants' => 'Choose which size or colour you want instead.']);
        } else { $wants = 'refund'; $exchangeVariant = 0; }
        // check every photo before anything is saved
        $photos = [];
        foreach (array_keys(array_filter($files['name'] ?? [])) as $i) {
            if (count($photos) >= 4) break;
            $photos[] = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
        }
        $saved = array_map(fn ($f) => Uploads::storeImage($f, 'returns/' . $o['public_id']), $photos);
        $rid = Db::tx(function () use ($o, $pick, $reason, $note, $wants, $exchangeVariant, $saved) {
            Db::one('SELECT id FROM orders WHERE id=? FOR UPDATE', [$o['id']]); // two requests at once cannot both take the last returnable piece
            $still = array_column(self::eligibility($o)['items'], 'returnable', 'id');
            foreach ($pick as $iid => $n) if (($still[$iid] ?? 0) < $n) throw HttpException::invalid(['qty' => 'These items are already in another return.']);
            $rid = Db::insert('return_requests', ['wants' => $wants, 'exchange_variant_id' => $exchangeVariant ?: null, 'public_id' => strtoupper(substr(bin2hex(random_bytes(8)), 0, 12)), 'order_id' => $o['id'], 'reason' => $reason, 'customer_note' => mb_substr($note, 0, 1000) ?: null]);
            foreach ($pick as $iid => $n) Db::insert('return_items', ['return_id' => $rid, 'order_item_id' => $iid, 'qty' => $n]);
            foreach ($saved as $x) Db::insert('return_evidence', ['return_id' => $rid, 'path' => $x['path'], 'mime' => $x['mime'], 'bytes' => $x['bytes']]);
            Orders::event((int) $o['id'], 'return_requested', self::REASONS[$reason], 'customer', CustomerAuth::id());
            return $rid;
        });
        Jobs::push('notify.return', ['return_id' => $rid, 'what' => 'requested'], 'notify.return:' . $rid . ':requested');
        return Db::one('SELECT * FROM return_requests WHERE id=?', [$rid]);
    }

    private static function move(int $rid, string $to, string $note = ''): array
    {
        return Db::tx(function () use ($rid, $to, $note) {
            $r = Db::one('SELECT * FROM return_requests WHERE id=? FOR UPDATE', [$rid]) ?? throw HttpException::notFound();
            if (!in_array($to, self::TRANSITIONS[$r['status']] ?? [], true)) throw new \DomainException("Return cannot move from {$r['status']} to $to");
            Db::update('return_requests', ['status' => $to, 'staff_note' => trim(($r['staff_note'] ?? '') . "\n" . $note) ?: null], 'id=?', [$rid]);
            Orders::event((int) $r['order_id'], 'return_' . $to, $note, 'staff', StaffAuth::user()['id'] ?? null);
            Audit::log('return.' . $to, 'return', $r['public_id'], ['status' => ['from' => $r['status'], 'to' => $to]], $note);
            return Db::one('SELECT * FROM return_requests WHERE id=?', [$rid]);
        });
    }

    /** Approve and queue the reverse pickup (one reverse shipment per return). While shipping is off staff arrange it by hand. */
    public static function approve(int $rid, string $note = ''): array
    {
        return Db::tx(function () use ($rid, $note) {
            $r = self::move($rid, 'approved', $note);
            $lines = array_map(fn ($i) => ['qty' => (int) $i['rq'], 'weight_g' => (int) ($i['unit_weight_g'] ?: Settings::int('default_parcel_g')), 'length_mm' => (int) $i['length_mm'], 'width_mm' => (int) $i['width_mm'], 'height_mm' => (int) $i['height_mm']],
                Db::all('SELECT oi.*, ri.qty AS rq FROM return_items ri JOIN order_items oi ON oi.id=ri.order_item_id WHERE ri.return_id=?', [$rid]));
            $p = \App\Shipping\Packer::pack($lines, \App\Shipping\Quotes::presets(), 1)[0] ?? null;
            [$l, $w, $h] = $p ? [$p['length_mm'], $p['width_mm'], $p['height_mm']] : array_map('intval', explode('x', Settings::get('default_parcel_dims_mm')));
            $sid = Db::insert('shipments', ['order_id' => $r['order_id'], 'kind' => 'reverse', 'op_key' => "rev:$rid", 'return_id' => $rid, 'provider' => Shipping::providerName(), 'declared_paise' => self::refundDue($rid), 'preset_name' => $p['preset'] ?? '',
                'weight_g' => $p['weight_g'] ?? array_sum(array_map(fn ($x) => $x['qty'] * $x['weight_g'], $lines)), 'length_mm' => $l, 'width_mm' => $w, 'height_mm' => $h]);
            if (Env::shippingMode() !== 'off') Jobs::push('ship.reverse', ['shipment_id' => $sid, 'return_id' => $rid], 'ship.reverse:' . $rid);
            Jobs::push('notify.return', ['return_id' => $rid, 'what' => 'approved'], 'notify.return:' . $rid . ':approved');
            return $r;
        });
    }

    /** Job: book the pickup and get its AWB. Safe to repeat. */
    public static function bookPickup(int $shipmentId, int $rid): void
    {
        Shipping::book($shipmentId);
        $s = Db::one('SELECT * FROM shipments WHERE id=?', [$shipmentId]);
        if (!$s['awb'] && $s['provider_shipment_id']) {
            $a = Shipping::courier()->assignAwb($s['provider_shipment_id'], null);
            Db::update('shipments', ['awb' => $a['awb'], 'courier' => $a['courier'], 'status' => 'pickup_scheduled'], 'id=?', [$shipmentId]);
        }
        if (Db::val('SELECT status FROM return_requests WHERE id=?', [$rid]) === 'approved') self::move($rid, 'pickup_scheduled', 'Pickup booked');
    }

    public static function reject(int $rid, string $reason): array
    {
        if (trim($reason) === '') throw new \DomainException('Give the customer a reason.');
        $r = self::move($rid, 'rejected', $reason);
        Jobs::push('notify.return', ['return_id' => $rid, 'what' => 'rejected'], 'notify.return:' . $rid . ':rejected');
        return $r;
    }

    public static function received(int $rid): array { return self::move($rid, 'received', 'Parcel received at store'); }

    /** @param array<int,string> $outcomes return_item_id => restock|damaged */
    public static function inspect(int $rid, array $outcomes, string $note): array
    {
        return Db::tx(function () use ($rid, $outcomes, $note) {
            $r = Db::one('SELECT * FROM return_requests WHERE id=? FOR UPDATE', [$rid]);
            if ($r['status'] !== 'received') throw new \DomainException('Mark the parcel as received first.');
            $staff = StaffAuth::user()['id'] ?? null;
            foreach (Db::all('SELECT ri.*, oi.variant_id FROM return_items ri JOIN order_items oi ON oi.id=ri.order_item_id WHERE ri.return_id=?', [$rid]) as $it) {
                $o = $outcomes[$it['id']] ?? '';
                if (!in_array($o, ['restock', 'damaged'], true)) throw new \DomainException('Choose restock or damaged for every item.');
                $oi = Db::one('SELECT * FROM order_items WHERE id=? FOR UPDATE', [$it['order_item_id']]);
                Db::update('return_items', ['outcome' => $o, 'value_paise' => Orders::piecesValue($oi, (int) $oi['returned_qty'] + (int) $oi['cancelled_qty'], (int) $it['qty'])], 'id=?', [$it['id']]);
                Db::run('UPDATE order_items SET returned_qty=returned_qty+? WHERE id=?', [$it['qty'], $it['order_item_id']]);
                if ($o === 'restock') Inventory::restock((int) $it['variant_id'], (int) $it['qty'], $rid, $staff);
                else Inventory::returnedDamaged((int) $it['variant_id'], (int) $it['qty'], $rid, $staff);
            }
            return self::move($rid, 'inspected', $note ?: 'Inspected');
        });
    }

    /** Amount the customer paid for the returned pieces (GST included, after every discount). Fixed at inspection so split returns always add up. */
    public static function refundDue(int $rid): int
    {
        $sum = 0;
        foreach (Db::all('SELECT ri.qty AS rq, ri.value_paise, oi.* FROM return_items ri JOIN order_items oi ON oi.id=ri.order_item_id WHERE ri.return_id=?', [$rid]) as $x)
            $sum += $x['value_paise'] !== null ? (int) $x['value_paise'] : Orders::piecesValue($x, min((int) $x['qty'] - (int) $x['rq'], (int) $x['returned_qty'] + (int) $x['cancelled_qty']), (int) $x['rq']);
        return $sum;
    }

    public static function refund(int $rid, int $amount, string $reason, string $channel = 'gateway', string $reference = ''): array
    {
        $r = Db::one('SELECT * FROM return_requests WHERE id=?', [$rid]);
        if ($r['status'] !== 'inspected') throw new \DomainException('Inspect the return before refunding.');
        $reason = $reason ?: 'Return ' . $r['public_id'];
        $ref = $channel === 'gateway' ? Payments::refund((int) $r['order_id'], $amount, $reason, StaffAuth::user()['id'] ?? null, $rid, 'return:' . $rid)
            : Payments::recordRepayment((int) $r['order_id'], $amount, $channel, $reference, $reason, (int) (StaffAuth::user()['id'] ?? 0), $rid);
        Db::update('return_requests', ['refund_id' => $ref['id']], 'id=?', [$rid]);
        $r = self::move($rid, 'refunded', Money::format($amount) . ' refund ' . $ref['status']);
        Jobs::push('notify.return', ['return_id' => $rid, 'what' => 'refunded'], 'notify.return:' . $rid . ':refunded');
        return $r;
    }

    /** Send a replacement instead of money: a ₹0 order linked to the first one. Stock moves like any sale; no invoice, no payment. */
    public static function exchange(int $rid, int $variantId): array
    {
        return Db::tx(function () use ($rid, $variantId) {
            $r = Db::one('SELECT * FROM return_requests WHERE id=? FOR UPDATE', [$rid]);
            if ($r['status'] !== 'inspected') throw new \DomainException('Inspect the return before sending a replacement.');
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$r['order_id']]); $n = (int) Db::val('SELECT SUM(qty) FROM return_items WHERE return_id=?', [$rid]);
            $line = Cart::linesFor([$variantId => $n])[0] ?? throw new \DomainException('That variant does not exist.');
            if ($line['weight_g'] <= 0) throw new \DomainException('The replacement has no parcel weight yet.');
            $line['net'] = self::refundDue($rid);
            $p = \App\Shipping\Packer::pack([$line], \App\Shipping\Quotes::presets(), Settings::int('max_parcels')) ?? throw new \DomainException('The replacement does not fit any package preset.');
            $copy = array_intersect_key($o, array_flip(['customer_id', 'name', 'email', 'phone', 'ship_line1', 'ship_line2', 'ship_city', 'ship_state', 'ship_state_code', 'ship_pin', 'placed_signed_in', 'access_token_hash']));
            $id = Db::insert('orders', $copy + ['kind' => 'exchange', 'parent_order_id' => $o['id'], 'public_id' => strtoupper(substr(bin2hex(random_bytes(8)), 0, 12)), 'number' => Db::nextSeq('order', 1001), 'status' => 'pending_payment', 'payment_status' => 'paid', 'subtotal_paise' => 0, 'total_paise' => 0,
                'idempotency_key' => hash('sha256', 'exchange:' . $rid), 'notes' => 'Replacement for order #' . $o['number'] . ', return ' . $r['public_id']]);
            $iid = Db::insert('order_items', ['order_id' => $id, 'variant_id' => $variantId, 'product_id' => $line['product_id'], 'sku' => $line['sku'], 'name' => $line['name'], 'snapshot' => json_encode(['code' => $line['code'], 'variant' => $line['variant'], 'img' => $line['img'], 'slug' => $line['slug'], 'unit_paise' => 0], JSON_UNESCAPED_UNICODE),
                'qty' => $n, 'unit_price_paise' => 0, 'tax_rate_bp' => $line['tax']['rate_bp'], 'tax_paise' => 0, 'line_total_paise' => 0, 'hsn' => $line['hsn'], 'unit_weight_g' => $line['weight_g'], 'length_mm' => $line['length_mm'], 'width_mm' => $line['width_mm'], 'height_mm' => $line['height_mm']]);
            $value = Money::allocate($line['net'], array_map(fn ($x) => $x['weight_g'], $p));
            Db::update('orders', ['parcels' => json_encode(array_map(fn ($x, $v) => ['items' => [$iid => $x['lines'][0]], 'declared' => $v] + array_intersect_key($x, array_flip(['preset', 'length_mm', 'width_mm', 'height_mm', 'weight_g'])), $p, $value))], 'id=?', [$id]);
            Inventory::reserve($id, [$variantId => $n], 60); Inventory::consume($id);
            Orders::transition($id, 'paid', 'system', null, 'Replacement for order #' . $o['number']);
            Fulfilment::afterConfirmed($id);
            Db::update('return_requests', ['exchange_order_id' => $id, 'exchange_variant_id' => $variantId], 'id=?', [$rid]);
            self::move($rid, 'closed', 'Replacement order created');
            return Db::one('SELECT * FROM orders WHERE id=?', [$id]);
        });
    }

    public static function close(int $rid, string $note = ''): array { return self::move($rid, 'closed', $note); }
}
