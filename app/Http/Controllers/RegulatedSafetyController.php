<?php

namespace App\Http\Controllers;

use App\Models\RegulatedSafetyCase;
use App\Models\SafetyEvent;
use App\Services\Regulated\SafetyCaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RegulatedSafetyController extends Controller
{
    public function store(Request $request, SafetyEvent $event, SafetyCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'case_number' => ['required', 'string', 'max:100', Rule::unique('regulated_safety_cases')->where('study_id', $event->subject->study_id)],
            'classification' => ['required', Rule::in(['ae', 'sae', 'aesi'])],
            'causality' => ['required', Rule::in(['not_related', 'unlikely', 'possible', 'probable', 'definite'])],
            'expectedness' => ['required', Rule::in(['expected', 'unexpected', 'unknown'])],
            'outcome' => ['required', Rule::in(['recovered', 'recovering', 'not_recovered', 'sequelae', 'fatal', 'unknown'])],
            'seriousness_criteria' => ['nullable', 'array'],
            'seriousness_criteria.*' => ['string', Rule::in(['death', 'life_threatening', 'hospitalization', 'disability', 'congenital_anomaly', 'other_medically_important'])],
            'sponsor_awareness_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->create($event, $request->user(), $data), 201);
    }

    public function finalize(Request $request, RegulatedSafetyCase $case, SafetyCaseService $service): JsonResponse
    {
        return response()->json($service->finalizeInitial($case, $request->user()));
    }

    public function followUp(Request $request, RegulatedSafetyCase $case, SafetyCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'information_received_at' => ['required', 'date', 'before_or_equal:now'],
            'narrative' => ['required', 'string', 'max:30000'],
            'causality' => ['required', Rule::in(['not_related', 'unlikely', 'possible', 'probable', 'definite'])],
            'expectedness' => ['required', Rule::in(['expected', 'unexpected', 'unknown'])],
            'outcome' => ['required', Rule::in(['recovered', 'recovering', 'not_recovered', 'sequelae', 'fatal', 'unknown'])],
            'source_references' => ['nullable', 'array'],
            'source_references.*' => ['string', 'max:500'],
        ]);

        return response()->json($service->followUp($case, $request->user(), $data), 201);
    }
}
