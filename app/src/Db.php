<?php
declare(strict_types=1);
namespace App;

use PDO;

/* Thin PDO wrapper: prepared statements only, strict SQL mode, query counter for profiling. */
final class Db
{
    private static ?PDO $pdo = null;
    public static int $queries = 0;

    public static function pdo(): PDO
    {
        if (!self::$pdo) self::$pdo = self::connect();
        return self::$pdo;
    }

    public static function connect(): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), Env::get('DB_NAME', 'eniyan'));
        $pdo = new PDO($dsn, Env::get('DB_USER', 'eniyan'), Env::get('DB_PASS', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,ONLY_FULL_GROUP_BY', time_zone='+00:00'");
        return $pdo;
    }

    public static function reset(?PDO $pdo = null): void { self::$pdo = $pdo; }

    public static function run(string $sql, array $args = []): \PDOStatement
    {
        self::$queries++;
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function all(string $sql, array $args = []): array { return self::run($sql, $args)->fetchAll(); }
    public static function one(string $sql, array $args = []): ?array { $r = self::run($sql, $args)->fetch(); return $r ?: null; }
    public static function val(string $sql, array $args = []): mixed { $r = self::run($sql, $args)->fetchColumn(); return $r === false ? null : $r; }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        self::run(sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`,`', $cols), implode(',', array_fill(0, count($cols), '?'))), array_values($row));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $set, string $where, array $args = []): int
    {
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(',', array_map(fn ($c) => "`$c`=?", array_keys($set))), $where);
        return self::run($sql, array_merge(array_values($set), $args))->rowCount();
    }

    /** Run $fn in a transaction (nested calls join the outer one). */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) return $fn();
        for ($try = 1; ; $try++) {
            $pdo->beginTransaction();
            try { $r = $fn(); $pdo->commit(); return $r; }
            catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                // MySQL picked this transaction as a deadlock victim: it was rolled back completely, so running it again is safe
                if ($try < 3 && $e instanceof \PDOException && ($e->errorInfo[1] ?? 0) === 1213) { usleep(random_int(20_000, 80_000)); continue; }
                throw $e;
            }
        }
    }

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /** Next number from a named sequence, safe under concurrency (row lock). */
    public static function nextSeq(string $name, int $start = 1): int
    {
        return self::tx(function () use ($name, $start) {
            self::run('INSERT IGNORE INTO sequences (name, value) VALUES (?, ?)', [$name, $start - 1]);
            $v = (int) self::val('SELECT value FROM sequences WHERE name=? FOR UPDATE', [$name]) + 1;
            self::run('UPDATE sequences SET value=? WHERE name=?', [$v, $name]);
            return $v;
        });
    }
}
