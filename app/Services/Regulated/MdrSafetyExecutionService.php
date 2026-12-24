<?php

namespace App\Services\Regulated;

use App\Enums\StudyRole;
use App\Models\DeviceIncident;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedMdrCapa;
use App\Models\RegulatedMdrCapaAction;
use App\Models\RegulatedMdrCapaEffectivenessReview;
use App\Models\RegulatedMdrReportabilitySnapshot;
use App\Models\RegulatedMdrSafetyVersion;
use App\Models\RegulatedSafetyAssessment;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MdrSafetyExecutionService
{
    public const SCHEMA_VERSION = 'clinic-mdr-safety.v1';

    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly RegulatedExecutionGate $executionGate,
        private readonly RegulatedDeadlinePolicy $deadlines,
        private readonly AuditTrailService $audit,
    ) {}

    public function createVersion(DeviceIncident $incident, User $actor, array $data): RegulatedMdrSafetyVersion
    {
        $study = Study::query()->with('tenant')->findOrFail($incident->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($incident->study_site_id);
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $release = $this->executionGate->active($study, 'cip');
        if ($incident->execution_release_id !== $release->id) {
            throw ValidationException::withMessages(['incident' => 'Safety execution wymaga incydentu z aktywnego CIP execution release.']);
        }
        $unit = isset($data['device_unit_id'])
            ? RegulatedDeviceUnit::query()->where('study_id', $study->id)->where('study_site_id', $site->id)
                ->where('device_id', $incident->device_id)->findOrFail($data['device_unit_id'])
            : null;

        return DB::transaction(function () use ($incident, $actor, $data, $study, $site, $release, $unit): RegulatedMdrSafetyVersion {
            $locked = DeviceIncident::query()->lockForUpdate()->findOrFail($incident->id);
            $version = ((int) RegulatedMdrSafetyVersion::query()->where('device_incident_id', $locked->id)->max('version')) + 1;
            $versionType = $data['version_type'] ?? ($version === 1 ? 'initial' : 'follow_up');
            if (($version === 1 && $versionType !== 'initial') || ($version > 1 && $versionType === 'initial')) {
                throw ValidationException::withMessages(['version_type' => 'Tylko pierwsza wersja MDR safety może mieć typ initial.']);
            }
            $recordedAt = CarbonImmutable::now('UTC');
            $payload = [
                'schema_version' => self::SCHEMA_VERSION,
                'incident' => [
                    'uuid' => $locked->uuid,
                    'incident_number' => $locked->incident_number,
                    'source_type' => $locked->type,
                    'occurred_at' => $locked->occurred_at->utc()->toIso8601String(),
                    'awareness_at' => $locked->awareness_at->utc()->toIso8601String(),
                    'description' => $locked->description,
                ],
                'version' => $version,
                'version_type' => $versionType,
                'classification' => $data['classification'],
                'device_unit_uuid' => $unit?->uuid,
                'clinical_narrative' => $data['clinical_narrative'],
                'new_information' => $data['new_information'] ?? null,
                'source_references' => array_values($data['source_references'] ?? []),
                'execution_release_uuid' => $release->uuid,
                'created_by' => $actor->id,
                'recorded_at' => $recordedAt->toIso8601String(),
            ];
            $record = RegulatedMdrSafetyVersion::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
                'execution_release_id' => $release->id, 'device_incident_id' => $locked->id,
                'device_id' => $locked->device_id, 'device_unit_id' => $unit?->id,
                'version' => $version, 'version_type' => $versionType, 'classification' => $data['classification'],
                'schema_version' => self::SCHEMA_VERSION, 'canonical_payload' => $payload,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'created_by' => $actor->id, 'recorded_at' => $recordedAt,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.safety_version_recorded', $record, [
                'incident_number' => $locked->incident_number, 'version' => $version,
                'classification' => $record->classification, 'payload_sha256' => $record->payload_sha256,
                'execution_release_uuid' => $release->uuid,
            ], 'Immutable versioned MDR AE/ADE/SAE/SADE/USADE, deficiency or new-finding evidence');

            return $record;
        }, 3);
    }

    public function assess(RegulatedMdrSafetyVersion $version, User $actor, array $data): RegulatedSafetyAssessment
    {
        $study = Study::query()->with('tenant')->findOrFail($version->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($version->study_site_id);
        $role = $data['assessment_type'] === 'investigator' ? StudyRole::Investigator : StudyRole::SafetyOfficer;
        $this->assertRole($actor, $study, $site, $role, $data['assessment_type'] === 'investigator');
        $release = $this->executionGate->active($study, 'cip');
        if ($version->execution_release_id !== $release->id) {
            throw ValidationException::withMessages(['version' => 'Assessment wymaga wersji z aktywnego execution release.']);
        }

        return DB::transaction(function () use ($version, $actor, $data, $study): RegulatedSafetyAssessment {
            $locked = RegulatedMdrSafetyVersion::query()->lockForUpdate()->findOrFail($version->id);
            $other = $data['assessment_type'] === 'investigator' ? 'sponsor' : 'investigator';
            if ($locked->assessments()->where('assessment_type', $data['assessment_type'])->exists()) {
                throw ValidationException::withMessages(['assessment_type' => 'Ta ocena została już utrwalona dla wersji.']);
            }
            if ($locked->assessments()->where('assessment_type', $other)->where('assessed_by', $actor->id)->exists()) {
                throw ValidationException::withMessages(['assessment_type' => 'Oceny badacza i sponsora muszą wykonać różne osoby.']);
            }
            $assessedAt = CarbonImmutable::now('UTC');
            $payload = [
                'mdr_safety_version_uuid' => $locked->uuid,
                'assessment_type' => $data['assessment_type'],
                'serious' => (bool) $data['serious'],
                'seriousness_criteria' => array_values($data['seriousness_criteria'] ?? []),
                'causality' => $data['causality'], 'expectedness' => $data['expectedness'],
                'rationale' => $data['rationale'], 'assessed_by' => $actor->id,
                'assessed_at' => $assessedAt->toIso8601String(),
            ];
            $assessment = RegulatedSafetyAssessment::query()->create([
                'uuid' => (string) Str::uuid(), 'safety_case_version_id' => null,
                'mdr_safety_version_id' => $locked->id, 'assessment_type' => $data['assessment_type'],
                'serious' => (bool) $data['serious'], 'seriousness_criteria' => array_values($data['seriousness_criteria'] ?? []),
                'causality' => $data['causality'], 'expectedness' => $data['expectedness'],
                'rationale' => $data['rationale'], 'assessed_by' => $actor->id, 'assessed_at' => $assessedAt,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.safety_assessed', $assessment, [
                'version_uuid' => $locked->uuid, 'assessment_type' => $assessment->assessment_type,
                'payload_sha256' => $assessment->payload_sha256,
            ], 'Independent investigator or sponsor MDR safety assessment using shared Safety v2 evidence');

            return $assessment;
        }, 3);
    }

    public function finalize(RegulatedMdrSafetyVersion $version, User $actor, array $data): RegulatedMdrReportabilitySnapshot
    {
        $study = Study::query()->with('tenant')->findOrFail($version->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($version->study_site_id);
        $this->assertRole($actor, $study, $site, StudyRole::SafetyOfficer, false);
        $release = $this->executionGate->active($study, 'cip');
        $version->load('assessments', 'incident');
        $investigator = $version->assessments->firstWhere('assessment_type', 'investigator');
        $sponsor = $version->assessments->firstWhere('assessment_type', 'sponsor');
        if (! $investigator || ! $sponsor || $version->execution_release_id !== $release->id) {
            throw ValidationException::withMessages(['assessments' => 'Snapshot wymaga obu niezależnych ocen z aktywnego release.']);
        }
        if (in_array($actor->id, [$version->created_by, $investigator->assessed_by, $sponsor->assessed_by], true)) {
            throw ValidationException::withMessages(['finalizer' => 'Finalizer musi być niezależny od autora wersji i obu oceniających.']);
        }
        $this->assertOwner($study, $data['owner_id']);
        $clock = CarbonImmutable::parse($version->incident->awareness_at)->utc();
        $hours = $this->deadlines->mdrVigilanceHours(
            $data['reportability'], $version->incident->type, (bool) $sponsor->serious, $version->incident->severity,
        );
        $due = $hours === null ? null : $clock->addHours($hours);
        $followUpDue = isset($data['follow_up_due_at']) ? CarbonImmutable::parse($data['follow_up_due_at'])->utc() : null;
        if ($followUpDue !== null && $followUpDue->lte($clock)) {
            throw ValidationException::withMessages(['follow_up_due_at' => 'Termin follow-up musi przypadać po rozpoczęciu zegara.']);
        }
        $finalizedAt = CarbonImmutable::now('UTC');
        $payload = [
            'schema_version' => 'clinic-mdr-reportability.v1',
            'mdr_safety_version_uuid' => $version->uuid,
            'source_payload_sha256' => $version->payload_sha256,
            'classification' => $version->classification,
            'reportability' => $data['reportability'],
            'investigator_assessment_sha256' => $investigator->payload_sha256,
            'sponsor_assessment_sha256' => $sponsor->payload_sha256,
            'owner_id' => (int) $data['owner_id'],
            'clock_started_at' => $clock->toIso8601String(),
            'initial_due_at' => $due?->toIso8601String(),
            'follow_up_due_at' => $followUpDue?->toIso8601String(),
            'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
            'finalized_by' => $actor->id, 'finalized_at' => $finalizedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($version, $actor, $data, $study, $release, $clock, $due, $followUpDue, $finalizedAt, $payload): RegulatedMdrReportabilitySnapshot {
            if (RegulatedMdrReportabilitySnapshot::query()->where('mdr_safety_version_id', $version->id)->exists()) {
                throw ValidationException::withMessages(['snapshot' => 'Ta wersja ma już niezmienny snapshot reportability.']);
            }
            $snapshot = RegulatedMdrReportabilitySnapshot::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $version->study_site_id,
                'execution_release_id' => $release->id, 'mdr_safety_version_id' => $version->id,
                'device_incident_id' => $version->device_incident_id, 'classification' => $version->classification,
                'reportability' => $data['reportability'], 'owner_id' => $data['owner_id'],
                'clock_started_at' => $clock, 'initial_due_at' => $due, 'follow_up_due_at' => $followUpDue,
                'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
                'snapshot_payload' => $payload, 'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'finalized_by' => $actor->id, 'finalized_at' => $finalizedAt,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.reportability_finalized', $snapshot, [
                'snapshot_uuid' => $snapshot->uuid, 'classification' => $snapshot->classification,
                'reportability' => $snapshot->reportability, 'initial_due_at' => $snapshot->initial_due_at?->toIso8601String(),
                'payload_sha256' => $snapshot->payload_sha256,
            ], 'Human-finalized MDR reportability, owner and deadline snapshot');

            return $snapshot;
        }, 3);
    }

    public function openCapa(RegulatedMdrReportabilitySnapshot $snapshot, User $actor, array $data): RegulatedMdrCapa
    {
        [$study, $release] = $this->assertCapaScope($snapshot->study_id, $snapshot->study_site_id, $snapshot->execution_release_id, $actor);
        $this->assertOwner($study, $data['owner_id']);

        return DB::transaction(function () use ($snapshot, $actor, $data, $study, $release): RegulatedMdrCapa {
            RegulatedMdrReportabilitySnapshot::query()->lockForUpdate()->findOrFail($snapshot->id);
            $sequence = ((int) RegulatedMdrCapa::query()->where('reportability_snapshot_id', $snapshot->id)->max('sequence')) + 1;
            $openedAt = CarbonImmutable::now('UTC');
            $definition = [
                'snapshot_uuid' => $snapshot->uuid, 'sequence' => $sequence,
                'root_cause' => $data['root_cause'], 'root_cause_method' => $data['root_cause_method'],
                'owner_id' => (int) $data['owner_id'], 'target_close_date' => $data['target_close_date'],
                'opened_by' => $actor->id, 'opened_at' => $openedAt->toIso8601String(),
            ];
            $capa = RegulatedMdrCapa::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $snapshot->study_site_id,
                'execution_release_id' => $release->id, 'reportability_snapshot_id' => $snapshot->id,
                'sequence' => $sequence, 'root_cause' => $data['root_cause'],
                'root_cause_method' => $data['root_cause_method'], 'owner_id' => $data['owner_id'],
                'target_close_date' => $data['target_close_date'],
                'definition_sha256' => hash('sha256', CanonicalJson::encode($definition)),
                'status' => 'open', 'opened_by' => $actor->id, 'opened_at' => $openedAt,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.capa_opened', $capa, [
                'capa_uuid' => $capa->uuid, 'sequence' => $capa->sequence,
                'definition_sha256' => $capa->definition_sha256,
            ], 'CAPA root-cause record opened under MDR reportability snapshot');

            return $capa;
        }, 3);
    }

    public function addAction(RegulatedMdrCapa $capa, User $actor, array $data): RegulatedMdrCapaAction
    {
        [$study] = $this->assertCapaScope($capa->study_id, $capa->study_site_id, $capa->execution_release_id, $actor);
        $this->assertOwner($study, $data['owner_id']);

        return DB::transaction(function () use ($capa, $actor, $data, $study): RegulatedMdrCapaAction {
            $lockedCapa = RegulatedMdrCapa::query()->lockForUpdate()->findOrFail($capa->id);
            if ($lockedCapa->status !== 'open') {
                throw ValidationException::withMessages(['capa' => 'Akcje można dodawać wyłącznie do otwartej CAPA.']);
            }
            $latestReview = RegulatedMdrCapaEffectivenessReview::query()
                ->where('capa_id', $lockedCapa->id)->lockForUpdate()->latest('sequence')->first();
            if ($latestReview?->outcome === 'effective') {
                throw ValidationException::withMessages(['capa' => 'Skutecznie zweryfikowana CAPA nie może otrzymać nowej akcji.']);
            }
            $actions = RegulatedMdrCapaAction::query()->where('capa_id', $lockedCapa->id)->lockForUpdate()->get();
            $sequence = ((int) $actions->max('sequence')) + 1;
            $action = RegulatedMdrCapaAction::query()->create([
                'uuid' => (string) Str::uuid(), 'capa_id' => $lockedCapa->id, 'study_id' => $study->id,
                'sequence' => $sequence, 'action_type' => $data['action_type'], 'description' => $data['description'],
                'owner_id' => $data['owner_id'], 'due_date' => $data['due_date'], 'created_by' => $actor->id,
                'status' => 'open',
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.capa_action_added', $action, [
                'capa_uuid' => $capa->uuid, 'action_uuid' => $action->uuid, 'sequence' => $action->sequence,
                'action_type' => $action->action_type,
            ], 'Controlled corrective/preventive action');

            return $action;
        }, 3);
    }

    public function completeAction(RegulatedMdrCapaAction $action, User $actor, string $evidence): RegulatedMdrCapaAction
    {
        $capa = RegulatedMdrCapa::query()->findOrFail($action->capa_id);
        [$study] = $this->assertCapaScope($capa->study_id, $capa->study_site_id, $capa->execution_release_id, $actor);

        return DB::transaction(function () use ($action, $actor, $evidence, $study): RegulatedMdrCapaAction {
            $locked = RegulatedMdrCapaAction::query()->lockForUpdate()->findOrFail($action->id);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['action' => 'Akcja została już zakończona.']);
            }
            $locked->update([
                'status' => 'completed', 'completion_evidence' => $evidence,
                'completion_sha256' => hash('sha256', $evidence), 'completed_by' => $actor->id,
                'completed_at' => CarbonImmutable::now('UTC'),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.capa_action_completed', $locked, [
                'action_uuid' => $locked->uuid, 'completion_sha256' => $locked->completion_sha256,
            ], 'CAPA action completion evidence frozen');

            return $locked->fresh();
        }, 3);
    }

    public function reviewEffectiveness(RegulatedMdrCapa $capa, User $actor, string $outcome, string $evidence): RegulatedMdrCapaEffectivenessReview
    {
        [$study] = $this->assertCapaScope($capa->study_id, $capa->study_site_id, $capa->execution_release_id, $actor);

        return DB::transaction(function () use ($capa, $actor, $outcome, $evidence, $study): RegulatedMdrCapaEffectivenessReview {
            $lockedCapa = RegulatedMdrCapa::query()->lockForUpdate()->findOrFail($capa->id);
            $actions = RegulatedMdrCapaAction::query()->where('capa_id', $lockedCapa->id)->lockForUpdate()->get();
            if ($lockedCapa->status !== 'open' || $actions->isEmpty() || $actions->contains('status', '!=', 'completed')) {
                throw ValidationException::withMessages(['capa' => 'Effectiveness review wymaga wszystkich akcji zakończonych.']);
            }
            $disallowedReviewers = $actions->pluck('owner_id')
                ->merge($actions->pluck('completed_by'))
                ->push($lockedCapa->opened_by)
                ->push($lockedCapa->owner_id)
                ->filter()->map(fn ($id): int => (int) $id)->unique();
            if ($disallowedReviewers->contains($actor->id)) {
                throw ValidationException::withMessages([
                    'reviewer' => 'Effectiveness review wymaga osoby niezależnej od otwarcia, ownership i wykonania CAPA.',
                ]);
            }
            $reviews = RegulatedMdrCapaEffectivenessReview::query()
                ->where('capa_id', $lockedCapa->id)->lockForUpdate()->get();
            if ($reviews->sortByDesc('sequence')->first()?->outcome === 'effective') {
                throw ValidationException::withMessages(['capa' => 'CAPA ma już skuteczne, końcowe effectiveness review.']);
            }
            $sequence = ((int) $reviews->max('sequence')) + 1;
            $reviewedAt = CarbonImmutable::now('UTC');
            $payload = [
                'capa_uuid' => $lockedCapa->uuid, 'sequence' => $sequence, 'outcome' => $outcome,
                'evidence' => $evidence, 'reviewed_by' => $actor->id, 'reviewed_at' => $reviewedAt->toIso8601String(),
            ];
            $review = RegulatedMdrCapaEffectivenessReview::query()->create([
                'uuid' => (string) Str::uuid(), 'capa_id' => $lockedCapa->id, 'study_id' => $study->id,
                'sequence' => $sequence, 'outcome' => $outcome, 'evidence' => $evidence,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'reviewed_by' => $actor->id, 'reviewed_at' => $reviewedAt,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.capa_effectiveness_reviewed', $review, [
                'capa_uuid' => $lockedCapa->uuid, 'outcome' => $review->outcome, 'payload_sha256' => $review->payload_sha256,
            ], 'Independent CAPA effectiveness evidence');

            return $review;
        }, 3);
    }

    public function closeCapa(RegulatedMdrCapa $capa, User $actor): RegulatedMdrCapa
    {
        [$study] = $this->assertCapaScope($capa->study_id, $capa->study_site_id, $capa->execution_release_id, $actor);

        return DB::transaction(function () use ($capa, $actor, $study): RegulatedMdrCapa {
            $lockedCapa = RegulatedMdrCapa::query()->lockForUpdate()->findOrFail($capa->id);
            $actions = RegulatedMdrCapaAction::query()->where('capa_id', $lockedCapa->id)->lockForUpdate()->get();
            $latest = RegulatedMdrCapaEffectivenessReview::query()
                ->where('capa_id', $lockedCapa->id)->lockForUpdate()->latest('sequence')->first();
            if ($lockedCapa->status !== 'open' || $actions->isEmpty() || $actions->contains('status', '!=', 'completed')
                || ! $latest || $latest->outcome !== 'effective'
                || in_array($actor->id, [$lockedCapa->opened_by, $lockedCapa->owner_id, $latest->reviewed_by], true)) {
                throw ValidationException::withMessages(['closure' => 'Zamknięcie wymaga zakończonych akcji, skutecznego review i niezależnego akceptanta.']);
            }
            $lockedCapa->update([
                'status' => 'closed', 'accepted_by' => $actor->id, 'accepted_at' => CarbonImmutable::now('UTC'),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.capa_closed', $lockedCapa, [
                'capa_uuid' => $lockedCapa->uuid, 'effectiveness_sha256' => $latest->payload_sha256,
            ], 'Independent CAPA closure after effectiveness confirmation');

            return $lockedCapa->fresh();
        }, 3);
    }

    private function assertRole(User $actor, Study $study, StudySite $site, StudyRole $role, bool $siteScoped): StudyMembership
    {
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $siteScoped ? $site : null);
        $membership = StudyMembership::query()
            ->where('study_id', $study->id)->where('user_id', $actor->id)->where('is_active', true)
            ->where('role', $role->value)
            ->when($siteScoped,
                fn ($query) => $query->where(fn ($scope) => $scope->whereNull('study_site_id')->orWhere('study_site_id', $site->id)),
                fn ($query) => $query->whereNull('study_site_id'))
            ->get()->first(fn (StudyMembership $candidate): bool => $candidate->hasCurrentTraining() && $candidate->hasCurrentAccessReview());
        abort_unless($membership, 403, "Ta czynność wymaga aktywnej roli {$role->value} we właściwym zakresie.");

        return $membership;
    }

    private function assertOwner(Study $study, int $ownerId): void
    {
        if (! StudyMembership::query()->where('study_id', $study->id)->where('user_id', $ownerId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['owner_id' => 'Owner musi mieć aktywną delegację w badaniu.']);
        }
    }

    private function assertCapaScope(int $studyId, int $siteId, int $releaseId, User $actor): array
    {
        $study = Study::query()->with('tenant')->findOrFail($studyId);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($siteId);
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $release = $this->executionGate->active($study, 'cip');
        if ($release->id !== $releaseId) {
            throw ValidationException::withMessages(['execution_release' => 'Operacja wymaga aktywnego CIP execution release.']);
        }

        return [$study, $release];
    }
}
