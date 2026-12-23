<?php
declare(strict_types=1);
/* Command line: php app/cli.php <command>
   migrate | figures | seed | create-owner <email> <name> | worker [seconds] | cron | expire-holds | alerts | reconcile
   backup | restore <file> [--force] | status | reset-staff-mfa <email> */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';

use App\{Alerts, Backup, Db, Env, Jobs, Migrator, Orders, Reconcile, Scheduler, Seeder, StaffAuth};

$cmd = $argv[1] ?? 'help';
$out = fn (string $s) => fwrite(STDOUT, $s . PHP_EOL);
$fail = function (string $s): never { fwrite(STDERR, $s . PHP_EOL); exit(1); };

try {
    switch ($cmd) {
        case 'migrate':
            $n = Migrator::run($out);
            $out("Applied $n migration(s).");
            break;
        case 'figures': // read-only fingerprint of what an upgrade must never change; compare the output before and after
            foreach (['products' => 'COUNT(*), SUM(CRC32(CONCAT(id,code,slug)))', 'variants' => 'COUNT(*), SUM(CRC32(CONCAT(id,sku,COALESCE(price_paise,0))))', 'inventory' => 'SUM(on_hand), SUM(reserved), SUM(sold)', 'inventory_movements' => 'COUNT(*), SUM(on_hand_delta)', 'orders' => 'COUNT(*), SUM(total_paise), SUM(refunded_paise), SUM(CRC32(CONCAT(number,public_id,status,payment_status)))',
                'order_items' => 'COUNT(*), SUM(line_total_paise), SUM(tax_paise)', 'invoices' => 'COUNT(*), SUM(CRC32(number))', 'credit_notes' => 'COUNT(*), SUM(amount_paise)', 'payments' => 'COUNT(*), SUM(amount_paise)', 'refunds' => 'COUNT(*), SUM(amount_paise)', 'shipments' => 'COUNT(*), SUM(CRC32(CONCAT(id,COALESCE(awb,""),status)))', 'customers' => 'COUNT(*), SUM(CRC32(COALESCE(email,"")))', 'enquiries' => 'COUNT(*)', 'content_blocks' => 'COUNT(*)', 'policies' => 'COUNT(*)', 'staff_users' => 'COUNT(*)'] as $t => $q) $out(str_pad($t, 22) . implode('  ', array_map(fn ($v) => $v ?? '0', array_values(Db::one("SELECT $q FROM $t")))));
            break;
        case 'seed':
            $file = $argv[2] ?? BASE_ROOT . '/tools/catalog-seed.json';
            $r = Seeder::import($file);
            $out('Imported: ' . json_encode($r));
            $out('Report: storage/logs/import-report.md. Every product is enquiry-only until you verify price & stock in the admin.');
            break;
        case 'create-owner':
            [$email, $name] = [$argv[2] ?? '', $argv[3] ?? 'Owner'];
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $fail('Usage: php app/cli.php create-owner you@example.com "Your Name"');
            if (Db::val("SELECT COUNT(*) FROM staff_users WHERE role='owner'") && !in_array('--another', $argv, true)) $fail('An owner exists already. Add more staff from the admin console (or pass --another).');
            $pass = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Kx'), '=');
            $id = StaffAuth::create($email, $name, 'owner', $pass, true);
            \App\Audit::log('staff.create_owner_cli', 'staff', $id, ['email' => $email], 'cli', ['id' => null, '_type' => 'system']);
            $out("Owner created. One-time password (shown once, change it at first sign-in): $pass");
            $out('Sign in at ' . Env::siteUrl() . '/admin/login: you will be asked to choose your own password' . (StaffAuth::mfaRequired() ? ' and set up two-step sign-in.' : '.'));
            break;
        case 'reset-staff-mfa':
            $id = (int) Db::val('SELECT id FROM staff_users WHERE email=?', [strtolower($argv[2] ?? '')]) ?: $fail('No such staff email.');
            Db::update('staff_users', ['mfa_enabled' => 0, 'mfa_secret_enc' => null, 'recovery_codes' => null], 'id=?', [$id]);
            Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
            \App\Audit::log('staff.mfa_reset_cli', 'staff', $id, [], 'cli', ['id' => null, '_type' => 'system']);
            $out('Two-step sign-in reset; they enrol again at next sign-in.');
            break;
        case 'worker':
            $out('Ran ' . Jobs::work(200, (int) ($argv[2] ?? 50)) . ' job(s).');
            break;
        case 'cron': // every minute: scheduled tasks, then the job queue for the rest of the minute
            $lock = fopen(BASE_ROOT . '/storage/cron.lock', 'c');
            if (!flock($lock, LOCK_EX | LOCK_NB)) { $out('Previous run still going.'); break; }
            $ran = Scheduler::tick();
            $n = Jobs::work(200, 50);
            $out(gmdate('c') . ' tasks=' . json_encode($ran) . " jobs=$n");
            break;
        case 'expire-holds': $out('Released ' . Orders::expireHolds() . ' hold(s).'); break;
        case 'alerts': $out('Open alerts: ' . (implode(', ', Alerts::check()) ?: 'none')); break;
        case 'reconcile': $out(json_encode(Reconcile::run())); break;
        case 'backup': $out('Backup written: ' . Backup::create()); break;
        case 'restore':
            $file = $argv[2] ?? $fail('Usage: php app/cli.php restore storage/backups/<file>.etmbak [--force]');
            $out('Backup restored (' . Backup::restore($file, in_array('--force', $argv, true)) . ' statements).');
            break;
        case 'status':
            $out('Payments mode: ' . Env::paymentsMode() . ' · Shipping mode: ' . Env::shippingMode());
            foreach (Db::all('SELECT * FROM heartbeats ORDER BY name') as $h) $out(str_pad($h['name'], 24) . $h['at'] . '  ' . $h['info']);
            foreach (Db::all('SELECT status, COUNT(*) n FROM jobs GROUP BY status') as $j) $out("jobs {$j['status']}: {$j['n']}");
            break;
        default:
            $out("Commands: migrate | figures | seed [file] | create-owner <email> <name> | reset-staff-mfa <email> | worker [seconds] | cron | expire-holds | alerts | reconcile | backup | restore <file> [--force] | status");
    }
} catch (Throwable $t) {
    $fail(get_class($t) . ': ' . $t->getMessage() . ' (' . basename($t->getFile()) . ':' . $t->getLine() . ')');
}
