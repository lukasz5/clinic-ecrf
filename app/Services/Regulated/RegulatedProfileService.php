<?php

namespace App\Services\Regulated;

use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedAccessGrantEvent;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Support\RegulatedTrustPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegulatedProfileService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly RegulatedAccessService $access,
    ) {}

    public function configure(Study $study, User $actor, string $profileCode, array $features): RegulatedStudyProfile
    {
        try {
            $normalized = RegulatedTrustPolicy::normalizeFeatures($profileCode, $features);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['features' => $exception->getMessage()]);
        }
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $study->id)) {
            throw ValidationException::withMessages([
                'actor' => 'Konfiguracja profilu wymaga aktualnej globalnej delegacji, szkolenia i access review.',
            ]);
        }

        return DB::transaction(function () use ($study, $actor, $profileCode, $normalized): RegulatedStudyProfile {
            Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $profiles = RegulatedStudyProfile::query()
                ->where('study_id', $study->id)
                ->lockForUpdate()
                ->get();
            if ($profiles->contains('status', 'draft')) {
                throw ValidationException::withMessages([
                    'regulated_profile' => 'Badanie ma już wersję roboczą profilu oczekującą na niezależną aktywację.',
                ]);
            }
            $profile = RegulatedStudyProfile::query()->create([
                'study_id' => $study->id,
                'version' => ((int) $profiles->max('version')) + 1,
                'profile_code' => $profileCode,
                'features' => $normalized,
                'status' => 'draft',
                'configured_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'regulated.profile_configured', $profile, [
                'version' => $profile->version,
                'profile_code' => $profileCode,
                'features' => $normalized,
            ], 'Configuration requires independent activation');

            return $profile;
        });
    }

    public function activate(RegulatedStudyProfile $profile, User $actor): RegulatedStudyProfile
    {
        if ($profile->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Aktywować można wyłącznie profil w stanie draft.']);
        }
        if ($profile->configured_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Aktywacja profilu wymaga innej osoby niż konfigurująca.']);
        }
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $profile->study_id)) {
            throw ValidationException::withMessages([
                'actor' => 'Aktywacja profilu wymaga aktualnej globalnej delegacji, szkolenia i access review.',
            ]);
        }

        return DB::transaction(function () use ($profile, $actor): RegulatedStudyProfile {
            Study::query()->whereKey($profile->study_id)->lockForUpdate()->firstOrFail();
            $profiles = RegulatedStudyProfile::query()
                ->where('study_id', $profile->study_id)
                ->lockForUpdate()
                ->get();
            $locked = $profiles->firstWhere('id', $profile->id);
            if (! $locked || $locked->status !== 'draft' || $locked->configured_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Aktywacja wymaga aktualnej wersji roboczej i niezależnej osoby.']);
            }
            $previous = $profiles->firstWhere('status', 'active');
            if ($previous) {
                $previous->update(['status' => 'superseded', 'superseded_at' => now()]);
            }
            $locked->update(['status' => 'active', 'activated_by' => $actor->id, 'activated_at' => now()]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'regulated.profile_activated', $locked, [
                'version' => $locked->version,
                'profile_code' => $locked->profile_code,
                'features' => $locked->features,
                'superseded_version' => $previous?->version,
            ], 'Independent regulated profile activation');

            return $locked->fresh();
        });
    }

    public function requestGrant(Study $study, User $user, User $actor, array $data): RegulatedAccessGrant
    {
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $study->id)) {
            throw ValidationException::withMessages(['actor' => 'Wniosek wymaga aktualnej globalnej delegacji zarządzającej.']);
        }
        $site = isset($data['study_site_id'])
            ? StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id'])
            : null;
        $this->access->assertGrantAssignment($study, $user, $data['scope'], $site);

        return DB::transaction(function () use ($study, $user, $actor, $data, $site): RegulatedAccessGrant {
            Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            if (RegulatedAccessGrant::query()->where([
                'study_id' => $study->id,
                'user_id' => $user->id,
                'study_site_id' => $site?->id,
                'scope' => $data['scope'],
            ])->whereIn('status', ['pending', 'active'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['scope' => 'Bieżący wniosek lub grant już istnieje; użyj kontrolowanego odnowienia.']);
            }

            $grant = RegulatedAccessGrant::query()->create([
                'study_id' => $study->id,
                'user_id' => $user->id,
                'study_site_id' => $site?->id,
                'scope' => $data['scope'],
                'status' => 'pending',
                'is_active' => false,
                'training_evidence_reference' => $data['training_evidence_reference'],
                'expires_at' => $data['expires_at'] ?? null,
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);
            $this->appendGrantEvent(
                $grant,
                'requested',
                $actor,
                'Initial regulated access request',
                $data['training_evidence_reference'],
            );
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'regulated.access_requested', $grant, [
                'user_id' => $user->id,
                'scope' => $grant->scope,
                'site_id' => $grant->study_site_id,
                'expires_at' => $grant->expires_at?->toIso8601String(),
                'training_evidence_sha256' => hash('sha256', $data['training_evidence_reference']),
            ], 'Regulated access requires an independent approver');

            return $grant;
        }, 3);
    }

    public function approveGrant(RegulatedAccessGrant $grant, User $actor, string $password): RegulatedAccessGrant
    {
        $this->assertReauthenticated($actor, $password);
        $grant->loadMissing('study.tenant', 'user', 'site');
        if ($grant->requested_by === $actor->id || $grant->user_id === $actor->id) {
            throw ValidationException::withMessages([
                'approval' => 'Zatwierdzający musi być inną osobą niż wnioskodawca i użytkownik docelowy.',
            ]);
        }
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $grant->study_id)) {
            throw ValidationException::withMessages(['actor' => 'Akceptacja wymaga aktualnej globalnej delegacji zarządzającej.']);
        }

        return DB::transaction(function () use ($grant, $actor): RegulatedAccessGrant {
            Study::query()->whereKey($grant->study_id)->lockForUpdate()->firstOrFail();
            $locked = RegulatedAccessGrant::query()->where([
                'study_id' => $grant->study_id,
                'user_id' => $grant->user_id,
                'study_site_id' => $grant->study_site_id,
                'scope' => $grant->scope,
            ])->lockForUpdate()->get()->firstWhere('id', $grant->id);
            abort_unless($locked, 404);
            $locked->loadMissing('study.tenant', 'user', 'site');
            if ($locked->status !== 'pending'
                || $locked->requested_by === $actor->id
                || $locked->user_id === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Grant nie oczekuje na niezależne zatwierdzenie.']);
            }
            $this->access->assertGrantAssignment(
                $locked->study,
                $locked->user,
                $locked->scope,
                $locked->site,
            );
            if ($locked->expires_at !== null && $locked->expires_at->isPast()) {
                throw ValidationException::withMessages(['expires_at' => 'Nie można aktywować grantu po terminie ważności.']);
            }

            $previous = $locked->previous_grant_id
                ? RegulatedAccessGrant::query()->lockForUpdate()->findOrFail($locked->previous_grant_id)
                : null;
            if ($previous && $previous->status === 'active') {
                $this->appendGrantEvent(
                    $previous,
                    'superseded',
                    $actor,
                    'Superseded by independently approved renewal',
                    'successor:'.$locked->id,
                    $locked,
                    true,
                );
            }
            if ($previous && ! in_array($previous->fresh()->status, ['expired', 'superseded'], true)) {
                throw ValidationException::withMessages(['renewal' => 'Poprzedni grant nie może zostać zastąpiony w bieżącym stanie.']);
            }
            $this->appendGrantEvent(
                $locked,
                'approved',
                $actor,
                'Independent approval with training evidence verification',
                'training-sha256:'.hash('sha256', $locked->training_evidence_reference),
                $previous,
                true,
            );
            $locked = $locked->fresh();
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'regulated.access_approved', $locked, [
                'user_id' => $locked->user_id,
                'scope' => $locked->scope,
                'site_id' => $locked->study_site_id,
                'expires_at' => $locked->expires_at?->toIso8601String(),
                'training_evidence_sha256' => hash('sha256', $locked->training_evidence_reference),
            ], 'Independent approver confirmed role, site and training evidence');

            return $locked->fresh();
        }, 3);
    }

    public function revokeGrant(RegulatedAccessGrant $grant, User $actor, string $password, string $reason, string $evidenceReference): RegulatedAccessGrant
    {
        $this->assertReauthenticated($actor, $password);
        if ($grant->user_id === $actor->id || ! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $grant->study_id)) {
            throw ValidationException::withMessages(['actor' => 'Cofnięcie wymaga niezależnego aktualnego globalnego managera.']);
        }

        return DB::transaction(function () use ($grant, $actor, $reason, $evidenceReference): RegulatedAccessGrant {
            Study::query()->whereKey($grant->study_id)->lockForUpdate()->firstOrFail();
            $locked = RegulatedAccessGrant::query()->lockForUpdate()->findOrFail($grant->id);
            if ($locked->status !== 'active' || ! $locked->is_active) {
                throw ValidationException::withMessages(['status' => 'Cofnąć można wyłącznie aktywny grant.']);
            }
            $this->appendGrantEvent($locked, 'revoked', $actor, trim($reason), $evidenceReference, null, true);
            $locked = $locked->fresh();
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'regulated.access_revoked', $locked, [
                'user_id' => $locked->user_id,
                'scope' => $locked->scope,
                'site_id' => $locked->study_site_id,
                'reason_sha256' => hash('sha256', trim($reason)),
                'evidence_sha256' => hash('sha256', $evidenceReference),
            ], trim($reason));

            return $locked;
        }, 3);
    }

    public function renewGrant(RegulatedAccessGrant $grant, User $actor, string $password, array $data): RegulatedAccessGrant
    {
        $this->assertReauthenticated($actor, $password);
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $grant->study_id)) {
            throw ValidationException::withMessages(['actor' => 'Odnowienie wymaga aktualnej globalnej delegacji zarządzającej.']);
        }

        return DB::transaction(function () use ($grant, $actor, $data): RegulatedAccessGrant {
            Study::query()->whereKey($grant->study_id)->lockForUpdate()->firstOrFail();
            $locked = RegulatedAccessGrant::query()->where([
                'study_id' => $grant->study_id,
                'user_id' => $grant->user_id,
                'study_site_id' => $grant->study_site_id,
                'scope' => $grant->scope,
            ])->lockForUpdate()->get()->firstWhere('id', $grant->id);
            abort_unless($locked, 404);
            if (! in_array($locked->status, ['active', 'expired'], true)) {
                throw ValidationException::withMessages(['status' => 'Odnowić można aktywny albo wygasły grant.']);
            }
            if ($locked->status === 'active' && $locked->expires_at?->isPast()) {
                $this->appendGrantEvent($locked, 'expired', null, 'Scheduled expiry acknowledged during renewal', 'automatic-expiry');
                $locked = $locked->fresh();
            }
            if (RegulatedAccessGrant::query()->where([
                'study_id' => $locked->study_id,
                'user_id' => $locked->user_id,
                'study_site_id' => $locked->study_site_id,
                'scope' => $locked->scope,
                'status' => 'pending',
            ])->exists()) {
                throw ValidationException::withMessages(['renewal' => 'Odnowienie tego grantu już oczekuje na decyzję.']);
            }
            $locked->loadMissing('study', 'user', 'site');
            $this->access->assertGrantAssignment($locked->study, $locked->user, $locked->scope, $locked->site);
            $renewal = RegulatedAccessGrant::query()->create([
                'study_id' => $locked->study_id,
                'user_id' => $locked->user_id,
                'study_site_id' => $locked->study_site_id,
                'scope' => $locked->scope,
                'status' => 'pending',
                'is_active' => false,
                'training_evidence_reference' => $data['training_evidence_reference'],
                'expires_at' => $data['expires_at'] ?? null,
                'requested_by' => $actor->id,
                'requested_at' => now(),
                'previous_grant_id' => $locked->id,
            ]);
            $this->appendGrantEvent(
                $renewal,
                'renewal_requested',
                $actor,
                trim($data['reason']),
                $data['training_evidence_reference'],
                $locked,
                true,
            );
            $renewal->loadMissing('study.tenant');
            $this->audit->record($renewal->study->tenant, $renewal->study, $actor, 'regulated.access_renewal_requested', $renewal, [
                'previous_grant_id' => $locked->id,
                'scope' => $renewal->scope,
                'expires_at' => $renewal->expires_at?->toIso8601String(),
                'training_evidence_sha256' => hash('sha256', $data['training_evidence_reference']),
            ], trim($data['reason']));

            return $renewal;
        }, 3);
    }

    public function expireDueGrants(int $limit = 500): int
    {
        $ids = RegulatedAccessGrant::query()
            ->where('status', 'active')
            ->where('is_active', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit($limit)
            ->pluck('id');
        $expired = 0;
        foreach ($ids as $id) {
            $expired += DB::transaction(function () use ($id): int {
                $grant = RegulatedAccessGrant::query()->lockForUpdate()->find($id);
                if (! $grant || $grant->status !== 'active' || ! $grant->is_active || $grant->expires_at?->isFuture()) {
                    return 0;
                }
                Study::query()->whereKey($grant->study_id)->lockForUpdate()->firstOrFail();
                $this->appendGrantEvent($grant, 'expired', null, 'Automatic expiry at configured access boundary', 'automatic-expiry');
                $grant = $grant->fresh();
                $grant->loadMissing('study.tenant');
                $this->audit->record($grant->study->tenant, $grant->study, null, 'regulated.access_expired', $grant, [
                    'user_id' => $grant->user_id,
                    'scope' => $grant->scope,
                    'expires_at' => $grant->expires_at?->toIso8601String(),
                ], 'Automatic configured expiry');

                return 1;
            }, 3);
        }

        return $expired;
    }

    private function assertReauthenticated(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Nieprawidłowe hasło ponownego uwierzytelnienia.']);
        }
    }

    private function appendGrantEvent(
        RegulatedAccessGrant $grant,
        string $eventType,
        ?User $actor,
        string $reason,
        string $evidenceReference,
        ?RegulatedAccessGrant $relatedGrant = null,
        bool $reauthenticated = false,
    ): RegulatedAccessGrantEvent {
        $previous = RegulatedAccessGrantEvent::query()
            ->where('regulated_access_grant_id', $grant->id)
            ->lockForUpdate()
            ->latest('sequence')
            ->first();
        $sequence = ((int) $previous?->sequence) + 1;
        $occurredAt = CarbonImmutable::now('UTC')->startOfSecond();
        $evidenceSha = hash('sha256', $evidenceReference);
        $payload = [
            'contract' => 'clinic-regulated-access-grant-event.v1',
            'grant_id' => $grant->id,
            'study_id' => $grant->study_id,
            'sequence' => $sequence,
            'event_type' => $eventType,
            'related_grant_id' => $relatedGrant?->id,
            'actor_id' => $actor?->id,
            'reauthenticated' => $reauthenticated,
            'reason_sha256' => hash('sha256', $reason),
            'evidence_sha256' => $evidenceSha,
            'occurred_at' => $occurredAt->toIso8601String(),
        ];
        $canonical = CanonicalJson::encode($payload);

        return RegulatedAccessGrantEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'regulated_access_grant_id' => $grant->id,
            'study_id' => $grant->study_id,
            'sequence' => $sequence,
            'event_type' => $eventType,
            'related_grant_id' => $relatedGrant?->id,
            'actor_id' => $actor?->id,
            'reauthenticated_at' => $reauthenticated ? $occurredAt : null,
            'reason' => $reason,
            'evidence_reference' => $evidenceReference,
            'evidence_sha256' => $evidenceSha,
            'occurred_at' => $occurredAt,
            'payload' => $canonical,
            'previous_event_sha256' => $previous?->payload_sha256,
            'payload_sha256' => hash('sha256', $canonical),
        ]);
    }
}
