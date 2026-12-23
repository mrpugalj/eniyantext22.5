<?php
declare(strict_types=1);
namespace App;

/* Applies app/migrations/*.sql in order, once each. Files ending .optional.sql may fail (e.g. triggers on shared hosting). */
final class Migrator
{
    public static function run(callable $log): int
    {
        $pdo = Db::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        // a migration that stops half way (timeout, lost connection) continues at the next statement instead of repeating finished ones
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migration_steps (version VARCHAR(100) PRIMARY KEY, done INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $done = array_flip($pdo->query('SELECT version FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN));
        $n = 0;
        foreach (glob(APP_ROOT . '/migrations/*.sql') as $f) {
            $v = basename($f);
            if (isset($done[$v])) continue;
            $sql = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($f));
            $optional = str_ends_with($v, '.optional.sql');
            try {
                $from = $optional ? 0 : (int) Db::val('SELECT done FROM schema_migration_steps WHERE version=?', [$v]);
                foreach (self::split($sql) as $i => $stmt) {
                    if ($i < $from) continue;
                    $pdo->exec($stmt);
                    if (!$optional) Db::run('INSERT INTO schema_migration_steps (version, done) VALUES (?,?) ON DUPLICATE KEY UPDATE done=VALUES(done)', [$v, $i + 1]);
                }
                $log("applied $v");
            } catch (\PDOException $e) {
                if (!$optional) throw new \RuntimeException("Migration $v failed: " . $e->getMessage(), 0, $e);
                $log("WARNING optional $v skipped: " . $e->getMessage());
            }
            $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$v]);
            $n++;
        }
        return $n;
    }

    /** @return string[] migrations that are not applied yet */
    public static function pending(): array
    {
        $done = Db::val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='schema_migrations'") ? array_column(Db::all('SELECT version FROM schema_migrations'), 'version') : [];
        return array_values(array_diff(array_map('basename', glob(APP_ROOT . '/migrations/*.sql') ?: []), $done));
    }

    /** Split on semicolons at line ends, ignoring comment lines. */
    public static function split(string $sql): array
    {
        $out = []; $buf = '';
        foreach (preg_split('/\R/', $sql) as $line) {
            if (preg_match('/^\s*--/', $line) || trim($line) === '') continue;
            $buf .= $line . "\n";
            if (preg_match('/;\s*$/', $line)) { $out[] = trim($buf); $buf = ''; }
        }
        if (trim($buf) !== '') $out[] = trim($buf);
        return $out;
    }
}
