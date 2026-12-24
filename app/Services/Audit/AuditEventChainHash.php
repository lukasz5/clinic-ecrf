<?php

namespace App\Services\Audit;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class AuditEventChainHash
{
    public const VERSION = 2;

    /**
     * The v2 storage chain deliberately binds the encrypted payload bytes. The
     * semantic (plaintext) chain remains available as v1 for historical rows.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function document(array $attributes): array
    {
        return [
            'actor_id' => self::nullableInteger($attributes['actor_id'] ?? null),
            'entity_id' => (string) $attributes['entity_id'],
            'entity_type' => (string) $attributes['entity_type'],
            'event_type' => (string) $attributes['event_type'],
            'hash_version' => self::VERSION,
            'ip_address' => self::nullableString($attributes['ip_address'] ?? null),
            'occurred_at' => self::occurredAt($attributes['occurred_at']),
            'payload_cipher_sha256' => (string) $attributes['payload_cipher_sha256'],
            'previous_hash' => self::nullableString($attributes['previous_hash'] ?? null),
            'reason' => self::nullableString($attributes['reason'] ?? null),
            'study_id' => self::nullableInteger($attributes['study_id'] ?? null),
            'tenant_id' => (int) $attributes['tenant_id'],
            'user_agent' => self::nullableString($attributes['user_agent'] ?? null),
            'uuid' => (string) $attributes['uuid'],
        ];
    }

    /** @param array<string, mixed> $attributes */
    public static function hash(array $attributes): string
    {
        return hash('sha256', CanonicalJson::encode(self::document($attributes)));
    }

    public static function payloadCipherHash(?string $ciphertext): string
    {
        return hash('sha256', $ciphertext ?? '');
    }

    private static function occurredAt(mixed $value): string
    {
        $date = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse((string) $value, 'UTC');

        return $date->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function nullableInteger(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
