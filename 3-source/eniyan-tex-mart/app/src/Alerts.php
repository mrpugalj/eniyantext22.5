<?php
declare(strict_types=1);
namespace App;

/* Operational alerts. One row per kind (counts repeats); the owner is emailed at most once an hour per kind. */
final class Alerts
{
    public static function raise(string $kind, string $message): void
    {
        try {
            Db::run("INSERT INTO alerts (kind, message) VALUES (?, ?) ON DUPLICATE KEY UPDATE count=IF(status='open', count+1, 1), status='open', message=VALUES(message), last_at=UTC_TIMESTAMP(),
                     first_at=IF(status='open', first_at, UTC_TIMESTAMP())", [$kind, mb_substr($message, 0, 255)]);
            $a = Db::one('SELECT * FROM alerts WHERE kind=?', [$kind]);
            if (!$a['notified_at'] || strtotime($a['notified_at'] . ' UTC') < time() - 3600) {
                Db::run('UPDATE alerts SET notified_at=UTC_TIMESTAMP() WHERE kind=?', [$kind]);
                Jobs::push('notify.alert', ['kind' => $kind], null);
            }
        } catch (\Throwable $t) {
            error_log('alert failed: ' . $kind . ' ' . $t->getMessage());
        }
    }

    public static function resolve(string $kind): void { Db::run("UPDATE alerts SET status='resolved' WHERE kind=?", [$kind]); }

    /** Periodic checks (scheduler, every 5 minutes). Each check raises or resolves its own alert. */
    public static function check(): array
    {
        $checks = [
            'worker_stale' => [(int) Db::val('SELECT COUNT(*) FROM heartbeats WHERE name="worker" AND at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE') === 0, 'Background worker has not run for 10 minutes'],
            'queue_delay' => [(int) Db::val("SELECT COUNT(*) FROM jobs WHERE status='queued' AND run_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE") > 0, 'Jobs are waiting more than 15 minutes'],
            'paid_unbooked' => [(int) Db::val("SELECT COUNT(*) FROM orders o WHERE o.status IN ('paid','confirmed','packing') AND COALESCE(o.first_paid_at,o.placed_at) < UTC_TIMESTAMP() - INTERVAL 24 HOUR
                AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id=o.id AND s.kind='forward' AND s.awb IS NOT NULL)") > 0, 'Paid orders waiting more than 24 h for a courier booking'],
            'expired_holds' => [(int) Db::val("SELECT COUNT(*) FROM orders WHERE status='pending_payment' AND hold_expires_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE") > 0, 'Stock holds are not being released'],
            'webhook_failures' => [(int) Db::val('SELECT COUNT(*) FROM provider_events WHERE processed_at IS NULL AND received_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE') > 0, 'Provider notifications are failing'],
            'payment_mismatch_open' => [(int) Db::val("SELECT COUNT(*) FROM recon_mismatches WHERE status='open'") > 0, 'Payment mismatches need review'],
            'backup_stale' => [(int) Db::val('SELECT COUNT(*) FROM heartbeats WHERE name="backup" AND at > UTC_TIMESTAMP() - INTERVAL 26 HOUR') === 0, 'No successful backup in the last 26 hours'],
            'errors_elevated' => [self::recentErrors() > 20, 'More than 20 server errors in the last hour'],
        ];
        $open = [];
        foreach ($checks as $k => [$bad, $msg]) { if ($bad) { self::raise($k, $msg); $open[] = $k; } else self::resolve($k); }
        Db::run('INSERT INTO heartbeats (name, at, info) VALUES ("alerts", UTC_TIMESTAMP(), ?) ON DUPLICATE KEY UPDATE at=VALUES(at), info=VALUES(info)', [implode(',', $open)]);
        return $open;
    }

    public static function recentErrors(): int
    {
        return (int) Db::val("SELECT COALESCE(SUM(CAST(info AS UNSIGNED)),0) FROM heartbeats WHERE name LIKE 'errors:%' AND at > UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    }

    /** Count server errors per hour bucket (called from the front controller's error handler). */
    public static function countError(): void
    {
        try { Db::run("INSERT INTO heartbeats (name, at, info) VALUES (?, UTC_TIMESTAMP(), '1') ON DUPLICATE KEY UPDATE info=CAST(info AS UNSIGNED)+1, at=UTC_TIMESTAMP()", ['errors:' . gmdate('YmdH')]); } catch (\Throwable) {}
    }
}
