<?php

namespace App\Services\Audit;

use App\Models\AuditEvent;
use App\Models\Tenant;

class AuditChainVerifier
{
    public function verify(Tenant $tenant, ?int $cutoffEventId = null): array
    {
        $previousHash = null;
        $checked = 0;
        $events = AuditEvent::query()
            ->where('tenant_id', $tenant->id)
            ->when($cutoffEventId !== null, fn ($query) => $query->where('id', '<=', $cutoffEventId))
            ->orderBy('id');

        foreach ($events->cursor() as $event) {
            $calculated = match ((int) ($event->hash_version ?? 1)) {
                1 => $this->legacyHash($event),
                AuditEventChainHash::VERSION => $this->storageHash($event),
                default => '',
            };

            if (! hash_equals((string) $event->event_hash, $calculated)
                || ($event->previous_hash ?? null) !== $previousHash) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'failed_event_uuid' => $event->uuid,
                    'reason' => $event->previous_hash !== $previousHash ? 'chain_link_mismatch' : 'event_hash_mismatch',
                ];
            }

            $previousHash = $event->event_hash;
            $checked++;
        }

        return ['valid' => true, 'checked' => $checked, 'last_hash' => $previousHash];
    }

    private function storageHash(AuditEvent $event): string
    {
        try {
            if (! is_array($event->payload)) {
                return '';
            }
        } catch (\Throwable) {
            return '';
        }

        $ciphertext = $event->getRawOriginal('payload');
        $payloadCipherSha256 = AuditEventChainHash::payloadCipherHash(
            is_string($ciphertext) ? $ciphertext : null,
        );

        if (! hash_equals((string) $event->payload_cipher_sha256, $payloadCipherSha256)) {
            return '';
        }

        return AuditEventChainHash::hash([
            ...$event->getRawOriginal(),
            'payload_cipher_sha256' => $payloadCipherSha256,
        ]);
    }

    private function legacyHash(AuditEvent $event): string
    {
        $document = [
            'uuid' => $event->uuid,
            'tenant_id' => $event->tenant_id,
            'study_id' => $event->study_id,
            'actor_id' => $event->actor_id,
            'event_type' => $event->event_type,
            'entity_type' => $event->entity_type,
            'entity_id' => $event->entity_id,
            'reason' => $event->reason,
            'payload' => $event->payload ?? [],
            'occurred_at' => $event->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'previous_hash' => $event->previous_hash,
        ];

        return hash('sha256', CanonicalJson::encode($document));
    }
}
