<?php
declare(strict_types=1);
namespace App;

/* Database job queue. Jobs are retried with backoff, can be replayed from the admin, and a unique key
   stops the same work being queued twice (e.g. one shipment booking per order). */
final class Jobs
{
    private static array $handlers = [];

    public static function on(string $type, callable $fn): void { self::$handlers[$type] = $fn; }

    public static function push(string $type, array $payload, ?string $unique = null, int $delaySeconds = 0, int $maxAttempts = 5): void
    {
        Db::run('INSERT INTO jobs (type, payload, unique_key, run_at, max_attempts) VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE status=IF(status IN ("failed","dead"), "queued", status), run_at=IF(status="queued", LEAST(run_at, VALUES(run_at)), run_at)',
            [$type, json_encode($payload), $unique, gmdate('Y-m-d H:i:s', time() + $delaySeconds), $maxAttempts]);
    }

    /** Claim and run due jobs. Safe with several workers (row claim via UPDATE … WHERE locked). */
    public static function work(int $max = 50, int $seconds = 50): int
    {
        Handlers::register();
        $worker = gethostname() . ':' . getmypid() . ':' . bin2hex(random_bytes(3));
        $end = time() + $seconds; $n = 0;
        Db::run("UPDATE jobs SET status='queued' WHERE status='running' AND locked_until < UTC_TIMESTAMP()"); // crashed workers
        while ($n < $max && time() < $end) {
            Db::run("UPDATE jobs SET status='running', locked_by=?, locked_until=UTC_TIMESTAMP() + INTERVAL 5 MINUTE, attempts=attempts+1
                     WHERE status='queued' AND run_at <= UTC_TIMESTAMP() ORDER BY run_at, id LIMIT 1", [$worker]);
            $job = Db::one("SELECT * FROM jobs WHERE locked_by=? AND status='running' ORDER BY id DESC LIMIT 1", [$worker]);
            if (!$job) break;
            self::runOne($job);
            $n++;
        }
        Db::run('INSERT INTO heartbeats (name, at, info) VALUES ("worker", UTC_TIMESTAMP(), ?) ON DUPLICATE KEY UPDATE at=VALUES(at), info=VALUES(info)', ["ran $n jobs"]);
        return $n;
    }

    public static function runOne(array $job): void
    {
        $fn = self::$handlers[$job['type']] ?? null;
        try {
            if (!$fn) throw new \RuntimeException('No handler for ' . $job['type']);
            $fn(json_decode($job['payload'], true) ?: []);
            Db::run("UPDATE jobs SET status='done', finished_at=UTC_TIMESTAMP(), last_error=NULL, locked_by=NULL WHERE id=?", [$job['id']]);
        } catch (\Throwable $t) {
            $dead = (int) $job['attempts'] >= (int) $job['max_attempts'];
            $delay = min(3600, 30 * (2 ** max(0, (int) $job['attempts'] - 1)));
            Db::run('UPDATE jobs SET status=?, run_at=UTC_TIMESTAMP() + INTERVAL ? SECOND, last_error=?, locked_by=NULL WHERE id=?',
                [$dead ? 'dead' : 'queued', $delay, mb_substr(get_class($t) . ': ' . $t->getMessage(), 0, 500), $job['id']]);
            if ($dead) Alerts::raise('job_dead', "Job {$job['type']} failed {$job['attempts']} times");
        }
    }

    /** Admin "retry": put a failed/dead job back in the queue now. */
    public static function retry(int $id): void
    {
        Db::run("UPDATE jobs SET status='queued', run_at=UTC_TIMESTAMP(), attempts=0 WHERE id=? AND status IN ('failed','dead')", [$id]);
    }
}
