<?php

namespace App\Services\Monitoring;

use App\Models\MonitoringFinding;
use App\Models\MonitoringPlanRelease;
use App\Models\MonitoringRiskSnapshot;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MonitoringRiskService
{
    public function __construct(
        private readonly ClinicalAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function snapshot(
        Study $study,
        ?StudySite $site,
        User $actor,
        CarbonImmutable $cutoff,
        ?Request $request = null,
    ): MonitoringRiskSnapshot {
        if ($site && $site->study_id !== $study->id) {
            abort(404);
        }
        $this->assertMonitor($actor, $study, $site);
        $cutoff = $cutoff->utc();
        if ($cutoff->isFuture()) {
            throw ValidationException::withMessages(['cutoff_at' => 'Cutoff snapshotu nie może być w przyszłości.']);
        }
        if ($cutoff->lessThan(CarbonImmutable::now('UTC')->subMinutes(5))) {
            throw ValidationException::withMessages([
                'cutoff_at' => 'Snapshot KRI/QTL jest bieżący; historyczny stan odczytuj z wcześniej utrwalonego snapshotu.',
            ]);
        }
        $scopeKey = $site ? 'site:'.$site->uuid : 'study';
        $parentTransactionLevel = DB::connection()->transactionLevel();

        return DB::transaction(function () use ($study, $site, $actor, $cutoff, $request, $scopeKey, $parentTransactionLevel): MonitoringRiskSnapshot {
            $isolation = $this->configureSnapshotIsolation($parentTransactionLevel);
            $lockedPlan = MonitoringPlanRelease::query()
                ->where('study_id', $study->id)
                ->where('status', 'approved')
                ->latest('version')
                ->lockForUpdate()
                ->first();
            $lockedStudy = Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
            if (! $lockedPlan || $lockedStudy->active_study_build_release_id !== $lockedPlan->study_build_release_id) {
                throw ValidationException::withMessages(['monitoring_plan' => 'Brak zatwierdzonego monitoring plan dla aktywnego study build.']);
            }
            $existing = MonitoringRiskSnapshot::query()
                ->where('monitoring_plan_release_id', $lockedPlan->id)
                ->where('scope_key', $scopeKey)
                ->where('cutoff_at', $cutoff)
                ->first();
            if ($existing) {
                return $existing;
            }
            [$counts, $sourceHighWater] = $this->counts($lockedStudy, $site, $cutoff, $isolation);
            [$metrics, $breaches, $score, $level] = $this->evaluate($lockedPlan->metric_definitions, $counts);
            $generatedAt = CarbonImmutable::now('UTC');
            $uuid = (string) Str::uuid();
            $document = [
                'contract' => 'clinic-monitoring-risk-snapshot.v1',
                'uuid' => $uuid,
                'study_uuid' => $lockedStudy->uuid,
                'site_uuid' => $site?->uuid,
                'scope_key' => $scopeKey,
                'monitoring_plan_uuid' => $lockedPlan->uuid,
                'monitoring_plan_sha256' => $lockedPlan->plan_sha256,
                'study_build_release_id' => $lockedPlan->study_build_release_id,
                'cutoff_at' => $cutoff->toIso8601String(),
                'source_counts' => $counts,
                'source_high_water' => $sourceHighWater,
                'metrics' => $metrics,
                'breaches' => $breaches,
                'risk_score' => $score,
                'risk_level' => $level,
                'generated_by' => $actor->uuid,
                'generated_at' => $generatedAt->toIso8601String(),
            ];
            $snapshot = MonitoringRiskSnapshot::query()->create([
                'uuid' => $uuid,
                'study_id' => $lockedStudy->id,
                'study_site_id' => $site?->id,
                'monitoring_plan_release_id' => $lockedPlan->id,
                'study_build_release_id' => $lockedPlan->study_build_release_id,
                'scope_key' => $scopeKey,
                'cutoff_at' => $cutoff,
                'source_counts' => $counts,
                'source_high_water' => $sourceHighWater,
                'metrics' => $metrics,
                'breaches' => $breaches,
                'risk_score' => $score,
                'risk_level' => $level,
                'snapshot_sha256' => hash('sha256', CanonicalJson::encode($document)),
                'generated_by' => $actor->id,
                'generated_at' => $generatedAt,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'monitoring.risk_snapshot_generated', $snapshot, [
                'site_uuid' => $site?->uuid,
                'cutoff_at' => $cutoff->toIso8601String(),
                'risk_level' => $level,
                'risk_score' => $score,
                'breach_keys' => collect($breaches)->pluck('key')->all(),
                'source_high_water_sha256' => hash('sha256', CanonicalJson::encode($sourceHighWater)),
                'snapshot_sha256' => $snapshot->snapshot_sha256,
            ], 'Immutable KRI/QTL monitoring snapshot', $request);

            return $snapshot;
        }, 3);
    }

    public function worklist(Study $study, User $actor): array
    {
        $this->access->assertStudy($actor, $study, 'study.read');
        $siteIds = $this->access->visibleSiteIds($actor, $study);

        return [
            'plan' => MonitoringPlanRelease::query()->where('study_id', $study->id)->where('status', 'approved')->latest('version')->first(),
            'latest_snapshots' => MonitoringRiskSnapshot::query()
                ->where('study_id', $study->id)
                ->when($siteIds !== null, fn ($query) => $query->whereIn('study_site_id', $siteIds))
                ->latest('cutoff_at')->limit(100)->get(),
            'findings' => MonitoringFinding::query()
                ->where('study_id', $study->id)
                ->where('status', '!=', 'closed')
                ->when($siteIds !== null, fn ($query) => $query->whereIn('study_site_id', $siteIds))
                ->with('capaActions')->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END")
                ->orderBy('due_at')->limit(200)->get(),
        ];
    }

    private function assertMonitor(User $actor, Study $study, ?StudySite $site): void
    {
        if ($this->access->allowsStudy($actor, $study, 'study.manage')) {
            return;
        }
        $this->access->assertStudy($actor, $study, 'monitoring.verify', $site);
        if ($site === null) {
            $visible = $this->access->visibleSiteIds($actor, $study);
            abort_unless($visible === null, 403, 'Snapshot całego badania wymaga globalnego zakresu monitoringu.');
        }
    }

    private function configureSnapshotIsolation(int $parentTransactionLevel): string
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql' && $parentTransactionLevel === 0) {
            // This is deliberately the first statement in the transaction. It
            // gives every source query one PostgreSQL MVCC view; the recorded
            // high-water marks additionally make the evidence boundary explicit.
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return 'repeatable_read';
        }

        if ($driver === 'pgsql') {
            return 'ambient_transaction_with_high_water';
        }

        return $driver === 'sqlite'
            ? 'sqlite_transaction_with_high_water'
            : 'transaction_with_high_water';
    }

    private function counts(
        Study $study,
        ?StudySite $site,
        CarbonImmutable $cutoff,
        string $isolation,
    ): array {
        $scopeSubjects = function (QueryBuilder $query) use ($study, $site, $cutoff): void {
            $query->where('subjects.study_id', $study->id)
                ->when($site, fn (QueryBuilder $query) => $query->where('subjects.study_site_id', $site->id))
                ->whereNotExists(function (QueryBuilder $restricted): void {
                    $restricted->selectRaw('1')->from('subject_processing_restrictions')
                        ->whereColumn('subject_processing_restrictions.subject_id', 'subjects.id')
                        ->where('subject_processing_restrictions.status', 'active');
                })
                ->where('subjects.created_at', '<=', $cutoff);
        };

        $subjectsBase = DB::table('subjects')
            ->where('study_id', $study->id)
            ->when($site, fn (QueryBuilder $query) => $query->where('study_site_id', $site->id))
            ->whereNotExists(function (QueryBuilder $restricted): void {
                $restricted->selectRaw('1')->from('subject_processing_restrictions')
                    ->whereColumn('subject_processing_restrictions.subject_id', 'subjects.id')
                    ->where('subject_processing_restrictions.status', 'active');
            })
            ->where('created_at', '<=', $cutoff);
        $queriesBase = DB::table('data_queries')
            ->join('crf_form_instances', 'crf_form_instances.id', '=', 'data_queries.crf_form_instance_id')
            ->join('subject_visits', 'subject_visits.id', '=', 'crf_form_instances.subject_visit_id')
            ->join('subjects', 'subjects.id', '=', 'subject_visits.subject_id')
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('data_queries.opened_at', '<=', $cutoff)
            ->where('data_queries.created_at', '<=', $cutoff);
        $deviationsBase = DB::table('protocol_deviations')
            ->where('study_id', $study->id)
            ->when($site, fn (QueryBuilder $query) => $query->where('study_site_id', $site->id))
            ->whereNotExists(function (QueryBuilder $restricted): void {
                $restricted->selectRaw('1')->from('subject_processing_restrictions')
                    ->whereColumn('subject_processing_restrictions.subject_id', 'protocol_deviations.subject_id')
                    ->where('subject_processing_restrictions.status', 'active');
            })
            ->where('detected_at', '<=', $cutoff)
            ->where('created_at', '<=', $cutoff);
        $safetyBase = DB::table('safety_events')
            ->join('subjects', 'subjects.id', '=', 'safety_events.subject_id')
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('safety_events.onset_at', '<=', $cutoff)
            ->where('safety_events.created_at', '<=', $cutoff);
        $reviewsBase = DB::table('data_review_marks')
            ->join('crf_form_instances', 'crf_form_instances.id', '=', 'data_review_marks.crf_form_instance_id')
            ->join('subject_visits', 'subject_visits.id', '=', 'crf_form_instances.subject_visit_id')
            ->join('subjects', 'subjects.id', '=', 'subject_visits.subject_id')
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('data_review_marks.reviewed_at', '<=', $cutoff)
            ->where('data_review_marks.created_at', '<=', $cutoff);
        $reconsentsBase = DB::table('reconsent_tasks')
            ->join('subjects', 'subjects.id', '=', 'reconsent_tasks.subject_id')
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('reconsent_tasks.created_at', '<=', $cutoff);
        $expectationsBase = Schema::hasTable('crf_form_expectations')
            ? DB::table('crf_form_expectations')
                ->join('subjects', 'subjects.id', '=', 'crf_form_expectations.subject_id')
                ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
                ->where('crf_form_expectations.created_at', '<=', $cutoff)
            : null;
        $susarBase = DB::table('regulated_susar_snapshots')
            ->join('regulated_safety_case_versions', 'regulated_safety_case_versions.id', '=', 'regulated_susar_snapshots.safety_case_version_id')
            ->join('regulated_safety_cases', 'regulated_safety_cases.id', '=', 'regulated_safety_case_versions.safety_case_id')
            ->join('subjects', 'subjects.id', '=', 'regulated_safety_cases.subject_id')
            ->where('regulated_susar_snapshots.study_id', $study->id)
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('regulated_susar_snapshots.finalized_at', '<=', $cutoff)
            ->where('regulated_susar_snapshots.created_at', '<=', $cutoff);
        $e2bAcknowledgementsBase = DB::table('regulated_e2b_transmissions')
            ->join('regulated_safety_cases', 'regulated_safety_cases.id', '=', 'regulated_e2b_transmissions.safety_case_id')
            ->join('subjects', 'subjects.id', '=', 'regulated_safety_cases.subject_id')
            ->where('regulated_e2b_transmissions.study_id', $study->id)
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('regulated_e2b_transmissions.status', 'ack')
            ->where('regulated_e2b_transmissions.created_at', '<=', $cutoff)
            ->whereNotNull('regulated_e2b_transmissions.acknowledged_at')
            ->where('regulated_e2b_transmissions.acknowledged_at', '<=', $cutoff);
        $pvItemsBase = $site ? null : DB::table('regulated_pv_reconciliation_items')
            ->join('regulated_pv_reconciliation_runs', 'regulated_pv_reconciliation_runs.id', '=', 'regulated_pv_reconciliation_items.reconciliation_run_id')
            ->leftJoin('regulated_safety_case_versions', 'regulated_safety_case_versions.id', '=', 'regulated_pv_reconciliation_items.safety_case_version_id')
            ->leftJoin('regulated_safety_cases', 'regulated_safety_cases.id', '=', 'regulated_safety_case_versions.safety_case_id')
            ->where('regulated_pv_reconciliation_runs.study_id', $study->id)
            ->whereNotExists(function (QueryBuilder $restricted): void {
                $restricted->selectRaw('1')->from('subject_processing_restrictions')
                    ->whereColumn('subject_processing_restrictions.subject_id', 'regulated_safety_cases.subject_id')
                    ->where('subject_processing_restrictions.status', 'active');
            })
            ->where('regulated_pv_reconciliation_runs.created_at', '<=', $cutoff)
            ->where('regulated_pv_reconciliation_items.created_at', '<=', $cutoff);
        $shipmentsBase = DB::table('regulated_imp_shipments')
            ->where('study_id', $study->id)
            ->when($site, fn (QueryBuilder $query) => $query->where('destination_site_id', $site->id))
            ->where('dispatched_at', '<=', $cutoff)
            ->where('created_at', '<=', $cutoff);
        $mdrCapasBase = DB::table('regulated_mdr_capas')
            ->where('study_id', $study->id)
            ->when($site, fn (QueryBuilder $query) => $query->where('study_site_id', $site->id))
            ->where('opened_at', '<=', $cutoff)
            ->where('created_at', '<=', $cutoff);
        $ivdrSourcesBase = DB::table('regulated_ivdr_result_sources')
            ->join('regulated_specimens', 'regulated_specimens.id', '=', 'regulated_ivdr_result_sources.specimen_id')
            ->join('subjects', 'subjects.id', '=', 'regulated_specimens.subject_id')
            ->where('regulated_ivdr_result_sources.study_id', $study->id)
            ->where(fn (QueryBuilder $query) => $scopeSubjects($query))
            ->where('regulated_ivdr_result_sources.staged_at', '<=', $cutoff)
            ->where('regulated_ivdr_result_sources.created_at', '<=', $cutoff);
        $findingsBase = DB::table('monitoring_findings')
            ->where('study_id', $study->id)
            ->when($site, fn (QueryBuilder $query) => $query->where('study_site_id', $site->id))
            ->where('opened_at', '<=', $cutoff)
            ->where('created_at', '<=', $cutoff);

        // Capture every boundary before calculating any metric. PostgreSQL
        // repeatable-read makes the boundary set atomic; max_id also prevents a
        // later back-dated insert from entering a read-committed ambient test tx.
        $sources = [
            'subjects' => $this->sourceBoundary($subjectsBase, 'subjects.id', ['subjects.created_at']),
            'data_queries' => $this->sourceBoundary($queriesBase, 'data_queries.id', ['subjects.created_at', 'data_queries.opened_at', 'data_queries.created_at']),
            'protocol_deviations' => $this->sourceBoundary($deviationsBase, 'protocol_deviations.id', ['protocol_deviations.detected_at', 'protocol_deviations.created_at']),
            'safety_events' => $this->sourceBoundary($safetyBase, 'safety_events.id', ['subjects.created_at', 'safety_events.onset_at', 'safety_events.created_at']),
            'data_review_marks' => $this->sourceBoundary($reviewsBase, 'data_review_marks.id', ['subjects.created_at', 'data_review_marks.reviewed_at', 'data_review_marks.created_at']),
            'reconsent_tasks' => $this->sourceBoundary($reconsentsBase, 'reconsent_tasks.id', ['subjects.created_at', 'reconsent_tasks.created_at']),
            'crf_form_expectations' => $expectationsBase
                ? $this->sourceBoundary($expectationsBase, 'crf_form_expectations.id', ['subjects.created_at', 'crf_form_expectations.created_at'])
                : $this->unavailableBoundary('table_not_available'),
            'susar_snapshots' => $this->sourceBoundary($susarBase, 'regulated_susar_snapshots.id', ['subjects.created_at', 'regulated_susar_snapshots.finalized_at', 'regulated_susar_snapshots.created_at']),
            'e2b_acknowledgements' => $this->sourceBoundary($e2bAcknowledgementsBase, 'regulated_e2b_transmissions.id', ['subjects.created_at', 'regulated_e2b_transmissions.created_at', 'regulated_e2b_transmissions.acknowledged_at']),
            'pv_reconciliation_items' => $pvItemsBase
                ? $this->sourceBoundary($pvItemsBase, 'regulated_pv_reconciliation_items.id', ['regulated_pv_reconciliation_runs.created_at', 'regulated_pv_reconciliation_items.created_at'])
                : $this->unavailableBoundary('central_study_scope_only'),
            'imp_shipments' => $this->sourceBoundary($shipmentsBase, 'regulated_imp_shipments.id', ['regulated_imp_shipments.dispatched_at', 'regulated_imp_shipments.created_at']),
            'mdr_capas' => $this->sourceBoundary($mdrCapasBase, 'regulated_mdr_capas.id', ['regulated_mdr_capas.opened_at', 'regulated_mdr_capas.created_at']),
            'ivdr_result_sources' => $this->sourceBoundary($ivdrSourcesBase, 'regulated_ivdr_result_sources.id', ['subjects.created_at', 'regulated_ivdr_result_sources.staged_at', 'regulated_ivdr_result_sources.created_at']),
            'monitoring_findings' => $this->sourceBoundary($findingsBase, 'monitoring_findings.id', ['monitoring_findings.opened_at', 'monitoring_findings.created_at']),
        ];

        $queryStateAtCutoff = function (QueryBuilder $query) use ($cutoff): void {
            $query->whereIn('data_queries.status', ['open', 'answered'])
                ->orWhere('data_queries.resolved_at', '>', $cutoff);
        };
        $openQueries = $this->bounded($queriesBase, 'data_queries.id', $sources['data_queries'])
            ->where(fn (QueryBuilder $query) => $queryStateAtCutoff($query))
            ->count();
        $overdueQueries = $this->bounded($queriesBase, 'data_queries.id', $sources['data_queries'])
            ->where(fn (QueryBuilder $query) => $queryStateAtCutoff($query))
            ->whereNotNull('data_queries.due_at')
            ->where('data_queries.due_at', '<', $cutoff)
            ->count();
        $deviations = $this->bounded($deviationsBase, 'protocol_deviations.id', $sources['protocol_deviations'])
            ->whereIn('priority', ['high', 'critical'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->whereNotIn('status', ['resolved', 'closed'])
                    ->orWhere('resolved_at', '>', $cutoff)
                    ->orWhere(function (QueryBuilder $query) use ($cutoff): void {
                        $query->whereNull('resolved_at')->where('closed_at', '>', $cutoff);
                    });
            })->count();
        $safety = $this->bounded($safetyBase, 'safety_events.id', $sources['safety_events'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('safety_events.status', 'open')
                    ->orWhere('safety_events.resolved_at', '>', $cutoff);
            })->count();
        $reviews = $this->bounded($reviewsBase, 'data_review_marks.id', $sources['data_review_marks'])
            ->where('data_review_marks.status', 'invalidated')
            ->whereNotNull('data_review_marks.invalidated_at')
            ->where('data_review_marks.invalidated_at', '<=', $cutoff)
            ->count();
        $reconsents = $this->bounded($reconsentsBase, 'reconsent_tasks.id', $sources['reconsent_tasks'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('reconsent_tasks.status', 'pending')
                    ->orWhere('reconsent_tasks.decided_at', '>', $cutoff);
            })
            ->where('reconsent_tasks.due_at', '<', $cutoff)
            ->count();
        $expectations = $expectationsBase
            ? $this->bounded($expectationsBase, 'crf_form_expectations.id', $sources['crf_form_expectations'])
                ->where(function (QueryBuilder $query) use ($cutoff): void {
                    $query->where(function (QueryBuilder $query) use ($cutoff): void {
                        $query->where('crf_form_expectations.status', 'overdue')
                            ->where('crf_form_expectations.status_changed_at', '<=', $cutoff);
                    })->orWhere(function (QueryBuilder $query) use ($cutoff): void {
                        $query->where('crf_form_expectations.fulfilled_at', '>', $cutoff)
                            ->where('crf_form_expectations.window_closes_at', '<', $cutoff->toDateString());
                    });
                })->count()
            : 0;
        $ackBoundary = $sources['e2b_acknowledgements'];
        $overdueSusar = $this->bounded($susarBase, 'regulated_susar_snapshots.id', $sources['susar_snapshots'])
            ->where('regulated_susar_snapshots.decision', 'susar')
            ->where('regulated_susar_snapshots.initial_due_at', '<', $cutoff)
            ->whereNotExists(function (QueryBuilder $query) use ($cutoff, $ackBoundary): void {
                $query->selectRaw('1')
                    ->from('regulated_e2b_transmissions')
                    ->whereColumn('regulated_e2b_transmissions.susar_snapshot_id', 'regulated_susar_snapshots.id')
                    ->where('regulated_e2b_transmissions.status', 'ack')
                    ->where('regulated_e2b_transmissions.created_at', '<=', $cutoff)
                    ->whereNotNull('regulated_e2b_transmissions.acknowledged_at')
                    ->where('regulated_e2b_transmissions.acknowledged_at', '<=', $cutoff);
                if ($ackBoundary['max_id'] === null) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where('regulated_e2b_transmissions.id', '<=', $ackBoundary['max_id']);
                }
            })->count();
        $pvItems = $pvItemsBase
            ? $this->bounded($pvItemsBase, 'regulated_pv_reconciliation_items.id', $sources['pv_reconciliation_items'])
                ->where(function (QueryBuilder $query) use ($cutoff): void {
                    $query->where('regulated_pv_reconciliation_items.status', 'open')
                        ->orWhere('regulated_pv_reconciliation_items.resolved_at', '>', $cutoff);
                })->count()
            : 0;
        $impQuarantine = $this->bounded($shipmentsBase, 'regulated_imp_shipments.id', $sources['imp_shipments'])
            ->whereNotNull('regulated_imp_shipments.received_at')
            ->where('regulated_imp_shipments.received_at', '<=', $cutoff)
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('regulated_imp_shipments.status', 'quarantined')
                    ->orWhere('regulated_imp_shipments.quarantine_decided_at', '>', $cutoff);
            })->count();
        $mdrCapas = $this->bounded($mdrCapasBase, 'regulated_mdr_capas.id', $sources['mdr_capas'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('regulated_mdr_capas.status', 'open')
                    ->orWhere('regulated_mdr_capas.accepted_at', '>', $cutoff);
            })->count();
        $ivdrSources = $this->bounded($ivdrSourcesBase, 'regulated_ivdr_result_sources.id', $sources['ivdr_result_sources'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('regulated_ivdr_result_sources.status', 'pending')
                    ->orWhere('regulated_ivdr_result_sources.reviewed_at', '>', $cutoff);
            })->count();
        $monitoringFindings = $this->bounded($findingsBase, 'monitoring_findings.id', $sources['monitoring_findings'])
            ->whereIn('severity', ['high', 'critical'])
            ->where(function (QueryBuilder $query) use ($cutoff): void {
                $query->where('status', '!=', 'closed')
                    ->orWhere('closed_at', '>', $cutoff);
            })->count();

        return [[
            'subjects' => $sources['subjects']['eligible_rows'],
            'open_queries' => $openQueries,
            'overdue_queries' => $overdueQueries,
            'critical_deviations' => $deviations,
            'open_safety_events' => $safety,
            'invalidated_reviews' => $reviews,
            'overdue_reconsents' => $reconsents,
            'overdue_form_expectations' => $expectations,
            'overdue_susar_ack' => $overdueSusar,
            'open_pv_reconciliation_items' => $pvItems,
            'quarantined_imp_shipments' => $impQuarantine,
            'open_mdr_capas' => $mdrCapas,
            'pending_ivdr_result_sources' => $ivdrSources,
            'open_monitoring_findings' => $monitoringFindings,
        ], [
            'contract' => 'clinic-monitoring-source-high-water.v1',
            'cutoff_at' => $cutoff->toIso8601String(),
            'scope_key' => $site ? 'site:'.$site->uuid : 'study',
            'consistency' => [
                'driver' => DB::getDriverName(),
                'isolation_level' => $isolation,
                'boundary_strategy' => 'temporal_cutoff_plus_source_max_id',
            ],
            'sources' => $sources,
        ]];
    }

    private function sourceBoundary(QueryBuilder $query, string $idColumn, array $temporalColumns): array
    {
        $maxId = (clone $query)->max($idColumn);

        return [
            'available' => true,
            'id_column' => $idColumn,
            'max_id' => $maxId === null ? null : (int) $maxId,
            'eligible_rows' => (clone $query)->count(),
            'temporal_cutoff_fields' => $temporalColumns,
        ];
    }

    private function unavailableBoundary(string $reason): array
    {
        return [
            'available' => false,
            'reason' => $reason,
            'id_column' => null,
            'max_id' => null,
            'eligible_rows' => 0,
            'temporal_cutoff_fields' => [],
        ];
    }

    private function bounded(QueryBuilder $query, string $idColumn, array $boundary): QueryBuilder
    {
        $bounded = clone $query;
        if ($boundary['max_id'] === null) {
            return $bounded->whereRaw('1 = 0');
        }

        return $bounded->where($idColumn, '<=', $boundary['max_id']);
    }

    private function evaluate(array $definitions, array $counts): array
    {
        $metrics = [];
        $breaches = [];
        $score = 0.0;
        foreach ($definitions as $definition) {
            $key = $definition['key'];
            $value = (float) ($counts[$key] ?? 0);
            $level = 'none';
            if ($value >= (float) $definition['critical_threshold']) {
                $level = 'critical';
                $score += (float) $definition['weight'] * 2;
            } elseif ($value >= (float) $definition['warning_threshold']) {
                $level = 'warning';
                $score += (float) $definition['weight'];
            }
            $metric = [
                'key' => $key,
                'value' => $value,
                'warning_threshold' => (float) $definition['warning_threshold'],
                'critical_threshold' => (float) $definition['critical_threshold'],
                'level' => $level,
            ];
            $metrics[] = $metric;
            if ($level !== 'none') {
                $breaches[] = [...$metric, 'critical_stop' => (bool) $definition['critical_stop']];
            }
        }
        $hasStop = collect($breaches)->contains(fn (array $item): bool => $item['level'] === 'critical' && $item['critical_stop']);
        $hasCritical = collect($breaches)->contains('level', 'critical');
        $hasWarning = collect($breaches)->contains('level', 'warning');
        $level = $hasStop ? 'critical' : ($hasCritical ? 'high' : ($hasWarning ? 'medium' : 'low'));

        return [$metrics, $breaches, round($score, 3), $level];
    }
}
