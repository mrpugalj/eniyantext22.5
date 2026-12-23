<?php
declare(strict_types=1);
/* Test helper (CLI only, never deployed to public_html):
   php tests/fixtures.php reset          drop every table, migrate, import the catalogue
   php tests/fixtures.php sql "<SELECT>"  print rows as JSON
   php tests/fixtures.php exec "<SQL>"     change test data (for example: move an order into the past)
   php tests/fixtures.php worker          run queued jobs that are due now
   php tests/fixtures.php tick            run every scheduled task now
   php tests/fixtures.php matrix          the role matrix as JSON */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';

use App\{Db, Jobs, Migrator, Seeder};

if (App\Env::get('PAYMENTS_MODE') === 'live') { fwrite(STDERR, "Refusing to run test fixtures with PAYMENTS_MODE=live\n"); exit(1); }

// "reset" deletes every table, so the database must look like a test database
if (!preg_match('/test|staging|demo/i', App\Env::get('DB_NAME', '')) && App\Env::get('TEST_DB_OK') !== 'yes') { fwrite(STDERR, "Refusing: the database name must contain “test”, “staging” or “demo” (or set TEST_DB_OK=yes).\n"); exit(1); }

switch ($argv[1] ?? '') {
    case 'reset':
        $pdo = Db::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(PDO::FETCH_COLUMN) as $t) $pdo->exec("DROP TABLE `$t`");
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        Migrator::run(fn () => null);
        Seeder::import(BASE_ROOT . '/tools/catalog-seed.json');
        foreach (glob(BASE_ROOT . '/storage/cache/*') ?: [] as $f) @unlink($f);
        echo "reset ok\n";
        break;
    case 'sql':
        echo json_encode(Db::all($argv[2]), JSON_UNESCAPED_UNICODE), "\n";
        break;
    case 'exec':
        echo Db::run($argv[2])->rowCount(), "\n";
        break;
    case 'tick':
        Db::run("DELETE FROM heartbeats WHERE name LIKE 'task:%'"); App\Handlers::register();
        echo json_encode(App\Scheduler::tick(), JSON_UNESCAPED_UNICODE), "\n";
        break;
    case 'photo': // a small generated photo, as base64
        $i = imagecreatetruecolor(900, 1200); for ($y = 0; $y < 1200; $y += 20) imagefilledrectangle($i, 0, $y, 900, $y + 19, imagecolorallocate($i, 30 + intdiv($y, 8), 60, 120)); ob_start(); imagepng($i); echo base64_encode((string) ob_get_clean()), "\n";
        break;
    case 'matrix':
        echo json_encode(App\Perm::MATRIX), "\n";
        break;
    case 'worker':
        Db::run('UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE status=\'queued\' AND run_at > UTC_TIMESTAMP()');
        echo Jobs::work(100, 5), "\n";
        break;
    default:
        fwrite(STDERR, "usage: reset | sql <query> | exec <sql> | worker | tick | matrix\n"); exit(1);
}
