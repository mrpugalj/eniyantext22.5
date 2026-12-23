<?php
declare(strict_types=1);
namespace App;

use App\Shipping\Shipping;

/* Run by cron every minute (php app/cli.php cron). Each task has its own interval, tracked in heartbeats. */
final class Scheduler
{
    public const TASKS = [
        'holds.expire' => 60,          // release unpaid stock holds
        'tracking.refresh' => 1800,    // courier tracking for active shipments
        'payments.sweep' => 600,       // unfinished payments whose webhook may be lost
        'products.publish' => 60,      // scheduled products and pages
        'campaigns.send' => 60,
        'alerts.check' => 300,
        'reconcile.daily' => 86400,    // payments ↔ orders ↔ settlements
        'exports.cleanup' => 3600,
        'data.cleanup' => 21600,
        'backup.run' => 86400,
    ];

    public static function due(string $task): bool
    {
        $at = Db::val('SELECT at FROM heartbeats WHERE name=?', ['task:' . $task]);
        return !$at || strtotime($at . ' UTC') <= time() - self::TASKS[$task] + 5;
    }

    public static function tick(): array
    {
        $ran = [];
        foreach (array_keys(self::TASKS) as $t) {
            if (!self::due($t)) continue;
            try {
                $info = match ($t) {
                    'holds.expire' => Orders::expireHolds() . ' expired',
                    'tracking.refresh' => Shipping::refreshDue() . ' refreshed',
                    'payments.sweep' => Payments\Payments::sweep() . ' confirmed',
                    'products.publish' => self::publishDue() . ' published',
                    'campaigns.send' => Campaigns::tick() . ' sent',
                    'data.cleanup' => self::cleanup(),
                    'alerts.check' => implode(',', Alerts::check()),
                    'reconcile.daily' => json_encode(Reconcile::run()),
                    'exports.cleanup' => Csv::cleanup() . ' removed',
                    'backup.run' => Env::get('BACKUP_KEY') ? basename(Backup::create()) : 'skipped: BACKUP_KEY not set',
                };
                Db::run('INSERT INTO heartbeats (name, at, info) VALUES (?, UTC_TIMESTAMP(), ?) ON DUPLICATE KEY UPDATE at=VALUES(at), info=VALUES(info)', ['task:' . $t, mb_substr((string) $info, 0, 255)]);
                $ran[$t] = $info;
            } catch (\Throwable $e) {
                Alerts::raise('task_' . str_replace('.', '_', $t), "Scheduled task $t failed: " . mb_substr($e->getMessage(), 0, 150));
                $ran[$t] = 'ERROR ' . $e->getMessage();
            }
        }
        return $ran;
    }

    /** Scheduled products go live only if they are still complete at that moment. */
    private static function publishDue(): int
    {
        $n = 0;
        foreach (Db::all("SELECT * FROM products WHERE status='scheduled' AND publish_at <= UTC_TIMESTAMP() LIMIT 50") as $p) {
            $miss = Catalog::missing($p);
            if ($miss['publish'] || ($p['listing_verified'] && $miss['sell'])) { Db::update('products', ['status' => 'draft'], 'id=?', [$p['id']]); Alerts::raise('schedule_failed', "Product {$p['code']} was not published: " . implode(', ', $miss['publish'] ?: $miss['sell']) . ' missing'); continue; }
            Db::update('products', ['status' => 'published', 'published_at' => $p['published_at'] ?? Db::now(), 'publish_at' => null], 'id=?', [$p['id']]); $n++;
        }
        return $n + Db::run("UPDATE cms_pages SET status='published', published_at=COALESCE(published_at, UTC_TIMESTAMP()), publish_at=NULL WHERE status='scheduled' AND publish_at <= UTC_TIMESTAMP()")->rowCount();
    }

    /** Short-lived data is removed in small batches. Orders, invoices, payments, stock and audit rows are never touched here. */
    private static function cleanup(): string
    {
        $ev = max(30, Settings::int('keep_events_days'));
        $n = ['quotes' => \App\Shipping\Quotes::cleanup(),
            'attempts' => Db::run('DELETE FROM login_attempts WHERE at < UTC_TIMESTAMP() - INTERVAL 2 DAY LIMIT 5000')->rowCount(),
            'resets' => Db::run('DELETE FROM password_resets WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY LIMIT 2000')->rowCount(),
            'carts' => Db::run('DELETE FROM carts WHERE updated_at < UTC_TIMESTAMP() - INTERVAL ? DAY LIMIT 2000', [max(7, Settings::int('keep_carts_days'))])->rowCount(),
            'jobs' => Db::run("DELETE FROM jobs WHERE status='done' AND finished_at < UTC_TIMESTAMP() - INTERVAL 60 DAY AND type LIKE 'notify.alert%' LIMIT 5000")->rowCount(),
            'events' => Db::run("UPDATE provider_events SET payload_redacted='{}' WHERE processed_at IS NOT NULL AND payload_redacted<>'{}' AND received_at < UTC_TIMESTAMP() - INTERVAL ? DAY LIMIT 5000", [$ev])->rowCount(),
            'errors' => Db::run("DELETE FROM heartbeats WHERE name LIKE 'errors:%' AND at < UTC_TIMESTAMP() - INTERVAL 7 DAY")->rowCount()];
        foreach (glob(BASE_ROOT . '/storage/cache/*') ?: [] as $f) if (filemtime($f) < time() - 7 * 86400) @unlink($f);
        foreach (glob(BASE_ROOT . '/storage/sessions/sess_*') ?: [] as $f) if (filemtime($f) < time() - 2 * 86400) @unlink($f);
        foreach (glob(BASE_ROOT . '/storage/logs/*.log') ?: [] as $f) if (filesize($f) > 5 * 1024 * 1024) { @unlink("$f.1"); @rename($f, "$f.1"); }
        foreach (glob(BASE_ROOT . '/storage/logs/*.log.1') ?: [] as $f) if (filemtime($f) < time() - max(7, Settings::int('keep_logs_days')) * 86400) @unlink($f);
        return json_encode($n);
    }
}
