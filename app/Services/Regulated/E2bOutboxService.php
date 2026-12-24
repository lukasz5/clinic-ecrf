<?php

namespace App\Services\Regulated;

use App\Models\E2bOutbox;
use App\Models\E2bTransmission;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class E2bOutboxService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    public function enqueue(E2bTransmission $transmission): E2bOutbox
    {
        $sequence = ((int) E2bOutbox::query()->where('transmission_id', $transmission->id)->max('sequence')) + 1;

        return E2bOutbox::query()->create([
            'uuid' => (string) Str::uuid(),
            'transmission_id' => $transmission->id,
            'sequence' => $sequence,
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, min(20, (int) config('services.e2b_adapter.max_attempts', 5))),
            'available_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /** @return array{outbox:E2bOutbox,claim_token:string,delivery:array<string,mixed>}|null */
    public function claim(string $adapterIdentifier): ?array
    {
        return DB::transaction(function () use ($adapterIdentifier): ?array {
            $now = CarbonImmutable::now('UTC');
            $this->deadLetterExhaustedLeases($now);
            $query = E2bOutbox::query()
                ->whereHas('transmission', fn ($transmission) => $transmission
                    ->whereNotNull('safety_case_version_id')
                    ->whereNotNull('susar_snapshot_id')
                    ->whereNotNull('source_snapshot_sha256'))
                ->whereColumn('attempts', '<', 'max_attempts')
                ->where('available_at', '<=', $now)
                ->where(function ($states) use ($now): void {
                    $states->where('status', 'pending')
                        ->orWhere(function ($expired) use ($now): void {
                            $expired->where('status', 'claimed')->where('lease_expires_at', '<=', $now);
                        });
                })
                ->orderBy('available_at')
                ->orderBy('id');
            if (DB::getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }
            /** @var E2bOutbox|null $outbox */
            $outbox = $query->first();
            if (! $outbox) {
                return null;
            }
            $token = Str::random(64);
            $leaseSeconds = max(30, min(3600, (int) config('services.e2b_adapter.claim_lease_seconds', 300)));
            $outbox->update([
                'status' => 'claimed',
                'attempts' => $outbox->attempts + 1,
                'claimed_at' => $now,
                'lease_expires_at' => $now->addSeconds($leaseSeconds),
                'claim_token_sha256' => hash('sha256', $token),
                'claimed_by_adapter' => $adapterIdentifier,
                'last_error' => null,
            ]);
            $outbox->loadMissing('transmission.safetyCase.study.tenant');
            $transmission = $outbox->transmission;
            $delivery = [
                'contract' => 'clinic-e2b-adapter-claim.v1',
                'official_eudravigilance_gateway' => false,
                'outbox_uuid' => $outbox->uuid,
                'claim_token' => $token,
                'idempotency_key' => $outbox->idempotency_key,
                'attempt' => $outbox->attempts,
                'max_attempts' => $outbox->max_attempts,
                'lease_expires_at' => $outbox->lease_expires_at->toIso8601String(),
                'transmission_id' => $transmission->id,
                'message_identifier' => $transmission->message_identifier,
                'receiver_identifier' => $transmission->receiver_identifier,
                'report_type' => $transmission->report_type,
                'payload_xml' => $transmission->payload_xml,
                'payload_sha256' => $transmission->payload_sha256,
                'source_snapshot_sha256' => $transmission->source_snapshot_sha256,
                'validation_status' => $transmission->validation_status,
            ];
            $this->audit->record(
                $transmission->safetyCase->study->tenant,
                $transmission->safetyCase->study,
                null,
                'e2b.outbox_claimed',
                $outbox,
                [
                    'outbox_uuid' => $outbox->uuid,
                    'idempotency_key' => $outbox->idempotency_key,
                    'attempt' => $outbox->attempts,
                    'adapter_identifier' => $adapterIdentifier,
                    'payload_sha256' => $transmission->payload_sha256,
                ],
                'Authenticated adapter claimed one transactional outbox item',
            );

            return ['outbox' => $outbox->fresh(), 'claim_token' => $token, 'delivery' => $delivery];
        }, 3);
    }

    public function assertClaim(E2bOutbox $outbox, string $adapterIdentifier, string $claimToken): void
    {
        if ($outbox->status !== 'claimed'
            || $outbox->lease_expires_at === null
            || $outbox->lease_expires_at->lessThanOrEqualTo(CarbonImmutable::now('UTC'))
            || ! hash_equals((string) $outbox->claimed_by_adapter, $adapterIdentifier)
            || ! hash_equals((string) $outbox->claim_token_sha256, hash('sha256', $claimToken))) {
            throw ValidationException::withMessages(['claim_token' => 'Claim E2B jest nieprawidłowy, wygasł albo należy do innego adaptera.']);
        }
    }

    public function retryAt(E2bOutbox $outbox): CarbonImmutable
    {
        $base = max(5, min(3600, (int) config('services.e2b_adapter.retry_base_seconds', 30)));

        return CarbonImmutable::now('UTC')->addSeconds(min(3600, $base * (2 ** max(0, $outbox->attempts - 1))));
    }

    public function sweepExpiredLeases(): int
    {
        return DB::transaction(fn (): int => $this->deadLetterExhaustedLeases(CarbonImmutable::now('UTC')), 3);
    }

    private function deadLetterExhaustedLeases(CarbonImmutable $now): int
    {
        $query = E2bOutbox::query()
            ->where('status', 'claimed')
            ->where('lease_expires_at', '<=', $now)
            ->whereColumn('attempts', '>=', 'max_attempts')
            ->orderBy('id');
        if (DB::getDriverName() === 'pgsql') {
            $query->lock('for update skip locked');
        } else {
            $query->lockForUpdate();
        }

        $count = 0;
        foreach ($query->get() as $outbox) {
            $outbox->loadMissing('transmission.safetyCase.study.tenant');
            $transmission = $outbox->transmission;
            $error = 'Adapter claim lease expired after the final allowed delivery attempt.';
            $outbox->update([
                'status' => 'dead_letter',
                'last_error' => $error,
                'dead_lettered_at' => $now,
            ]);
            $transmission->update([
                'status' => 'failed',
                'attempts' => max($transmission->attempts, $outbox->attempts),
                'last_error' => $error,
                'next_attempt_at' => null,
            ]);
            $this->audit->record(
                $transmission->safetyCase->study->tenant,
                $transmission->safetyCase->study,
                null,
                'e2b.outbox_lease_exhausted',
                $outbox,
                [
                    'outbox_uuid' => $outbox->uuid,
                    'idempotency_key' => $outbox->idempotency_key,
                    'attempts' => $outbox->attempts,
                    'adapter_identifier' => $outbox->claimed_by_adapter,
                ],
                'Expired final adapter lease moved the transactional outbox item to dead letter',
            );
            $count++;
        }

        return $count;
    }

    /** @return array{timestamp:string,signature:string,body_sha256:string} */
    public function signDelivery(string $body): array
    {
        $secret = (string) config('services.e2b_adapter.shared_secret');
        if (strlen($secret) < 32) {
            throw ValidationException::withMessages(['adapter' => 'E2B adapter signing secret is not configured.']);
        }
        $timestamp = (string) CarbonImmutable::now('UTC')->getTimestamp();
        $bodyHash = hash('sha256', $body);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$bodyHash, $secret, true));

        return ['timestamp' => $timestamp, 'signature' => $signature, 'body_sha256' => $bodyHash];
    }
}
