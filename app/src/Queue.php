<?php
declare(strict_types=1);
namespace App;

/* Work that needs a person, computed live from the real records: kind, age, priority, next step and due time. queue_claims only adds owner, note and resolution. */
final class Queue
{
    /** kind => [label, priority 1 (urgent) – 3, hours until due, next step, permission] */
    public const KINDS = [
        'oversold' => ['Paid but out of stock', 1, 4, 'Allocate new stock or refund', 'orders.view'],
        'refund' => ['Refund failed or stuck', 1, 24, 'Check the gateway and retry', 'payments.view'],
        'mismatch' => ['Money or freight mismatch', 1, 24, 'Compare and resolve', 'payments.view'],
        'refund_due' => ['Refund due after return to us', 1, 24, 'Refund the customer', 'payments.view'],
        'ndr' => ['Delivery attempt failed', 1, 48, 'Call the customer, then re-attempt or return', 'shipping.view'],
        'cod' => ['COD order to confirm', 2, 12, 'Phone the customer', 'orders.view'],
        'unbooked' => ['Paid, waiting to be packed or booked', 2, 24, 'Pack and book', 'shipping.view'],
        'pickup' => ['Pickup is late', 2, 24, 'Ask the courier', 'shipping.view'],
        'rto' => ['Returned parcel to inspect', 2, 48, 'Check items, restock', 'shipping.view'],
        'return' => ['Return waiting for us', 2, 48, 'Approve, inspect or refund', 'returns.view'],
        'payment' => ['Payment not finished', 3, 24, 'Check again with the gateway', 'payments.view'],
        'lead' => ['Enquiry without an answer', 2, 24, 'Reply', 'leads.manage'],
        'stock' => ['Low stock', 3, 72, 'Reorder or receive', 'inventory.view'],
        'review' => ['Review to check', 3, 72, 'Approve or reject', 'reviews.moderate'],
        'job' => ['Background task failed', 1, 12, 'Read the error, retry', 'system.view'],
        'backup' => ['Backup is old', 1, 12, 'Check BACKUP_KEY and cron', 'system.view'],
    ];

    /** @return array<int,array> open items the user may see, most urgent first */
    public static function items(?array $user, string $only = ''): array
    {
        $it = []; $add = function (string $kind, string|int $id, string $what, string $href, ?string $at, array $x = []) use (&$it) { $it[] = $x + ['key' => "$kind:$id", 'kind' => $kind, 'what' => $what, 'href' => $href, 'at' => $at]; };
        $can = fn (string $k) => ($only === '' || $only === $k) && ($user === null || Perm::can($user, self::KINDS[$k][4])); $m = fn ($p) => Money::format((int) $p);
        if ($can('oversold')) foreach (Db::all("SELECT id, number, public_id, first_paid_at FROM orders WHERE hold_reason='out_of_stock' LIMIT 200") as $x) $add('oversold', $x['id'], "Order #{$x['number']}", "/admin/orders/{$x['public_id']}", $x['first_paid_at']);
        if ($can('cod')) foreach (Db::all("SELECT id, number, public_id, placed_at, total_paise FROM orders WHERE cod_check='to_verify' AND status='confirmed' LIMIT 200") as $x) $add('cod', $x['id'], "Order #{$x['number']} · {$m($x['total_paise'])}", "/admin/orders/{$x['public_id']}", $x['placed_at']);
        if ($can('unbooked')) foreach (Db::all("SELECT s.id, s.last_error, s.parcel_no, s.parcel_count, o.number, o.confirmed_at FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.kind='forward' AND s.awb IS NULL AND s.status IN ('pending','booked','failed') AND o.status IN ('paid','confirmed','packing') AND o.cod_check<>'to_verify' AND o.hold_reason IS NULL ORDER BY o.confirmed_at LIMIT 300") as $x) $add('unbooked', $x['id'], "Order #{$x['number']}" . ($x['parcel_count'] > 1 ? " parcel {$x['parcel_no']}" : '') . ($x['last_error'] ? ' · ' . $x['last_error'] : ''), "/admin/shipping/{$x['id']}", $x['confirmed_at'], $x['last_error'] ? ['urgent' => true] : []);
        if ($can('pickup')) foreach (Db::all("SELECT s.id, s.awb, s.courier, s.pickup_at, o.number FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.status IN ('awb_assigned','pickup_scheduled') AND COALESCE(s.pickup_at, s.updated_at) < UTC_TIMESTAMP() - INTERVAL 24 HOUR LIMIT 200") as $x) $add('pickup', $x['id'], "Order #{$x['number']} · {$x['courier']} {$x['awb']}", "/admin/shipping/{$x['id']}", $x['pickup_at']);
        if ($can('ndr')) foreach (Db::all("SELECT s.*, o.number FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.status='ndr' LIMIT 200") as $x) $add('ndr', $x['id'] . '-' . strtotime((string) $x['ndr_deadline']), "Order #{$x['number']} · " . ($x['ndr_reason'] ?: 'not delivered'), "/admin/shipping/{$x['id']}", $x['updated_at'], ['due' => $x['ndr_deadline']]);
        if ($can('rto')) foreach (Db::all("SELECT s.id, s.updated_at, o.number FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.status='rto_delivered' AND s.kind='forward' AND s.rto_inspected_at IS NULL LIMIT 200") as $x) $add('rto', $x['id'], "Order #{$x['number']}", "/admin/shipping/{$x['id']}", $x['updated_at']);
        if ($can('refund_due')) foreach (Db::all("SELECT o.* FROM orders o WHERE o.status='rto' AND o.payment_method='prepaid' AND o.payment_status IN ('paid','partially_refunded') AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id=o.id AND s.kind='forward' AND s.status<>'cancelled' AND s.rto_inspected_at IS NULL) LIMIT 200") as $x) if (($l = Payments\Payments::refundable($x)) > 0) $add('refund_due', $x['id'], "Order #{$x['number']} · up to {$m($l)}", "/admin/orders/{$x['public_id']}", $x['updated_at']);
        if ($can('refund')) foreach (Db::all("SELECT r.*, o.number, o.public_id FROM refunds r JOIN orders o ON o.id=r.order_id WHERE r.status='failed' OR (r.status='pending' AND (r.unsure=1 OR r.created_at < UTC_TIMESTAMP() - INTERVAL 2 DAY)) LIMIT 200") as $x) if ($x['status'] !== 'failed' || Payments\Payments::refundable(Db::one('SELECT * FROM orders WHERE id=?', [$x['order_id']])) > 0) $add('refund', $x['id'], "Order #{$x['number']} · {$m($x['amount_paise'])} · {$x['status']}" . ($x['last_error'] ? ' · ' . $x['last_error'] : ''), "/admin/orders/{$x['public_id']}", $x['created_at']);
        if ($can('mismatch')) foreach (Db::all("SELECT * FROM recon_mismatches WHERE status='open' ORDER BY id LIMIT 300") as $x) $add('mismatch', $x['id'], str_replace('_', ' ', $x['kind']) . " · {$x['detail']}", '/admin/finance?tab=mismatches&q=' . rawurlencode($x['ref']), $x['created_at'], str_starts_with($x['kind'], 'freight') || $x['kind'] === 'weight_higher' ? ['prio' => 3] : []);
        if ($can('return')) foreach (Db::all("SELECT r.*, o.number FROM return_requests r JOIN orders o ON o.id=r.order_id WHERE r.status IN ('requested','received','inspected') ORDER BY r.id LIMIT 200") as $x) $add('return', $x['id'] . '-' . $x['status'], "{$x['public_id']} · order #{$x['number']} · {$x['status']}", "/admin/returns/{$x['id']}", $x['updated_at']);
        if ($can('payment')) foreach (Db::all("SELECT p.id, p.status, p.created_at, o.number, o.public_id FROM payments p JOIN orders o ON o.id=p.order_id WHERE (p.status IN ('created','authorized') AND o.status='pending_payment' AND p.created_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE) OR (p.signature_ok=1 AND p.status<>'captured' AND p.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY AND o.status IN ('pending_payment','expired')) LIMIT 100") as $x) $add('payment', $x['id'], "Order #{$x['number']} · {$x['status']}", "/admin/orders/{$x['public_id']}", $x['created_at']);
        if ($can('lead')) foreach (Db::all("SELECT id, kind, name, subject, created_at, follow_up_at, priority FROM enquiries WHERE status='new' OR (status='in_progress' AND follow_up_at < UTC_TIMESTAMP()) ORDER BY id LIMIT 200") as $x) $add('lead', $x['id'], ucfirst($x['kind']) . " · {$x['name']}" . ($x['subject'] ? " · {$x['subject']}" : ''), "/admin/support/{$x['id']}", $x['created_at'], ['due' => $x['follow_up_at'], 'urgent' => $x['priority'] === 'urgent']);
        if ($can('stock')) foreach (Db::all("SELECT v.id, v.sku, p.name, i.on_hand-i.reserved a, i.incoming, i.updated_at FROM inventory i JOIN variants v ON v.id=i.variant_id JOIN products p ON p.id=v.product_id WHERE p.status='published' AND p.listing_verified=1 AND v.active=1 AND i.on_hand-i.reserved <= i.low_stock_threshold LIMIT 200") as $x) $add('stock', $x['id'], "{$x['sku']} · {$x['name']} · {$x['a']} left" . ($x['incoming'] ? ", {$x['incoming']} coming" : ''), "/admin/inventory/{$x['id']}", $x['updated_at']);
        if ($can('review')) foreach (Db::all("SELECT r.id, r.rating, r.created_at, p.name, (SELECT COUNT(*) FROM review_reports x WHERE x.review_id=r.id) rep FROM reviews r LEFT JOIN products p ON p.id=r.product_id WHERE r.status='pending' OR EXISTS (SELECT 1 FROM review_reports x WHERE x.review_id=r.id) LIMIT 200") as $x) $add('review', $x['id'], "{$x['rating']} stars · " . ($x['name'] ?? 'whole order') . ($x['rep'] ? " · reported {$x['rep']}×" : ''), "/admin/reviews?id={$x['id']}", $x['created_at']);
        if ($can('job')) foreach (Db::all("SELECT * FROM jobs WHERE status IN ('dead','failed') ORDER BY id DESC LIMIT 100") as $x) $add('job', $x['id'], "{$x['type']} · " . mb_substr((string) $x['last_error'], 0, 140), '/admin/settings?tab=system', $x['created_at'], ['job' => (int) $x['id']]);
        if ($can('backup') && (!($b = Db::val("SELECT at FROM heartbeats WHERE name='backup'")) || strtotime($b . ' UTC') < time() - 26 * 3600)) $add('backup', gmdate('Ymd'), $b ? 'Last one ' . Admin\Ui::ist($b) : 'No backup was ever taken', '/admin/settings?tab=system', $b);
        $claims = []; foreach (Db::all('SELECT q.*, s.name FROM queue_claims q LEFT JOIN staff_users s ON s.id=q.assignee_id') as $c) $claims[$c['item_key']] = $c;
        $out = [];
        foreach ($it as $i) {
            $c = $claims[$i['key']] ?? null;
            // a resolved item that is still wrong comes back after a day instead of being hidden for ever
            if ($c && $c['resolved_at'] && strtotime($c['resolved_at'] . ' UTC') > time() - 86400) continue;
            [$i['label'], $p, $h, $i['next']] = self::KINDS[$i['kind']];
            $i['prio'] = !empty($i['urgent']) ? 1 : ($i['prio'] ?? $p); $i['claim'] = $c && !$c['resolved_at'] ? $c : null;
            $i['due'] = $c['due_at'] ?? $i['due'] ?? ($i['at'] ? gmdate('Y-m-d H:i:s', strtotime($i['at'] . ' UTC') + $h * 3600) : null); $i['late'] = $i['due'] && strtotime($i['due'] . ' UTC') < time();
            $out[] = $i;
        }
        usort($out, fn ($a, $b) => [$a['prio'], (string) $a['due']] <=> [$b['prio'], (string) $b['due']]);
        return $out;
    }

    /** @return array<string,array{n:int,late:int,oldest:?string}> */
    public static function counts(array $items): array
    {
        $c = [];
        foreach ($items as $i) { $k = $i['kind']; $c[$k] ??= ['n' => 0, 'late' => 0, 'oldest' => null, 'prio' => $i['prio']]; $c[$k]['n']++; $c[$k]['late'] += $i['late'] ? 1 : 0; $c[$k]['prio'] = min($c[$k]['prio'], $i['prio']); if ($i['at'] && ($c[$k]['oldest'] === null || $i['at'] < $c[$k]['oldest'])) $c[$k]['oldest'] = $i['at']; }
        return $c;
    }
}
