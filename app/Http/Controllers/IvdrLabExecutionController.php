<?php

namespace App\Http\Controllers;

use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedAssay;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedSpecimen;
use App\Models\Study;
use App\Services\Regulated\IvdrLabExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class IvdrLabExecutionController extends Controller
{
    public function assay(Request $request, Study $study, IvdrLabExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'plan_endpoint_id' => ['required', 'integer', Rule::exists('regulated_plan_endpoints', 'id')->where('study_id', $study->id)],
            'assay_code' => ['required', 'string', 'max:150'],
            'name' => ['required', 'string', 'max:300'],
            'version' => ['required', 'integer', 'min:1'],
            'unit' => ['nullable', 'string', 'max:100'],
            'reference_method' => ['nullable', 'string', 'max:10000'],
        ]);
        $endpoint = RegulatedPlanEndpoint::query()->findOrFail($data['plan_endpoint_id']);

        return response()->json($service->registerAssay($study, $endpoint, $request->user(), $data, $request), 201);
    }

    public function run(Request $request, RegulatedSpecimen $specimen, IvdrLabExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'analyzer_id' => ['required', 'integer', Rule::exists('regulated_analyzers', 'id')->where('study_id', $specimen->study_id)],
            'assay_id' => ['required', 'integer', Rule::exists('regulated_assays', 'id')->where('study_id', $specimen->study_id)],
            'run_number' => ['required', 'string', 'max:150', Rule::unique('regulated_lab_runs')->where('study_id', $specimen->study_id)],
            'reagent_lot' => ['nullable', 'string', 'max:150'],
            'calibrator_lot' => ['nullable', 'string', 'max:150'],
            'control_lot' => ['nullable', 'string', 'max:150'],
            'started_at' => ['required', 'date', 'before_or_equal:now'],
        ]);
        $analyzer = RegulatedAnalyzer::query()->findOrFail($data['analyzer_id']);
        $assay = RegulatedAssay::query()->findOrFail($data['assay_id']);

        return response()->json($service->startRun($specimen, $analyzer, $assay, $request->user(), $data, $request), 201);
    }

    public function qcResult(Request $request, RegulatedLabRun $run, IvdrLabExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'control_name' => ['required', 'string', 'max:200'],
            'control_lot' => ['nullable', 'string', 'max:150'],
            'observed_value' => ['required', 'numeric'],
            'expected_min' => ['required', 'numeric'],
            'expected_max' => ['required', 'numeric'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->addQcResult($run, $request->user(), $data, $request), 201);
    }

    public function qcDecision(Request $request, RegulatedLabRun $run, IvdrLabExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accepted', 'rejected', 'override_requested'])],
            'reason' => ['required', 'string', 'min:8', 'max:10000'],
        ]);

        return response()->json($service->decide($run, $request->user(), $data, $request), 201);
    }

    public function approveOverride(
        Request $request,
        RegulatedLabQcDecision $decision,
        IvdrLabExecutionService $service,
    ): JsonResponse {
        return response()->json($service->approveOverride($decision, $request->user(), $request));
    }
}
