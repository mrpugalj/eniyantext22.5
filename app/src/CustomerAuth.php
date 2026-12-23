<?php
declare(strict_types=1);
namespace App;

/* Optional customer accounts. Guests reach their own orders only through a secret per-order link. */
final class CustomerAuth
{
    private static ?array $me = null;

    /** Signed-in customer. A password change or "sign out everywhere" raises session_epoch, which ends every older session. */
    public static function id(): ?int
    {
        $v = (int) Session::get('customer_id');
        if (!$v) return null;
        if (self::$me === null || (int) self::$me['id'] !== $v) self::$me = Db::one('SELECT id, session_epoch, email_verified_at, anonymized_at FROM customers WHERE id=?', [$v]);
        if (!self::$me || self::$me['anonymized_at'] || (int) self::$me['session_epoch'] !== (int) Session::get('customer_epoch', 0)) return null;
        return $v;
    }

    /** True once this person opened a link sent to their mailbox. */
    public static function emailVerified(): bool { return self::id() !== null && self::$me['email_verified_at'] !== null; }

    public static function markVerified(int $id): void
    {
        Db::run('UPDATE customers SET email_verified_at=COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id=?', [$id]);
        self::$me = null;
    }

    public static function sendVerification(int $id): void
    {
        $c = Db::one('SELECT email FROM customers WHERE id=?', [$id]);
        $t = StaffAuth::issueReset('customer', $id);
        Mail::send($c['email'], 'Confirm your email', "Open this link within 30 minutes to confirm your email address. Your earlier guest orders then appear in your account:\n" . Storefront::url('account/verify?t=' . $t) . "\n\nIf you did not create an account at " . Storefront::NAME . ', ignore this email.');
    }

    public static function signOutEverywhere(int $id): void { Db::run('UPDATE customers SET session_epoch=session_epoch+1 WHERE id=?', [$id]); self::$me = null; }
    public static function user(): ?array { $id = self::id(); return $id ? Db::one('SELECT id, name, email, phone, email_verified_at, created_at FROM customers WHERE id=?', [$id]) : null; }

    public static function register(string $name, string $email, string $phone, string $password, bool $consent): int
    {
        $email = strtolower(trim($email));
        $errors = [];
        if ($name === '') $errors['name'] = 'Enter your name.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email.';
        if (strlen($password) < 10 || strlen($password) > 200) $errors['password'] = 'Use at least 10 characters.';
        if (Db::val('SELECT id FROM customers WHERE email=? AND password_hash IS NOT NULL', [$email])) $errors['email'] = 'An account already exists for this email. Sign in instead.';
        if ($errors) throw HttpException::invalid($errors);
        $existing = Db::val('SELECT id FROM customers WHERE email=?', [$email]);
        $row = ['name' => $name, 'phone' => preg_replace('/\D/', '', $phone), 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];
        if ($existing) { Db::update('customers', $row, 'id=?', [$existing]); $id = (int) $existing; }
        else $id = Db::insert('customers', $row + ['email' => $email]);
        if ($consent) Consent::request('email', $email, 'account', $id, false);
        self::sendVerification($id);
        self::login($id);
        return $id;
    }

    public static function attempt(string $email, string $password, string $ip): bool
    {
        $email = strtolower(trim($email));
        if (!Security::throttle('cust-login:' . $email, 8, 900) || !Security::throttle('cust-ip:' . $ip, 30, 900)) throw new HttpException(429, 'Too many attempts. Please wait 15 minutes.');
        $c = Db::one('SELECT id, password_hash FROM customers WHERE email=? AND password_hash IS NOT NULL', [$email]);
        if (!$c || !password_verify($password, $c['password_hash'])) return false;
        Security::clearThrottle('cust-login:' . $email);
        self::login((int) $c['id']);
        return true;
    }

    public static function login(int $id): void { Session::rotate(); Session::set('customer_id', $id); Session::set('customer_epoch', (int) Db::val('SELECT session_epoch FROM customers WHERE id=?', [$id])); self::$me = null; }
    public static function logout(): void { Session::forget('customer_id'); Session::rotate(); self::$me = null; }
}
