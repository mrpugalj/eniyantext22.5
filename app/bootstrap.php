<?php
declare(strict_types=1);
/* Loaded by public/index.php and app/cli.php. Reads .env, sets up errors, autoload and the database. */
define('APP_ROOT', __DIR__);
define('BASE_ROOT', dirname(__DIR__));

spl_autoload_register(function (string $c) {
    if (strncmp($c, 'App\\', 4) !== 0) return;
    $f = APP_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php';
    if (is_file($f)) require $f;
});

App\Env::load(getenv('APP_ENV_FILE') ?: BASE_ROOT . '/.env');
// the web root: the project folder itself when index.php sits beside app/ (Hostinger public_html),
// otherwise public/ or public_html/ next to app/ (set PUBLIC_DIR in .env when it is elsewhere)
define('PUBLIC_ROOT', rtrim(App\Env::get('PUBLIC_DIR') ?: (is_file(BASE_ROOT . '/index.php') ? BASE_ROOT : (is_dir(BASE_ROOT . '/public') ? BASE_ROOT . '/public' : BASE_ROOT . '/public_html')), '/'));
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', App\Env::bool('APP_DEBUG') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', App\Env::get('LOG_FILE', BASE_ROOT . '/storage/logs/php-error.log'));
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($msg, 0, $no, $file, $line);
});
