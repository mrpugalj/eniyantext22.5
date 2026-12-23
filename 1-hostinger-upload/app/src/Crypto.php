<?php
declare(strict_types=1);
namespace App;

/* AES-256-GCM with a key derived from APP_KEY. Used for MFA secrets and backups. */
final class Crypto
{
    private static function key(string $purpose): string
    {
        $k = (string) Env::get('APP_KEY', '');
        if (strlen($k) < 32 && !Env::bool('APP_DEBUG')) throw new \RuntimeException('APP_KEY must be set (32+ characters)');
        return hash_hkdf('sha256', $k ?: 'dev-only-key-change-me-0000000000', 32, $purpose);
    }

    public static function encrypt(string $plain, string $purpose = 'field'): string
    {
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $c);
    }

    public static function decrypt(string $blob, string $purpose = 'field'): string
    {
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 28) throw new \RuntimeException('Bad ciphertext');
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($p === false) throw new \RuntimeException('Decryption failed');
        return $p;
    }
}
