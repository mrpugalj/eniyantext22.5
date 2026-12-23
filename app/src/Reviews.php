<?php
declare(strict_types=1);
namespace App;

/* Only people who received the item can review it: once per order line, plus one rating for the order itself. Nothing is public before staff approve it. */
final class Reviews
{
    /** Lines of an order that can be (or were) reviewed. */
    public static function lines(array $o): array
    {
        if (!in_array($o['status'], ['delivered', 'closed'], true) || $o['kind'] !== 'sale') return [];
        return Db::all('SELECT oi.*, r.id review_id, r.rating, r.title, r.body, r.status review_status, r.moderation_reason FROM order_items oi LEFT JOIN reviews r ON r.order_item_id=oi.id WHERE oi.order_id=? AND oi.qty > oi.cancelled_qty ORDER BY oi.id', [$o['id']]);
    }

    public static function forOrder(int $orderId): ?array { return Db::one('SELECT * FROM reviews WHERE op_key=?', ['order:' . $orderId]); }

    /** Create or edit. An edited review goes back to moderation. $itemId = null rates the order as a whole. */
    public static function save(array $o, ?int $itemId, int $rating, string $title, string $body, string $name): void
    {
        if (!Settings::bool('reviews_enabled')) throw new HttpException(409, 'Reviews are switched off.');
        if ($rating < 1 || $rating > 5) throw HttpException::invalid(['rating' => 'Choose 1 to 5 stars.']);
        $line = null;
        foreach (self::lines($o) as $l) if ((int) $l['id'] === $itemId) $line = $l;
        if ($itemId !== null && !$line || !self::lines($o)) throw HttpException::notFound();
        $name = mb_substr(trim($name), 0, 60) ?: explode(' ', trim($o['name']))[0];
        $row = ['rating' => $rating, 'title' => mb_substr(trim($title), 0, 120), 'body' => mb_substr(trim($body), 0, 2000) ?: null, 'display_name' => $name, 'status' => 'pending', 'moderation_reason' => null, 'moderated_by' => null];
        $key = $itemId === null ? 'order:' . $o['id'] : 'item:' . $itemId;
        if ($id = Db::val('SELECT id FROM reviews WHERE op_key=?', [$key])) Db::update('reviews', $row, 'id=?', [$id]);
        else Db::insert('reviews', $row + ['order_id' => $o['id'], 'order_item_id' => $itemId, 'product_id' => $line['product_id'] ?? null, 'op_key' => $key]);
        Orders::event((int) $o['id'], 'reviewed', $rating . ' stars', 'customer', $o['customer_id'] ? (int) $o['customer_id'] : null);
    }

    public static function approved(int $productId, int $limit = 20): array { return Db::all("SELECT id, rating, title, body, display_name, reply, created_at FROM reviews WHERE product_id=? AND status='approved' ORDER BY id DESC LIMIT " . $limit, [$productId]); }

    public static function moderate(int $id, string $to, string $reason, int $staffId): void
    {
        $r = Db::one('SELECT * FROM reviews WHERE id=?', [$id]) ?? throw HttpException::notFound();
        if (!in_array($to, ['approved', 'rejected'], true)) throw new \DomainException('Choose approve or reject.');
        if ($to === 'rejected' && trim($reason) === '') throw new \DomainException('Write why the review is not shown (for example: contains a phone number). Low stars are not a reason.');
        Db::update('reviews', ['status' => $to, 'moderation_reason' => mb_substr($reason, 0, 190) ?: null, 'moderated_by' => $staffId], 'id=?', [$id]);
        if ($to === 'approved') Db::run('DELETE FROM review_reports WHERE review_id=?', [$id]);
        Audit::log('review.' . $to, 'review', $id, ['status' => ['from' => $r['status'], 'to' => $to], 'rating' => (int) $r['rating']], $reason);
    }

    public static function reply(int $id, string $text): void
    {
        Db::update('reviews', ['reply' => mb_substr(trim($text), 0, 1000) ?: null, 'replied_at' => trim($text) !== '' ? Db::now() : null], 'id=?', [$id]);
        Audit::log('review.reply', 'review', $id);
    }

    public static function report(int $id, string $reason): void
    {
        if (Db::val("SELECT 1 FROM reviews WHERE id=? AND status='approved'", [$id])) Db::run('INSERT IGNORE INTO review_reports (review_id, ip_hash, reason) VALUES (?,?,?)', [$id, Security::ipHash(Audit::$ip), mb_substr($reason, 0, 190)]);
    }
}
