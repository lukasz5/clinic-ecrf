<?php

namespace App\Http\Controllers;

use App\Models\PrivacyPolicyRelease;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Privacy\PrivacyPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrivacyPolicyController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, PrivacyPolicyService $service): JsonResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $validated = $request->validate([
            'processing_rules' => ['required', 'array', 'min:1'],
            'processing_rules.*' => ['required', 'array'],
            'processing_rules.*.purpose_code' => ['required', 'distinct', 'regex:/^[a-z0-9_.:-]{2,120}$/'],
            'processing_rules.*.article_6_basis' => ['required', Rule::in(['consent', 'contract', 'legal_obligation', 'vital_interests', 'public_task', 'legitimate_interests'])],
            'processing_rules.*.article_9_condition' => ['required', Rule::in(['explicit_consent', 'employment_social_security', 'vital_interests', 'not_for_profit', 'manifestly_public', 'legal_claims', 'substantial_public_interest', 'health_social_care', 'public_health', 'research_statistics'])],
            'processing_rules.*.record_classes' => ['required', 'array', 'min:1'],
            'processing_rules.*.record_classes.*' => ['string', 'regex:/^[a-z0-9_.:-]{2,120}$/'],
            'processing_rules.*.recipients' => ['present', 'array'],
            'processing_rules.*.recipients.*' => ['string', 'regex:/^[a-z0-9_.:-]{2,120}$/'],
            'processing_rules.*.transfers' => ['present', 'array'],
            'processing_rules.*.transfers.*' => ['string', 'regex:/^[a-z0-9_.:-]{2,160}$/'],
        ]);
        $policy = $service->create($study, $validated, $request->user(), $request);

        return response()->json($policy, 201);
    }

    public function approve(Request $request, PrivacyPolicyRelease $privacyPolicyRelease, ClinicalAccessService $access, PrivacyPolicyService $service): JsonResponse
    {
        $privacyPolicyRelease->loadMissing('study');
        $access->assertStudy($request->user(), $privacyPolicyRelease->study, 'study.manage');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'effective_at' => ['nullable', 'date'],
        ]);
        $policy = $service->approve(
            $privacyPolicyRelease,
            $request->user(),
            $validated['password'],
            isset($validated['effective_at']) ? CarbonImmutable::parse($validated['effective_at'])->utc() : null,
            $request,
        );

        return response()->json($policy);
    }
}
