<?php

namespace App\Services\Privacy;

use App\Models\PersonalDataIncidentEvent;
use App\Models\PrivacyAdapterNonce;
use App\Models\PrivacyHostOutbox;
use App\Models\PrivacyRequestEvent;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class PrivacyHostOutboxService
{
    public function __construct(private readonly PrivacyHostEndpointPolicy $endpointPolicy) {}

    public function enqueuePrivacyEvent(PrivacyRequestEvent $event): PrivacyHostOutbox
    {
        $event->loadMissing('privacyRequest.policy', 'privacyRequest.dispositionPlan');
        $request = $event->privacyRequest;
        $payload = [
            'contract_version' => 'clinic-privacy-host-event.v1',
            'event_kind' => 'privacy_request',
            'request_uuid' => $request->uuid,
            'external_request_id' => $request->external_request_id,
            'scope_type' => $request->scope_type,
            'request_type' => $request->request_type,
            'policy_definition_sha256' => $request->policy?->definition_sha256,
            'purpose_code' => $request->purpose_code,
            'record_class' => $request->privacy_record_class,
            'status' => $request->status,
            'requested_at' => $request->requested_at?->utc()->toIso8601String(),
            'due_at' => $request->due_at?->utc()->toIso8601String(),
            'completed_at' => $request->completed_at?->utc()->toIso8601String(),
            'artifact_ready_at' => $request->artifact_ready_at?->utc()->toIso8601String(),
            'artifact_ready_sha256' => $request->artifact_ready_sha256,
            'artifact_ready_evidence_sha256' => $request->artifact_ready_evidence_sha256,
            'artifact_failed_at' => $request->artifact_failed_at?->utc()->toIso8601String(),
            'artifact_failure_evidence_sha256' => $request->artifact_failure_evidence_sha256,
            'delivered_at' => $request->delivered_at?->utc()->toIso8601String(),
            'delivery_recipient_code' => $request->delivery_recipient_code,
            'delivery_evidence_sha256' => $request->delivery_evidence_sha256,
            'event_uuid' => $event->uuid,
            'event_type' => $event->event_type,
            'event_sequence' => $event->sequence,
            'event_hash' => $event->event_hash,
            'occurred_at' => $event->occurred_at?->utc()->toIso8601String(),
            'artifact_sha256' => $request->artifact_sha256,
            'resolution_code' => $request->resolution_code,
            'restriction_outcome' => $request->restriction_outcome,
            'retention_outcome' => $request->retention_outcome,
            'disposition_plan_sha256' => $request->dispositionPlan?->snapshot_sha256,
            'disposition_verification_sha256' => $request->dispositionPlan?->verification_sha256,
        ];

        return $this->create([
            'privacy_request_id' => $request->id,
            'privacy_request_event_id' => $event->id,
            'source_event_hash' => $event->event_hash,
        ], $payload);
    }

    public function enqueueIncidentEvent(PersonalDataIncidentEvent $event): PrivacyHostOutbox
    {
        $event->loadMissing('incident');
        $incident = $event->incident;
        $payload = [
            'contract_version' => 'clinic-privacy-host-event.v1',
            'event_kind' => 'personal_data_incident',
            'incident_uuid' => $incident->uuid,
            'external_incident_id' => $incident->external_incident_id,
            'category' => $incident->category,
            'severity' => $incident->severity,
            'status' => $incident->status,
            'event_uuid' => $event->uuid,
            'event_type' => $event->event_type,
            'event_sequence' => $event->sequence,
            'event_hash' => $event->event_hash,
            'occurred_at' => $event->occurred_at?->utc()->toIso8601String(),
            'processor_notify_due_at' => $incident->processor_notify_due_at?->utc()->toIso8601String(),
            'controller_72h_due_at' => $incident->controller_72h_due_at?->utc()->toIso8601String(),
            'affected_subjects_count' => $incident->affected_subjects_count,
            'affected_records_count' => $incident->affected_records_count,
            'risk_to_rights' => $incident->risk_to_rights,
            'authority_notification_required' => $incident->authority_notification_required,
            'data_subject_notification_required' => $incident->data_subject_notification_required,
            'triaged_at' => $incident->triaged_at?->utc()->toIso8601String(),
            'processor_notified_at' => $incident->processor_notified_at?->utc()->toIso8601String(),
            'authority_notified_at' => $incident->authority_notified_at?->utc()->toIso8601String(),
            'data_subjects_notified_at' => $incident->data_subjects_notified_at?->utc()->toIso8601String(),
            'contained_at' => $incident->contained_at?->utc()->toIso8601String(),
            'resolved_at' => $incident->resolved_at?->utc()->toIso8601String(),
            'notification_delay_reason_code' => $incident->notification_delay_reason_code,
            'notification_delay_evidence_sha256' => $incident->notification_delay_evidence_sha256,
        ];

        return $this->create([
            'personal_data_incident_id' => $incident->id,
            'personal_data_incident_event_id' => $event->id,
            'source_event_hash' => $event->event_hash,
        ], $payload);
    }

    /** @return array{attempted:int,acknowledged:int,retried:int,dead_lettered:int} */
    public function dispatchBatch(int $limit = 50): array
    {
        $result = ['attempted' => 0, 'acknowledged' => 0, 'retried' => 0, 'dead_lettered' => 0];
        $result['dead_lettered'] += $this->expireExhaustedClaims();
        for ($i = 0; $i < max(1, min($limit, 500)); $i++) {
            $claim = $this->claimNext();
            if ($claim === null) {
                break;
            }
            $result['attempted']++;
            try {
                $this->deliver($claim['outbox'], $claim['token']);
                $result['acknowledged']++;
            } catch (Throwable $exception) {
                $state = $this->fail($claim['outbox'], $claim['token'], $exception);
                $result[$state === 'dead_letter' ? 'dead_lettered' : 'retried']++;
            }
        }

        return $result;
    }

    private function expireExhaustedClaims(): int
    {
        return DB::transaction(function (): int {
            $now = CarbonImmutable::now('UTC');

            return PrivacyHostOutbox::query()
                ->where('status', 'claimed')
                ->whereColumn('attempts', '>=', 'max_attempts')
                ->where('lease_expires_at', '<=', $now)
                ->update([
                    'status' => 'dead_letter',
                    'lease_expires_at' => null,
                    'claim_token_sha256' => null,
                    'last_error' => 'Delivery lease expired after the maximum attempt count.',
                    'dead_lettered_at' => $now,
                    'updated_at' => $now,
                ]);
        }, 3);
    }

    /** @param array<string, int|string|null> $source @param array<string, mixed> $payload */
    private function create(array $source, array $payload): PrivacyHostOutbox
    {
        $canonical = CanonicalJson::encode($payload);

        return PrivacyHostOutbox::query()->create([
            'uuid' => (string) Str::uuid(),
            ...$source,
            'idempotency_key' => (string) Str::uuid(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', $canonical),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, min(20, (int) config('clinic.privacy.host.max_attempts', 8))),
            'available_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /** @return array{outbox:PrivacyHostOutbox,token:string}|null */
    private function claimNext(): ?array
    {
        return DB::transaction(function (): ?array {
            $now = CarbonImmutable::now('UTC');
            $query = PrivacyHostOutbox::query()
                ->where('attempts', '<', DB::raw('max_attempts'))
                ->where(function ($eligible) use ($now): void {
                    $eligible->where(function ($pending) use ($now): void {
                        $pending->where('status', 'pending')->where('available_at', '<=', $now);
                    })->orWhere(function ($stale) use ($now): void {
                        $stale->where('status', 'claimed')->where('lease_expires_at', '<=', $now);
                    });
                })
                ->orderBy('available_at')
                ->orderBy('id');
            if (DB::getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }
            $outbox = $query->first();
            if (! $outbox) {
                return null;
            }
            $token = Str::random(64);
            $outbox->forceFill([
                'status' => 'claimed',
                'attempts' => $outbox->attempts + 1,
                'claimed_at' => $now,
                'lease_expires_at' => $now->addSeconds(max(30, (int) config('clinic.privacy.host.claim_lease_seconds', 120))),
                'claim_token_sha256' => hash('sha256', $token),
                'last_error' => null,
            ])->save();

            return ['outbox' => $outbox->fresh(), 'token' => $token];
        }, 3);
    }

    private function deliver(PrivacyHostOutbox $outbox, string $token): void
    {
        // Re-evaluate the exact endpoint policy for every attempt so runtime
        // configuration drift fails closed after an item has been queued.
        $endpoint = $this->endpointPolicy->assertConfigured();
        $secret = (string) config('clinic.privacy.adapter.shared_secret');
        $adapter = (string) config('clinic.privacy.adapter.identifier');
        if (strlen($secret) < 32 || $adapter === '') {
            throw new RuntimeException('Privacy host HTTPS adapter is not fully configured.');
        }
        $body = CanonicalJson::encode($outbox->payload);
        if (! hash_equals($outbox->payload_sha256, hash('sha256', $body))) {
            throw new RuntimeException('Privacy outbox payload integrity check failed.');
        }
        $timestamp = (string) CarbonImmutable::now('UTC')->timestamp;
        $nonce = Str::random(32);
        $signature = base64_encode(hash_hmac('sha256', implode("\n", [
            $timestamp, $nonce, 'POST', $endpoint['path'], $outbox->payload_sha256,
        ]), $secret, true));

        $response = Http::timeout(max(1, min(60, (int) config('clinic.privacy.host.timeout_seconds', 15))))
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([
                'X-Privacy-Adapter-Id' => $adapter,
                'X-Privacy-Timestamp' => $timestamp,
                'X-Privacy-Nonce' => $nonce,
                'X-Privacy-Signature' => $signature,
                'Idempotency-Key' => $outbox->idempotency_key,
                'X-Content-SHA256' => $outbox->payload_sha256,
            ])
            ->withBody($body, 'application/json')
            ->post($endpoint['endpoint']);

        $ack = $this->verifyAck($outbox, $response, $secret);
        DB::transaction(function () use ($outbox, $token, $ack): void {
            $locked = PrivacyHostOutbox::query()->whereKey($outbox->id)->lockForUpdate()->firstOrFail();
            $this->assertClaim($locked, $token);
            if (PrivacyAdapterNonce::query()->where('nonce', $ack['nonce'])->exists()) {
                throw new RuntimeException('Privacy host ACK nonce was replayed.');
            }
            PrivacyAdapterNonce::query()->create([
                'uuid' => (string) Str::uuid(),
                'adapter_identifier' => 'host-ack:'.config('clinic.privacy.adapter.identifier'),
                'nonce' => $ack['nonce'],
                'request_method' => 'ACK',
                'request_path' => '/privacy-host-ack',
                'request_body_sha256' => $ack['body_sha256'],
                'signed_at' => $ack['signed_at'],
                'consumed_at' => CarbonImmutable::now('UTC'),
            ]);
            $locked->forceFill([
                'status' => 'acknowledged',
                'ack_nonce' => $ack['nonce'],
                'ack_body_sha256' => $ack['body_sha256'],
                'ack_signature_sha256' => $ack['signature_sha256'],
                'ack_receipt' => $ack['body'],
                'acknowledged_at' => CarbonImmutable::now('UTC'),
                'lease_expires_at' => null,
                'claim_token_sha256' => null,
            ])->save();
        }, 3);
    }

    /** @return array{nonce:string,signed_at:CarbonImmutable,body_sha256:string,signature_sha256:string,body:array<string,mixed>} */
    private function verifyAck(PrivacyHostOutbox $outbox, Response $response, string $secret): array
    {
        if (! $response->successful()) {
            throw new RuntimeException('Privacy host returned HTTP '.$response->status().'.');
        }
        $timestamp = (string) $response->header('X-Privacy-Ack-Timestamp');
        $nonce = (string) $response->header('X-Privacy-Ack-Nonce');
        $signature = (string) $response->header('X-Privacy-Ack-Signature');
        if (! ctype_digit($timestamp) || ! preg_match('/^[A-Za-z0-9_-]{16,100}$/', $nonce) || $signature === '') {
            throw new RuntimeException('Privacy host ACK signature headers are missing.');
        }
        $signedAt = CarbonImmutable::createFromTimestampUTC((int) $timestamp);
        $tolerance = max(30, (int) config('clinic.privacy.adapter.signature_tolerance_seconds', 300));
        if (abs(CarbonImmutable::now('UTC')->timestamp - $signedAt->timestamp) > $tolerance) {
            throw new RuntimeException('Privacy host ACK signature has expired.');
        }
        $bodyText = $response->body();
        $bodyHash = hash('sha256', $bodyText);
        $expected = base64_encode(hash_hmac('sha256', implode("\n", [
            $timestamp, $nonce, 'ACK', $outbox->idempotency_key, $bodyHash,
        ]), $secret, true));
        if (! hash_equals($expected, $signature)) {
            throw new RuntimeException('Privacy host ACK signature is invalid.');
        }
        $body = $response->json();
        $expectedKeys = ['acknowledged_at', 'idempotency_key', 'received_payload_sha256', 'status'];
        $actualKeys = is_array($body) ? array_keys($body) : [];
        sort($actualKeys);
        if (! is_array($body)
            || $actualKeys !== $expectedKeys
            || ($body['status'] ?? null) !== 'accepted'
            || ($body['idempotency_key'] ?? null) !== $outbox->idempotency_key
            || ($body['received_payload_sha256'] ?? null) !== $outbox->payload_sha256
            || ! is_string($body['acknowledged_at'] ?? null)) {
            throw new RuntimeException('Privacy host ACK does not bind the accepted idempotent payload.');
        }
        try {
            $acknowledgedAt = CarbonImmutable::parse($body['acknowledged_at'])->utc();
        } catch (Throwable) {
            throw new RuntimeException('Privacy host ACK time is invalid.');
        }
        if (abs($acknowledgedAt->timestamp - $signedAt->timestamp) > $tolerance) {
            throw new RuntimeException('Privacy host ACK time is outside the signed tolerance window.');
        }

        return [
            'nonce' => $nonce,
            'signed_at' => $signedAt,
            'body_sha256' => $bodyHash,
            'signature_sha256' => hash('sha256', $signature),
            'body' => $body,
        ];
    }

    private function fail(PrivacyHostOutbox $outbox, string $token, Throwable $exception): string
    {
        return DB::transaction(function () use ($outbox, $token, $exception): string {
            $locked = PrivacyHostOutbox::query()->whereKey($outbox->id)->lockForUpdate()->firstOrFail();
            $this->assertClaim($locked, $token);
            $dead = $locked->attempts >= $locked->max_attempts;
            $delay = min(3600, max(1, (int) config('clinic.privacy.host.retry_base_seconds', 30)) * (2 ** max(0, $locked->attempts - 1)));
            $locked->forceFill([
                'status' => $dead ? 'dead_letter' : 'pending',
                'available_at' => $dead ? $locked->available_at : CarbonImmutable::now('UTC')->addSeconds($delay),
                'lease_expires_at' => null,
                'claim_token_sha256' => null,
                'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                'dead_lettered_at' => $dead ? CarbonImmutable::now('UTC') : null,
            ])->save();

            return $dead ? 'dead_letter' : 'pending';
        }, 3);
    }

    private function assertClaim(PrivacyHostOutbox $outbox, string $token): void
    {
        if ($outbox->status !== 'claimed' || ! $outbox->claim_token_sha256
            || ! hash_equals($outbox->claim_token_sha256, hash('sha256', $token))) {
            throw new RuntimeException('Privacy outbox lease ownership was lost.');
        }
    }
}
