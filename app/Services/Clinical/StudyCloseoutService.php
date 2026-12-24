<?php

namespace App\Services\Clinical;

use App\Enums\FormStatus;
use App\Models\Study;
use App\Models\StudyCloseoutApproval;
use App\Models\StudyCloseoutSnapshot;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\DataManagement\ClinicalReconstructionPackageService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudyCloseoutService
{
    public function __construct(
        private readonly ActiveStudyBuildGate $builds,
        private readonly ClinicalReconstructionPackageService $reconstruction,
        private readonly AuditTrailService $audit,
    ) {}

    public function prepare(
        Study $study,
        User $maker,
        string $password,
        string $reason,
        Request $request,
    ): StudyCloseoutSnapshot {
        $this->reauthenticate($maker, $password);

        return DB::transaction(function () use ($study, $maker, $reason, $request): StudyCloseoutSnapshot {
            $locked = Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
            $this->assertCloseoutDelegation($locked, $maker);
            $snapshot = $this->buildGateSnapshot($locked);
            $generation = $locked->lock_generation + 1;
            if (StudyCloseoutSnapshot::query()->where('study_id', $locked->id)->where('lock_generation', $generation)->exists()) {
                throw ValidationException::withMessages([
                    'closeout' => 'Dla tej generacji istnieje już immutable closeout snapshot.',
                ]);
            }
            $package = $this->reconstruction->buildForStudy($locked);
            $manifest = [
                'contract' => 'clinic-closeout-manifest.v1',
                'study_uuid' => $locked->uuid,
                'study_build_uuid' => $snapshot['study_build_uuid'],
                'study_build_manifest_sha256' => $snapshot['study_build_manifest_sha256'],
                'lock_generation' => $generation,
                'gate_snapshot_sha256' => hash('sha256', CanonicalJson::encode($snapshot)),
                'reconstruction_package_sha256' => hash('sha256', CanonicalJson::encode($package)),
                'reconstruction_manifest_sha256' => $package['manifest_sha256'],
            ];
            $record = StudyCloseoutSnapshot::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $locked->id,
                'study_build_release_id' => $locked->active_study_build_release_id,
                'lock_generation' => $generation,
                'snapshot' => $snapshot,
                'snapshot_sha256' => $manifest['gate_snapshot_sha256'],
                'reconstruction_package' => $package,
                'reconstruction_sha256' => $manifest['reconstruction_package_sha256'],
                'manifest' => $manifest,
                'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
                'reason' => $reason,
                'made_by' => $maker->id,
                'made_at' => now(),
            ]);
            $this->audit->record(
                $locked->tenant,
                $locked,
                $maker,
                'study.closeout_snapshot_prepared',
                $record,
                [
                    'lock_generation' => $generation,
                    'snapshot_sha256' => $record->snapshot_sha256,
                    'manifest_sha256' => $record->manifest_sha256,
                    'reconstruction_sha256' => $record->reconstruction_sha256,
                ],
                $reason,
                $request,
            );

            return $record;
        }, 3);
    }

    public function approve(
        StudyCloseoutSnapshot $snapshot,
        User $checker,
        string $password,
        string $attestation,
        Request $request,
    ): StudyCloseoutApproval {
        $this->reauthenticate($checker, $password);

        return DB::transaction(function () use ($snapshot, $checker, $attestation, $request): StudyCloseoutApproval {
            $locked = StudyCloseoutSnapshot::query()->whereKey($snapshot->id)
                ->lockForUpdate()->with('study.tenant')->firstOrFail();
            if ($locked->made_by === $checker->id) {
                throw ValidationException::withMessages(['checker' => 'Maker nie może zatwierdzić własnego closeout snapshot.']);
            }
            $this->assertCloseoutDelegation($locked->study, $checker);
            if ($locked->approval()->exists()) {
                throw ValidationException::withMessages(['closeout' => 'Closeout snapshot został już rozstrzygnięty.']);
            }
            $current = $this->buildGateSnapshot($locked->study);
            if (! hash_equals($locked->snapshot_sha256, hash('sha256', CanonicalJson::encode($current)))) {
                throw ValidationException::withMessages(['closeout' => 'Stan badania zmienił się po utworzeniu snapshotu.']);
            }
            $authenticatedAt = now();
            $approvalPayload = [
                'snapshot_uuid' => $locked->uuid,
                'snapshot_sha256' => $locked->snapshot_sha256,
                'manifest_sha256' => $locked->manifest_sha256,
                'checker_uuid' => $checker->uuid,
                'authentication_method' => 'password_reauthentication',
                'authenticated_at' => $authenticatedAt->utc()->toIso8601String(),
                'attestation' => $attestation,
            ];
            $approval = StudyCloseoutApproval::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_closeout_snapshot_id' => $locked->id,
                'study_id' => $locked->study_id,
                'approved_by' => $checker->id,
                'authentication_method' => 'password_reauthentication',
                'authenticated_at' => $authenticatedAt,
                'attestation' => $attestation,
                'snapshot_sha256' => $locked->snapshot_sha256,
                'manifest_sha256' => $locked->manifest_sha256,
                'approval_sha256' => hash('sha256', CanonicalJson::encode($approvalPayload)),
                'approved_at' => now(),
            ]);
            $this->audit->record(
                $locked->study->tenant,
                $locked->study,
                $checker,
                'study.closeout_snapshot_approved',
                $approval,
                [
                    'snapshot_uuid' => $locked->uuid,
                    'snapshot_sha256' => $locked->snapshot_sha256,
                    'manifest_sha256' => $locked->manifest_sha256,
                    'approval_sha256' => $approval->approval_sha256,
                ],
                $attestation,
                $request,
            );

            return $approval;
        }, 3);
    }

    public function assertApprovedForLock(Study $study): StudyCloseoutSnapshot
    {
        return $this->assertApproved($study, $study->lock_generation + 1);
    }

    public function assertApprovedForClose(Study $study): StudyCloseoutSnapshot
    {
        return $this->assertApproved($study, $study->lock_generation);
    }

    /** @return array<string, mixed> */
    public function buildGateSnapshot(Study $study): array
    {
        $study->loadMissing('activeBuildRelease');
        $build = $this->builds->assertActive($study);
        if ($build === null) {
            throw ValidationException::withMessages(['study_build' => 'Closeout wymaga aktywnego, zatwierdzonego builda.']);
        }

        $counts = [
            'outstanding_required_expectations' => DB::table('crf_form_expectations')
                ->where('study_id', $study->id)->where('required', true)->whereNull('fulfilled_at')
                ->where('status', '!=', 'not_applicable')->count(),
            'overdue_expectations' => DB::table('crf_form_expectations')
                ->where('study_id', $study->id)->where('status', 'overdue')->whereNull('fulfilled_at')->count(),
            'open_queries' => DB::table('data_queries')
                ->join('crf_form_instances', 'crf_form_instances.id', '=', 'data_queries.crf_form_instance_id')
                ->where('crf_form_instances.study_id', $study->id)
                ->whereIn('data_queries.status', ['open', 'answered'])->count(),
            'pending_form_unlocks' => DB::table('crf_unlock_requests')
                ->join('crf_form_instances', 'crf_form_instances.id', '=', 'crf_unlock_requests.crf_form_instance_id')
                ->where('crf_form_instances.study_id', $study->id)
                ->where('crf_unlock_requests.status', 'pending')->count(),
            'pending_study_unlocks' => DB::table('study_unlock_requests')
                ->where('study_id', $study->id)->where('status', 'pending')->count(),
            'blocking_reconsent' => DB::table('reconsent_tasks')
                ->where('study_id', $study->id)->whereIn('status', ['pending', 'overdue', 'declined'])->count(),
            'open_critical_deviations' => DB::table('protocol_deviations')
                ->where('study_id', $study->id)->where('priority', 'critical')->where('status', '!=', 'closed')->count(),
            'unlocked_forms' => DB::table('crf_form_instances')
                ->where('study_id', $study->id)->where('status', '!=', FormStatus::Locked->value)->count(),
            'missing_signature_sets' => $this->missingSignatureSets($study),
            'integration_reconciliation_pending_or_exception' => $this->countForStudy(
                'clinical_reconciliation_items', $study,
                fn (Builder $query): Builder => $query->whereNotIn('status', ['applied', 'rejected']),
            ),
            'participant_evidence_staged_or_quarantined' => $this->countForStudy(
                'participant_evidence_envelopes', $study,
                fn (Builder $query): Builder => $query->whereNotIn('status', ['accepted', 'rejected']),
            ),
            'medical_coding_proposed' => $this->countForStudy(
                'medical_coding_assignments', $study,
                fn (Builder $query): Builder => $query->whereNotIn('status', ['approved', 'rejected', 'superseded']),
            ),
            'safety_cases_initial_not_finalized' => $this->countForStudy(
                'regulated_safety_cases', $study,
                fn (Builder $query): Builder => $query->whereNull('initial_finalized_at'),
            ),
            'safety_cases_missing_canonical_version' => $this->countWhenTables(
                ['regulated_safety_cases', 'regulated_safety_case_versions'],
                fn (): Builder => DB::table('regulated_safety_cases as safety_case')
                    ->where('safety_case.study_id', $study->id)
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('regulated_safety_case_versions as version')
                        ->whereColumn('version.safety_case_id', 'safety_case.id')),
            ),
            'safety_followups_missing_canonical_version' => $this->countWhenTables(
                ['regulated_safety_cases', 'regulated_safety_followups', 'regulated_safety_case_versions'],
                fn (): Builder => DB::table('regulated_safety_followups as followup')
                    ->join('regulated_safety_cases as safety_case', 'safety_case.id', '=', 'followup.safety_case_id')
                    ->where('safety_case.study_id', $study->id)
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('regulated_safety_case_versions as version')
                        ->whereColumn('version.source_followup_id', 'followup.id')),
            ),
            'safety_versions_missing_assessment_pair' => $this->countWhenTables(
                ['regulated_safety_case_versions', 'regulated_safety_assessments'],
                fn (): Builder => DB::table('regulated_safety_case_versions as version')
                    ->where('version.study_id', $study->id)
                    ->where(function (Builder $query): void {
                        $query->whereNotExists(fn (Builder $subquery): Builder => $subquery->selectRaw('1')
                            ->from('regulated_safety_assessments as assessment')
                            ->whereColumn('assessment.safety_case_version_id', 'version.id')
                            ->where('assessment.assessment_type', 'investigator'))
                            ->orWhereNotExists(fn (Builder $subquery): Builder => $subquery->selectRaw('1')
                                ->from('regulated_safety_assessments as assessment')
                                ->whereColumn('assessment.safety_case_version_id', 'version.id')
                                ->where('assessment.assessment_type', 'sponsor'));
                    }),
            ),
            'safety_versions_missing_approved_medical_review' => $this->countWhenTables(
                ['regulated_safety_case_versions', 'regulated_safety_medical_reviews'],
                fn (): Builder => DB::table('regulated_safety_case_versions as version')
                    ->where('version.study_id', $study->id)
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('regulated_safety_medical_reviews as review')
                        ->whereColumn('review.safety_case_version_id', 'version.id')
                        ->where('review.decision', 'approved')),
            ),
            'safety_versions_missing_susar_decision' => $this->countWhenTables(
                ['regulated_safety_case_versions', 'regulated_susar_snapshots'],
                fn (): Builder => DB::table('regulated_safety_case_versions as version')
                    ->where('version.study_id', $study->id)
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('regulated_susar_snapshots as snapshot')
                        ->whereColumn('snapshot.safety_case_version_id', 'version.id')),
            ),
            'susar_decisions_missing_acknowledged_e2b' => $this->countWhenTables(
                ['regulated_susar_snapshots', 'regulated_e2b_transmissions'],
                fn (): Builder => DB::table('regulated_susar_snapshots as snapshot')
                    ->where('snapshot.study_id', $study->id)->where('snapshot.decision', 'susar')
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('regulated_e2b_transmissions as transmission')
                        ->whereColumn('transmission.susar_snapshot_id', 'snapshot.id')
                        ->where('transmission.status', 'ack')),
            ),
            'e2b_transmissions_not_acknowledged' => $this->countForStudy(
                'regulated_e2b_transmissions', $study,
                fn (Builder $query): Builder => $query->where('status', '!=', 'ack'),
            ),
            'e2b_outbox_not_delivered' => $this->countWhenTables(
                ['regulated_e2b_outbox', 'regulated_e2b_transmissions'],
                fn (): Builder => DB::table('regulated_e2b_outbox')
                    ->join('regulated_e2b_transmissions', 'regulated_e2b_transmissions.id', '=', 'regulated_e2b_outbox.transmission_id')
                    ->where('regulated_e2b_transmissions.study_id', $study->id)
                    ->where('regulated_e2b_outbox.status', '!=', 'delivered'),
            ),
            'pv_reconciliations_unapproved' => $this->unapprovedPvReconciliations($study),
            'pv_v2_open_items' => $this->countWhenTables(
                ['regulated_pv_reconciliation_items', 'regulated_pv_reconciliation_runs'],
                fn (): Builder => DB::table('regulated_pv_reconciliation_items')
                    ->join('regulated_pv_reconciliation_runs', 'regulated_pv_reconciliation_runs.id', '=', 'regulated_pv_reconciliation_items.reconciliation_run_id')
                    ->where('regulated_pv_reconciliation_runs.study_id', $study->id)
                    ->whereNotIn('regulated_pv_reconciliation_items.status', ['matched', 'resolved']),
            ),
            'imp_shipments_quarantined' => $this->countForStudy(
                'regulated_imp_shipments', $study,
                fn (Builder $query): Builder => $query->where('status', 'quarantined'),
            ),
            'imp_reconciliations_unapproved' => $this->countForStudy(
                'regulated_imp_reconciliations', $study,
                fn (Builder $query): Builder => $query->where(function (Builder $query): void {
                    $query->where('status', '!=', 'approved')->orWhereNull('approved_by')->orWhereNull('approved_at');
                }),
            ),
            'blind_break_retrospective_reviews_pending' => $this->countWhenTables(
                ['regulated_emergency_unblind_disclosures', 'regulated_emergency_unblind_reviews'],
                fn (): Builder => DB::table('regulated_emergency_unblind_disclosures')
                    ->leftJoin('regulated_emergency_unblind_reviews', 'regulated_emergency_unblind_reviews.disclosure_id', '=', 'regulated_emergency_unblind_disclosures.id')
                    ->where('regulated_emergency_unblind_disclosures.study_id', $study->id)
                    ->whereNull('regulated_emergency_unblind_reviews.id'),
            ),
            'mdr_reportability_pending' => $this->pendingMdrReportability($study),
            'mdr_capas_open' => $this->countForStudy(
                'regulated_mdr_capas', $study,
                fn (Builder $query): Builder => $query->where('status', '!=', 'closed'),
            ),
            'ivdr_result_sources_pending' => $this->countForStudy(
                'regulated_ivdr_result_sources', $study,
                fn (Builder $query): Builder => $query->whereNotIn('status', ['approved', 'rejected']),
            ),
            'ivdr_analysis_snapshots_draft' => $this->countForStudy(
                'regulated_ivdr_analysis_snapshots', $study,
                fn (Builder $query): Builder => $query->where('status', '!=', 'approved'),
            ),
            'monitoring_findings_not_closed' => $this->countForStudy(
                'monitoring_findings', $study,
                fn (Builder $query): Builder => $query->where('status', '!=', 'closed'),
            ),
            'monitoring_capas_not_verified' => $this->countWhenTables(
                ['monitoring_capa_actions', 'monitoring_findings'],
                fn (): Builder => DB::table('monitoring_capa_actions')
                    ->join('monitoring_findings', 'monitoring_findings.id', '=', 'monitoring_capa_actions.monitoring_finding_id')
                    ->where('monitoring_findings.study_id', $study->id)
                    ->where('monitoring_capa_actions.status', '!=', 'verified'),
            ),
        ];
        $blockers = array_filter($counts, fn (int $count): bool => $count > 0);
        if ($blockers !== []) {
            throw ValidationException::withMessages([
                'closeout' => 'Closeout gate zablokowany: '.collect($blockers)->map(
                    fn (int $count, string $key): string => "{$key}={$count}",
                )->implode(', '),
            ]);
        }

        return [
            'contract' => 'clinic-closeout-gate.v1',
            'study_uuid' => $study->uuid,
            'study_build_uuid' => $build->uuid,
            'study_build_manifest_sha256' => $build->manifest_sha256,
            'counts' => $counts,
            'form_set_sha256' => hash('sha256', CanonicalJson::encode(
                DB::table('crf_form_instances')->where('study_id', $study->id)->orderBy('id')
                    ->get(['uuid', 'revision', 'signature_generation', 'status', 'data_sha256'])->map(fn ($row) => (array) $row)->all(),
            )),
            'consent_set_sha256' => hash('sha256', CanonicalJson::encode(
                DB::table('subject_consents')->join('subjects', 'subjects.id', '=', 'subject_consents.subject_id')
                    ->where('subjects.study_id', $study->id)->orderBy('subject_consents.id')
                    ->get(['subject_consents.uuid', 'subject_consents.status', 'subject_consents.document_sha256', 'subject_consents.decision_evidence_sha256'])
                    ->map(fn ($row) => (array) $row)->all(),
            )),
        ];
    }

    private function assertApproved(Study $study, int $generation): StudyCloseoutSnapshot
    {
        $study->loadMissing('tenant', 'activeBuildRelease');
        $snapshot = StudyCloseoutSnapshot::query()
            ->where('study_id', $study->id)
            ->where('lock_generation', $generation)
            ->whereHas('approval')
            ->with('approval.approver', 'maker', 'build')
            ->first();
        if (! $snapshot) {
            throw ValidationException::withMessages([
                'closeout' => 'Wymagany jest aktualny closeout snapshot zatwierdzony przez niezależnego checkera.',
            ]);
        }
        try {
            $storedGate = $snapshot->snapshot;
            $package = $snapshot->reconstruction_package;
            $manifest = $snapshot->manifest;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'closeout' => 'Nie można odszyfrować lub odczytać zatwierdzonego closeout evidence.',
            ]);
        }
        $approval = $snapshot->approval;
        $maker = $snapshot->maker;
        $checker = $approval?->approver;
        if (! is_array($storedGate) || ! is_array($package) || ! is_array($manifest)
            || ! $approval || ! $maker || ! $checker || ! $snapshot->build
            || $snapshot->lock_generation !== $generation
            || $snapshot->study_build_release_id !== $study->active_study_build_release_id
            || $snapshot->build->study_id !== $study->id || $snapshot->build->status !== 'approved'
            || $snapshot->build->protocol_version !== $study->protocol_version
            || $maker->tenant_id !== $study->tenant_id || $checker->tenant_id !== $study->tenant_id
            || $snapshot->made_by === $approval->approved_by
            || trim((string) $snapshot->reason) === '' || trim((string) $approval->attestation) === '') {
            throw ValidationException::withMessages(['closeout' => 'Powiązania closeout evidence są nieprawidłowe.']);
        }
        $this->assertCloseoutDelegation($study, $maker);
        $this->assertCloseoutDelegation($study, $checker);

        $storedGateSha = hash('sha256', CanonicalJson::encode($storedGate));
        $packageSha = hash('sha256', CanonicalJson::encode($package));
        $manifestSha = hash('sha256', CanonicalJson::encode($manifest));
        $packageVerification = $this->reconstruction->verify($package);
        $packageStudyUuid = ($package['contract'] ?? null) === ClinicalReconstructionPackageService::CONTRACT
            ? ($package['scope']['study_uuid'] ?? null)
            : ($package['payload']['study']['uuid'] ?? null);
        $packageTenantUuid = ($package['contract'] ?? null) === ClinicalReconstructionPackageService::CONTRACT
            ? ($package['scope']['tenant_uuid'] ?? null)
            : ($package['payload']['study']['tenant_uuid'] ?? $study->tenant->uuid);
        if (! $this->sameHash($snapshot->snapshot_sha256, $storedGateSha)
            || ! $this->sameHash($snapshot->reconstruction_sha256, $packageSha)
            || ! $this->sameHash($snapshot->manifest_sha256, $manifestSha)
            || ! $packageVerification['valid']
            || ! $this->sameHash($packageVerification['package_sha256'], $snapshot->reconstruction_sha256)
            || $packageStudyUuid !== $study->uuid
            || $packageTenantUuid !== $study->tenant->uuid
            || ($manifest['contract'] ?? null) !== 'clinic-closeout-manifest.v1'
            || ($manifest['study_uuid'] ?? null) !== $study->uuid
            || ($manifest['study_build_uuid'] ?? null) !== $snapshot->build->uuid
            || ! $this->sameHash($manifest['study_build_manifest_sha256'] ?? null, $snapshot->build->manifest_sha256)
            || (int) ($manifest['lock_generation'] ?? -1) !== $generation
            || ! $this->sameHash($manifest['gate_snapshot_sha256'] ?? null, $snapshot->snapshot_sha256)
            || ! $this->sameHash($manifest['reconstruction_package_sha256'] ?? null, $snapshot->reconstruction_sha256)
            || ! $this->sameHash($manifest['reconstruction_manifest_sha256'] ?? null, $package['manifest_sha256'] ?? null)) {
            throw ValidationException::withMessages([
                'closeout' => 'Integralność closeout snapshot, manifestu lub pakietu rekonstrukcyjnego jest naruszona.',
            ]);
        }

        if ($approval->study_id !== $study->id
            || $approval->study_closeout_snapshot_id !== $snapshot->id
            || $approval->authentication_method !== 'password_reauthentication'
            || ! $approval->authenticated_at || ! $approval->approved_at
            || $approval->approved_at->lt($approval->authenticated_at)
            || ($snapshot->made_at && $approval->authenticated_at->lt($snapshot->made_at))
            || ! $this->sameHash($approval->snapshot_sha256, $snapshot->snapshot_sha256)
            || ! $this->sameHash($approval->manifest_sha256, $snapshot->manifest_sha256)) {
            throw ValidationException::withMessages(['closeout' => 'Dowód niezależnego zatwierdzenia closeoutu jest nieprawidłowy.']);
        }
        $approvalPayload = [
            'snapshot_uuid' => $snapshot->uuid,
            'snapshot_sha256' => $approval->snapshot_sha256,
            'manifest_sha256' => $approval->manifest_sha256,
            'checker_uuid' => $checker->uuid,
            'authentication_method' => $approval->authentication_method,
            'authenticated_at' => $approval->authenticated_at->utc()->toIso8601String(),
            'attestation' => $approval->attestation,
        ];
        if (! $this->sameHash(
            $approval->approval_sha256,
            hash('sha256', CanonicalJson::encode($approvalPayload)),
        )) {
            throw ValidationException::withMessages(['closeout' => 'Hash niezależnego zatwierdzenia closeoutu jest nieprawidłowy.']);
        }

        $current = $this->buildGateSnapshot($study);
        if (! $this->sameHash($snapshot->snapshot_sha256, hash('sha256', CanonicalJson::encode($current)))) {
            throw ValidationException::withMessages(['closeout' => 'Zatwierdzony closeout snapshot jest nieaktualny.']);
        }

        return $snapshot;
    }

    private function sameHash(mixed $expected, mixed $actual): bool
    {
        return is_string($expected) && is_string($actual)
            && preg_match('/^[0-9a-f]{64}$/', $expected) === 1
            && preg_match('/^[0-9a-f]{64}$/', $actual) === 1
            && hash_equals($expected, $actual);
    }

    private function missingSignatureSets(Study $study): int
    {
        $missing = 0;
        $instances = $study->subjects()->with('visits.formInstances.signatures.invalidation')->get()
            ->flatMap(fn ($subject) => $subject->visits)
            ->flatMap(fn ($visit) => $visit->formInstances);
        foreach ($instances as $instance) {
            foreach (['investigator_approval', 'data_management_approval'] as $meaning) {
                $valid = $instance->signatures
                    ->where('generation', $instance->signature_generation)
                    ->where('meaning', $meaning)
                    ->where('signature_version', '>=', 2)
                    ->first(fn ($signature): bool => $signature->invalidation === null);
                if (! $valid) {
                    $missing++;
                }
            }
        }

        return $missing;
    }

    private function unapprovedPvReconciliations(Study $study): int
    {
        return $this->countForStudy(
            'regulated_pv_reconciliations',
            $study,
            fn (Builder $query): Builder => $query->where(function (Builder $query): void {
                $query->where('status', '!=', 'approved')->orWhereNull('approved_by')->orWhereNull('approved_at');
            }),
        ) + $this->countForStudy(
            'regulated_pv_reconciliation_runs',
            $study,
            fn (Builder $query): Builder => $query->where(function (Builder $query): void {
                $query->where('status', '!=', 'approved')->orWhereNull('approved_by')->orWhereNull('approved_at');
            }),
        );
    }

    private function pendingMdrReportability(Study $study): int
    {
        return $this->countForStudy(
            'regulated_device_incidents',
            $study,
            fn (Builder $query): Builder => $query->whereNotIn('reportability', ['reportable', 'not_reportable']),
        ) + $this->countForStudy(
            'regulated_mdr_reportability_snapshots',
            $study,
            fn (Builder $query): Builder => $query->whereNotIn('reportability', ['reportable', 'not_reportable']),
        );
    }

    private function countForStudy(string $table, Study $study, Closure $scope): int
    {
        return $this->countWhenTables([$table], function () use ($table, $study, $scope): Builder {
            $query = DB::table($table)->where('study_id', $study->id);

            return $scope($query);
        });
    }

    /** @param array<int, string> $tables */
    private function countWhenTables(array $tables, Closure $query): int
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return 0;
            }
        }

        return (int) $query()->count();
    }

    private function reauthenticate(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }
    }

    private function assertCloseoutDelegation(Study $study, User $user): void
    {
        $membership = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->whereNull('study_site_id')
            ->where('is_active', true)
            ->whereIn('role', ['sponsor_admin', 'data_manager'])
            ->whereNotNull('training_confirmed_at')
            ->where(fn ($query) => $query->whereNull('training_expires_at')->orWhere('training_expires_at', '>', now()))
            ->first();
        if (! $membership || ! $membership->hasCurrentAccessReview()) {
            throw ValidationException::withMessages([
                'closeout' => 'Closeout wymaga aktywnej, przeszkolonej i aktualnie zweryfikowanej delegacji.',
            ]);
        }
    }
}
