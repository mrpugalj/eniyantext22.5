<?php
declare(strict_types=1);
/* Failure drills on the TEST database (run after tests/run.php or acceptance.mjs):  php tests/drills.php
   Email server down, worker killed in the middle of a task, photo storage full, export expiry, scheduled task interrupted. */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';
use App\{Csv, Db, Handlers, HttpException, Jobs, Media, Scheduler, Settings};
if (App\Env::get('PAYMENTS_MODE') === 'live' || (!preg_match('/test|staging|demo/i', App\Env::get('DB_NAME', '')) && App\Env::get('TEST_DB_OK') !== 'yes')) { fwrite(STDERR, "Refusing: not a test database.\n"); exit(1); }
$bad = 0; $ok = function (string $n, bool $x, string $d = '') use (&$bad) { if (!$x) $bad++; echo ($x ? 'PASS  ' : 'FAIL  ') . $n . ($d ? " ($d)" : '') . "\n"; };
Handlers::register(); Db::run("DELETE FROM jobs WHERE type LIKE 'drill.%'");

// 1. email server refuses: the task fails, waits, and succeeds when mail works again. The rest of the queue goes on.
$down = true; $sent = 0; $other = 0;
Jobs::on('drill.mail', function () use (&$down, &$sent) { if ($down) throw new RuntimeException('mail() failed'); $sent++; }); Jobs::on('drill.other', function () use (&$other) { $other++; });
Jobs::push('drill.mail', ['a' => 1], 'drill.mail:1'); Jobs::push('drill.other', [], 'drill.other:1'); Jobs::work(20, 5);
$j = Db::one("SELECT * FROM jobs WHERE unique_key='drill.mail:1'"); $ok('mail down: task is kept and tried again later, other tasks still run', $j['status'] === 'queued' && (int) $j['attempts'] === 1 && $j['run_at'] > Db::now() && $other === 1, $j['last_error']);
$down = false; Db::run("UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE unique_key='drill.mail:1'"); Jobs::work(20, 5); $ok('mail back: sent exactly once', $sent === 1 && Db::val("SELECT status FROM jobs WHERE unique_key='drill.mail:1'") === 'done');

// 2. the worker was killed while a task was running: another run takes it over after the lock ends, not before
$runs = 0; Jobs::on('drill.kill', function () use (&$runs) { $runs++; }); Jobs::push('drill.kill', [], 'drill.kill:1');
Db::run("UPDATE jobs SET status='running', attempts=1, locked_by='dead', locked_until=UTC_TIMESTAMP() + INTERVAL 5 MINUTE WHERE unique_key='drill.kill:1'"); Jobs::work(20, 3); $early = $runs;
Db::run("UPDATE jobs SET locked_until=UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE unique_key='drill.kill:1'"); Jobs::work(20, 3); $ok('killed worker: task is picked up after its lock ends', $early === 0 && $runs === 1);

// 3. cron did not run for a day: one tick catches up, a second tick right after does nothing twice
Db::run("UPDATE heartbeats SET at=at - INTERVAL 1 DAY WHERE name LIKE 'task:%'"); $a = Scheduler::tick(); $b = Scheduler::tick(); $ok('cron gap: every task catches up once', count($a) === count(Scheduler::TASKS) && !$b && !str_contains(json_encode($a), 'ERROR'));

// 4. photo storage full
$img = function (int $n): array { $i = imagecreatetruecolor(700, 700); for ($k = 0; $k < 4000; $k++) imagesetpixel($i, random_int(0, 699), random_int(0, 699), random_int(0, 0xffffff)); imagestring($i, 5, 9, 9, "drill $n", 0xffffff); $f = tempnam(sys_get_temp_dir(), 'dr'); imagejpeg($i, $f, 90); return ['name' => "d$n.jpg", 'type' => 'image/jpeg', 'tmp_name' => $f, 'error' => 0, 'size' => filesize($f)]; };
$was = Settings::get('media_total_mb'); Settings::set('media_total_mb', '0'); $before = count(glob(PUBLIC_ROOT . '/assets/img/uploads/*') ?: []); $msg = '';
try { Media::store($img(1), null, null); } catch (HttpException $e) { $msg = implode(' ', $e->errors); } Settings::set('media_total_mb', $was);
$ok('storage full: upload refused with a reason, no half-written files', str_contains($msg, 'storage limit') && count(glob(PUBLIC_ROOT . '/assets/img/uploads/*') ?: []) === $before);

// 5. an export nobody downloaded is deleted
$u = Db::one('SELECT * FROM staff_users LIMIT 1') ?? ['id' => 1]; $x = Csv::exportStream('drill', ['a'], [['=1+1']], $u); $f = Db::one("SELECT * FROM export_files WHERE label='drill' ORDER BY id DESC"); $p = BASE_ROOT . '/storage/exports/' . $f['file']; $text = (string) file_get_contents($p);
Db::run('UPDATE export_files SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=?', [$f['id']]); Csv::cleanup(); $ok('expired export: file and link are gone, formula was made harmless', !is_file($p) && str_contains($text, "'=1+1"));
echo $bad ? "\n$bad drill(s) failed\n" : "\nAll drills passed.\n"; exit($bad ? 1 : 0);
