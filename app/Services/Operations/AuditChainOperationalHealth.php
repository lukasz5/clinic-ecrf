<?php

namespace App\Services\Operations;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class AuditChainOperationalHealth
{
    public const CACHE_KEY = 'clinic:operations:audit-chain-checkpoint:v1';

    public function __construct(private readonly AuditChainVerifier $verifier) {}

    /**
     * The expensive full-chain verification is performed by the scheduled
     * sweep, never by the HTTP/readiness hot path. Valid checkpoints are reused
     * until their verification interval elapses; database insert guards protect
     * the verified prefix and every subsequently appended link in between.
     *
     * @return array{contract:string,valid:bool,checked_at:string,cutoff_event_id:int,events_at_cutoff:int,tenants_checked:int,invalid_tenants:int,reused:bool}
     */
    public function refresh(bool $force = false): array
    {
        $now = CarbonImmutable::now('UTC');
        $existing = $this->checkpoint();
        $interval = max(60, (int) config('operations.readiness.audit_chain_verify_interval_seconds', 3600));

        if (! $force && $existing !== null
            && ! CarbonImmutable::parse($existing['checked_at'])->utc()->gt($now->addMinutes(5))
            && $this->ageSeconds($existing['checked_at'], $now) < $interval) {
            return $existing + ['reused' => true];
        }

        // Bound the claim to the immutable database prefix visible before the
        // scan. Concurrent inserts are guarded by the database and belong to a
        // later checkpoint; they are never falsely claimed as verified here.
        $cutoff = (int) (AuditEvent::query()->max('id') ?? 0);
        $eventsAtCutoff = $cutoff === 0
            ? 0
            : AuditEvent::query()->where('id', '<=', $cutoff)->count();
        $tenantsChecked = 0;
        $invalidTenants = 0;

        if ($cutoff > 0) {
            $tenants = Tenant::query()
                ->whereExists(fn ($query) => $query->selectRaw('1')
                    ->from('audit_events')
                    ->whereColumn('audit_events.tenant_id', 'tenants.id')
                    ->where('audit_events.id', '<=', $cutoff))
                ->orderBy('id')
                ->cursor();

            foreach ($tenants as $tenant) {
                $tenantsChecked++;
                try {
                    if (! ($this->verifier->verify($tenant, $cutoff)['valid'] ?? false)) {
                        $invalidTenants++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $invalidTenants++;
                }
            }
        }

        $checkpoint = [
            'contract' => 'clinic-audit-chain-checkpoint.v1',
            'valid' => $invalidTenants === 0,
            'checked_at' => $now->toIso8601String(),
            'cutoff_event_id' => $cutoff,
            'events_at_cutoff' => $eventsAtCutoff,
            'tenants_checked' => $tenantsChecked,
            'invalid_tenants' => $invalidTenants,
        ];
        if (! Cache::forever(self::CACHE_KEY, $this->seal($checkpoint))) {
            throw new RuntimeException('Audit-chain checkpoint could not be persisted.');
        }

        return $checkpoint + ['reused' => false];
    }

    /**
     * @return array{healthy:bool,message:string,meta:array<string,int|bool>}
     */
    public function status(): array
    {
        $latestEventId = (int) (AuditEvent::query()->max('id') ?? 0);
        $currentEventCount = AuditEvent::query()->count();
        if ($latestEventId === 0) {
            $existing = $this->checkpoint();
            if ($existing !== null && $existing['events_at_cutoff'] > 0) {
                return $this->unhealthy('Audit-chain checkpoint is ahead of the current database state.', [
                    'events_at_checkpoint' => $existing['events_at_cutoff'],
                    'events_after_checkpoint' => 0,
                    'tenants_checked' => $existing['tenants_checked'],
                    'checkpoint_age_seconds' => $this->ageSeconds($existing['checked_at'], CarbonImmutable::now('UTC')),
                    'invalid_tenants' => $existing['invalid_tenants'],
                ]);
            }

            return [
                'healthy' => true,
                'message' => 'Audit chain has no events awaiting verification.',
                'meta' => [
                    'events_at_checkpoint' => 0,
                    'events_after_checkpoint' => 0,
                    'tenants_checked' => 0,
                    'checkpoint_age_seconds' => 0,
                ],
            ];
        }

        $checkpoint = $this->checkpoint();
        if ($checkpoint === null) {
            return $this->unhealthy('Audit-chain verification checkpoint is missing or untrusted.');
        }

        $now = CarbonImmutable::now('UTC');
        $age = $this->ageSeconds($checkpoint['checked_at'], $now);
        $checkpointTime = CarbonImmutable::parse($checkpoint['checked_at'])->utc();
        $maximumAge = max(60, (int) config('operations.readiness.audit_chain_checkpoint_max_age_seconds', 4500));
        $meta = [
            'events_at_checkpoint' => $checkpoint['events_at_cutoff'],
            // PostgreSQL sequence values can commit out of order. Comparing
            // total visible rows catches a link that received id <= cutoff but
            // committed only after the checkpoint scan.
            'events_after_checkpoint' => max(0, $currentEventCount - $checkpoint['events_at_cutoff']),
            'tenants_checked' => $checkpoint['tenants_checked'],
            'checkpoint_age_seconds' => $age,
            'invalid_tenants' => $checkpoint['invalid_tenants'],
        ];

        if (! $checkpoint['valid']) {
            return $this->unhealthy('Audit-chain verification failed.', $meta);
        }
        if ($checkpointTime->gt($now->addMinutes(5))) {
            return $this->unhealthy('Audit-chain verification checkpoint is future-dated.', $meta);
        }
        if ($checkpoint['cutoff_event_id'] > $latestEventId) {
            return $this->unhealthy('Audit-chain checkpoint is ahead of the current database state.', $meta);
        }
        if ($currentEventCount < $checkpoint['events_at_cutoff']) {
            return $this->unhealthy('Audit-chain checkpoint contains more events than the current database state.', $meta);
        }
        if ($age > $maximumAge) {
            return $this->unhealthy('Audit-chain verification checkpoint is stale.', $meta);
        }

        return [
            'healthy' => true,
            'message' => 'Audit-chain verification checkpoint is current.',
            'meta' => $meta,
        ];
    }

    /** @return array{contract:string,valid:bool,checked_at:string,cutoff_event_id:int,events_at_cutoff:int,tenants_checked:int,invalid_tenants:int}|null */
    private function checkpoint(): ?array
    {
        $checkpoint = Cache::get(self::CACHE_KEY);
        if (! is_array($checkpoint)
            || ($checkpoint['contract'] ?? null) !== 'clinic-audit-chain-checkpoint.v1'
            || ! is_bool($checkpoint['valid'] ?? null)
            || ! is_string($checkpoint['checked_at'] ?? null)
            || ! is_int($checkpoint['cutoff_event_id'] ?? null)
            || ! is_int($checkpoint['events_at_cutoff'] ?? null)
            || ! is_int($checkpoint['tenants_checked'] ?? null)
            || ! is_int($checkpoint['invalid_tenants'] ?? null)
            || ! is_string($checkpoint['checkpoint_hmac'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/', $checkpoint['checkpoint_hmac']) !== 1) {
            return null;
        }

        $hmac = $checkpoint['checkpoint_hmac'];
        unset($checkpoint['checkpoint_hmac']);
        $signingKey = $this->signingKey();
        if ($signingKey === null || ! hash_equals(
            $hmac,
            hash_hmac('sha256', CanonicalJson::encode($checkpoint), $signingKey),
        )) {
            return null;
        }

        try {
            CarbonImmutable::parse($checkpoint['checked_at']);
        } catch (Throwable) {
            return null;
        }

        return $checkpoint;
    }

    /** @param array<string, bool|int|string> $checkpoint @return array<string, bool|int|string> */
    private function seal(array $checkpoint): array
    {
        $signingKey = $this->signingKey();
        if ($signingKey === null) {
            throw new RuntimeException('Audit-chain checkpoint signing key is unavailable.');
        }

        return $checkpoint + [
            'checkpoint_hmac' => hash_hmac('sha256', CanonicalJson::encode($checkpoint), $signingKey),
        ];
    }

    private function signingKey(): ?string
    {
        $configured = (string) config('app.key');
        if (str_starts_with($configured, 'base64:')) {
            $decoded = base64_decode(substr($configured, 7), true);
            if ($decoded === false) {
                return null;
            }
            $configured = $decoded;
        }
        if (strlen($configured) < 32) {
            return null;
        }

        return hash_hmac('sha256', 'clinic-audit-chain-checkpoint-signing.v1', $configured, true);
    }

    private function ageSeconds(string $checkedAt, CarbonImmutable $now): int
    {
        return max(0, (int) CarbonImmutable::parse($checkedAt)->utc()->diffInSeconds($now));
    }

    /** @param array<string, int|bool> $meta @return array{healthy:false,message:string,meta:array<string,int|bool>} */
    private function unhealthy(string $message, array $meta = []): array
    {
        return ['healthy' => false, 'message' => $message, 'meta' => $meta];
    }
}
