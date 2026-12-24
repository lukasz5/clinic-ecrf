<?php

namespace App\Http\Controllers;

use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\SusarSnapshot;
use App\Services\Regulated\E2bTransmissionService;
use App\Services\Regulated\SafetyCaseV2Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileBSafetyV2Controller extends Controller
{
    public function version(Request $request, RegulatedSafetyCase $case, SafetyCaseV2Service $service): JsonResponse
    {
        $data = $request->validate([
            'version_type' => ['nullable', Rule::in(['initial', 'follow_up', 'correction', 'nullification'])],
            'source_followup_id' => ['nullable', 'integer', 'exists:regulated_safety_followups,id'],
            'patient' => ['required', 'array'],
            'patient.sex' => ['nullable', Rule::in(['M', 'F', 'UN', 'UNK'])],
            'patient.age' => ['nullable', 'numeric', 'min:0', 'max:150'],
            'patient.age_unit' => ['nullable', Rule::in(['a', 'mo', 'wk', 'd'])],
            'reporter' => ['required', 'array'],
            'reporter.qualification' => ['required', Rule::in(['physician', 'pharmacist', 'other_health_professional', 'consumer', 'lawyer', 'other'])],
            'reporter.country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'reaction' => ['required', 'array'],
            'reaction.narrative' => ['required', 'string', 'min:10', 'max:30000'],
            'reaction.meddra_code' => ['nullable', 'string', 'max:30'],
            'reaction.meddra_version' => ['nullable', 'string', 'max:30', 'required_with:reaction.meddra_code'],
            'suspect_products' => ['required', 'array', 'min:1', 'max:20'],
            'suspect_products.*.product_name' => ['required', 'string', 'max:500'],
            'suspect_products.*.active_substance' => ['nullable', 'string', 'max:500'],
            'suspect_products.*.product_code' => ['nullable', 'string', 'max:100'],
            'suspect_products.*.dose' => ['nullable', 'numeric', 'min:0'],
            'suspect_products.*.dose_unit' => ['nullable', 'string', 'max:30', 'required_with:suspect_products.*.dose'],
            'suspect_products.*.route' => ['nullable', 'string', 'max:100'],
            'suspect_products.*.therapy_start_at' => ['nullable', 'date', 'before_or_equal:now'],
            'suspect_products.*.therapy_stop_at' => ['nullable', 'date', 'before_or_equal:now'],
            'suspect_products.*.action_taken' => ['nullable', Rule::in(['drug_withdrawn', 'dose_reduced', 'dose_increased', 'dose_not_changed', 'unknown', 'not_applicable'])],
            'source_references' => ['nullable', 'array', 'max:100'],
            'source_references.*' => ['string', 'max:500'],
        ]);

        return response()->json($service->createVersion($case, $request->user(), $data), 201);
    }

    public function assessment(Request $request, RegulatedSafetyCaseVersion $version, SafetyCaseV2Service $service): JsonResponse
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

    public function medicalReview(Request $request, RegulatedSafetyCaseVersion $version, SafetyCaseV2Service $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rework'])],
            'notes' => ['required', 'string', 'min:10', 'max:10000'],
        ]);

        return response()->json($service->medicalReview($version, $request->user(), $data), 201);
    }

    public function susar(Request $request, RegulatedSafetyCaseVersion $version, SafetyCaseV2Service $service): JsonResponse
    {
        return response()->json($service->finalizeSusar($version, $request->user()), 201);
    }

    public function e2b(Request $request, SusarSnapshot $snapshot, E2bTransmissionService $service): JsonResponse
    {
        $data = $request->validate([
            'receiver_identifier' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ]);

        return response()->json($service->draftFromSusar(
            $snapshot,
            $request->user(),
            $data['receiver_identifier'],
        ), 201);
    }
}
