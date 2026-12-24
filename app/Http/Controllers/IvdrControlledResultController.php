<?php

namespace App\Http\Controllers;

use App\Models\RegulatedIvdrAnalysisSnapshot;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabRun;
use App\Models\Study;
use App\Services\Regulated\IvdrControlledResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class IvdrControlledResultController extends Controller
{
    public function stage(Request $request, RegulatedLabRun $run, IvdrControlledResultService $service): JsonResponse
    {
        $data = $request->validate([
            'source_mode' => ['required', Rule::in(['authenticated_inbound', 'manual'])],
            'clinical_integration_id' => ['nullable', 'integer', 'required_if:source_mode,authenticated_inbound', 'exists:clinical_integrations,id'],
            'inbound_clinical_message_id' => ['nullable', 'integer', 'required_if:source_mode,authenticated_inbound', 'exists:inbound_clinical_messages,id'],
            'clinical_mapping_version_id' => ['nullable', 'integer', 'required_if:source_mode,authenticated_inbound', 'exists:clinical_mapping_versions,id'],
            'external_identifier' => ['nullable', 'string', 'max:255', 'required_if:source_mode,manual'],
            'source_payload' => ['required', 'string', 'max:200000'],
            'source_payload_sha256' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'proposed_value' => ['nullable', 'string', 'max:4000'],
            'proposed_unit' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($service->stage($run, $request->user(), $data), 201);
    }

    public function review(Request $request, RegulatedIvdrResultSource $source, IvdrControlledResultService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required', 'string', 'min:8', 'max:4000'],
        ]);

        return response()->json($service->review($source, $request->user(), $data['decision'], $data['reason']));
    }

    public function analysis(Request $request, Study $study, IvdrControlledResultService $service): JsonResponse
    {
        $data = $request->validate([
            'plan_endpoint_id' => ['required', 'integer', Rule::exists('regulated_plan_endpoints', 'id')->where('study_id', $study->id)],
            'included_result_ids' => ['required', 'array', 'min:1', 'max:100000'],
            'included_result_ids.*' => ['required', 'integer', 'distinct'],
            'exclusions' => ['sometimes', 'array', 'max:100000'],
            'exclusions.*.specimen_id' => ['required', 'integer', 'distinct'],
            'exclusions.*.reason' => ['required', 'string', 'min:8', 'max:4000'],
        ]);

        return response()->json($service->createAnalysis($study, $request->user(), $data), 201);
    }

    public function approve(Request $request, RegulatedIvdrAnalysisSnapshot $snapshot, IvdrControlledResultService $service): JsonResponse
    {
        return response()->json($service->approveAnalysis($snapshot, $request->user()));
    }

    public function package(Request $request, RegulatedIvdrAnalysisSnapshot $snapshot, IvdrControlledResultService $service): JsonResponse
    {
        return response()->json($service->package($snapshot, $request->user()));
    }
}
