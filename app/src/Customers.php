<?php
declare(strict_types=1);
namespace App;

/* Customer records: segments and removal of personal data. Two records are never merged because a phone number or an unconfirmed email looks the same. */
final class Customers
{
    public const SEGMENTS = ['' => 'All', 'accounts' => 'Accounts', 'guests' => 'Guests', 'repeat' => 'Bought twice or more', 'new' => 'New in 30 days', 'quiet' => 'No order for 180 days', 'never' => 'Never bought', 'returns' => 'Returned something', 'offers' => 'Agreed to offers'];

    /** SQL condition for a segment; needs Exporter::CUST joined as a/b. */
    public static function segment(string $s): string
    {
        return ['accounts' => 'c.password_hash IS NOT NULL', 'guests' => 'c.password_hash IS NULL', 'repeat' => 'a.n >= 2', 'new' => 'c.created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY', 'quiet' => 'a.l < UTC_TIMESTAMP() - INTERVAL 180 DAY', 'never' => 'a.n IS NULL',
            'returns' => 'EXISTS (SELECT 1 FROM return_requests q JOIN orders o ON o.id=q.order_id WHERE o.customer_id=c.id)', 'offers' => "EXISTS (SELECT 1 FROM subscriptions u WHERE u.channel='email' AND u.address=c.email AND u.status='active')"][$s] ?? '1=1';
    }

    /**
     * Remove a person's details. Invoices must be kept by law, so past orders keep the billing name, address and amounts; email and phone go everywhere.
     * Refused while something is still being delivered, returned or refunded.
     */
    public static function anonymize(int $id, string $reason, int $staffId): void
    {
        Db::tx(function () use ($id, $reason, $staffId) {
            $c = Db::one('SELECT * FROM customers WHERE id=? FOR UPDATE', [$id]) ?? throw HttpException::notFound();
            if ($c['anonymized_at']) throw new \DomainException('The details were already removed.');
            if (trim($reason) === '') throw new \DomainException('Write who asked for this and when.');
            if (Db::val("SELECT 1 FROM orders WHERE customer_id=? AND status IN ('pending_payment','paid','confirmed','packing','shipped','rto') LIMIT 1", [$id])) throw new \DomainException('An order is still open. Finish or cancel it first.');
            if (Db::val("SELECT 1 FROM return_requests r JOIN orders o ON o.id=r.order_id WHERE o.customer_id=? AND r.status NOT IN ('closed','rejected') LIMIT 1", [$id]) || Db::val("SELECT 1 FROM refunds r JOIN orders o ON o.id=r.order_id WHERE o.customer_id=? AND r.status='pending' LIMIT 1", [$id])) throw new \DomainException('A return or refund is still open. Finish it first.');
            $gone = "removed-$id@invalid"; $ids = array_column(Db::all('SELECT id FROM orders WHERE customer_id=?', [$id]), 'id'); $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
            Db::update('customers', ['name' => 'Removed customer', 'email' => null, 'phone' => null, 'password_hash' => null, 'marketing_consent' => 0, 'session_epoch' => (int) $c['session_epoch'] + 1, 'anonymized_at' => Db::now()], 'id=?', [$id]);
            Db::run('DELETE FROM customer_addresses WHERE customer_id=?', [$id]);
            Db::run("UPDATE orders SET email=?, phone='', notes=NULL WHERE id IN ($in)", [$gone]); foreach ($ids as $o) Orders::revokeLinks((int) $o);
            Db::run("UPDATE reviews SET display_name='Customer' WHERE order_id IN ($in)");
            foreach (Db::all('SELECT id FROM enquiries WHERE customer_id=? OR (email<>"" AND email=?)', [$id, (string) $c['email']]) as $e) { Db::run('DELETE FROM enquiry_messages WHERE enquiry_id=?', [$e['id']]); Db::update('enquiries', ['name' => 'Removed customer', 'phone' => '', 'email' => '', 'business' => '', 'message' => null, 'subject' => '', 'status' => 'closed'], 'id=?', [$e['id']]); }
            // the "do not write" mark stays, without the address in readable form
            foreach (Db::all('SELECT * FROM subscriptions WHERE customer_id=? OR address IN (?,?)', [$id, (string) $c['email'], (string) $c['phone']]) as $s) { Consent::withdraw($s['token'], 'removed', $staffId); Db::update('subscriptions', ['address' => 'removed:' . Security::hash('sub:' . $s['address']), 'customer_id' => null], 'id=?', [$s['id']]); }
            foreach (Db::all("SELECT e.path FROM return_evidence e JOIN return_requests r ON r.id=e.return_id WHERE r.order_id IN ($in)") as $e) @unlink(Uploads::privatePath($e['path']));
            Db::run("DELETE e FROM return_evidence e JOIN return_requests r ON r.id=e.return_id WHERE r.order_id IN ($in)");
            Audit::log('customer.anonymized', 'customer', $id, ['orders_kept_for_tax' => count($ids)], $reason);
        });
    }
}
