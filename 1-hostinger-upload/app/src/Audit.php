<?php
declare(strict_types=1);
namespace App;

/* Append-only audit trail: actor, target, action, redacted change, reason, time, request id. */
final class Audit
{
    public static string $requestId = '0000000000000000';
    public static string $ip = '';

    public static function log(string $action, string $targetType, string|int $targetId, array $changes = [], string $reason = '', ?array $actor = null): void
    {
        $actor ??= StaffAuth::user();
        Db::insert('audit_log', [
            'actor_type' => $actor ? ($actor['_type'] ?? 'staff') : 'system',
            'actor_id' => $actor['id'] ?? null,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => (string) $targetId,
            'changes' => $changes ? json_encode(Security::redact($changes), JSON_UNESCAPED_UNICODE) : null,
            'reason' => mb_substr($reason, 0, 255),
            'request_id' => self::$requestId,
            'ip_hash' => self::$ip ? Security::ipHash(self::$ip) : null,
        ]);
        if ($actor && ($actor['_type'] ?? 'staff') === 'staff' && preg_match('/^(product|variant|media|inventory|content|department|category|gallery|policy|promotion|cms|review|settings|tax|incident|shiprule)\./', $action)) Catalog::bump();
    }

    /** Field-level diff of two rows, for the "changes" column. */
    public static function diff(array $before, array $after): array
    {
        $d = [];
        foreach ($after as $k => $v) if (!array_key_exists($k, $before) || (string) $before[$k] !== (string) $v) $d[$k] = ['from' => $before[$k] ?? null, 'to' => $v];
        return $d;
    }
}
