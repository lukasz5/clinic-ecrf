<?php

namespace App\Services\Monitoring;

use App\Models\MonitoringPlanRelease;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MonitoringPlanService
{
    public const METRICS = [
        'open_queries', 'overdue_queries', 'critical_deviations',
        'open_safety_events', 'invalidated_reviews', 'overdue_reconsents',
        'overdue_form_expectations', 'overdue_susar_ack',
        'open_pv_reconciliation_items', 'quarantined_imp_shipments',
        'open_mdr_capas', 'pending_ivdr_result_sources', 'open_monitoring_findings',
    ];

    public function __construct(
        private readonly ClinicalAccessService $access,
        private readonly ActiveStudyBuildGate $builds,
        private readonly AuditTrailService $audit,
    ) {}

    public function create(Study $study, User $actor, array $data, ?Request $request = null): MonitoringPlanRelease
    {
        $this->access->assertStudy($actor, $study, 'study.manage');
        $build = $this->builds->assertActive($study);
        if (! $build) {
            throw ValidationException::withMessages(['study_build' => 'Monitoring plan wymaga aktywnego study build.']);
        }
        $strategy = $this->strategy($data['strategy'] ?? []);
        $definitions = $this->definitions($data['metric_definitions'] ?? []);

        return DB::transaction(function () use ($study, $actor, $build, $strategy, $definitions, $request): MonitoringPlanRelease {
            $lockedStudy = Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
            $lockedBuild = StudyBuildRelease::query()->whereKey($build->id)->lockForUpdate()->firstOrFail();
            if ($lockedStudy->active_study_build_release_id !== $lockedBuild->id || $lockedBuild->status !== 'approved') {
                throw ValidationException::withMessages(['study_build' => 'Aktywny study build zmienił się przed zapisaniem monitoring plan.']);
            }
            if (MonitoringPlanRelease::query()->where('study_id', $study->id)->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['monitoring_plan' => 'Badanie ma już monitoring plan oczekujący na zatwierdzenie.']);
            }
            // The study row above serializes plan creation for this study. Do not add
            // FOR UPDATE to an aggregate query: PostgreSQL rejects MAX(...) FOR UPDATE.
            $version = ((int) MonitoringPlanRelease::query()->where('study_id', $study->id)->max('version')) + 1;
            $document = $this->document($lockedStudy, $lockedBuild, $version, $strategy, $definitions);
            $plan = MonitoringPlanRelease::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'study_build_release_id' => $lockedBuild->id,
                'version' => $version,
                'status' => 'draft',
                'strategy' => $strategy,
                'metric_definitions' => $definitions,
                'plan_sha256' => hash('sha256', CanonicalJson::encode($document)),
                'created_by' => $actor->id,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'monitoring.plan_created', $plan, [
                'version' => $version,
                'study_build_uuid' => $lockedBuild->uuid,
                'study_build_sha256' => $lockedBuild->manifest_sha256,
                'plan_sha256' => $plan->plan_sha256,
                'metric_keys' => collect($definitions)->pluck('key')->all(),
            ], 'Versioned risk-based monitoring plan draft', $request);

            return $plan;
        }, 3);
    }

    public function approve(
        MonitoringPlanRelease $plan,
        User $actor,
        string $password,
        ?Request $request = null,
    ): MonitoringPlanRelease {
        $plan->loadMissing('study.tenant');
        $this->access->assertStudy($actor, $plan->study, 'study.manage');
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }

        return DB::transaction(function () use ($plan, $actor, $request): MonitoringPlanRelease {
            $study = Study::query()->whereKey($plan->study_id)->lockForUpdate()->with('tenant')->firstOrFail();
            $locked = MonitoringPlanRelease::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $build = StudyBuildRelease::query()->whereKey($locked->study_build_release_id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Monitoring plan wymaga niezależnego zatwierdzenia draftu.']);
            }
            if ($study->active_study_build_release_id !== $build->id || $build->status !== 'approved') {
                throw ValidationException::withMessages(['study_build' => 'Monitoring plan nie odpowiada aktywnemu study build.']);
            }
            $actual = hash('sha256', CanonicalJson::encode(
                $this->document($study, $build, $locked->version, $locked->strategy, $locked->metric_definitions),
            ));
            if (! hash_equals($locked->plan_sha256, $actual)) {
                throw ValidationException::withMessages(['integrity' => 'Integralność monitoring plan nie została potwierdzona.']);
            }
            MonitoringPlanRelease::query()
                ->where('study_id', $study->id)
                ->where('status', 'approved')
                ->lockForUpdate()
                ->get()
                ->each(fn (MonitoringPlanRelease $current) => $current->update(['status' => 'superseded']));
            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now('UTC'),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'monitoring.plan_approved', $locked, [
                'version' => $locked->version,
                'plan_sha256' => $locked->plan_sha256,
                'study_build_uuid' => $build->uuid,
            ], 'Independent monitoring plan approval', $request);

            return $locked->fresh();
        }, 3);
    }

    private function strategy(mixed $strategy): array
    {
        if (! is_array($strategy) || trim((string) ($strategy['objective'] ?? '')) === '') {
            throw ValidationException::withMessages(['strategy.objective' => 'Monitoring plan wymaga celu nadzoru.']);
        }

        return [
            'contract' => 'clinic-monitoring-strategy.v1',
            'objective' => trim((string) $strategy['objective']),
            'review_frequency_days' => max(1, min(365, (int) ($strategy['review_frequency_days'] ?? 30))),
            'sdv_strategy' => (string) ($strategy['sdv_strategy'] ?? 'risk_based'),
            'central_monitoring' => (bool) ($strategy['central_monitoring'] ?? true),
            'on_site_monitoring' => (bool) ($strategy['on_site_monitoring'] ?? true),
        ];
    }

    private function definitions(mixed $definitions): array
    {
        if (! is_array($definitions) || $definitions === []) {
            throw ValidationException::withMessages(['metric_definitions' => 'Zdefiniuj co najmniej jeden KRI/QTL.']);
        }
        $seen = [];
        $normalized = [];
        foreach ($definitions as $index => $definition) {
            if (! is_array($definition) || ! in_array($definition['key'] ?? null, self::METRICS, true)) {
                throw ValidationException::withMessages(["metric_definitions.$index.key" => 'Nieobsługiwany KRI/QTL.']);
            }
            $key = (string) $definition['key'];
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["metric_definitions.$index.key" => 'KRI/QTL nie może się powtarzać.']);
            }
            $warning = filter_var($definition['warning_threshold'] ?? null, FILTER_VALIDATE_FLOAT);
            $critical = filter_var($definition['critical_threshold'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($warning === false || $critical === false || $warning < 0 || $critical < $warning) {
                throw ValidationException::withMessages(["metric_definitions.$index.critical_threshold" => 'Progi muszą być liczbami, a critical nie może być niższy od warning.']);
            }
            $weight = (float) ($definition['weight'] ?? 1);
            if ($weight <= 0 || $weight > 100) {
                throw ValidationException::withMessages(["metric_definitions.$index.weight" => 'Waga musi mieścić się w zakresie 0–100.']);
            }
            $seen[$key] = true;
            $normalized[] = [
                'key' => $key,
                'label' => trim((string) ($definition['label'] ?? $key)),
                'direction' => 'high_is_bad',
                'warning_threshold' => $this->stableNumber((float) $warning),
                'critical_threshold' => $this->stableNumber((float) $critical),
                'weight' => $this->stableNumber($weight),
                'critical_stop' => (bool) ($definition['critical_stop'] ?? false),
            ];
        }

        return collect($normalized)->sortBy('key')->values()->all();
    }

    private function stableNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
    }

    private function document(
        Study $study,
        StudyBuildRelease $build,
        int $version,
        array $strategy,
        array $definitions,
    ): array {
        return [
            'contract' => 'clinic-monitoring-plan.v1',
            'study_uuid' => $study->uuid,
            'study_build_uuid' => $build->uuid,
            'study_build_sha256' => $build->manifest_sha256,
            'version' => $version,
            'strategy' => $strategy,
            'metric_definitions' => $definitions,
        ];
    }
}
