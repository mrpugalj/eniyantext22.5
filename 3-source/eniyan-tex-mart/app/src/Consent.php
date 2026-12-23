<?php
declare(strict_types=1);
namespace App;

/* Marketing permission, kept apart from order messages. An address gets offers only after its owner confirmed from the mailbox (double opt-in)
   and stops the moment they withdraw. Every step is logged with source and time. Order, payment and return emails never depend on this. */
final class Consent
{
    /** Ask for permission. $proved = the person is signed in with a verified mailbox, so no confirmation email is needed. */
    public static function request(string $channel, string $address, string $source, ?int $customerId, bool $proved): int
    {
        $address = $channel === 'email' ? strtolower(trim($address)) : substr(preg_replace('/\D/', '', $address), -10);
        if ($channel === 'email' ? !filter_var($address, FILTER_VALIDATE_EMAIL) : !preg_match('/^[6-9]\d{9}$/', $address)) throw HttpException::invalid(['contact' => $channel === 'email' ? 'Enter a valid email.' : 'Enter a valid 10-digit mobile number.']);
        return Db::tx(function () use ($channel, $address, $source, $customerId, $proved) {
            $s = Db::one('SELECT * FROM subscriptions WHERE channel=? AND address=? FOR UPDATE', [$channel, $address]);
            if ($s && $s['status'] === 'active') return (int) $s['id'];
            if ($s) { $id = (int) $s['id']; Db::update('subscriptions', ['status' => 'pending', 'source' => $source, 'withdrawn_at' => null], 'id=?', [$id]); $token = $s['token']; }
            else { $token = Security::token(32); $id = Db::insert('subscriptions', ['channel' => $channel, 'address' => $address, 'customer_id' => $proved ? $customerId : null, 'token' => $token, 'source' => $source]); }
            self::log($id, 'requested', $source);
            if ($proved) self::confirm($token, $source);
            elseif ($channel === 'email' && (!$s || $s['status'] !== 'pending' || Security::throttle('consent-mail:' . $address, 2, 86400))) Jobs::push('notify.confirm_offers', ['subscription_id' => $id], 'confirm:' . $id . ':' . gmdate('Ymd'));
            return $id;
        });
    }

    public static function confirm(string $token, string $source = 'link'): bool
    {
        $s = Db::one('SELECT * FROM subscriptions WHERE token=?', [$token]);
        if (!$s) return false;
        if ($s['status'] !== 'active') {
            Db::update('subscriptions', ['status' => 'active', 'confirmed_at' => Db::now(), 'withdrawn_at' => null], 'id=?', [$s['id']]);
            self::log((int) $s['id'], 'confirmed', $source);
            if ($s['channel'] === 'email') Db::run('UPDATE customers SET marketing_consent=1, consent_at=UTC_TIMESTAMP() WHERE email=?', [$s['address']]);
        }
        return true;
    }

    /** Stop offers now: also removes the address from campaigns that are already queued. */
    public static function withdraw(string $token, string $source = 'link', ?int $staffId = null): bool
    {
        $s = Db::one('SELECT * FROM subscriptions WHERE token=?', [$token]);
        if (!$s) return false;
        Db::tx(function () use ($s, $source, $staffId) {
            if ($s['status'] !== 'withdrawn') {
                Db::update('subscriptions', ['status' => 'withdrawn', 'withdrawn_at' => Db::now()], 'id=?', [$s['id']]);
                self::log((int) $s['id'], 'withdrawn', $source, $staffId);
            }
            Db::run("UPDATE campaign_recipients SET status='suppressed', at=UTC_TIMESTAMP(), error='withdrawn' WHERE subscription_id=? AND status='queued'", [$s['id']]);
            Db::run('DELETE FROM restock_requests WHERE subscription_id=? AND status="waiting"', [$s['id']]);
            if ($s['channel'] === 'email') Db::run('UPDATE customers SET marketing_consent=0 WHERE email=?', [$s['address']]);
        });
        return true;
    }

    public static function forEmail(string $email): ?array { return Db::one("SELECT * FROM subscriptions WHERE channel='email' AND address=?", [strtolower($email)]); }

    private static function log(int $id, string $action, string $source, ?int $staffId = null): void
    {
        Db::insert('consent_log', ['subscription_id' => $id, 'action' => $action, 'source' => mb_substr($source, 0, 40), 'ip_hash' => Audit::$ip ? Security::ipHash(Audit::$ip) : null, 'staff_id' => $staffId]);
    }
}
