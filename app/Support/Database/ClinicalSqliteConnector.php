<?php

namespace App\Support\Database;

use App\Services\Audit\AuditEventChainHash;
use Illuminate\Database\Connectors\SQLiteConnector;
use PDO;

/**
 * The audit and manifest triggers call these functions on SQLite. They are
 * registered while the file is being opened, so the first query already has
 * them and nothing opens the file earlier than that query.
 */
class ClinicalSqliteConnector extends SQLiteConnector
{
    public function connect(array $config): PDO
    {
        $pdo = parent::connect($config);

        $pdo->sqliteCreateFunction(
            'clinic_sha256',
            static fn (mixed $value): string => hash('sha256', (string) $value),
            1,
            PDO::SQLITE_DETERMINISTIC,
        );

        $pdo->sqliteCreateFunction(
            'clinic_audit_event_hash_v2',
            static fn (
                mixed $uuid,
                mixed $tenantId,
                mixed $studyId,
                mixed $actorId,
                mixed $eventType,
                mixed $entityType,
                mixed $entityId,
                mixed $reason,
                mixed $payloadCipherSha256,
                mixed $ipAddress,
                mixed $userAgent,
                mixed $occurredAt,
                mixed $previousHash,
                mixed $hashVersion,
            ): string => AuditEventChainHash::hash([
                'uuid' => $uuid,
                'tenant_id' => $tenantId,
                'study_id' => $studyId,
                'actor_id' => $actorId,
                'event_type' => $eventType,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'reason' => $reason,
                'payload_cipher_sha256' => $payloadCipherSha256,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'occurred_at' => $occurredAt,
                'previous_hash' => $previousHash,
                'hash_version' => $hashVersion,
            ]),
            14,
            PDO::SQLITE_DETERMINISTIC,
        );

        return $pdo;
    }
}
