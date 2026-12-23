<?php
declare(strict_types=1);
namespace App\Payments;

/* Our contract for a payment gateway. Razorpay (test/live) and the staging simulator both implement it. */
interface Provider
{
    public function name(): string;
    /** @return array{id:string} */
    public function createOrder(int $amountPaise, string $receipt, array $notes): array;
    /** @return array{id:string,status:string,amount:int,order_id:string,method:?string,error:?string} */
    public function fetchPayment(string $paymentId): array;
    public function capture(string $paymentId, int $amountPaise): array;
    /** Every payment attempt for one gateway order. @return array<int,array{id:string,status:string,amount:int,order_id:string,method:?string,error:?string,currency:string}> */
    public function orderPayments(string $orderId): array;
    /** Look a refund up by our own reference (used after a timeout). @return ?array{id:string,status:string} */
    public function findRefund(string $paymentId, string $ref): ?array;
    /** @return array{id:string,status:string} status: processed|pending|failed */
    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array;
    public function checkoutSignatureOk(string $orderId, string $paymentId, string $signature): bool;
    public function webhookSignatureOk(string $rawBody, string $signature): bool;
    /** Public settings for the browser checkout (never the secret). */
    public function publicConfig(): array;
}
