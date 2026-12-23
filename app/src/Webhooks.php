<?php
declare(strict_types=1);
namespace App;

use App\Shipping\Shipping;

/* Courier tracking webhook. The event is stored first and marked processed only after it was applied, so a crash in between is retried, not lost. */
final class Webhooks
{
    public static function courier(string $raw, string $token): array
    {
        $want = (string) Env::get('SHIPROCKET_WEBHOOK_TOKEN', '');
        if (strlen($want) < 12 || !hash_equals($want, $token)) return [401, 'unauthorised'];
        $j = strlen($raw) > 262144 ? null : json_decode($raw, true);
        if (!is_array($j) || empty($j['awb'])) return [400, 'no awb'];
        // keep only what tracking needs: no names, phones or addresses
        $keep = ['awb' => (string) $j['awb'], 'current_status' => (string) ($j['current_status'] ?? ''), 'scans' => array_map(fn ($x) => array_intersect_key((array) $x, array_flip(['date', 'activity', 'location', 'sr-status-label'])), array_slice((array) ($j['scans'] ?? []), 0, 60))];
        $key = hash('sha256', json_encode($keep));
        if (!Db::run('INSERT IGNORE INTO provider_events (provider, event_key, event_type, signature_ok, payload_redacted) VALUES ("shiprocket", ?, ?, 1, ?)', [$key, mb_substr($keep['current_status'] ?: 'tracking', 0, 64), json_encode($keep)])->rowCount()
            && Db::val('SELECT processed_at FROM provider_events WHERE provider="shiprocket" AND event_key=?', [$key])) return [200, 'duplicate'];
        try { self::applyCourier($key); return [200, 'ok']; }
        catch (\Throwable $t) {
            Db::run('UPDATE provider_events SET error=?, attempts=attempts+1 WHERE provider="shiprocket" AND event_key=?', [mb_substr($t->getMessage(), 0, 255), $key]);
            Jobs::push('courier.event', ['key' => $key], 'courier.event:' . $key, 60);
            return [200, 'queued'];
        }
    }

    public static function applyCourier(string $key): void
    {
        $e = Db::one('SELECT * FROM provider_events WHERE provider="shiprocket" AND event_key=?', [$key]);
        if (!$e || $e['processed_at']) return;
        $j = json_decode($e['payload_redacted'], true);
        $s = Db::one('SELECT * FROM shipments WHERE awb=?', [$j['awb']]);
        if ($s) Shipping::apply($s, Shipping::mapStatus($j['current_status']), array_map(fn ($x) => ['status' => Shipping::mapStatus((string) ($x['sr-status-label'] ?? $x['activity'] ?? '')), 'location' => (string) ($x['location'] ?? ''), 'note' => (string) ($x['activity'] ?? ''), 'at' => self::time((string) ($x['date'] ?? ''))], $j['scans']));
        Db::run('UPDATE provider_events SET processed_at=UTC_TIMESTAMP(), attempts=attempts+1, error=? WHERE id=?', [$s ? null : 'No shipment with this AWB', $e['id']]);
    }

    /** Courier times are Indian time. */
    public static function time(string $v): string { $t = $v === '' ? false : strtotime($v . ' Asia/Kolkata'); return gmdate('Y-m-d H:i:s', $t ?: time()); }
}
