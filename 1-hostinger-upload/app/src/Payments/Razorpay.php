<?php
declare(strict_types=1);
namespace App\Payments;

use App\Env;
use App\Http\Client;

/* Razorpay Orders / Payments / Refunds REST API (https://razorpay.com/docs/api/). Keys come only from .env. */
final class Razorpay implements Provider
{
    private const BASE = 'https://api.razorpay.com/v1';

    public function __construct(private ?Client $http = null) { $this->http ??= new Client(); }

    public function name(): string { return 'razorpay'; }

    private function auth(): string { return 'Basic ' . base64_encode(Env::get('RAZORPAY_KEY_ID', '') . ':' . Env::get('RAZORPAY_KEY_SECRET', '')); }

    private function call(string $method, string $path, ?array $body = null, array $extra = []): array
    {
        if (!Env::get('RAZORPAY_KEY_ID') || !Env::get('RAZORPAY_KEY_SECRET')) throw new ProviderError('Razorpay keys are not configured', 401);
        $r = $this->http->request($method, self::BASE . $path, ['Authorization' => $this->auth(), 'Content-Type' => 'application/json'] + $extra, $body === null ? null : json_encode($body));
        $j = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 400) throw new ProviderError('Razorpay ' . $r['status'] . ': ' . ($j['error']['description'] ?? 'request failed'), $r['status']);
        return $j;
    }

    public function createOrder(int $amountPaise, string $receipt, array $notes): array
    {
        $j = $this->call('POST', '/orders', ['amount' => $amountPaise, 'currency' => 'INR', 'receipt' => $receipt, 'notes' => $notes, 'payment_capture' => 1]);
        return ['id' => (string) $j['id']];
    }

    private static function shape(array $j): array
    {
        return ['id' => (string) $j['id'], 'status' => (string) $j['status'], 'amount' => (int) $j['amount'], 'order_id' => (string) ($j['order_id'] ?? ''), 'method' => $j['method'] ?? null, 'error' => $j['error_description'] ?? null, 'currency' => (string) ($j['currency'] ?? 'INR')];
    }

    public function fetchPayment(string $paymentId): array { return self::shape($this->call('GET', '/payments/' . rawurlencode($paymentId))); }

    public function orderPayments(string $orderId): array { return array_map([self::class, 'shape'], $this->call('GET', '/orders/' . rawurlencode($orderId) . '/payments')['items'] ?? []); }

    public function findRefund(string $paymentId, string $ref): ?array
    {
        foreach ($this->call('GET', '/payments/' . rawurlencode($paymentId) . '/refunds')['items'] ?? [] as $r) if (($r['notes']['ref'] ?? '') === $ref) return ['id' => (string) $r['id'], 'status' => self::refundStatus((string) $r['status'])];
        return null;
    }

    private static function refundStatus(string $s): string { return in_array($s, ['processed', 'failed'], true) ? $s : 'pending'; }

    public function capture(string $paymentId, int $amountPaise): array
    {
        return $this->call('POST', '/payments/' . rawurlencode($paymentId) . '/capture', ['amount' => $amountPaise, 'currency' => 'INR']);
    }

    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array
    {
        // X-Refund-Idempotency makes a repeated request return the first refund instead of creating another one
        $j = $this->call('POST', '/payments/' . rawurlencode($paymentId) . '/refund', ['amount' => $amountPaise, 'speed' => 'normal', 'notes' => $notes], ['X-Refund-Idempotency' => $idempotencyKey]);
        return ['id' => (string) $j['id'], 'status' => self::refundStatus((string) $j['status'])];
    }

    public function checkoutSignatureOk(string $orderId, string $paymentId, string $signature): bool
    {
        $secret = (string) Env::get('RAZORPAY_KEY_SECRET', '');
        return $secret !== '' && hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $secret), $signature); // no secret configured = nothing can be genuine
    }

    public function webhookSignatureOk(string $rawBody, string $signature): bool
    {
        $secret = (string) Env::get('RAZORPAY_WEBHOOK_SECRET', '');
        return $secret !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public function publicConfig(): array { return ['key' => Env::get('RAZORPAY_KEY_ID', ''), 'script' => 'https://checkout.razorpay.com/v1/checkout.js']; }

    /** Settlement recon for one day (used by the reconcile job). */
    public function settlementRecon(int $y, int $m, int $d): array
    {
        return $this->call('GET', "/settlements/recon/combined?year=$y&month=$m&day=$d&count=1000")['items'] ?? [];
    }
}
