<?php
declare(strict_types=1);
namespace App;

use App\Payments\Payments;
use App\Shipping\Shipping;

/* Job handlers. Each is safe to run twice. */
final class Handlers
{
    private static bool $done = false;

    public static function register(): void
    {
        if (self::$done) return;
        self::$done = true;
        Jobs::on('invoice.issue', fn ($p) => Invoices::issue((int) $p['order_id']));
        // a booking that is on hold is not an error: staff continue it from the order page
        Jobs::on('ship.book', function ($p) { try { isset($p['shipment_id']) ? Shipping::book((int) $p['shipment_id']) : Shipping::bookOrder((int) $p['order_id']); } catch (\DomainException $e) { if (!str_contains($e->getMessage(), 'on hold') && !str_contains($e->getMessage(), 'Confirm the cash')) throw $e; } });
        Jobs::on('ship.reverse', fn ($p) => Returns::bookPickup((int) $p['shipment_id'], (int) $p['return_id']));
        Jobs::on('payment.sync', fn ($p) => Payments::sync((int) $p['order_id']));
        Jobs::on('refund.send', fn ($p) => Payments::sendRefund((int) $p['refund_id'], true));
        Jobs::on('courier.event', fn ($p) => Webhooks::applyCourier((string) $p['key']));
        Jobs::on('notify.confirm_offers', function ($p) {
            $s = Db::one("SELECT * FROM subscriptions WHERE id=? AND status='pending'", [$p['subscription_id']]);
            if ($s) Mail::send($s['address'], 'Confirm offers from ' . Storefront::NAME, "Someone (we hope you) asked for new arrivals and offers from us at this address.\n\nYes, send them: " . Storefront::url('offers/confirm?t=' . $s['token']) . "\n\nIf this was not you, do nothing: we will not write again.");
        });
        Jobs::on('notify.shipped', function ($p) {
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$p['order_id']]);
            $t = implode("\n", array_map(fn ($s) => "{$s['courier']} · tracking number {$s['awb']}", Db::all("SELECT courier, awb FROM shipments WHERE order_id=? AND kind='forward' AND awb IS NOT NULL", [$o['id']])));
            Mail::send($o['email'], "Order #{$o['number']} is on its way", "Hello {$o['name']},\n\nYour order #{$o['number']} has been picked up by the courier.\n\n$t\n\nTrack it: " . Orders::linkFor($o) . "\n\n" . Storefront::NAME);
        });
        Jobs::on('notify.support', function ($p) {
            $m = Db::one('SELECT m.*, e.email, e.name, e.public_id, e.subject FROM enquiry_messages m JOIN enquiries e ON e.id=m.enquiry_id WHERE m.id=?', [$p['message_id']]);
            if ($m && $m['email']) Mail::send($m['email'], 'Re: ' . ($m['subject'] ?: 'your message') . " [{$m['public_id']}]", "Hello {$m['name']},\n\n{$m['body']}\n\n" . Storefront::NAME . "\n" . Settings::get('support_phone'));
        });
        Jobs::on('events.retry', function ($p) {
            $e = Db::one("SELECT * FROM provider_events WHERE provider='razorpay' AND event_key=?", [$p['key']]);
            if (!$e || $e['processed_at']) return;
            Payments::process(json_decode($e['payload_redacted'], true));
            Db::run('UPDATE provider_events SET processed_at=UTC_TIMESTAMP(), error=NULL, attempts=attempts+1 WHERE id=?', [$e['id']]);
        });
        Jobs::on('notify.order_confirmed', function ($p) {
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$p['order_id']]); $m = fn ($k) => Money::format((int) $o[$k]);
            $lines = implode("\n", array_map(fn ($i) => "• {$i['name']}" . (($v = json_decode($i['snapshot'], true)['variant'] ?? '') ? " ($v)" : '') . " × {$i['qty']} — " . Money::format((int) $i['line_total_paise']), Orders::items((int) $o['id'])));
            if ($o['kind'] === 'exchange') { Mail::send($o['email'], "Your replacement #{$o['number']} is being packed", "Hello {$o['name']},\n\nWe are sending your replacement:\n\n$lines\n\nNothing to pay.\n\n" . Storefront::NAME); return; }
            $sum = "Items: {$m('subtotal_paise')}" . ($o['discount_paise'] ? "\nCoupon: −{$m('discount_paise')}" : '') . "\nDelivery: " . ($o['shipping_paise'] ? $m('shipping_paise') : 'Free') . ($o['cod_fee_paise'] ? "\nCash on delivery fee: {$m('cod_fee_paise')}" : '') . "\nTotal: {$m('total_paise')} (includes GST {$m('tax_paise')})";
            $cod = $o['payment_method'] === 'cod'; $pay = $cod ? null : Db::val("SELECT provider_payment_id FROM payments WHERE order_id=? AND status='captured'", [$o['id']]);
            Mail::send($o['email'], $cod ? "Order #{$o['number']} received — pay on delivery" : "Payment received for order #{$o['number']}",
                "Hello {$o['name']},\n\nThank you! " . ($cod ? "We have your order #{$o['number']}." : "We have received your payment for order #{$o['number']}.") . "\n\n$lines\n\n$sum\n\n"
                . ($cod ? "Amount to pay the courier: {$m('total_paise')}" . ($o['cod_check'] === 'to_verify' ? "\nWe will call {$o['phone']} to confirm before we send it." : '') : "Paid online. Payment reference: $pay")
                . "\n\nSee and track your order: " . Orders::linkFor($o) . "\nWe will email you when it ships.\n\n" . Storefront::NAME . "\n" . Settings::get('support_phone'));
        });
        Jobs::on('notify.delivered', function ($p) {
            $o = Db::one('SELECT * FROM orders WHERE id=?', [$p['order_id']]);
            Mail::send($o['email'], "Order #{$o['number']} delivered", "Hello {$o['name']},\n\nYour order #{$o['number']} has been delivered. If anything is not right, you can request a return within " . Settings::int('return_window_days') . " days, and you can review what you bought, from your order page:\n" . Orders::linkFor($o) . "\n\n" . Storefront::NAME);
        });
        Jobs::on('notify.refund', function ($p) {
            $r = Db::one('SELECT r.*, o.email, o.name, o.number FROM refunds r JOIN orders o ON o.id=r.order_id WHERE r.id=?', [$p['refund_id']]);
            Mail::send($r['email'], "Refund for order #{$r['number']}", "Hello {$r['name']},\n\nWe have refunded " . Money::format((int) $r['amount_paise']) . " for order #{$r['number']}" . ($r['channel'] === 'gateway' ? ' to the way you paid. Banks usually show it within 5–7 working days.' : " by " . ['bank' => 'bank transfer', 'upi' => 'UPI', 'cash' => 'cash'][$r['channel']] . " (reference {$r['reference']}).") . "\n\n" . Storefront::NAME);
        });
        Jobs::on('notify.return', function ($p) {
            $r = Db::one('SELECT r.*, o.email, o.name, o.number FROM return_requests r JOIN orders o ON o.id=r.order_id WHERE r.id=?', [$p['return_id']]);
            $msg = ['requested' => 'We have received your return request and will review it within 2 working days.', 'approved' => 'Your return is approved. A courier will pick up the parcel — please pack the item with its tags.',
                'rejected' => 'We could not accept this return: ' . trim((string) $r['staff_note']), 'refunded' => 'Your return was inspected and the refund has been issued.'][$p['what']] ?? '';
            Mail::send($r['email'], "Return {$r['public_id']} for order #{$r['number']}", "Hello {$r['name']},\n\n$msg\n\n" . Storefront::NAME);
        });
        Jobs::on('notify.alert', function ($p) {
            $a = Db::one('SELECT * FROM alerts WHERE kind=?', [$p['kind']]);
            $to = Env::get('ALERT_EMAIL') ?: Db::val("SELECT email FROM staff_users WHERE role='owner' AND active=1 ORDER BY id LIMIT 1");
            if ($a && $to) Mail::send((string) $to, '[Eniyan alert] ' . $a['message'], "Alert: {$a['kind']}\n{$a['message']}\nSeen {$a['count']} time(s) since {$a['first_at']} UTC.\n\nOpen: " . Storefront::url('admin/system'));
        });
        Jobs::on('scheduler.tick', fn () => Scheduler::tick());
    }
}
