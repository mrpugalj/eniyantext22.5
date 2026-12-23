<?php
declare(strict_types=1);
namespace App\Shipping;

/* Our contract for a courier aggregator. Shiprocket (live) and the staging simulator implement it; Disabled is used while shipping is off. */
interface Courier
{
    public function name(): string;
    /**
     * rate_paise = everything the courier charges for this parcel; cod_paise = the COD part inside it (0 for prepaid).
     * @param int[] $dimsMm outer length, width, height
     * @return array<int,array{id:int,name:string,rate_paise:int,cod_paise:int,etd_days:?int,cod:bool}>
     */
    public function rates(string $fromPin, string $toPin, int $weightG, bool $cod, int $declaredPaise, array $dimsMm): array;
    /** @param array $shipment row plus 'ref' (our unique order reference for this parcel) and 'money' (sub_total, shipping, cod_fee in paise) @return array{order_id:string,shipment_id:string} */
    public function createOrder(array $order, array $items, array $shipment): array;
    /** Look a booking up by our reference. Used after a timeout, before anything is sent again. @return ?array{order_id:string,shipment_id:string} */
    public function findOrder(string $ref): ?array;
    public function cancelOrder(string $providerOrderId): void;
    /** @return array{awb:string,courier:string,courier_id:int} */
    public function assignAwb(string $shipmentId, ?int $courierId): array;
    public function schedulePickup(array $shipmentIds): array;
    /** @return string URL of the label PDF */
    public function label(array $shipmentIds): string;
    public function manifest(array $shipmentIds): string;
    /** @return array{status:string,events:array<int,array{status:string,location:string,note:string,at:string}>} */
    public function track(string $awb): array;
    /** @return array{order_id:string,shipment_id:string} */
    public function createReturn(array $order, array $items, array $shipment): array;
    public function ndrAction(string $awb, string $action, string $comment): array;
}
