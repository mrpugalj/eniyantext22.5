<?php
declare(strict_types=1);
namespace App;

/* Staff sign-in: password → (rotate if required) → MFA (enrol if new) → session row that can be revoked. */
final class StaffAuth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (self::$loaded) return self::$user;
        self::$loaded = true;
        $sid = Session::get('staff_sid');
        if (!$sid) return null;
        $row = Db::one('SELECT u.*, s.mfa_passed, s.id AS sid FROM staff_sessions s JOIN staff_users u ON u.id=s.staff_id
                        WHERE s.id=? AND s.revoked_at IS NULL AND u.active=1 AND s.last_seen_at > (UTC_TIMESTAMP() - INTERVAL 8 HOUR)', [hash('sha256', $sid)]);
        if (!$row) { Session::forget('staff_sid'); return null; }
        Db::run('UPDATE staff_sessions SET last_seen_at=UTC_TIMESTAMP() WHERE id=? AND last_seen_at < (UTC_TIMESTAMP() - INTERVAL 1 MINUTE)', [$row['sid']]);
        $row['_type'] = 'staff';
        return self::$user = $row;
    }

    /** Two-step sign-in for staff: off unless ADMIN_2FA=yes in .env (then password + authenticator code). */
    public static function mfaRequired(): bool { return Env::bool('ADMIN_2FA', false); }

    /** Fully signed in: password ok, password rotated, MFA passed (when two-step sign-in is on). */
    public static function ready(): ?array
    {
        $u = self::user();
        return $u && !$u['must_rotate'] && (!self::mfaRequired() || ($u['mfa_enabled'] && $u['mfa_passed'])) ? $u : null;
    }

    public static function setUserForTest(?array $u): void { self::$user = $u; self::$loaded = true; }

    /** @return string error message or '' on success */
    public static function attempt(string $email, string $password, string $ip): string
    {
        $email = strtolower(trim($email));
        if (!Security::throttle('staff-login:' . $email, 5, 900) || !Security::throttle('staff-ip:' . $ip, 20, 900)) {
            Audit::log('staff.login_throttled', 'staff', $email, [], '', null);
            return 'Too many attempts. Wait 15 minutes and try again.';
        }
        $u = Db::one('SELECT * FROM staff_users WHERE email=? AND active=1', [$email]);
        if (!$u || !password_verify($password, $u['password_hash'])) {
            password_verify($password, '$2y$12$0000000000000000000000000000000000000000000000000000.'); // even timing
            return 'Email or password is wrong.';
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) Db::update('staff_users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id=?', [$u['id']]);
        Security::clearThrottle('staff-login:' . $email);
        self::startSession((int) $u['id'], $ip);
        Audit::log('staff.login', 'staff', $u['id'], [], '', ['id' => $u['id'], '_type' => 'staff']);
        return '';
    }

    public static function startSession(int $staffId, string $ip): void
    {
        Session::rotate();
        $sid = Security::token();
        Db::insert('staff_sessions', ['id' => hash('sha256', $sid), 'staff_id' => $staffId, 'ip_hash' => Security::ipHash($ip), 'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? 'cli', 0, 255)]);
        Session::set('staff_sid', $sid);
        self::$loaded = false;
    }

    public static function passMfa(): void
    {
        $sid = Session::get('staff_sid');
        Db::run('UPDATE staff_sessions SET mfa_passed=1 WHERE id=?', [hash('sha256', (string) $sid)]);
        Db::run('UPDATE staff_users SET last_login_at=UTC_TIMESTAMP() WHERE id=?', [self::user()['id']]);
        Session::rotate();
        self::$loaded = false;
    }

    public static function verifyMfa(array $u, string $code): bool
    {
        if (!$u['mfa_secret_enc']) return false;
        if (Totp::verify(Crypto::decrypt($u['mfa_secret_enc'], 'mfa'), $code)) return true;
        // recovery code (single use)
        $codes = json_decode((string) $u['recovery_codes'], true) ?: [];
        $h = Security::hash('recovery:' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
        if (($i = array_search($h, $codes, true)) !== false) {
            unset($codes[$i]);
            Db::update('staff_users', ['recovery_codes' => json_encode(array_values($codes))], 'id=?', [$u['id']]);
            Audit::log('staff.mfa_recovery_used', 'staff', $u['id'], ['remaining' => count($codes)], '', $u);
            return true;
        }
        return false;
    }

    /** @return string[] plain recovery codes (shown once) */
    public static function enrolMfa(array $u, string $secret): array
    {
        $plain = []; $hashes = [];
        for ($i = 0; $i < 8; $i++) { $c = strtoupper(bin2hex(random_bytes(5))); $plain[] = substr($c, 0, 5) . '-' . substr($c, 5); $hashes[] = Security::hash('recovery:' . $c); }
        Db::update('staff_users', ['mfa_secret_enc' => Crypto::encrypt($secret, 'mfa'), 'mfa_enabled' => 1, 'recovery_codes' => json_encode($hashes)], 'id=?', [$u['id']]);
        Audit::log('staff.mfa_enrolled', 'staff', $u['id'], [], '', $u);
        return $plain;
    }

    public static function validPassword(string $p): string
    {
        if (strlen($p) < 12) return 'Use at least 12 characters.';
        if (preg_match('/^(.)\1+$/', $p) || in_array(strtolower($p), ['password1234', '123456789012', 'eniyantexmart'], true)) return 'Choose a less common password.';
        return '';
    }

    public static function setPassword(int $id, string $p, bool $rotateDone = true): void
    {
        Db::update('staff_users', ['password_hash' => password_hash($p, PASSWORD_DEFAULT), 'must_rotate' => $rotateDone ? 0 : 1], 'id=?', [$id]);
        // other sessions of this user are revoked when the password changes
        $keep = Session::get('staff_sid') ? hash('sha256', (string) Session::get('staff_sid')) : '';
        Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND id<>? AND revoked_at IS NULL', [$id, $keep]);
    }

    /** Ask for the password again before something sensitive (personal data leaves the shop, a record is erased). */
    public static function reauth(array $u, string $password): bool
    {
        if (!Security::throttle('reauth:' . $u['id'], 5, 900)) throw new \DomainException('Too many tries. Wait 15 minutes.');
        $ok = password_verify($password, (string) Db::val('SELECT password_hash FROM staff_users WHERE id=?', [$u['id']]));
        Audit::log($ok ? 'staff.reauth' : 'staff.reauth_failed', 'staff', (int) $u['id']);
        if ($ok) Security::clearThrottle('reauth:' . $u['id']);
        return $ok;
    }

    public static function logout(): void
    {
        $sid = Session::get('staff_sid');
        if ($sid) Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE id=?', [hash('sha256', (string) $sid)]);
        Session::forget('staff_sid');
        Session::rotate();
        self::$user = null; self::$loaded = true;
    }

    public static function create(string $email, string $name, string $role, string $password, bool $mustRotate = true): int
    {
        if (!isset(array_flip(['owner', 'manager', 'catalog', 'fulfilment', 'support', 'finance'])[$role])) throw new \InvalidArgumentException('Bad role');
        return Db::insert('staff_users', ['email' => strtolower(trim($email)), 'name' => $name, 'role' => $role, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_rotate' => $mustRotate ? 1 : 0]);
    }

    /** Password reset token (30 minutes unless told otherwise, single use). Returns the plain token for the email link. */
    public static function issueReset(string $kind, int $userId, int $ttl = 1800): string
    {
        $t = Security::token();
        Db::insert('password_resets', ['kind' => $kind, 'user_id' => $userId, 'token_hash' => hash('sha256', $t), 'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttl)]);
        return $t;
    }

    public static function consumeReset(string $kind, string $token): ?int
    {
        return Db::tx(function () use ($kind, $token) {
            $r = Db::one('SELECT * FROM password_resets WHERE token_hash=? AND kind=? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() FOR UPDATE', [hash('sha256', $token), $kind]);
            if (!$r) return null;
            Db::run('UPDATE password_resets SET used_at=UTC_TIMESTAMP() WHERE id=?', [$r['id']]);
            return (int) $r['user_id'];
        });
    }
}
