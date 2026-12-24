<?php

namespace App\Services\Privacy;

use App\Models\PrivacyRequest;
use App\Models\PrivacyRequestEvent;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PrivacyRequestEventService
{
    /** @param array<string, mixed> $evidence */
    public function append(
        PrivacyRequest $request,
        string $eventType,
        array $evidence,
        string $source = 'system',
        ?User $actor = null,
    ): PrivacyRequestEvent {
        return DB::transaction(function () use ($request, $eventType, $evidence, $source, $actor): PrivacyRequestEvent {
            $locked = PrivacyRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $previous = PrivacyRequestEvent::query()
                ->where('privacy_request_id', $locked->id)
                ->orderByDesc('sequence')
                ->first();
            $occurredAt = CarbonImmutable::now('UTC');
            $uuid = (string) Str::uuid();
            $canonicalEvidence = CanonicalJson::encode($evidence);
            $document = [
                'uuid' => $uuid,
                'request_uuid' => $locked->uuid,
                'sequence' => ($previous?->sequence ?? 0) + 1,
                'event_type' => $eventType,
                'source' => $source,
                'actor_uuid' => $actor?->uuid,
                'evidence_sha256' => hash('sha256', $canonicalEvidence),
                'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
                'previous_hash' => $previous?->event_hash,
            ];

            return PrivacyRequestEvent::query()->create([
                'uuid' => $uuid,
                'privacy_request_id' => $locked->id,
                'tenant_id' => $locked->tenant_id,
                'study_id' => $locked->study_id,
                'sequence' => $document['sequence'],
                'event_type' => $eventType,
                'source' => $source,
                'actor_user_id' => $actor?->id,
                'evidence' => $evidence,
                'evidence_sha256' => $document['evidence_sha256'],
                'occurred_at' => $occurredAt,
                'previous_hash' => $previous?->event_hash,
                'event_hash' => hash('sha256', CanonicalJson::encode($document)),
                'created_at' => $occurredAt,
            ]);
        }, 3);
    }
}
