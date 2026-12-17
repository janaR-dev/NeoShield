<?php
declare(strict_types=1);

namespace NeoShield\Core;

final class AuditLogger
{
    public static function log(string $action, ?string $entity = null, ?string $entityId = null, array $details = []): void
    {
        Database::insert(
            'INSERT INTO audit_logs (user_id, action, entity, entity_id, ip, details) VALUES (?,?,?,?,?,?)',
            [
                Http::$user['id'] ?? null,
                $action,
                $entity,
                $entityId,
                Http::$ip,
                json_encode($details, JSON_UNESCAPED_SLASHES),
            ]
        );
    }
}
