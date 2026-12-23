<?php
declare(strict_types=1);
namespace App;

/* CSRF, security headers, throttling, token helpers, redaction. */
final class Security
{
    public static ?string $nonce = null;

    public static function nonce(): string { return self::$nonce ??= base64_encode(random_bytes(16)); }

    /** Headers on every response. CSP allows only our own origin plus the documented checkout / map / font origins. */
    public static function headers(): array
    {
        $rz = 'https://checkout.razorpay.com https://api.razorpay.com https://*.razorpay.com';
        $csp = "default-src 'self'; img-src 'self' data: https://*.razorpay.com; style-src 'self' 'unsafe-inline'; font-src 'self'; "
            . "script-src 'self' 'nonce-" . self::nonce() . "' 'sha256-" . base64_encode(hash('sha256', Storefront::BOOT_JS, true)) . "' https://checkout.razorpay.com; connect-src 'self' $rz https://lumberjack.razorpay.com; "
            . "frame-src $rz https://www.google.com https://www.instagram.com https://www.facebook.com; form-action 'self' $rz; base-uri 'self'; frame-ancestors 'self'; object-src 'none'";
        $h = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(self "https://checkout.razorpay.com")',
            Env::bool('CSP_ENFORCE') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only' => $csp,
        ];
        if (Env::bool('HSTS')) $h['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        return $h;
    }

    public static function csrfToken(): string
    {
        Session::start();
        return $_SESSION['_csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::csrfToken() . '">';
    }

    public static function checkCsrf(Request $r): void
    {
        $sent = $r->p('_csrf') ?: $r->header('x-csrf-token');
        if (!$sent || !hash_equals(self::csrfToken(), $sent)) throw new HttpException(419, 'Your session expired. Please reload the page and try again.');
    }

    public static function token(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
    public static function hash(string $v): string { return hash_hmac('sha256', $v, self::appKey()); }
    private static function appKey(): string { $k = (string) Env::get('APP_KEY', ''); if (strlen($k) < 32) throw new \RuntimeException('APP_KEY is missing in .env (64 hex characters)'); return $k; }
    public static function ipHash(string $ip): string { return self::hash('ip:' . $ip); }

    /** Sliding-window throttle. Returns false when the key exceeded $max hits in $seconds. */
    public static function throttle(string $key, int $max, int $seconds): bool
    {
        $h = self::hash('throttle:' . $key);
        $n = (int) Db::val('SELECT COUNT(*) FROM login_attempts WHERE key_hash=? AND at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)', [$h, $seconds]);
        if ($n >= $max) return false;
        Db::run('INSERT INTO login_attempts (key_hash) VALUES (?)', [$h]);
        return true;
    }

    public static function clearThrottle(string $key): void { Db::run('DELETE FROM login_attempts WHERE key_hash=?', [self::hash('throttle:' . $key)]); }

    /** Remove personal details and secrets before anything is logged or stored as an event. */
    public static function redact(mixed $data): mixed
    {
        if (!is_array($data)) return $data;
        $out = [];
        foreach ($data as $k => $v) {
            $lk = strtolower((string) $k);
            if (preg_match('/pass|secret|token|signature|otp|cvv|card|vpa|bank|account_number|key_id|authorization/', $lk)) $out[$k] = '[redacted]';
            elseif (preg_match('/email/', $lk) && is_string($v)) $out[$k] = self::maskEmail($v);
            elseif (preg_match('/phone|contact|mobile/', $lk) && is_string($v)) $out[$k] = self::maskPhone($v);
            elseif (preg_match('/^(address|line1|line2|billing_address|shipping_address)$/', $lk)) $out[$k] = '[redacted]';
            else $out[$k] = is_array($v) ? self::redact($v) : $v;
        }
        return $out;
    }

    public static function maskEmail(string $e): string
    {
        if (!str_contains($e, '@')) return $e === '' ? '' : '***';
        [$u, $d] = explode('@', $e, 2);
        return mb_substr($u, 0, 1) . str_repeat('*', max(2, mb_strlen($u) - 1)) . '@' . $d;
    }

    public static function maskPhone(string $p): string
    {
        $d = preg_replace('/\D/', '', $p);
        return $d === '' ? '' : str_repeat('•', max(0, strlen($d) - 4)) . substr($d, -4);
    }

    /** Only allow outbound calls to known provider hosts (no user-controlled URLs). */
    public static function assertOutbound(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        $ok = ['api.razorpay.com', 'apiv2.shiprocket.in'];
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($host, $ok, true)) throw new \RuntimeException('Outbound URL not allowed: ' . $host);
    }
}
