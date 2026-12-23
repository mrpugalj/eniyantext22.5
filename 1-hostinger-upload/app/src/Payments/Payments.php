<?php
declare(strict_types=1);
namespace App\Payments;

use App\Alerts;
use App\Audit;
use App\Db;
use App\Env;
use App\Fulfilment;
use App\Inventory;
use App\Jobs;
use App\Orders;
use App\Security;

/* Money in and out. An order becomes "paid" only after the gateway confirms a capture of exactly the order total —
   from the browser callback (signature + server fetch) or the signed webhook, whichever arrives first. Both paths are idempotent. */
final class Payments
{
    private static ?Provider $provider = null;

    public static function provider(): Provider
    {
        if (self::$provider) return self::$provider;
        // OFF uses the real adapter too: refunds and late webhooks of earlier orders still need the real signature check.
        // The simulator's secrets are public, so it may only answer in simulate mode.
        return Env::paymentsMode() === 'simulate' ? new Simulator() : new Razorpay();
    }

    public static function useProvider(?Provider $p): void { self::$provider = $p; }

    /** Create (or reuse) the gateway order for an unpaid order. */
    public static function start(array $order): array
    {
        if ($order['status'] !== 'pending_payment') throw new \DomainException('This order is not waiting for payment.');
        if (Env::paymentsMode() === 'off') throw new \DomainException('Online payment is switched off.');
        $p = self::provider();
        $existing = Db::one("SELECT * FROM payments WHERE order_id=? AND status='created' AND provider=? AND amount_paise=? ORDER BY id DESC LIMIT 1", [$order['id'], $p->name(), $order['total_paise']]);
        if ($existing) return $existing;
        $g = $p->createOrder((int) $order['total_paise'], 'ETM-' . $order['number'], ['order' => (string) $order['number']]);
        $id = Db::insert('payments', ['order_id' => $order['id'], 'provider' => $p->name(), 'provider_order_id' => $g['id'], 'amount_paise' => $order['total_paise']]);
        Orders::event((int) $order['id'], 'payment_started', 'Payment window opened');
        return Db::one('SELECT * FROM payments WHERE id=?', [$id]);
    }

    /** Browser came back from checkout. Never trust it alone: the gateway order must be one we created for THIS order, the signature must match, then the gateway is asked. */
    public static function verifyCheckout(string $providerOrderId, string $paymentId, string $signature, ?int $orderId = null): array
    {
        $p = self::provider();
        $row = Db::one('SELECT * FROM payments WHERE provider_order_id=? AND provider=?', [$providerOrderId, $p->name()]);
        if (!$row || ($orderId !== null && (int) $row['order_id'] !== $orderId)) return ['ok' => false, 'message' => 'This payment does not belong to this order.'];
        $good = $p->checkoutSignatureOk($row['provider_order_id'], $paymentId, $signature);
        Db::update('payments', ['signature_ok' => $good ? 1 : 0], 'id=?', [$row['id']]);
        if (!$good) {
            Alerts::raise('payment_signature', 'A checkout callback had an invalid signature');
            return ['ok' => false, 'message' => 'We could not verify this payment. If money was taken, it will be confirmed or refunded automatically.'];
        }
        try {
            $pay = $p->fetchPayment($paymentId);
            if ($pay['order_id'] !== $providerOrderId) return ['ok' => false, 'message' => 'Payment does not match this order.'];
            if ($pay['status'] === 'authorized') $pay = self::captureIfWanted($row, $pay);
        } catch (ProviderError $e) {
            Jobs::push('payment.sync', ['order_id' => (int) $row['order_id']], 'payment.sync:' . $row['id'] . ':' . gmdate('YmdHi'), 60);
            return ['ok' => false, 'pending' => true, 'message' => 'Your payment is being confirmed with the bank. This page updates by itself; please do not pay again.'];
        }
        if ($pay['status'] === 'authorized') return ['ok' => false, 'pending' => true, 'message' => 'Your payment is being confirmed with the bank.'];
        if ($pay['status'] !== 'captured') {
            self::markFailed($providerOrderId, $paymentId, (string) ($pay['error'] ?? 'Payment not completed'));
            return ['ok' => false, 'message' => 'The payment did not go through. You can try again.'];
        }
        $r = self::markCaptured($providerOrderId, $paymentId, (int) $pay['amount'], (string) $pay['method'], 'checkout', (string) ($pay['currency'] ?? 'INR'));
        return ['ok' => $r !== 'mismatch', 'result' => $r, 'message' => $r === 'mismatch' ? 'We received a payment that does not match the order total. Our team will contact you.' : ''];
    }

    /** Capture an authorised payment only while the order still wants it and the amount is right. Otherwise the bank releases it. */
    private static function captureIfWanted(array $row, array $pay): array
    {
        $o = Db::one('SELECT status, total_paise FROM orders WHERE id=?', [$row['order_id']]);
        if (!in_array($o['status'], ['pending_payment', 'expired'], true) || (int) $pay['amount'] !== (int) $o['total_paise']) return $pay;
        self::provider()->capture($pay['id'], (int) $pay['amount']);
        return self::provider()->fetchPayment($pay['id']); // only the gateway's own word counts
    }

    /** Ask the gateway what happened to an order's payments. Used by the "check again" button, the hold timer and the background sweep. Returns true when the order is paid now. */
    public static function sync(int $orderId): bool
    {
        $p = self::provider();
        foreach (Db::all('SELECT * FROM payments WHERE order_id=? AND provider=? AND status<>? ORDER BY id DESC LIMIT 5', [$orderId, $p->name(), 'captured']) as $row) {
            Db::update('payments', ['checked_at' => Db::now()], 'id=?', [$row['id']]);
            foreach ($p->orderPayments($row['provider_order_id']) as $pay) {
                if ($pay['status'] === 'authorized') $pay = self::captureIfWanted($row, $pay);
                if ($pay['status'] === 'captured') self::markCaptured($row['provider_order_id'], $pay['id'], (int) $pay['amount'], (string) $pay['method'], 'sync', (string) ($pay['currency'] ?? 'INR'));
            }
        }
        return in_array(Db::val('SELECT payment_status FROM orders WHERE id=?', [$orderId]), ['paid', 'partially_refunded', 'refunded'], true);
    }

    /** Background: unfinished payments of the last day whose webhook may have been lost. */
    public static function sweep(): int
    {
        if (Env::paymentsMode() === 'off') return 0;
        $n = 0;
        foreach (Db::all("SELECT DISTINCT o.id FROM orders o JOIN payments p ON p.order_id=o.id WHERE o.status IN ('pending_payment','expired') AND p.status<>'captured' AND p.created_at BETWEEN UTC_TIMESTAMP() - INTERVAL 1 DAY AND UTC_TIMESTAMP() - INTERVAL 3 MINUTE
                          AND (p.checked_at IS NULL OR p.checked_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE) LIMIT 20") as $o) { try { if (self::sync((int) $o['id'])) $n++; } catch (ProviderError) { break; } }
        return $n;
    }

    /**
     * Idempotent capture handling. Returns: paid | already | mismatch | late_paid | late_oversold | unknown
     */
    public static function markCaptured(string $providerOrderId, string $paymentId, int $amount, string $method, string $source, string $currency = 'INR'): string
    {
        $result = Db::tx(function () use ($providerOrderId, $paymentId, $amount, $method, $source, $currency) {
            $pay = Db::one('SELECT * FROM payments WHERE provider_order_id=? AND provider=? FOR UPDATE', [$providerOrderId, self::provider()->name()]);
            if (!$pay) {
                Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, actual_paise, detail) VALUES (?,?,?,?)', ['capture_unknown_order', $paymentId, $amount, "Gateway order $providerOrderId not found"]);
                return 'unknown';
            }
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$pay['order_id']]);
            if ($pay['status'] === 'captured') {
                if ($pay['provider_payment_id'] !== $paymentId) {
                    // a second, different payment for the same gateway order — must be refunded by finance
                    Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?)', ['duplicate_capture', $paymentId, 0, $amount, 'Order #' . $o['number'] . ' already paid by ' . $pay['provider_payment_id']]);
                    return 'mismatch';
                }
                return 'already';
            }
            Db::update('payments', ['status' => 'captured', 'provider_payment_id' => $paymentId, 'method' => mb_substr($method, 0, 32), 'captured_at' => Db::now(), 'confirmed_via' => $source, 'error_reason' => null] + ($currency === 'INR' ? [] : ['error_reason' => "Currency $currency"]), 'id=?', [$pay['id']]);
            if ($currency !== 'INR' || $amount !== (int) $o['total_paise'] || $amount !== (int) $pay['amount_paise']) {
                Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?)', ['amount_mismatch', $paymentId, $o['total_paise'], $amount, 'Order #' . $o['number']]);
                Orders::event((int) $o['id'], 'payment_mismatch', "Captured $amount paise, expected {$o['total_paise']}", 'provider');
                return 'mismatch';
            }
            $late = $o['status'] === 'expired';
            if (!in_array($o['status'], ['pending_payment', 'expired'], true)) {
                Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, expected_paise, actual_paise, detail) VALUES (?,?,?,?,?)', ['capture_on_closed_order', $paymentId, 0, $amount, 'Order #' . $o['number'] . ' was ' . $o['status']]);
                return 'mismatch';
            }
            $stockOk = $late ? Inventory::sellWithoutHold((int) $o['id'], self::itemQty((int) $o['id'])) : Inventory::consume((int) $o['id']);
            Db::update('orders', ['payment_status' => 'paid', 'first_paid_at' => $o['first_paid_at'] ?? Db::now(), 'confirmed_at' => $o['confirmed_at'] ?? Db::now()], 'id=?', [$o['id']]);
            Orders::transition((int) $o['id'], 'paid', 'system', null, "Payment $paymentId captured via $source");
            if ($late && !$stockOk) {
                Db::update('orders', ['hold_reason' => 'out_of_stock'], 'id=?', [$o['id']]);
                Orders::event((int) $o['id'], 'oversold', 'Paid after hold expired and the stock was sold — refund or source stock', 'system');
                return 'late_oversold';
            }
            Fulfilment::afterConfirmed((int) $o['id']); // same transaction: a paid order always has its invoice, email and booking jobs
            return $late ? 'late_paid' : 'paid';
        });
        if ($result === 'mismatch' || $result === 'late_oversold') Alerts::raise('payment_mismatch', 'A payment needs review in Payments → Mismatches');
        return $result;
    }

    private static function itemQty(int $orderId): array
    {
        $q = []; foreach (Orders::items($orderId) as $i) $q[(int) $i['variant_id']] = ($q[(int) $i['variant_id']] ?? 0) + (int) $i['qty'];
        return $q;
    }

    public static function markFailed(string $providerOrderId, string $paymentId, string $reason): void
    {
        $pay = Db::one('SELECT * FROM payments WHERE provider_order_id=?', [$providerOrderId]);
        if (!$pay || $pay['status'] === 'captured') return;
        Db::update('payments', ['status' => 'failed', 'checked_at' => Db::now(), 'error_reason' => mb_substr($reason, 0, 255)], 'id=? AND status<>?', [$pay['id'], 'captured']);
        Orders::event((int) $pay['order_id'], 'payment_failed', mb_substr($reason, 0, 255), 'provider');
    }

    /* ---------------- webhooks ---------------- */

    /** Store every signed event once; process it; replays are acknowledged without re-processing. */
    public static function handleWebhook(string $raw, string $signature, string $eventId): array
    {
        $p = self::provider();
        if (strlen($raw) > 262144) return [413, 'too large'];
        $ok = $p->webhookSignatureOk($raw, $signature);
        $j = json_decode($raw, true);
        if (!$ok || !is_array($j)) {
            Alerts::raise('webhook_signature', 'Payment webhook with a bad signature was rejected');
            return [401, 'bad signature'];
        }
        $key = $eventId !== '' ? $eventId : hash('sha256', $raw);
        $ins = Db::run('INSERT IGNORE INTO provider_events (provider, event_key, event_type, signature_ok, payload_redacted) VALUES (?,?,?,?,?)',
            ['razorpay', $key, (string) ($j['event'] ?? 'unknown'), 1, json_encode(self::essentials($j))])->rowCount();
        if (!$ins) {
            $done = Db::val("SELECT processed_at FROM provider_events WHERE provider='razorpay' AND event_key=?", [$key]);
            if ($done) return [200, 'duplicate'];
        }
        try {
            self::process($j);
            Db::run("UPDATE provider_events SET processed_at=UTC_TIMESTAMP(), error=NULL, attempts=attempts+1 WHERE provider='razorpay' AND event_key=?", [$key]);
            return [200, 'ok'];
        } catch (\Throwable $t) {
            Db::run("UPDATE provider_events SET error=?, attempts=attempts+1 WHERE provider='razorpay' AND event_key=?", [mb_substr($t->getMessage(), 0, 255), $key]);
            Jobs::push('events.retry', ['key' => $key], 'events.retry:' . $key, 60);
            return [500, 'queued for retry'];
        }
    }

    /** Only what we need to process and prove an event: ids, amounts and outcomes. No customer or card details are stored. */
    private static function essentials(array $j): array
    {
        $keep = ['payment' => ['id', 'order_id', 'amount', 'currency', 'status', 'method', 'error_code', 'error_description'], 'refund' => ['id', 'payment_id', 'amount', 'currency', 'status', 'receipt', 'notes'], 'dispute' => ['id', 'payment_id', 'amount', 'reason_code', 'status', 'respond_by'], 'order' => ['id', 'amount', 'amount_paid', 'status']];
        $out = ['event' => (string) ($j['event'] ?? ''), 'created_at' => $j['created_at'] ?? null, 'payload' => []];
        foreach ($keep as $k => $f) if (is_array($e = $j['payload'][$k]['entity'] ?? null)) { $e = array_intersect_key($e, array_flip($f)); if (isset($e['notes'])) $e['notes'] = ['ref' => (string) ($e['notes']['ref'] ?? '')]; $out['payload'][$k]['entity'] = $e; }
        return $out;
    }

    /** Re-run a stored event (used by retry job and admin "replay"). Needs the original body, so we keep the unredacted ids only. */
    public static function process(array $j): void
    {
        $ev = (string) ($j['event'] ?? '');
        $pay = $j['payload']['payment']['entity'] ?? null;
        switch ($ev) {
            case 'payment.captured':
            case 'order.paid':
                if ($pay && ($pay['status'] ?? 'captured') === 'captured') self::markCaptured((string) $pay['order_id'], (string) $pay['id'], (int) $pay['amount'], (string) ($pay['method'] ?? ''), 'webhook', (string) ($pay['currency'] ?? 'INR'));
                break;
            case 'payment.authorized': // not money yet: capture it if the order still wants it, then trust only what the gateway answers
                if ($pay && ($row = Db::one('SELECT * FROM payments WHERE provider_order_id=? AND provider=?', [(string) $pay['order_id'], self::provider()->name()])) && $row['status'] !== 'captured') {
                    $p = self::captureIfWanted($row, ['id' => (string) $pay['id'], 'amount' => (int) $pay['amount'], 'status' => 'authorized', 'method' => $pay['method'] ?? '']);
                    if ($p['status'] === 'captured') self::markCaptured((string) $pay['order_id'], (string) $pay['id'], (int) $p['amount'], (string) $p['method'], 'webhook');
                    else Db::run("UPDATE payments SET status='authorized' WHERE id=? AND status='created'", [$row['id']]);
                }
                break;
            case 'payment.failed':
                if ($pay) self::markFailed((string) $pay['order_id'], (string) $pay['id'], (string) ($pay['error_description'] ?? 'failed'));
                break;
            case 'refund.processed':
            case 'refund.failed':
                $r = $j['payload']['refund']['entity'] ?? null;
                if ($r && !self::refundUpdated((string) $r['id'], $ev === 'refund.processed' ? 'processed' : 'failed', (string) ($r['notes']['ref'] ?? '')))
                    Db::run('INSERT IGNORE INTO recon_mismatches (kind, ref, actual_paise, detail) VALUES (?,?,?,?)', ['refund_outside', (string) $r['id'], (int) ($r['amount'] ?? 0), 'Refund made outside this admin for payment ' . ($r['payment_id'] ?? '')]);
                break;
            case 'payment.dispute.created':
            case 'payment.dispute.won':
            case 'payment.dispute.lost':
            case 'payment.dispute.closed':
                $d = $j['payload']['dispute']['entity'] ?? null;
                if ($d) {
                    Db::run('INSERT INTO disputes (provider_dispute_id, provider_payment_id, amount_paise, reason, status, respond_by) VALUES (?,?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE status=VALUES(status)', [$d['id'], $d['payment_id'] ?? '', (int) ($d['amount'] ?? 0), (string) ($d['reason_code'] ?? ''), (string) ($d['status'] ?? substr($ev, 16)), isset($d['respond_by']) ? gmdate('Y-m-d H:i:s', (int) $d['respond_by']) : null]);
                    Alerts::raise('dispute', 'A payment dispute needs a response');
                }
                break;
        }
    }

    /* ---------------- refunds ---------------- */

    /** Money that can still go back: what was received minus refunds that are done or on their way. */
    public static function refundable(array $o): int
    {
        if (!in_array($o['payment_status'], ['paid', 'partially_refunded', 'cod_collected'], true)) return 0;
        $received = $o['payment_method'] === 'cod' ? (int) Db::val("SELECT COALESCE(SUM(cod_amount_paise),0) FROM shipments WHERE order_id=? AND kind='forward' AND status='delivered'", [$o['id']]) : (int) $o['total_paise'];
        return max(0, $received - (int) Db::val("SELECT COALESCE(SUM(amount_paise),0) FROM refunds WHERE order_id=? AND status IN ('pending','processed')", [$o['id']]));
    }

    /** Full or partial refund to the original payment method. Caller must have checked the payments.refund permission. */
    public static function refund(int $orderId, int $amount, string $reason, ?int $staffId, ?int $returnId = null, string $requestKey = ''): array
    {
        if ($amount <= 0) throw new \InvalidArgumentException('Refund amount must be more than zero.');
        if (trim($reason) === '') throw new \InvalidArgumentException('A reason is required.');
        $key = hash('sha256', $requestKey !== '' ? $requestKey : "order:$orderId:return:" . ($returnId ?? 'none') . ":$amount");
        if ($r = Db::one("SELECT * FROM refunds WHERE idempotency_key=? AND status<>'failed'", [$key])) return $r;

        $id = Db::tx(function () use ($orderId, $amount, $reason, $staffId, $returnId, $key) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if ($o['payment_method'] !== 'prepaid' || !in_array($o['payment_status'], ['paid', 'partially_refunded'], true)) throw new \DomainException('Only paid online orders can be refunded here.');
            $left = self::refundable($o);
            if ($amount > $left) throw new \DomainException('At most ' . \App\Money::format($left) . ' can still be refunded.');
            $pay = Db::one("SELECT * FROM payments WHERE order_id=? AND status='captured' ORDER BY id DESC LIMIT 1", [$orderId]) ?? throw new \DomainException('No captured payment found.');
            if ($old = Db::one('SELECT id FROM refunds WHERE idempotency_key=?', [$key])) { Db::update('refunds', ['status' => 'pending', 'amount_paise' => $amount, 'last_error' => null], 'id=?', [$old['id']]); return (int) $old['id']; }
            return Db::insert('refunds', ['order_id' => $orderId, 'payment_id' => $pay['id'], 'idempotency_key' => $key, 'amount_paise' => $amount, 'reason' => mb_substr($reason, 0, 255), 'return_id' => $returnId, 'staff_id' => $staffId]);
        });
        Audit::log('payment.refund_requested', 'order', $orderId, ['amount_paise' => $amount, 'return_id' => $returnId], $reason);
        self::sendRefund($id);
        $r = Db::one('SELECT * FROM refunds WHERE id=?', [$id]);
        if ($r['status'] === 'failed') throw new \DomainException('The gateway refused the refund: ' . $r['last_error']);
        return $r;
    }

    /**
     * Send (or safely re-send) one refund. The same idempotency key is used until the gateway gives a clear answer; after a timeout
     * the gateway is asked first. An unclear refund stays "pending" and keeps blocking its amount, so it can never be paid twice.
     */
    public static function sendRefund(int $refundId, bool $fromJob = false): void
    {
        $r = Db::one('SELECT r.*, p.provider_payment_id FROM refunds r JOIN payments p ON p.id=r.payment_id WHERE r.id=?', [$refundId]);
        if (!$r || $r['status'] !== 'pending' || $r['channel'] !== 'gateway' || $r['provider_refund_id']) return;
        $p = self::provider(); $ref = substr($r['idempotency_key'], 0, 36) . '-' . (int) $r['attempts'];
        try {
            $g = $r['unsure'] ? $p->findRefund((string) $r['provider_payment_id'], $ref) : null;
            $g ??= $p->refund((string) $r['provider_payment_id'], (int) $r['amount_paise'], $ref, ['ref' => $ref, 'reason' => mb_substr($r['reason'], 0, 100)]);
            Db::update('refunds', ['provider_refund_id' => $g['id'], 'unsure' => 0, 'last_error' => null], 'id=?', [$refundId]);
            if ($g['status'] !== 'pending') self::refundUpdated($g['id'], $g['status']);
        } catch (ProviderError $e) {
            if ($e->getCode() === 0 || $e->getCode() >= 500 || $e->getCode() === 429) {
                Db::update('refunds', ['unsure' => 1, 'last_error' => mb_substr($e->getMessage(), 0, 255)], 'id=?', [$refundId]);
                if ($fromJob) throw $e; // the queue retries with a growing delay and alerts staff if it never succeeds
                Jobs::push('refund.send', ['refund_id' => $refundId], 'refund.send:' . $refundId . ':' . (int) $r['attempts'], 60, 8);
                return;
            }
            Db::run("UPDATE refunds SET status='failed', attempts=attempts+1, last_error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 255), $refundId]);
            Orders::event((int) $r['order_id'], 'refund_failed', $e->getMessage(), 'provider');
            Alerts::raise('refund_failed', 'A refund failed at the gateway');
        }
    }

    /** Money given back by bank transfer, UPI or cash (COD orders, or when the gateway cannot refund). Needs the bank reference and is audited. */
    public static function recordRepayment(int $orderId, int $amount, string $channel, string $reference, string $reason, int $staffId, ?int $returnId = null): array
    {
        $reference = mb_substr(trim($reference), 0, 64);
        if (!in_array($channel, ['bank', 'upi', 'cash'], true) || $reference === '' || trim($reason) === '' || $amount <= 0) throw new \DomainException('Enter the amount, how it was paid, the bank or UPI reference and a reason.');
        return Db::tx(function () use ($orderId, $amount, $channel, $reference, $reason, $staffId, $returnId) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            $left = self::refundable($o);
            if ($amount > $left) throw new \DomainException('At most ' . \App\Money::format($left) . ' was received and not refunded yet.');
            if ($channel !== 'cash' && Db::val('SELECT 1 FROM refunds WHERE channel=? AND reference=?', [$channel, $reference])) throw new \DomainException('That reference is already recorded.');
            $id = Db::insert('refunds', ['order_id' => $orderId, 'idempotency_key' => hash('sha256', "manual:$orderId:$channel:$reference:$amount:" . ($channel === 'cash' ? microtime() : '')), 'amount_paise' => $amount, 'reason' => mb_substr($reason, 0, 255), 'return_id' => $returnId, 'staff_id' => $staffId, 'channel' => $channel, 'reference' => $reference]);
            self::settle($id, 'processed');
            Audit::log('payment.repayment_recorded', 'order', $o['number'], ['amount_paise' => $amount, 'channel' => $channel, 'reference_last4' => substr($reference, -4)], $reason);
            return Db::one('SELECT * FROM refunds WHERE id=?', [$id]);
        });
    }

    /** Refund confirmed (or failed) by the gateway. Finds it by gateway id, or by our reference when the webhook is faster than the API answer. */
    public static function refundUpdated(string $providerRefundId, string $status, string $ref = ''): bool
    {
        return Db::tx(function () use ($providerRefundId, $status, $ref) {
            $r = Db::one('SELECT * FROM refunds WHERE provider_refund_id=? FOR UPDATE', [$providerRefundId]);
            if (!$r && strlen($ref) > 36 && ($r = Db::one('SELECT * FROM refunds WHERE idempotency_key LIKE ? AND provider_refund_id IS NULL FOR UPDATE', [substr($ref, 0, 36) . '%']))) Db::update('refunds', ['provider_refund_id' => $providerRefundId, 'unsure' => 0], 'id=?', [$r['id']]);
            if (!$r) return false;
            if ($r['status'] === 'pending') self::settle((int) $r['id'], $status);
            return true;
        });
    }

    /** One place where a refund changes the order: totals once, credit note once, email once. */
    private static function settle(int $refundId, string $status): void
    {
        Db::tx(function () use ($refundId, $status) {
            $r = Db::one('SELECT * FROM refunds WHERE id=? FOR UPDATE', [$refundId]);
            if ($r['status'] !== 'pending') return;
            Db::update('refunds', ['status' => $status, 'processed_at' => Db::now()], 'id=?', [$refundId]);
            if ($status !== 'processed') { Db::run('UPDATE refunds SET attempts=attempts+1, provider_refund_id=NULL WHERE id=?', [$refundId]); Orders::event((int) $r['order_id'], 'refund_failed', 'Gateway reported refund failure', 'provider'); Alerts::raise('refund_failed', 'A refund failed at the gateway'); return; }
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$r['order_id']]);
            $new = (int) $o['refunded_paise'] + (int) $r['amount_paise'];
            $full = $new >= ($o['payment_method'] === 'cod' ? (int) Db::val("SELECT COALESCE(SUM(cod_amount_paise),0) FROM shipments WHERE order_id=? AND kind='forward' AND status='delivered'", [$o['id']]) : (int) $o['total_paise']);
            Db::update('orders', ['refunded_paise' => $new, 'payment_status' => $full ? 'refunded' : 'partially_refunded'], 'id=?', [$o['id']]);
            Orders::event((int) $o['id'], 'refunded', \App\Money::format((int) $r['amount_paise']) . ' refunded' . ($r['channel'] === 'gateway' ? '' : " by {$r['channel']}, ref {$r['reference']}"), $r['channel'] === 'gateway' ? 'provider' : 'staff', $r['staff_id'] ? (int) $r['staff_id'] : null);
            \App\Invoices::creditNote($refundId);
            Jobs::push('notify.refund', ['refund_id' => $refundId], 'notify.refund:' . $refundId);
        });
    }
}
