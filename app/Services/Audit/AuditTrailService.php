<?php

namespace App\Services\Audit;

use App\Models\AuditEvent;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditTrailService
{
    public function record(
        Tenant $tenant,
        ?Study $study,
        ?User $actor,
        string $eventType,
        Model|string $entity,
        array $payload = [],
        ?string $reason = null,
        ?Request $request = null,
    ): AuditEvent {
        return DB::transaction(function () use ($tenant, $study, $actor, $eventType, $entity, $payload, $reason, $request): AuditEvent {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();

            $previous = AuditEvent::query()
                ->where('tenant_id', $tenant->getKey())
                ->latest('id')
                ->first();
            $occurredAt = CarbonImmutable::now('UTC');
            $uuid = (string) Str::uuid();
            $entityType = $entity instanceof Model ? $entity::class : 'external';
            $entityId = $entity instanceof Model ? (string) $entity->getKey() : $entity;

            $event = new AuditEvent([
                'uuid' => $uuid,
                'tenant_id' => $tenant->getKey(),
                'study_id' => $study?->getKey(),
                'actor_id' => $actor?->getKey(),
                'event_type' => $eventType,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'reason' => $reason,
                'payload' => $payload,
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s\Z'),
                'previous_hash' => $previous?->event_hash,
                'hash_version' => AuditEventChainHash::VERSION,
            ]);

            $attributes = $event->getAttributes();
            $payloadCipherSha256 = AuditEventChainHash::payloadCipherHash($attributes['payload'] ?? null);
            $attributes['payload_cipher_sha256'] = $payloadCipherSha256;
            $eventHash = AuditEventChainHash::hash($attributes);

            $event->forceFill([
                'payload_cipher_sha256' => $payloadCipherSha256,
                'event_hash' => $eventHash,
            ]);

            $event->saveOrFail();

            return $event;
        }, 3);
    }
}
