<?php

namespace App\Http\Controllers;

use App\Models\MonitoringCapaAction;
use App\Models\MonitoringFinding;
use App\Models\MonitoringPlanRelease;
use App\Models\Study;
use App\Models\StudySite;
use App\Services\Monitoring\MonitoringFindingService;
use App\Services\Monitoring\MonitoringPlanService;
use App\Services\Monitoring\MonitoringRiskService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MonitoringController extends Controller
{
    public function index(Request $request, Study $study, MonitoringRiskService $monitoring): JsonResponse
    {
        return response()->json($monitoring->worklist($study, $request->user()));
    }

    public function createPlan(Request $request, Study $study, MonitoringPlanService $plans): JsonResponse
    {
        $data = $request->validate([
            'strategy' => ['required', 'array'],
            'strategy.objective' => ['required', 'string', 'min:10', 'max:2000'],
            'strategy.review_frequency_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'strategy.sdv_strategy' => ['nullable', Rule::in(['risk_based', 'targeted', 'full'])],
            'strategy.central_monitoring' => ['nullable', 'boolean'],
            'strategy.on_site_monitoring' => ['nullable', 'boolean'],
            'metric_definitions' => ['required', 'array', 'min:1', 'max:20'],
            'metric_definitions.*.key' => ['required', 'string', Rule::in(MonitoringPlanService::METRICS)],
            'metric_definitions.*.label' => ['nullable', 'string', 'max:200'],
            'metric_definitions.*.warning_threshold' => ['required', 'numeric', 'min:0'],
            'metric_definitions.*.critical_threshold' => ['required', 'numeric', 'min:0'],
            'metric_definitions.*.weight' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'metric_definitions.*.critical_stop' => ['nullable', 'boolean'],
        ]);
        $plan = $plans->create($study, $request->user(), $data, $request);

        return response()->json($this->plan($plan), 201, ['Cache-Control' => 'no-store, private']);
    }

    public function approvePlan(
        Request $request,
        MonitoringPlanRelease $plan,
        MonitoringPlanService $plans,
    ): JsonResponse {
        $data = $request->validate(['password' => ['required', 'string', 'max:500']]);
        $plan = $plans->approve($plan, $request->user(), $data['password'], $request);

        return response()->json($this->plan($plan), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function snapshot(Request $request, Study $study, MonitoringRiskService $monitoring): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer', 'exists:study_sites,id'],
            'cutoff_at' => ['nullable', 'date'],
        ]);
        $site = isset($data['study_site_id']) ? StudySite::query()->findOrFail($data['study_site_id']) : null;
        $snapshot = $monitoring->snapshot(
            $study,
            $site,
            $request->user(),
            isset($data['cutoff_at']) ? CarbonImmutable::parse($data['cutoff_at']) : CarbonImmutable::now('UTC'),
            $request,
        );

        return response()->json([
            'id' => $snapshot->id,
            'uuid' => $snapshot->uuid,
            'scope_key' => $snapshot->scope_key,
            'cutoff_at' => $snapshot->cutoff_at?->toIso8601String(),
            'source_counts' => $snapshot->source_counts,
            'source_high_water' => $snapshot->source_high_water,
            'metrics' => $snapshot->metrics,
            'breaches' => $snapshot->breaches,
            'risk_score' => (float) $snapshot->risk_score,
            'risk_level' => $snapshot->risk_level,
            'snapshot_sha256' => $snapshot->snapshot_sha256,
        ], $snapshot->wasRecentlyCreated ? 201 : 200, ['Cache-Control' => 'no-store, private']);
    }

    public function openFinding(
        Request $request,
        Study $study,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer', 'exists:study_sites,id'],
            'risk_snapshot_id' => ['nullable', 'integer', 'exists:monitoring_risk_snapshots,id'],
            'category' => ['required', Rule::in(['data_quality', 'consent', 'safety', 'protocol', 'site_process', 'device', 'laboratory', 'security', 'other'])],
            'severity' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'title' => ['required', 'string', 'min:5', 'max:300'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', 'date', 'after:now'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $site = isset($data['study_site_id']) ? StudySite::query()->findOrFail($data['study_site_id']) : null;
        $finding = $findings->open($study, $site, $request->user(), $data, $request);

        return response()->json($this->finding($finding), 201, ['Cache-Control' => 'no-store, private']);
    }

    public function respond(
        Request $request,
        MonitoringFinding $finding,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'response' => ['required', 'string', 'min:5', 'max:10000'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $finding = $findings->respond(
            $finding,
            $request->user(),
            $data['response'],
            $data['reason'],
            $data['expected_version'],
            $request,
        );

        return response()->json($this->finding($finding), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function verify(
        Request $request,
        MonitoringFinding $finding,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'accepted' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $finding = $findings->verify(
            $finding,
            $request->user(),
            $data['accepted'],
            $data['reason'],
            $data['expected_version'],
            $request,
        );

        return response()->json($this->finding($finding), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function close(
        Request $request,
        MonitoringFinding $finding,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $finding = $findings->close(
            $finding,
            $request->user(),
            $data['reason'],
            $data['expected_version'],
            $request,
        );

        return response()->json($this->finding($finding), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function createCapa(
        Request $request,
        MonitoringFinding $finding,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'action_type' => ['required', Rule::in(['correction', 'corrective', 'preventive'])],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'due_at' => ['required', 'date', 'after:now'],
        ]);
        $action = $findings->createCapa($finding, $request->user(), $data, $request);

        return response()->json($this->capa($action), 201, ['Cache-Control' => 'no-store, private']);
    }

    public function startCapa(
        Request $request,
        MonitoringCapaAction $action,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $action = $findings->startCapa($action, $request->user(), $data['expected_version'], $request);

        return response()->json($this->capa($action), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function completeCapa(
        Request $request,
        MonitoringCapaAction $action,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'completion_evidence_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
        ]);
        $action = $findings->completeCapa(
            $action,
            $request->user(),
            $data['expected_version'],
            $data['completion_evidence_sha256'],
            $request,
        );

        return response()->json($this->capa($action), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function verifyCapa(
        Request $request,
        MonitoringCapaAction $action,
        MonitoringFindingService $findings,
    ): JsonResponse {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'effective' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $action = $findings->verifyCapa(
            $action,
            $request->user(),
            $data['expected_version'],
            $data['effective'],
            $data['reason'],
            $request,
        );

        return response()->json($this->capa($action), 200, ['Cache-Control' => 'no-store, private']);
    }

    private function plan(MonitoringPlanRelease $plan): array
    {
        return [
            'id' => $plan->id,
            'uuid' => $plan->uuid,
            'study_id' => $plan->study_id,
            'study_build_release_id' => $plan->study_build_release_id,
            'version' => $plan->version,
            'status' => $plan->status,
            'plan_sha256' => $plan->plan_sha256,
            'approved_at' => $plan->approved_at?->toIso8601String(),
        ];
    }

    private function finding(MonitoringFinding $finding): array
    {
        return [
            'id' => $finding->id,
            'uuid' => $finding->uuid,
            'finding_number' => $finding->finding_number,
            'category' => $finding->category,
            'severity' => $finding->severity,
            'status' => $finding->status,
            'owner_id' => $finding->owner_id,
            'due_at' => $finding->due_at?->toIso8601String(),
            'lifecycle_version' => $finding->lifecycle_version,
            'last_event_hash' => $finding->last_event_hash,
            'events_count' => $finding->events()->count(),
            'capa_count' => $finding->capaActions()->count(),
        ];
    }

    private function capa(MonitoringCapaAction $action): array
    {
        return [
            'id' => $action->id,
            'uuid' => $action->uuid,
            'sequence' => $action->sequence,
            'action_type' => $action->action_type,
            'status' => $action->status,
            'owner_id' => $action->owner_id,
            'due_at' => $action->due_at?->toIso8601String(),
            'lifecycle_version' => $action->lifecycle_version,
            'completion_evidence_sha256' => $action->completion_evidence_sha256,
            'effectiveness_confirmed' => $action->effectiveness_confirmed,
        ];
    }
}
