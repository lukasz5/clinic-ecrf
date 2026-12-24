<?php

namespace App\Http\Controllers;

use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedSubmission;
use App\Models\Study;
use App\Services\Regulated\DeviceRegulatoryEvidenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceRegulatoryEvidenceController extends Controller
{
    public function createPlan(Request $request, Study $study, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'plan_type' => ['required', Rule::in(DeviceRegulatoryEvidenceService::PLAN_TYPES)],
            'reference_code' => ['required', 'string', 'max:100'],
            'title' => ['required', 'string', 'max:500'],
            'definition' => ['required', 'array', 'min:1'],
        ]);

        return response()->json($service->createPlan($study, $request->user(), $data, $request), 201);
    }

    public function addEndpoint(Request $request, RegulatedPlanVersion $plan, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'endpoint_code' => ['required', 'string', 'max:150'],
            'endpoint_role' => ['required', Rule::in(DeviceRegulatoryEvidenceService::ENDPOINT_ROLES)],
            'endpoint_domain' => ['required', Rule::in(DeviceRegulatoryEvidenceService::ENDPOINT_DOMAINS)],
            'unit' => ['nullable', 'string', 'max:100'],
            'definition' => ['required', 'array', 'min:1'],
        ]);

        return response()->json($service->addEndpoint($plan, $request->user(), $data, $request), 201);
    }

    public function addJurisdiction(Request $request, RegulatedPlanVersion $plan, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'authority_name' => ['required', 'string', 'max:300'],
            'authority_identifier' => ['nullable', 'string', 'max:200'],
            'regulatory_pathway' => ['required', 'string', 'max:80'],
            'ethics_required' => ['required', 'boolean'],
            'requirements' => ['required', 'array', 'min:1'],
        ]);

        return response()->json($service->addJurisdiction($plan, $request->user(), $data, $request), 201);
    }

    public function storeArtifact(Request $request, RegulatedPlanVersion $plan, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'artifact_type' => ['required', Rule::in(DeviceRegulatoryEvidenceService::ARTIFACT_TYPES)],
            'original_name' => ['required', 'string', 'max:500'],
            'media_type' => ['required', 'string', 'max:200'],
            'content_base64' => ['required', 'string', 'max:14000000'],
            'content_sha256' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
        ]);

        return response()->json($service->storeArtifact($plan, $request->user(), $data, $request), 201);
    }

    public function approvePlan(Request $request, RegulatedPlanVersion $plan, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        return response()->json($service->approvePlan($plan, $request->user(), $request));
    }

    public function createSubmission(Request $request, RegulatedPlanVersion $plan, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'jurisdiction_id' => ['required', 'integer'],
            'submission_type' => ['required', Rule::in(DeviceRegulatoryEvidenceService::SUBMISSION_TYPES)],
            'artifact_ids' => ['required', 'array', 'min:1', 'max:100'],
            'artifact_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        return response()->json($service->createSubmission($plan, $request->user(), $data, $request), 201);
    }

    public function approveSubmission(Request $request, RegulatedSubmission $submission, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        return response()->json($service->approveSubmission($submission, $request->user(), $request));
    }

    public function recordManualSubmission(Request $request, RegulatedSubmission $submission, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'authority_reference' => ['required', 'string', 'max:500'],
            'submitted_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->recordManualSubmission($submission, $request->user(), $data, $request));
    }

    public function recordReceipt(Request $request, RegulatedSubmission $submission, DeviceRegulatoryEvidenceService $service): JsonResponse
    {
        $data = $request->validate([
            'receipt_type' => ['required', Rule::in(DeviceRegulatoryEvidenceService::RECEIPT_TYPES)],
            'artifact_id' => ['required', 'integer'],
            'authority_reference' => ['required', 'string', 'max:500'],
            'received_at' => ['required', 'date', 'before_or_equal:now'],
            'payload' => ['required', 'array', 'min:1'],
        ]);

        return response()->json($service->recordReceipt($submission, $request->user(), $data, $request), 201);
    }
}
