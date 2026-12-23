<?php
declare(strict_types=1);
namespace App\Shipping;

use App\Payments\ProviderError;

/* Shipping is switched off: every courier call fails clearly. Nothing is ever simulated for a real order; staff enter the courier and AWB by hand. */
final class Disabled implements Courier
{
    private function no(): never { throw new ProviderError('Courier booking is switched off. Enter the courier and tracking number by hand.', 409); }
    public function name(): string { return 'manual'; }
    public function rates(string $fromPin, string $toPin, int $weightG, bool $cod, int $declaredPaise, array $dimsMm): array { $this->no(); }
    public function createOrder(array $order, array $items, array $shipment): array { $this->no(); }
    public function findOrder(string $ref): ?array { $this->no(); }
    public function cancelOrder(string $providerOrderId): void { $this->no(); }
    public function assignAwb(string $shipmentId, ?int $courierId): array { $this->no(); }
    public function schedulePickup(array $shipmentIds): array { $this->no(); }
    public function label(array $shipmentIds): string { $this->no(); }
    public function manifest(array $shipmentIds): string { $this->no(); }
    public function track(string $awb): array { $this->no(); }
    public function createReturn(array $order, array $items, array $shipment): array { $this->no(); }
    public function ndrAction(string $awb, string $action, string $comment): array { $this->no(); }
}
