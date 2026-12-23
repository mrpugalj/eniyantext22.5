<?php
declare(strict_types=1);
namespace App;

/* Opt-in offers, new-arrival and back-in-stock messages. Email works through the configured mailbox. WhatsApp needs an approved Business API account:
   until one is connected those campaigns cannot be started (click-to-chat links cannot send messages by themselves). */
final class Campaigns
{
    public const AUDIENCES = ['all' => 'Everyone who confirmed offers', 'buyers' => 'Confirmed, and bought at least once', 'repeat' => 'Confirmed, and bought twice or more', 'category' => 'Confirmed, and bought from a category', 'restock' => 'Asked to be told about one item'];

    public static function channelReady(string $ch): string
    {
        if (!Settings::bool('campaigns_enabled')) return 'Campaigns are switched off in Store settings.';
        if ($ch === 'whatsapp') return 'WhatsApp Business API is not connected, so WhatsApp campaigns cannot be sent.';
        return Env::get('MAIL_MODE', 'log') === 'off' ? 'Email is switched off (MAIL_MODE).' : '';
    }

    /** @return array{0:string,1:array} SQL selecting subscription ids for an audience */
    private static function sql(array $c): array
    {
        $base = "FROM subscriptions s WHERE s.channel=? AND s.status='active'"; $a = [$c['channel']];
        $orders = "SELECT 1 FROM orders o WHERE o.email=s.address AND o.kind='sale' AND o.status IN ('paid','packing','shipped','delivered','closed','confirmed')";
        return match ($c['audience']) {
            'buyers' => [$base . " AND EXISTS ($orders)", $a],
            'repeat' => [$base . " AND (SELECT COUNT(*) FROM orders o WHERE o.email=s.address AND o.kind='sale' AND o.status IN ('paid','packing','shipped','delivered','closed','confirmed')) >= 2", $a],
            'category' => [$base . " AND EXISTS (SELECT 1 FROM orders o JOIN order_items oi ON oi.order_id=o.id JOIN products p ON p.id=oi.product_id JOIN categories k ON k.id=p.category_id WHERE o.email=s.address AND k.slug=? AND o.status IN ('paid','packing','shipped','delivered','closed','confirmed'))", [...$a, $c['audience_arg']]],
            'restock' => [$base . " AND EXISTS (SELECT 1 FROM restock_requests r WHERE r.subscription_id=s.id AND r.variant_id=? AND r.status='waiting')", [...$a, (int) $c['audience_arg']]],
            default => [$base, $a],
        };
    }

    public static function count(array $c): int { [$q, $a] = self::sql($c); return (int) Db::val("SELECT COUNT(*) $q", $a); }

    public static function schedule(int $id, ?string $atUtc): void
    {
        $c = Db::one('SELECT * FROM campaigns WHERE id=?', [$id]);
        if (!in_array($c['status'], ['draft', 'paused'], true)) throw new \DomainException('Only a draft or paused campaign can be started.');
        if ($e = self::channelReady($c['channel'])) throw new \DomainException($e);
        if (!$c['tested_at']) throw new \DomainException('Send yourself a test first.');
        if (!self::count($c)) throw new \DomainException('Nobody matches this audience yet.');
        Db::update('campaigns', ['status' => 'scheduled', 'scheduled_at' => $atUtc ?? Db::now()], 'id=?', [$id]);
    }

    public static function body(array $c, array $sub): string
    {
        $u = Storefront::url('offers/stop?t=' . $sub['token']);
        return $c['body'] . "\n\n—\n" . Storefront::NAME . ', ' . Settings::get('seller_address') . "\nYou get this because you confirmed offers from us. Stop these emails: " . $u;
    }

    /** Cron: start due campaigns, then send a small batch. Each address is queued once per campaign and re-checked for consent just before sending. */
    public static function tick(): int
    {
        if (!Settings::bool('campaigns_enabled')) return 0;
        self::autoNewArrival(); self::autoRestock();
        foreach (Db::all("SELECT * FROM campaigns WHERE status='scheduled' AND scheduled_at <= UTC_TIMESTAMP()") as $c) {
            if (self::channelReady($c['channel'])) continue;
            [$q, $a] = self::sql($c);
            Db::tx(function () use ($c, $q, $a) { Db::run("INSERT IGNORE INTO campaign_recipients (campaign_id, subscription_id) SELECT ?, s.id $q", [$c['id'], ...$a]); Db::run("UPDATE campaigns SET status='sending' WHERE id=? AND status='scheduled'", [$c['id']]); });
        }
        $n = 0; $limit = max(1, Settings::int('campaign_per_minute'));
        foreach (Db::all("SELECT * FROM campaigns WHERE status='sending' ORDER BY id") as $c) {
            if (self::channelReady($c['channel'])) continue;
            foreach (Db::all("SELECT r.subscription_id, s.* FROM campaign_recipients r JOIN subscriptions s ON s.id=r.subscription_id WHERE r.campaign_id=? AND r.status='queued' ORDER BY s.id LIMIT " . max(0, $limit - $n), [$c['id']]) as $s) {
                // claim first: a crash after sending can lose one mail but never sends it twice
                if (!Db::run("UPDATE campaign_recipients SET status=IF((SELECT status FROM subscriptions WHERE id=?)='active','sent','suppressed'), at=UTC_TIMESTAMP() WHERE campaign_id=? AND subscription_id=? AND status='queued'", [$s['id'], $c['id'], $s['id']])->rowCount() || $s['status'] !== 'active') continue;
                try { Mail::send($s['address'], $c['subject'], self::body($c, $s), ['List-Unsubscribe' => '<' . Storefront::url('offers/stop?t=' . $s['token']) . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']); }
                catch (\Throwable $t) { Db::run("UPDATE campaign_recipients SET status='failed', error=? WHERE campaign_id=? AND subscription_id=?", [mb_substr($t->getMessage(), 0, 190), $c['id'], $s['id']]); }
                if ($c['audience'] === 'restock') Db::run("UPDATE restock_requests SET status='notified', notified_at=UTC_TIMESTAMP() WHERE variant_id=? AND subscription_id=?", [(int) $c['audience_arg'], $s['id']]);
                $n++;
            }
            if (!Db::val("SELECT 1 FROM campaign_recipients WHERE campaign_id=? AND status='queued' LIMIT 1", [$c['id']])) Db::run("UPDATE campaigns SET status='sent', finished_at=UTC_TIMESTAMP() WHERE id=?", [$c['id']]);
            if ($n >= $limit) break;
        }
        return $n;
    }

    /** A product published for the very first time becomes a DRAFT campaign for staff to check. It is never announced twice, whatever its status does later. */
    private static function autoNewArrival(): void
    {
        foreach (Db::all("SELECT id, code, name, slug FROM products WHERE status='published' AND is_new=1 AND announced_at IS NULL AND published_at > UTC_TIMESTAMP() - INTERVAL 2 DAY LIMIT 10") as $p) {
            Db::run('INSERT IGNORE INTO campaigns (name, kind, subject, body, op_key) VALUES (?,?,?,?,?)', ['New arrival ' . $p['code'], 'new_arrival', 'New at ' . Storefront::NAME . ': ' . $p['name'], "Just added to our collection: {$p['name']} ({$p['code']}).\n\nSee it here: " . Storefront::url('product/' . $p['slug']), 'new:' . $p['id']]);
            Db::update('products', ['announced_at' => Db::now()], 'id=?', [$p['id']]);
        }
    }

    /** Back in stock: people asked for exactly this message, so it starts by itself. */
    private static function autoRestock(): void
    {
        foreach (Db::all("SELECT r.variant_id FROM restock_requests r JOIN subscriptions s ON s.id=r.subscription_id AND s.status='active' JOIN inventory i ON i.variant_id=r.variant_id WHERE r.status='waiting' AND i.on_hand > i.reserved GROUP BY r.variant_id LIMIT 10") as $r) {
            $v = Cart::sellable((int) $r['variant_id']); if (!$v) continue;
            if (Db::val("SELECT 1 FROM campaigns WHERE audience='restock' AND audience_arg=? AND status IN ('scheduled','sending')", [(string) $r['variant_id']])) continue;
            $what = trim($v['name'] . ' ' . Cart::variantLabel($v));
            Db::insert('campaigns', ['name' => 'Back in stock ' . $v['sku'], 'kind' => 'restock', 'subject' => "Back in stock: $what", 'body' => "$what is available again.\n\n" . Storefront::url('product/' . $v['slug']) . "\n\nPieces are limited and are not reserved for you.", 'audience' => 'restock', 'audience_arg' => (string) $r['variant_id'], 'status' => 'scheduled', 'scheduled_at' => Db::now(), 'tested_at' => Db::now()]);
        }
    }
}
