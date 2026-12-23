<?php
declare(strict_types=1);
namespace App;

/* RFC 6238 TOTP (30 s, 6 digits, SHA-1) — works with Google Authenticator, Microsoft Authenticator, 1Password … */
final class Totp
{
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $s = '';
        foreach (str_split($bits, 5) as $chunk) $s .= self::B32[bindec($chunk)];
        return $s; // 160 random bits → 32 base32 characters
    }

    public static function code(string $secret, int $t): string
    {
        $key = self::b32decode($secret);
        $msg = pack('N*', 0) . pack('N*', $t);
        $h = hash_hmac('sha1', $msg, $key, true);
        $o = ord($h[19]) & 0xf;
        $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Accepts the current code or one step either side (clock drift). */
    public static function verify(string $secret, string $code, ?int $now = null): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) return false;
        $t = intdiv($now ?? time(), 30);
        foreach ([-1, 0, 1] as $d) if (hash_equals(self::code($secret, $t + $d), $code)) return true;
        return false;
    }

    public static function uri(string $secret, string $account, string $issuer = 'Eniyan Tex Mart'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
    }

    private static function b32decode(string $s): string
    {
        $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s)); $bits = ''; $out = '';
        foreach (str_split($s) as $c) $bits .= str_pad(decbin(strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT);
        foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }
}
