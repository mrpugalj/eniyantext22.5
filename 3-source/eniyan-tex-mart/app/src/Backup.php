<?php
declare(strict_types=1);
namespace App;

/* Logical database backup in pure PHP (works on shared hosting without mysqldump): gzip + AES-256-GCM with BACKUP_KEY.
   Restore replays it into an EMPTY database (the restore drill uses a separate database name). */
final class Backup
{
    private static function key(): string
    {
        $k = (string) Env::get('BACKUP_KEY', '');
        if (strlen($k) < 32) throw new \RuntimeException('BACKUP_KEY (32+ characters) is required for backups');
        return hash('sha256', $k, true);
    }

    public static function create(?string $dir = null): string
    {
        $dir ??= BASE_ROOT . '/storage/backups';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $pdo = Db::pdo();
        $sql = "-- Eniyan backup " . gmdate('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(\PDO::FETCH_NUM) as [$t]) {
            if ($t === 'login_attempts') continue;
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(\PDO::FETCH_NUM)[1];
            $sql .= "DROP TABLE IF EXISTS `$t`;\n$create;\n";
            $st = $pdo->query("SELECT * FROM `$t`");
            while ($r = $st->fetch(\PDO::FETCH_ASSOC)) {
                $sql .= "INSERT INTO `$t` VALUES (" . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r)) . ");\n";
            }
        }
        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt(gzencode($sql, 6), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        $file = $dir . '/eniyan-' . gmdate('Ymd-His') . '.sql.gz.enc';
        file_put_contents($file, 'ETMB1' . $iv . $tag . $c);
        chmod($file, 0600);
        foreach (array_slice(array_reverse(glob($dir . '/eniyan-*.sql.gz.enc') ?: []), 14) as $old) unlink($old); // keep 14 days locally
        Db::run('INSERT INTO heartbeats (name, at, info) VALUES ("backup", UTC_TIMESTAMP(), ?) ON DUPLICATE KEY UPDATE at=VALUES(at), info=VALUES(info)', [basename($file) . ' ' . filesize($file) . ' bytes']);
        return $file;
    }

    public static function decrypt(string $file): string
    {
        $raw = (string) file_get_contents($file);
        if (substr($raw, 0, 5) !== 'ETMB1') throw new \RuntimeException('Not an Eniyan backup file');
        $p = openssl_decrypt(substr($raw, 33), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 5, 12), substr($raw, 17, 16));
        if ($p === false) throw new \RuntimeException('Wrong BACKUP_KEY or damaged file');
        return (string) gzdecode($p);
    }

    /** Restore into the database configured for this process. Refuses a non-empty database unless $force. */
    public static function restore(string $file, bool $force = false): int
    {
        $sql = self::decrypt($file);
        $pdo = Db::pdo();
        $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
        if ($tables > 0 && !$force) throw new \RuntimeException('Target database is not empty. Restore into a fresh database, or pass --force.');
        $n = 0; $buf = '';
        foreach (explode("\n", $sql) as $line) {
            if ($line === '' || str_starts_with($line, '--')) continue;
            $buf .= $line . "\n";
            if (str_ends_with(rtrim($line), ';') && self::balanced($buf)) { $pdo->exec($buf); $buf = ''; $n++; }
        }
        return $n;
    }

    private static function balanced(string $s): bool
    {
        // a statement ends at ';' only outside quotes
        $q = false; $len = strlen($s);
        for ($i = 0; $i < $len; $i++) { $c = $s[$i]; if ($c === '\\') { $i++; continue; } if ($c === "'") $q = !$q; }
        return !$q;
    }
}
