<?php

namespace App\Services\Regulated;

use App\Enums\StudyRole;
use App\Models\RegulatedSafetyAssessment;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\RegulatedSafetyFollowup;
use App\Models\RegulatedSafetyMedicalReview;
use App\Models\StudyMembership;
use App\Models\SusarSnapshot;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SafetyCaseV2Service
{
    public const SCHEMA_VERSION = 'clinic-safety.v2';

    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly SusarDeadlinePolicy $deadlines,
    ) {}

    public function createVersion(RegulatedSafetyCase $case, User $actor, array $data): RegulatedSafetyCaseVersion
    {
        $case->loadMissing('study.tenant', 'event.subject.site');
        $this->access->assertScope($actor, $case->study, 'ctr_pv', RegulatedAccessService::PV_CASE, $case->event->subject->site);
        $followup = isset($data['source_followup_id'])
            ? RegulatedSafetyFollowup::query()->where('safety_case_id', $case->id)->findOrFail($data['source_followup_id'])
            : null;

        return DB::transaction(function () use ($case, $actor, $data, $followup): RegulatedSafetyCaseVersion {
            $locked = RegulatedSafetyCase::query()->lockForUpdate()->findOrFail($case->id);
            $locked->loadMissing('study.tenant', 'event.subject.site');
            $version = ((int) $locked->versions()->max('version')) + 1;
            $versionType = $data['version_type'] ?? ($version === 1 ? 'initial' : ($followup ? 'follow_up' : 'correction'));
            if ($version === 1 && $versionType !== 'initial') {
                throw ValidationException::withMessages(['version_type' => 'Pierwsza wersja safety v2 musi być wersją initial.']);
            }
            if ($version > 1 && $versionType === 'initial') {
                throw ValidationException::withMessages(['version_type' => 'Kolejna wersja nie może ponownie być initial.']);
            }

            $payload = $this->canonicalPayload($locked, $version, $versionType, $followup, $data);
            $recordedAt = CarbonImmutable::now('UTC');
            $record = RegulatedSafetyCaseVersion::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $locked->study_id,
                'safety_case_id' => $locked->id,
                'source_followup_id' => $followup?->id,
                'version' => $version,
                'version_type' => $versionType,
                'schema_version' => self::SCHEMA_VERSION,
                'canonical_payload' => $payload,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'created_by' => $actor->id,
                'recorded_at' => $recordedAt,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'pv.safety_v2_version_recorded', $record, [
                'case_number' => $locked->case_number,
                'version' => $version,
                'version_type' => $versionType,
                'schema_version' => self::SCHEMA_VERSION,
                'payload_sha256' => $record->payload_sha256,
            ], 'Immutable canonical safety/PV v2 source snapshot');

            return $record;
        }, 3);
    }

    public function assess(RegulatedSafetyCaseVersion $version, User $actor, array $data): RegulatedSafetyAssessment
    {
        $version->load('safetyCase.study.tenant', 'safetyCase.event.subject.site', 'assessments');
        $case = $version->safetyCase;
        $type = $data['assessment_type'];
        if ($type === 'investigator') {
            $this->assertRole($actor, $case, StudyRole::Investigator, true);
        } else {
            $this->assertRole($actor, $case, StudyRole::SafetyOfficer, false);
        }
        $otherType = $type === 'investigator' ? 'sponsor' : 'investigator';
        if ($version->assessments->where('assessment_type', $otherType)->contains('assessed_by', $actor->id)) {
            throw ValidationException::withMessages(['assessment_type' => 'Oceny badacza i sponsora muszą wykonać różne osoby.']);
        }
        if ($version->assessments->contains('assessment_type', $type)) {
            throw ValidationException::withMessages(['assessment_type' => 'Ta ocena została już zapisana dla wersji.']);
        }

        $assessedAt = CarbonImmutable::now('UTC');
        $payload = [
            'safety_case_version_uuid' => $version->uuid,
            'assessment_type' => $type,
            'serious' => (bool) $data['serious'],
            'seriousness_criteria' => array_values($data['seriousness_criteria'] ?? []),
            'causality' => $data['causality'],
            'expectedness' => $data['expectedness'],
            'rationale' => $data['rationale'],
            'assessed_by' => $actor->id,
            'assessed_at' => $assessedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($version, $actor, $case, $data, $payload, $assessedAt, $type): RegulatedSafetyAssessment {
            $locked = RegulatedSafetyCaseVersion::query()->lockForUpdate()->findOrFail($version->id);
            if ($locked->assessments()->where('assessment_type', $type)->exists()) {
                throw ValidationException::withMessages(['assessment_type' => 'Ta ocena została już zapisana dla wersji.']);
            }
            $otherType = $type === 'investigator' ? 'sponsor' : 'investigator';
            if ($locked->assessments()->where('assessment_type', $otherType)->where('assessed_by', $actor->id)->exists()) {
                throw ValidationException::withMessages(['assessment_type' => 'Oceny badacza i sponsora muszą wykonać różne osoby.']);
            }
            $assessment = $locked->assessments()->create([
                'uuid' => (string) Str::uuid(),
                'assessment_type' => $type,
                'serious' => (bool) $data['serious'],
                'seriousness_criteria' => array_values($data['seriousness_criteria'] ?? []),
                'causality' => $data['causality'],
                'expectedness' => $data['expectedness'],
                'rationale' => $data['rationale'],
                'assessed_by' => $actor->id,
                'assessed_at' => $assessedAt,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            ]);
            $this->audit->record($case->study->tenant, $case->study, $actor, 'pv.safety_v2_assessed', $assessment, [
                'case_number' => $case->case_number,
                'version' => $version->version,
                'assessment_type' => $type,
                'payload_sha256' => $assessment->payload_sha256,
            ], 'Independent investigator or sponsor safety assessment');

            return $assessment;
        }, 3);
    }

    public function medicalReview(RegulatedSafetyCaseVersion $version, User $actor, array $data): RegulatedSafetyMedicalReview
    {
        $version->load('safetyCase.study.tenant', 'safetyCase.event.subject.site', 'assessments', 'medicalReviews');
        $case = $version->safetyCase;
        $this->assertRole($actor, $case, StudyRole::SafetyOfficer, false);
        if ($version->assessments->whereIn('assessment_type', ['investigator', 'sponsor'])->count() !== 2) {
            throw ValidationException::withMessages(['assessments' => 'Medical review wymaga odrębnej oceny badacza i sponsora.']);
        }
        if ($version->assessments->contains('assessed_by', $actor->id)) {
            throw ValidationException::withMessages(['review' => 'Medical review musi wykonać osoba niezależna od obu oceniających.']);
        }
        if ($version->medicalReviews->contains('decision', 'approved')) {
            throw ValidationException::withMessages(['review' => 'Wersja ma już zatwierdzony medical review.']);
        }

        return DB::transaction(function () use ($version, $actor, $data, $case): RegulatedSafetyMedicalReview {
            $locked = RegulatedSafetyCaseVersion::query()->lockForUpdate()->findOrFail($version->id);
            if ($locked->medicalReviews()->where('decision', 'approved')->exists()) {
                throw ValidationException::withMessages(['review' => 'Wersja ma już zatwierdzony medical review.']);
            }
            $sequence = ((int) $locked->medicalReviews()->max('sequence')) + 1;
            $reviewedAt = CarbonImmutable::now('UTC');
            $payload = [
                'safety_case_version_uuid' => $locked->uuid,
                'sequence' => $sequence,
                'decision' => $data['decision'],
                'notes' => $data['notes'],
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt->toIso8601String(),
            ];
            $review = $locked->medicalReviews()->create([
                'uuid' => (string) Str::uuid(),
                'sequence' => $sequence,
                'decision' => $data['decision'],
                'notes' => $data['notes'],
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            ]);
            $this->audit->record($case->study->tenant, $case->study, $actor, 'pv.safety_v2_medical_reviewed', $review, [
                'case_number' => $case->case_number,
                'version' => $version->version,
                'decision' => $review->decision,
                'payload_sha256' => $review->payload_sha256,
            ], 'Independent medical review of a frozen safety version');

            return $review;
        }, 3);
    }

    public function finalizeSusar(RegulatedSafetyCaseVersion $version, User $actor): SusarSnapshot
    {
        $version->load('safetyCase.study.tenant', 'safetyCase.event.subject.site', 'assessments', 'medicalReviews');
        $case = $version->safetyCase;
        $this->assertRole($actor, $case, StudyRole::SafetyOfficer, false);
        if ($version->susarSnapshot()->exists()) {
            throw ValidationException::withMessages(['snapshot' => 'Wersja ma już niezmienny snapshot decyzji SUSAR.']);
        }
        $investigator = $version->assessments->firstWhere('assessment_type', 'investigator');
        $sponsor = $version->assessments->firstWhere('assessment_type', 'sponsor');
        $medical = $version->medicalReviews->where('decision', 'approved')->sortByDesc('sequence')->first();
        if (! $investigator || ! $sponsor || ! $medical) {
            throw ValidationException::withMessages(['snapshot' => 'Snapshot SUSAR wymaga obu ocen i zatwierdzonego medical review.']);
        }
        if ($sponsor->expectedness === 'unknown') {
            throw ValidationException::withMessages(['expectedness' => 'Sponsor musi rozstrzygnąć expectedness przed snapshotem SUSAR.']);
        }
        $isSusar = $sponsor->serious
            && in_array($sponsor->causality, ['possible', 'probable', 'definite'], true)
            && $sponsor->expectedness === 'unexpected';
        $awarenessAt = CarbonImmutable::parse($case->sponsor_awareness_at)->utc();
        $resolved = $this->deadlines->resolve($awarenessAt, $isSusar, $sponsor->seriousness_criteria ?? []);
        $finalizedAt = CarbonImmutable::now('UTC');
        $payload = [
            'schema_version' => 'clinic-susar.v1',
            'decision' => $isSusar ? 'susar' : 'not_susar',
            'safety_case_version_uuid' => $version->uuid,
            'source_payload_sha256' => $version->payload_sha256,
            'canonical_safety' => $version->canonical_payload,
            'investigator_assessment' => $this->assessmentSnapshot($investigator),
            'sponsor_assessment' => $this->assessmentSnapshot($sponsor),
            'medical_review' => [
                'uuid' => $medical->uuid,
                'decision' => $medical->decision,
                'reviewed_by' => $medical->reviewed_by,
                'reviewed_at' => $medical->reviewed_at->toIso8601String(),
                'payload_sha256' => $medical->payload_sha256,
            ],
            'deadline_policy' => $resolved['policy'],
            'finalized_by' => $actor->id,
            'finalized_at' => $finalizedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($version, $actor, $case, $isSusar, $resolved, $awarenessAt, $finalizedAt, $payload): SusarSnapshot {
            $locked = RegulatedSafetyCaseVersion::query()->lockForUpdate()->findOrFail($version->id);
            if ($locked->susarSnapshot()->exists()) {
                throw ValidationException::withMessages(['snapshot' => 'Wersja ma już niezmienny snapshot decyzji SUSAR.']);
            }
            $snapshot = SusarSnapshot::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $version->study_id,
                'safety_case_version_id' => $version->id,
                'decision' => $isSusar ? 'susar' : 'not_susar',
                'fatal_or_life_threatening' => $resolved['fatal_or_life_threatening'],
                'clock_started_at' => $awarenessAt,
                'initial_due_at' => $resolved['initial_due_at'],
                'follow_up_due_at' => $resolved['follow_up_due_at'],
                'deadline_policy_version' => SusarDeadlinePolicy::VERSION,
                'snapshot_payload' => $payload,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'finalized_by' => $actor->id,
                'finalized_at' => $finalizedAt,
            ]);
            $this->audit->record($case->study->tenant, $case->study, $actor, 'pv.susar_snapshot_finalized', $snapshot, [
                'case_number' => $case->case_number,
                'version' => $version->version,
                'decision' => $snapshot->decision,
                'deadline_policy_version' => $snapshot->deadline_policy_version,
                'initial_due_at' => $snapshot->initial_due_at?->toIso8601String(),
                'follow_up_due_at' => $snapshot->follow_up_due_at?->toIso8601String(),
                'payload_sha256' => $snapshot->payload_sha256,
            ], 'Human-finalized SUSAR decision and regulatory clock snapshot');

            return $snapshot;
        }, 3);
    }

    private function assertRole(User $actor, RegulatedSafetyCase $case, StudyRole $role, bool $siteScoped): StudyMembership
    {
        $site = $siteScoped ? $case->event->subject->site : null;
        $this->access->assertScope($actor, $case->study, 'ctr_pv', RegulatedAccessService::PV_CASE, $site);
        $membership = StudyMembership::query()
            ->where('study_id', $case->study_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->where('role', $role->value)
            ->when(
                $siteScoped,
                fn ($query) => $query->where(fn ($scope) => $scope->whereNull('study_site_id')->orWhere('study_site_id', $case->event->subject->study_site_id)),
                fn ($query) => $query->whereNull('study_site_id'),
            )
            ->get()
            ->first(fn (StudyMembership $candidate): bool => $candidate->hasCurrentTraining() && $candidate->hasCurrentAccessReview());
        abort_unless($membership, 403, "Ta czynność wymaga aktywnej roli {$role->value} we właściwym zakresie.");

        return $membership;
    }

    private function canonicalPayload(
        RegulatedSafetyCase $case,
        int $version,
        string $versionType,
        ?RegulatedSafetyFollowup $followup,
        array $data,
    ): array {
        $event = $case->event;
        $subject = $event->subject;

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'case' => [
                'case_number' => $case->case_number,
                'version' => $version,
                'version_type' => $versionType,
                'sponsor_awareness_at' => $case->sponsor_awareness_at->toIso8601String(),
                'source_event_uuid' => $event->uuid,
                'source_followup_uuid' => $followup?->uuid,
            ],
            'patient' => [
                'subject_key' => $subject->subject_key,
                'sex' => $data['patient']['sex'] ?? null,
                'age' => $data['patient']['age'] ?? null,
                'age_unit' => $data['patient']['age_unit'] ?? null,
            ],
            'reporter' => [
                'qualification' => $data['reporter']['qualification'],
                'country_code' => strtoupper($data['reporter']['country_code']),
            ],
            'reaction' => [
                'verbatim_term' => $event->term,
                'meddra_code' => $data['reaction']['meddra_code'] ?? null,
                'meddra_version' => $data['reaction']['meddra_version'] ?? null,
                'onset_at' => $event->onset_at->toIso8601String(),
                'resolved_at' => $event->resolved_at?->toIso8601String(),
                'outcome' => $followup?->outcome ?? $case->outcome,
                'narrative' => $data['reaction']['narrative'],
            ],
            'suspect_products' => array_values(array_map(fn (array $product): array => [
                'product_name' => $product['product_name'],
                'active_substance' => $product['active_substance'] ?? null,
                'product_code' => $product['product_code'] ?? null,
                'dose' => $product['dose'] ?? null,
                'dose_unit' => $product['dose_unit'] ?? null,
                'route' => $product['route'] ?? null,
                'therapy_start_at' => $product['therapy_start_at'] ?? null,
                'therapy_stop_at' => $product['therapy_stop_at'] ?? null,
                'action_taken' => $product['action_taken'] ?? null,
            ], $data['suspect_products'])),
            'source_references' => array_values($data['source_references'] ?? []),
        ];
    }

    private function assessmentSnapshot(RegulatedSafetyAssessment $assessment): array
    {
        return [
            'uuid' => $assessment->uuid,
            'assessment_type' => $assessment->assessment_type,
            'serious' => $assessment->serious,
            'seriousness_criteria' => $assessment->seriousness_criteria,
            'causality' => $assessment->causality,
            'expectedness' => $assessment->expectedness,
            'assessed_by' => $assessment->assessed_by,
            'assessed_at' => $assessment->assessed_at->toIso8601String(),
            'payload_sha256' => $assessment->payload_sha256,
        ];
    }
}
