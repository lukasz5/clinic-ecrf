<?php

namespace App\Http\Controllers;

use App\Models\PerformanceResult;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedSpecimen;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Regulated\IvdrWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IvdrWorkflowController extends Controller
{
    public function registerAnalyzer(Request $request, Study $study, IvdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'analyzer_identifier' => ['required', 'string', 'max:150', Rule::unique('regulated_analyzers')->where('study_id', $study->id)],
            'manufacturer' => ['required', 'string', 'max:300'], 'model' => ['required', 'string', 'max:200'],
            'software_version' => ['nullable', 'string', 'max:100'], 'last_calibrated_at' => ['required', 'date', 'before_or_equal:now'],
            'calibration_evidence_sha256' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'status' => ['required', Rule::in(['qualified', 'suspended', 'retired'])],
        ]);

        return response()->json($service->registerAnalyzer($study, $request->user(), $data), 201);
    }

    public function collectSpecimen(Request $request, Subject $subject, IvdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'accession_number' => ['required', 'string', 'max:150', Rule::unique('regulated_specimens')->where('study_id', $subject->study_id)],
            'specimen_type' => ['required', 'string', 'max:150'], 'collected_at' => ['required', 'date', 'before_or_equal:now'],
            'container_type' => ['nullable', 'string', 'max:120'], 'additive' => ['nullable', 'string', 'max:120'],
            'initial_volume' => ['required', 'numeric', 'gt:0'], 'volume_unit' => ['required', 'string', 'max:30'],
            'location' => ['required', 'string', 'max:300'], 'custodian' => ['required', 'string', 'max:300'],
            'temperature_c' => ['nullable', 'numeric', 'between:-196,100'], 'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json($service->collectSpecimen($subject, $request->user(), $data), 201);
    }

    public function aliquot(Request $request, RegulatedSpecimen $specimen, IvdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'accession_number' => ['required', 'string', 'max:150', Rule::unique('regulated_specimens')->where('study_id', $specimen->study_id)],
            'volume' => ['required', 'numeric', 'gt:0'], 'volume_unit' => ['required', 'string', 'max:30'],
            'container_type' => ['nullable', 'string', 'max:120'], 'additive' => ['nullable', 'string', 'max:120'],
            'location' => ['required', 'string', 'max:300'], 'custodian' => ['required', 'string', 'max:300'],
            'temperature_c' => ['nullable', 'numeric', 'between:-196,100'],
            'aliquoted_at' => ['required', 'date', 'before_or_equal:now'],
            'reason' => ['required', 'string', 'min:8', 'max:4000'],
        ]);

        return response()->json($service->aliquot($specimen, $request->user(), $data), 201);
    }

    public function transfer(Request $request, RegulatedSpecimen $specimen, IvdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'event_type' => ['required', Rule::in(['received', 'shipped', 'aliquoted', 'in_analysis', 'analyzed', 'invalid', 'stored', 'rejected', 'lost', 'destroyed'])],
            'from_location' => ['required', 'string', 'max:300'], 'to_location' => ['required', 'string', 'max:300'],
            'custodian' => ['required', 'string', 'max:300'], 'temperature_c' => ['nullable', 'numeric', 'between:-196,100'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'], 'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json($service->transfer($specimen, $request->user(), $data), 201);
    }

    public function result(Request $request, RegulatedSpecimen $specimen, IvdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'lab_run_id' => ['required', 'integer', Rule::exists('regulated_lab_runs', 'id')
                ->where('study_id', $specimen->study_id)->where('specimen_id', $specimen->id)],
            'result_source_id' => ['required', 'integer', Rule::exists('regulated_ivdr_result_sources', 'id')
                ->where('study_id', $specimen->study_id)->where('specimen_id', $specimen->id)],
            'replicate' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'result_value' => ['nullable', 'string', 'max:4000'],
            'unit' => ['nullable', 'string', 'max:100'], 'interpretation' => ['nullable', 'string', 'max:1000'],
            'validity' => ['required', Rule::in(['valid', 'invalid', 'indeterminate'])], 'invalid_reason' => ['nullable', 'string', 'max:2000'],
            'source_message_identifier' => ['nullable', 'string', 'max:200'], 'source_payload' => ['required', 'string', 'max:200000'],
            'source_payload_sha256' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'measured_at' => ['required', 'date', 'before_or_equal:now'],
        ]);
        $run = RegulatedLabRun::query()->with('assay.endpoint')->findOrFail($data['lab_run_id']);
        $source = RegulatedIvdrResultSource::query()->findOrFail($data['result_source_id']);
        $endpointCode = $run->assay?->endpoint?->endpoint_code;
        $duplicate = PerformanceResult::query()
            ->where('specimen_id', $specimen->id)->where('endpoint_code', $endpointCode)
            ->where('replicate', $data['replicate'] ?? 1)->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['replicate' => 'Endpoint i numer powtórzenia muszą być unikalne dla próbki.']);
        }

        return response()->json($service->recordPerformanceResult($specimen, $run, $source, $request->user(), $data), 201);
    }
}
