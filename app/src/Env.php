<?php
declare(strict_types=1);
namespace App;

/* Configuration from the environment / .env file. Secrets are only ever read here and never printed. */
final class Env
{
    private static array $v = [];

    public static function load(string $file): void
    {
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                [$k, $val] = array_map('trim', explode('=', $line, 2));
                if (strlen($val) > 1 && ($val[0] === '"' || $val[0] === "'") && $val[-1] === $val[0]) $val = substr($val, 1, -1);
                self::$v[$k] = $val;
            }
        }
    }

    public static function get(string $k, ?string $default = null): ?string
    {
        $e = getenv($k);
        if ($e !== false && $e !== '') return $e;
        return self::$v[$k] ?? $default;
    }

    public static function bool(string $k, bool $default = false): bool
    {
        $v = self::get($k);
        return $v === null ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function set(string $k, string $v): void { self::$v[$k] = $v; putenv("$k=$v"); }

    /** For display: only says whether a secret is set. No part of the value is ever shown. */
    public static function masked(string $k): string
    {
        $v = self::get($k);
        if (!$v) return 'not set';
        return 'set';
    }

    public static function siteUrl(): string { return rtrim(self::get('SITE_URL', 'http://localhost:8080'), '/'); }

    /** Simulators move no money and book no courier, so they may only run on a private test address (or with ALLOW_SIMULATORS=yes on staging). */
    public static function simulatorsAllowed(): bool
    {
        $h = strtolower((string) parse_url(self::siteUrl(), PHP_URL_HOST));
        return self::bool('ALLOW_SIMULATORS') || in_array($h, ['localhost', '127.0.0.1', 'app'], true) || str_ends_with($h, '.test') || str_ends_with($h, '.localhost');
    }

    /** payments: off | simulate | test | live.  Live needs LIVE_LAUNCH_APPROVED=yes as well. Anything unclear is off. */
    public static function paymentsMode(): string { return self::mode('PAYMENTS_MODE', ['off', 'simulate', 'test', 'live']); }

    /** shipping: off | simulate | live (live also needs LIVE_LAUNCH_APPROVED=yes). Never falls back to the simulator. */
    public static function shippingMode(): string { return self::mode('SHIPPING_MODE', ['off', 'simulate', 'live']); }

    private static function mode(string $key, array $known): string
    {
        $m = self::get($key, 'off');
        if (!in_array($m, $known, true)) return 'off';
        if ($m === 'live' && !self::bool('LIVE_LAUNCH_APPROVED')) return 'off';
        if ($m === 'simulate' && !self::simulatorsAllowed()) return 'off';
        return $m;
    }
}
