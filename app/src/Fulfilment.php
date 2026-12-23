<?php
declare(strict_types=1);
namespace App;

/* What happens once an order is paid (or a COD order confirmed): invoice, email, one shipment row per agreed parcel, booking job.
   Called INSIDE the transaction that changes the order, so a crash can never leave a paid order without its jobs.
   Every step has a unique key, so replays and retries never create a second invoice, parcel or booking. */
final class Fulfilment
{
    public static function afterConfirmed(int $orderId): void
    {
        $o = Db::one('SELECT * FROM orders WHERE id=?', [$orderId]);
        if ($o['kind'] === 'sale') Jobs::push('invoice.issue', ['order_id' => $orderId], 'invoice:' . $orderId);
        Jobs::push('notify.order_confirmed', ['order_id' => $orderId], 'notify.confirmed:' . $orderId);
        self::parcels($o);
        self::queueBooking($o);
    }

    /** Create the forward shipments from the snapshot taken when the customer accepted the price. */
    private static function parcels(array $o): void
    {
        $id = (int) $o['id'];
        if (Db::val("SELECT 1 FROM shipments WHERE order_id=? AND kind='forward'", [$id])) return;
        $parcels = json_decode((string) $o['parcels'], true) ?: self::legacyParcel($id);
        // each COD parcel collects its own goods plus its share of the delivery and COD charges; together exactly the order total
        $w = array_map(fn ($p) => max(1, (int) $p['declared']), $parcels); $shipParts = Money::allocate((int) $o['shipping_paise'], $w); $feeParts = Money::allocate((int) $o['cod_fee_paise'], $w);
        $costParts = Money::allocate((int) $o['freight_est_paise'], array_map(fn ($p) => max(1, (int) ($p['chargeable_g'] ?? $p['weight_g'])), $parcels));
        foreach (array_values($parcels) as $n => $p) {
            $sid = Db::insert('shipments', ['order_id' => $id, 'kind' => 'forward', 'op_key' => "fwd:$id:" . ($n + 1), 'parcel_no' => $n + 1, 'parcel_count' => count($parcels), 'provider' => Shipping\Shipping::providerName(),
                'preset_name' => $p['preset'], 'weight_g' => $p['weight_g'], 'length_mm' => $p['length_mm'], 'width_mm' => $p['width_mm'], 'height_mm' => $p['height_mm'], 'declared_paise' => $p['declared'],
                'cod_amount_paise' => $o['payment_method'] !== 'cod' ? 0 : (count($parcels) === 1 ? (int) $o['total_paise'] : $p['declared'] + $shipParts[$n] + $feeParts[$n]), 'freight_est_paise' => $o['freight_est_paise'] === null ? null : $costParts[$n], 'wanted_courier_id' => $o['courier_id']]);
            foreach ($p['items'] as $item => $qty) Db::insert('shipment_items', ['shipment_id' => $sid, 'order_item_id' => $item, 'qty' => $qty]);
        }
    }

    /** Orders placed before parcels were stored: one parcel from the order's own numbers; staff must check it before dispatch. */
    private static function legacyParcel(int $id): array
    {
        [$l, $w, $h] = array_map('intval', explode('x', Settings::get('default_parcel_dims_mm')));
        $items = Orders::items($id); $g = 0;
        foreach ($items as $i) $g += (int) ($i['unit_weight_g'] ?: Settings::int('default_parcel_g')) * (int) $i['qty'];
        return [['preset' => '', 'length_mm' => $l, 'width_mm' => $w, 'height_mm' => $h, 'weight_g' => max(100, $g), 'declared' => array_sum(array_column($items, 'line_total_paise')), 'items' => array_column($items, 'qty', 'id')]];
    }

    public static function queueBooking(array $o): void
    {
        if (Env::shippingMode() === 'off' || $o['cod_check'] === 'to_verify' || $o['hold_reason']) return; // manual dispatch, unverified COD and orders on hold wait for staff
        foreach (Db::all("SELECT id FROM shipments WHERE order_id=? AND kind='forward' AND provider_shipment_id IS NULL AND status IN ('pending','failed')", [$o['id']]) as $s) Jobs::push('ship.book', ['shipment_id' => (int) $s['id']], 'ship.book:' . $s['id']);
    }
}
