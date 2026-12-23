<?php
declare(strict_types=1);
namespace App\Payments;

use App\Db;
use App\Env;

/* Staging payment gateway. Behaves like Razorpay's contract (ids, HMAC signatures, webhooks) but moves no money.
   Its secrets are fixed test values so tests and the acceptance journey can sign payloads. */
class Simulator implements Provider
{
    public const KEY_SECRET = 'sim_key_secret_not_for_production';
    public const WEBHOOK_SECRET = 'sim_webhook_secret_not_for_production';

    public function name(): string { return 'simulator'; }

    public function createOrder(int $amountPaise, string $receipt, array $notes): array
    {
        $id = 'order_SIM' . strtoupper(bin2hex(random_bytes(6)));
        Db::insert('sim_gateway', ['kind' => 'order', 'ref' => $id, 'amount_paise' => $amountPaise, 'status' => 'created', 'data' => json_encode(['receipt' => $receipt])]);
        return ['id' => $id];
    }

    /** Called by the simulated checkout page: the "customer" pays (or fails). Returns what the browser would post back. */
    public function pay(string $orderId, bool $succeed, string $status = ''): array
    {
        $o = Db::one("SELECT * FROM sim_gateway WHERE kind='order' AND ref=?", [$orderId]) ?? throw new ProviderError('unknown order', 404);
        $pid = 'pay_SIM' . strtoupper(bin2hex(random_bytes(6)));
        Db::insert('sim_gateway', ['kind' => 'payment', 'ref' => $pid, 'amount_paise' => $o['amount_paise'], 'status' => $status ?: ($succeed ? 'captured' : 'failed'), 'data' => json_encode(['order_id' => $orderId])]);
        return ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $pid, 'razorpay_signature' => hash_hmac('sha256', $orderId . '|' . $pid, self::KEY_SECRET), 'amount' => (int) $o['amount_paise']];
    }

    public function fetchPayment(string $paymentId): array
    {
        if (self::$down) throw new ProviderError('Simulated gateway timeout', 0);
        $p = Db::one("SELECT * FROM sim_gateway WHERE kind='payment' AND ref=?", [$paymentId]) ?? throw new ProviderError('unknown payment', 404);
        $d = json_decode($p['data'], true);
        return ['id' => $paymentId, 'status' => $p['status'], 'amount' => (int) $p['amount_paise'], 'order_id' => $d['order_id'], 'method' => 'upi', 'error' => $p['status'] === 'failed' ? 'Simulated decline' : null, 'currency' => 'INR'];
    }

    /** Tests: make the gateway unreachable. */
    public static bool $down = false;

    public function orderPayments(string $orderId): array
    {
        if (self::$down) throw new ProviderError('Simulated gateway timeout', 0);
        return array_map(fn ($r) => $this->fetchPayment($r['ref']), Db::all("SELECT ref FROM sim_gateway WHERE kind='payment' AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.order_id'))=? ORDER BY id", [$orderId]));
    }

    public function findRefund(string $paymentId, string $ref): ?array
    {
        $r = Db::one("SELECT ref FROM sim_gateway WHERE kind='refund' AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.key'))=?", [$ref]);
        return $r ? ['id' => $r['ref'], 'status' => 'processed'] : null;
    }

    public function capture(string $paymentId, int $amountPaise): array { Db::run("UPDATE sim_gateway SET status='captured' WHERE kind='payment' AND ref=?", [$paymentId]); return ['status' => 'captured']; }

    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array
    {
        $existing = Db::one("SELECT ref FROM sim_gateway WHERE kind='refund' AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.key'))=?", [$idempotencyKey]);
        if ($existing) return ['id' => $existing['ref'], 'status' => 'processed'];
        $id = 'rfnd_SIM' . strtoupper(bin2hex(random_bytes(6)));
        Db::insert('sim_gateway', ['kind' => 'refund', 'ref' => $id, 'amount_paise' => $amountPaise, 'status' => 'processed', 'data' => json_encode(['payment_id' => $paymentId, 'key' => $idempotencyKey])]);
        return ['id' => $id, 'status' => 'processed'];
    }

    public function checkoutSignatureOk(string $orderId, string $paymentId, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, self::KEY_SECRET), $signature);
    }

    public function webhookSignatureOk(string $rawBody, string $signature): bool { return hash_equals(hash_hmac('sha256', $rawBody, self::WEBHOOK_SECRET), $signature); }

    public function publicConfig(): array { return ['key' => 'rzp_sim', 'script' => null]; }

    /** Build a Razorpay-shaped webhook body + signature (used by the simulator page and by tests to replay events). */
    public static function webhook(string $event, array $entity, string $entityName = 'payment'): array
    {
        $body = json_encode(['entity' => 'event', 'event' => $event, 'contains' => [$entityName], 'payload' => [$entityName => ['entity' => $entity]], 'created_at' => time()]);
        return [$body, hash_hmac('sha256', $body, self::WEBHOOK_SECRET), 'evt_SIM' . substr(sha1($body), 0, 14)];
    }

    public static function enabled(): bool { return Env::paymentsMode() === 'simulate'; }
}
