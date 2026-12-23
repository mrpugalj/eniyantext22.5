<?php
declare(strict_types=1);
namespace App;

/* PHP session with secure cookie flags. Started lazily so public catalogue pages stay cacheable (no cookie). */
final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        if (PHP_SAPI === 'cli') { $_SESSION ??= []; return; }
        $secure = str_starts_with(Env::siteUrl(), 'https://');
        session_name($secure ? '__Host-etm' : 'etm');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', '28800');
        $dir = BASE_ROOT . '/storage/sessions';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        session_save_path($dir);
        session_start();
    }

    public static function active(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE || isset($_COOKIE['etm']) || isset($_COOKIE['__Host-etm']);
    }

    /** New session id after login / privilege change (prevents fixation). */
    public static function rotate(): void
    {
        self::start();
        if (PHP_SAPI !== 'cli') session_regenerate_id(true);
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    public static function get(string $k, mixed $d = null): mixed { if (!self::active()) return $d; self::start(); return $_SESSION[$k] ?? $d; }
    public static function set(string $k, mixed $v): void { self::start(); $_SESSION[$k] = $v; }
    public static function forget(string $k): void { if (self::active()) { self::start(); unset($_SESSION[$k]); } }

    public static function flash(string $msg, string $type = 'ok'): void { self::start(); $_SESSION['_flash'][] = [$type, $msg]; }
    public static function takeFlash(): array { if (!self::active()) return []; self::start(); $f = $_SESSION['_flash'] ?? []; unset($_SESSION['_flash']); return $f; }
}
