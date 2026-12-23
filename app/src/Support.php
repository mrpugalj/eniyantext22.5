<?php
declare(strict_types=1);
namespace App;

/* Conversations: website enquiries (contact, bulk, service) and customers' support tickets share one inbox with owner, priority, due date and history. */
final class Support
{
    public static function open(array $row): array
    {
        $body = mb_substr(trim((string) ($row['message'] ?? '')), 0, 4000);
        return Db::tx(function () use ($row, $body) {
            $row['message'] = $body; $row['public_id'] = strtoupper(substr(bin2hex(random_bytes(8)), 0, 12));
            $row['follow_up_at'] = gmdate('Y-m-d H:i:s', time() + 86400 * (($row['kind'] ?? '') === 'support' ? 1 : 2));
            $id = Db::insert('enquiries', $row);
            if ($body !== '') Db::insert('enquiry_messages', ['enquiry_id' => $id, 'direction' => 'in', 'body' => $body]);
            return Db::one('SELECT * FROM enquiries WHERE id=?', [$id]);
        });
    }

    public static function messages(int $id): array { return Db::all('SELECT m.*, s.name staff FROM enquiry_messages m LEFT JOIN staff_users s ON s.id=m.staff_id WHERE m.enquiry_id=? ORDER BY m.id', [$id]); }

    public static function customerSays(array $e, string $body): void
    {
        $body = mb_substr(trim($body), 0, 4000); if ($body === '') throw HttpException::invalid(['body' => 'Write a message.']);
        Db::insert('enquiry_messages', ['enquiry_id' => $e['id'], 'direction' => 'in', 'body' => $body]);
        Db::update('enquiries', ['status' => 'new', 'closed_at' => null, 'follow_up_at' => gmdate('Y-m-d H:i:s', time() + 86400)], 'id=?', [$e['id']]);
    }

    public static function reply(int $id, string $body, int $staffId): void
    {
        $body = mb_substr(trim($body), 0, 4000); if ($body === '') throw new \DomainException('Write a reply.');
        $e = Db::one('SELECT * FROM enquiries WHERE id=?', [$id]) ?? throw HttpException::notFound();
        $m = Db::insert('enquiry_messages', ['enquiry_id' => $id, 'direction' => 'out', 'body' => $body, 'staff_id' => $staffId]);
        Db::update('enquiries', ['status' => 'in_progress', 'assignee_id' => $e['assignee_id'] ?? $staffId, 'first_reply_at' => $e['first_reply_at'] ?? Db::now()], 'id=?', [$id]);
        if ($e['email'] !== '') Jobs::push('notify.support', ['message_id' => $m], 'notify.support:' . $m);
        Audit::log('support.reply', 'enquiry', $id);
    }
}
