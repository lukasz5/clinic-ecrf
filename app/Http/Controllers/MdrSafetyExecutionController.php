<?php

namespace App\Http\Controllers;

use App\Models\DeviceIncident;
use App\Models\RegulatedMdrCapa;
use App\Models\RegulatedMdrCapaAction;
use App\Models\RegulatedMdrReportabilitySnapshot;
use App\Models\RegulatedMdrSafetyVersion;
use App\Services\Regulated\MdrSafetyExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MdrSafetyExecutionController extends Controller
{
    public function version(Request $request, DeviceIncident $incident, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'device_unit_id' => ['nullable', 'integer', 'exists:regulated_device_units,id'],
            'version_type' => ['nullable', Rule::in(['initial', 'follow_up', 'correction', 'nullification'])],
            'classification' => ['required', Rule::in(['ae', 'ade', 'sae', 'sade', 'usade', 'device_deficiency', 'new_finding'])],
            'clinical_narrative' => ['required', 'string', 'min:10', 'max:30000'],
            'new_information' => ['nullable', 'string', 'max:30000'],
            'source_references' => ['sometimes', 'array', 'max:100'],
            'source_references.*' => ['string', 'max:500'],
        ]);

        return response()->json($service->createVersion($incident, $request->user(), $data), 201);
    }

    public function assessment(Request $request, RegulatedMdrSafetyVersion $version, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'assessment_type' => ['required', Rule::in(['investigator', 'sponsor'])],
            'serious' => ['required', 'boolean'],
            'seriousness_criteria' => ['nullable', 'array', 'required_if:serious,true'],
            'seriousness_criteria.*' => ['string', Rule::in(['death', 'life_threatening', 'hospitalization', 'disability', 'congenital_anomaly', 'other_medically_important'])],
            'causality' => ['required', Rule::in(['not_related', 'unlikely', 'possible', 'probable', 'definite'])],
            'expectedness' => ['required', Rule::in(['expected', 'unexpected', 'unknown'])],
            'rationale' => ['required', 'string', 'min:10', 'max:10000'],
        ]);

        return response()->json($service->assess($version, $request->user(), $data), 201);
    }

    public function finalize(Request $request, RegulatedMdrSafetyVersion $version, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'reportability' => ['required', Rule::in(['reportable', 'not_reportable', 'pending_follow_up'])],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'follow_up_due_at' => ['nullable', 'date', 'after:now'],
        ]);

        return response()->json($service->finalize($version, $request->user(), $data), 201);
    }

    public function capa(Request $request, RegulatedMdrReportabilitySnapshot $snapshot, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'root_cause' => ['required', 'string', 'min:10', 'max:30000'],
            'root_cause_method' => ['required', 'string', 'max:100'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'target_close_date' => ['required', 'date', 'after_or_equal:today'],
        ]);

        return response()->json($service->openCapa($snapshot, $request->user(), $data), 201);
    }

    public function action(Request $request, RegulatedMdrCapa $capa, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'action_type' => ['required', Rule::in(['corrective', 'preventive'])],
            'description' => ['required', 'string', 'min:10', 'max:30000'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'due_date' => ['required', 'date', 'after_or_equal:today'],
        ]);

        return response()->json($service->addAction($capa, $request->user(), $data), 201);
    }

    public function completeAction(Request $request, RegulatedMdrCapaAction $action, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate(['evidence' => ['required', 'string', 'min:10', 'max:30000']]);

        return response()->json($service->completeAction($action, $request->user(), $data['evidence']));
    }

    public function effectiveness(Request $request, RegulatedMdrCapa $capa, MdrSafetyExecutionService $service): JsonResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['effective', 'ineffective'])],
            'evidence' => ['required', 'string', 'min:10', 'max:30000'],
        ]);

        return response()->json($service->reviewEffectiveness($capa, $request->user(), $data['outcome'], $data['evidence']), 201);
    }

    public function close(Request $request, RegulatedMdrCapa $capa, MdrSafetyExecutionService $service): JsonResponse
    {
        return response()->json($service->closeCapa($capa, $request->user()));
    }
}
