<?php

namespace App\Services\Regulated;

use App\Enums\SubjectProcessingPurpose;
use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\InboundClinicalMessage;
use App\Models\PerformanceResult;
use App\Models\RegulatedIvdrAnalysisPopulation;
use App\Models\RegulatedIvdrAnalysisSnapshot;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedSpecimen;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Privacy\PrivacyProcessingGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IvdrControlledResultService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly RegulatedExecutionGate $executionGate,
        private readonly AuditTrailService $audit,
        private readonly PrivacyProcessingGuard $privacy,
    ) {}

    public function stage(RegulatedLabRun $run, User $actor, array $data): RegulatedIvdrResultSource
    {
        $run->loadMissing(['assay.endpoint', 'specimen']);
        $study = Study::query()->with('tenant')->findOrFail($run->study_id);
        $this->assertSpecimensProcessingAllowed($study, [$run->specimen_id]);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($run->study_site_id);
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $site);
        $release = $this->executionGate->active($study, 'psp');
        $endpoint = $run->assay?->endpoint;
        if (! $endpoint || $run->execution_release_id !== $release->id || $run->status !== 'accepted'
            || $run->specimen?->study_site_id !== $site->id || $endpoint->plan_version_id !== $release->plan_version_id) {
            throw ValidationException::withMessages(['lab_run' => 'Źródło wyniku wymaga accepted run i endpointu z aktywnego PSP execution release.']);
        }
        if (! hash_equals(strtolower($data['source_payload_sha256']), hash('sha256', $data['source_payload']))) {
            throw ValidationException::withMessages(['source_payload_sha256' => 'Checksum źródłowego komunikatu nie jest zgodny.']);
        }

        $origin = [
            'clinical_integration_id' => null,
            'inbound_clinical_message_id' => null,
            'clinical_mapping_version_id' => null,
            'mapping_crf_form_id' => null,
            'external_identifier' => $data['external_identifier'] ?? null,
        ];
        $sourceEvidence = ['mode' => $data['source_mode'], 'external_identifier' => $origin['external_identifier']];
        if ($data['source_mode'] === 'authenticated_inbound') {
            $integration = ClinicalIntegration::query()->findOrFail($data['clinical_integration_id']);
            $message = InboundClinicalMessage::query()->findOrFail($data['inbound_clinical_message_id']);
            $mapping = ClinicalMappingVersion::query()->findOrFail($data['clinical_mapping_version_id']);
            if ($integration->study_id !== $study->id
                || ($integration->study_site_id !== null && $integration->study_site_id !== $site->id)
                || $integration->status !== 'active'
                || $message->clinical_integration_id !== $integration->id
                || $message->status !== 'received'
                || $message->validation_status !== 'locally_validated'
                || $message->payload === null
                || $mapping->clinical_integration_id !== $integration->id
                || $mapping->study_id !== $study->id
                || $mapping->status !== 'approved'
                || $mapping->approved_at === null
                || $mapping->approved_by === null
                || $mapping->approved_by === $mapping->created_by
                || ($mapping->effective_from !== null && $mapping->effective_from->isFuture())) {
                throw ValidationException::withMessages(['source' => 'Inbound wymaga aktywnej integracji, lokalnie zwalidowanego komunikatu i niezależnie zatwierdzonego mapowania.']);
            }
            if (! hash_equals($message->payload_sha256, $data['source_payload_sha256'])) {
                throw ValidationException::withMessages(['source_payload_sha256' => 'Checksum musi odpowiadać uwierzytelnionemu komunikatowi inbound.']);
            }
            $origin = [
                'clinical_integration_id' => $integration->id,
                'inbound_clinical_message_id' => $message->id,
                'clinical_mapping_version_id' => $mapping->id,
                'mapping_crf_form_id' => $mapping->crf_form_id,
                'external_identifier' => $message->external_message_id,
            ];
            $sourceEvidence = [
                'mode' => 'authenticated_inbound',
                'integration_uuid' => $integration->uuid,
                'message_uuid' => $message->uuid,
                'message_payload_sha256' => $message->payload_sha256,
                'mapping_uuid' => $mapping->uuid,
                'mapping_definition_sha256' => $mapping->definition_sha256,
            ];
        } elseif (blank($origin['external_identifier'])) {
            throw ValidationException::withMessages(['external_identifier' => 'Manualne źródło wymaga kontrolowanego identyfikatora dokumentu lub wpisu.']);
        }

        $stagedAt = CarbonImmutable::now('UTC');
        $snapshot = [
            'schema_version' => 'clinic-ivdr-result-source.v1',
            'study_uuid' => $study->uuid,
            'execution_release_uuid' => $release->uuid,
            'lab_run_uuid' => $run->uuid,
            'specimen_uuid' => $run->specimen->uuid,
            'endpoint_uuid' => $endpoint->uuid,
            'source' => $sourceEvidence,
            'source_payload_sha256' => strtolower($data['source_payload_sha256']),
            'proposed_value' => $data['proposed_value'] ?? null,
            'proposed_unit' => $data['proposed_unit'] ?? null,
            'staged_by' => $actor->id,
            'staged_at' => $stagedAt->toIso8601String(),
        ];

        $source = RegulatedIvdrResultSource::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'execution_release_id' => $release->id,
            'plan_version_id' => $release->plan_version_id,
            'plan_endpoint_id' => $endpoint->id,
            'lab_run_id' => $run->id,
            'specimen_id' => $run->specimen_id,
            'source_mode' => $data['source_mode'],
            ...$origin,
            'source_payload_sha256' => strtolower($data['source_payload_sha256']),
            'proposed_value' => $data['proposed_value'] ?? null,
            'proposed_unit' => $data['proposed_unit'] ?? null,
            'snapshot_payload' => $snapshot,
            'snapshot_sha256' => hash('sha256', CanonicalJson::encode($snapshot)),
            'status' => 'pending',
            'staged_by' => $actor->id,
            'staged_at' => $stagedAt,
        ]);
        $this->audit->record($study->tenant, $study, $actor, 'ivdr.result_source_staged', $source, [
            'source_uuid' => $source->uuid,
            'source_mode' => $source->source_mode,
            'snapshot_sha256' => $source->snapshot_sha256,
            'execution_release_uuid' => $release->uuid,
        ], 'Controlled IVDR inbound/manual source staged for independent reconciliation');

        return $source;
    }

    public function review(RegulatedIvdrResultSource $source, User $actor, string $decision, string $reason): RegulatedIvdrResultSource
    {
        $study = Study::query()->with('tenant')->findOrFail($source->study_id);
        $this->assertSpecimensProcessingAllowed($study, [$source->specimen_id]);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($source->study_site_id);
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $site);
        $release = $this->executionGate->active($study, 'psp');
        if ($source->execution_release_id !== $release->id || $source->status !== 'pending') {
            throw ValidationException::withMessages(['source' => 'Do review kwalifikuje się wyłącznie pending source z aktywnego execution release.']);
        }
        if ($source->staged_by === $actor->id) {
            throw ValidationException::withMessages(['reviewer' => 'Źródło musi zatwierdzić inna osoba niż maker.']);
        }

        return DB::transaction(function () use ($source, $actor, $decision, $reason, $study): RegulatedIvdrResultSource {
            $locked = RegulatedIvdrResultSource::query()->lockForUpdate()->findOrFail($source->id);
            if ($locked->status !== 'pending' || $locked->staged_by === $actor->id) {
                throw ValidationException::withMessages(['source' => 'Źródło zostało już rozstrzygnięte albo narusza maker-checker.']);
            }
            $locked->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => CarbonImmutable::now('UTC'),
                'review_reason' => $reason,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'ivdr.result_source_reviewed', $locked, [
                'source_uuid' => $locked->uuid,
                'decision' => $decision,
                'snapshot_sha256' => $locked->snapshot_sha256,
            ], $reason);

            return $locked->fresh();
        }, 3);
    }

    public function createAnalysis(Study $study, User $actor, array $data): RegulatedIvdrAnalysisSnapshot
    {
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY);
        $release = $this->executionGate->active($study, 'psp');
        $endpoint = RegulatedPlanEndpoint::query()
            ->where('study_id', $study->id)->where('plan_version_id', $release->plan_version_id)
            ->findOrFail($data['plan_endpoint_id']);
        $ids = array_values(array_unique(array_map('intval', $data['included_result_ids'])));
        $results = PerformanceResult::query()->with('resultSource')->whereIn('id', $ids)->orderBy('id')->get();
        if ($ids === [] || $results->count() !== count($ids)
            || $results->contains(fn (PerformanceResult $result): bool => $result->study_id !== $study->id
                || $result->execution_release_id !== $release->id || $result->plan_endpoint_id !== $endpoint->id
                || ! $result->resultSource || $result->resultSource->status !== 'approved')) {
            throw ValidationException::withMessages(['included_result_ids' => 'Analiza może obejmować tylko wyniki endpointu z aktywnego execution release.']);
        }
        if ($results->pluck('specimen_id')->unique()->count() !== $results->count()) {
            throw ValidationException::withMessages(['included_result_ids' => 'Snapshot wymaga jednego wybranego wyniku na próbkę.']);
        }
        $exclusions = collect($data['exclusions'] ?? [])->map(fn (array $row): array => [
            'specimen_id' => (int) $row['specimen_id'], 'reason' => trim($row['reason']),
        ]);
        $excludedSpecimenIds = $exclusions->pluck('specimen_id');
        if ($excludedSpecimenIds->unique()->count() !== $exclusions->count()
            || $exclusions->pluck('specimen_id')->intersect($results->pluck('specimen_id'))->isNotEmpty()
            || RegulatedSpecimen::query()->whereIn('id', $excludedSpecimenIds)
                ->where('study_id', $study->id)->where('execution_release_id', $release->id)->count() !== $exclusions->count()) {
            throw ValidationException::withMessages(['exclusions' => 'Wykluczenia muszą być unikalne, uzasadnione i należeć do tego badania.']);
        }
        $this->assertSpecimensProcessingAllowed(
            $study,
            $results->pluck('specimen_id')->merge($excludedSpecimenIds)->all(),
        );
        $counts = $results->countBy('validity');

        return DB::transaction(function () use ($study, $release, $endpoint, $results, $exclusions, $counts, $actor): RegulatedIvdrAnalysisSnapshot {
            Study::query()->lockForUpdate()->findOrFail($study->id);
            $versions = RegulatedIvdrAnalysisSnapshot::query()
                ->where('study_id', $study->id)->where('plan_endpoint_id', $endpoint->id)
                ->lockForUpdate()->get();
            $version = ((int) $versions->max('version')) + 1;
            $payload = [
                'schema_version' => 'clinic-ivdr-performance-analysis.v1',
                'study_uuid' => $study->uuid,
                'execution_release_uuid' => $release->uuid,
                'execution_manifest_sha256' => $release->manifest_sha256,
                'endpoint_uuid' => $endpoint->uuid,
                'endpoint_definition_sha256' => $endpoint->definition_sha256,
                'version' => $version,
                'results' => $results->map(fn (PerformanceResult $result): array => [
                    'uuid' => $result->uuid,
                    'specimen_id' => $result->specimen_id,
                    'validity' => $result->validity,
                    'source_payload_sha256' => $result->source_payload_sha256,
                    'result_source_snapshot_sha256' => $result->resultSource->snapshot_sha256,
                ])->values()->all(),
                'exclusions' => $exclusions->values()->all(),
                'created_by' => $actor->id,
                'created_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ];
            $snapshot = RegulatedIvdrAnalysisSnapshot::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'execution_release_id' => $release->id,
                'plan_version_id' => $release->plan_version_id,
                'plan_endpoint_id' => $endpoint->id,
                'version' => $version,
                'denominator' => $results->count() + $exclusions->count(),
                'included_count' => $results->count(),
                'excluded_count' => $exclusions->count(),
                'valid_count' => (int) ($counts['valid'] ?? 0),
                'invalid_count' => (int) ($counts['invalid'] ?? 0),
                'indeterminate_count' => (int) ($counts['indeterminate'] ?? 0),
                'snapshot_payload' => $payload,
                'snapshot_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'status' => 'building',
                'created_by' => $actor->id,
            ]);
            foreach ($results as $result) {
                RegulatedIvdrAnalysisPopulation::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'analysis_snapshot_id' => $snapshot->id,
                    'study_id' => $study->id,
                    'execution_release_id' => $release->id,
                    'plan_endpoint_id' => $endpoint->id,
                    'performance_result_id' => $result->id,
                    'specimen_id' => $result->specimen_id,
                    'disposition' => 'included',
                    'validity' => $result->validity,
                    'source_snapshot_sha256' => $result->resultSource->snapshot_sha256,
                ]);
            }
            foreach ($exclusions as $exclusion) {
                RegulatedIvdrAnalysisPopulation::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'analysis_snapshot_id' => $snapshot->id,
                    'study_id' => $study->id,
                    'execution_release_id' => $release->id,
                    'plan_endpoint_id' => $endpoint->id,
                    'specimen_id' => $exclusion['specimen_id'],
                    'disposition' => 'excluded',
                    'exclusion_reason' => $exclusion['reason'],
                ]);
            }
            $snapshot->update(['status' => 'draft']);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'ivdr.analysis_snapshot_created', $snapshot, [
                'snapshot_uuid' => $snapshot->uuid, 'snapshot_sha256' => $snapshot->snapshot_sha256,
                'denominator' => $snapshot->denominator, 'included_count' => $snapshot->included_count,
                'excluded_count' => $snapshot->excluded_count,
            ], 'Frozen IVDR performance analysis population and lineage');

            return $snapshot->fresh();
        }, 3);
    }

    public function approveAnalysis(RegulatedIvdrAnalysisSnapshot $snapshot, User $actor): RegulatedIvdrAnalysisSnapshot
    {
        $study = Study::query()->with('tenant')->findOrFail($snapshot->study_id);
        $this->assertAnalysisProcessingAllowed($study, $snapshot);
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY);
        $release = $this->executionGate->active($study, 'psp');
        if ($snapshot->execution_release_id !== $release->id || $snapshot->status !== 'draft' || $snapshot->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Snapshot musi być draftem aktywnego release i wymaga niezależnego checkera.']);
        }

        return DB::transaction(function () use ($snapshot, $actor, $study): RegulatedIvdrAnalysisSnapshot {
            $locked = RegulatedIvdrAnalysisSnapshot::query()->lockForUpdate()->findOrFail($snapshot->id);
            if ($locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Snapshot został już rozstrzygnięty albo narusza maker-checker.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => CarbonImmutable::now('UTC')]);
            $this->audit->record($study->tenant, $study, $actor, 'ivdr.analysis_snapshot_approved', $locked, [
                'snapshot_uuid' => $locked->uuid, 'snapshot_sha256' => $locked->snapshot_sha256,
            ], 'Independent approval of frozen IVDR performance analysis');

            return $locked->fresh();
        }, 3);
    }

    public function package(RegulatedIvdrAnalysisSnapshot $snapshot, User $actor): array
    {
        $study = Study::query()->findOrFail($snapshot->study_id);
        $this->assertAnalysisProcessingAllowed($study, $snapshot);
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY);
        if ($snapshot->status !== 'approved') {
            throw ValidationException::withMessages(['snapshot' => 'Pakiet raportowy wymaga zatwierdzonego snapshotu analizy.']);
        }

        return [
            'schema_version' => 'clinic-ivdr-performance-report.v1',
            'snapshot_uuid' => $snapshot->uuid,
            'snapshot_sha256' => $snapshot->snapshot_sha256,
            'status' => $snapshot->status,
            'counts' => [
                'denominator' => $snapshot->denominator,
                'included' => $snapshot->included_count,
                'excluded' => $snapshot->excluded_count,
                'valid' => $snapshot->valid_count,
                'invalid' => $snapshot->invalid_count,
                'indeterminate' => $snapshot->indeterminate_count,
            ],
            'lineage' => $snapshot->snapshot_payload,
            'approved_by' => $snapshot->approved_by,
            'approved_at' => $snapshot->approved_at?->toIso8601String(),
        ];
    }

    /** @param array<int, int|string|null> $specimenIds */
    private function assertSpecimensProcessingAllowed(Study $study, array $specimenIds): void
    {
        $ids = collect($specimenIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $subjectIds = RegulatedSpecimen::query()
            ->where('study_id', $study->id)
            ->whereIn('id', $ids)
            ->pluck('subject_id')
            ->filter()
            ->unique();
        $subjects = Subject::query()
            ->where('study_id', $study->id)
            ->whereIn('id', $subjectIds)
            ->get();

        foreach ($subjects as $subject) {
            $this->privacy->assertSubjectProcessingAllowed(
                $subject,
                SubjectProcessingPurpose::IvdrLaboratory,
            );
        }
    }

    private function assertAnalysisProcessingAllowed(
        Study $study,
        RegulatedIvdrAnalysisSnapshot $snapshot,
    ): void {
        $specimenIds = RegulatedIvdrAnalysisPopulation::query()
            ->where('analysis_snapshot_id', $snapshot->id)
            ->pluck('specimen_id')
            ->all();
        $this->assertSpecimensProcessingAllowed($study, $specimenIds);
    }
}
