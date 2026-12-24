<?php

namespace App\Http\Controllers;

use App\Models\AiReviewCase;
use App\Models\AiUseCaseRelease;
use App\Models\Study;
use App\Services\Ai\ClinicalAiAssistanceService;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClinicalAiController extends Controller
{
    public function page(Request $request, Study $study, ClinicalAccessService $access): View
    {
        $access->assertStudy($request->user(), $study, 'study.read');

        return view('studies.clinical-ai', [
            'study' => $study,
            'releases' => AiUseCaseRelease::query()->where('study_id', $study->id)->latest('id')->get(),
            'cases' => AiReviewCase::query()
                ->where('study_id', $study->id)
                ->with('release:id,uuid,use_case,version,status,model,model_version')
                ->latest('requested_at')
                ->limit(200)
                ->get(),
            'canManage' => $access->allowsStudy($request->user(), $study, 'study.manage'),
            'globallyEnabled' => (bool) config('clinic.ai.enabled'),
        ]);
    }

    public function releases(Request $request, Study $study, ClinicalAccessService $access): JsonResponse
    {
        $access->assertStudy($request->user(), $study, 'study.read');

        return response()->json(AiUseCaseRelease::query()
            ->where('study_id', $study->id)
            ->latest('id')
            ->get()
            ->makeHidden(['policy_snapshot']));
    }

    public function createRelease(Request $request, Study $study, ClinicalAiAssistanceService $service): JsonResponse
    {
        $data = $request->validate([
            'use_case' => ['required', 'string', 'max:80'],
            'intended_purpose' => ['required', 'string', 'min:20', 'max:4000'],
            'provider' => ['required', 'string', 'max:100'],
            'model' => ['required', 'string', 'max:120'],
            'model_version' => ['required', 'string', 'max:120'],
            'prompt_template_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/i'],
            'validation_dataset_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/i'],
            'allowed_input_classifications' => ['required', 'array', 'min:1', 'max:10'],
            'allowed_input_classifications.*' => ['required', 'string', 'max:80'],
            'allowed_source_types' => ['required', 'array', 'min:1', 'max:20'],
            'allowed_source_types.*' => ['required', 'string', 'max:80'],
        ]);

        return response()->json($service->createRelease($study, $request->user(), $data), 201);
    }

    public function approveRelease(Request $request, AiUseCaseRelease $release, ClinicalAiAssistanceService $service): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:1000']]);

        return response()->json($service->approveRelease($release, $request->user(), $data['password']));
    }

    public function suspendRelease(Request $request, AiUseCaseRelease $release, ClinicalAiAssistanceService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:20', 'max:4000']]);

        return response()->json($service->suspendRelease($release, $request->user(), $data['reason']));
    }

    public function worklist(Request $request, Study $study, ClinicalAccessService $access): JsonResponse
    {
        $access->assertStudy($request->user(), $study, 'study.read');
        $cases = AiReviewCase::query()
            ->where('study_id', $study->id)
            ->with('release:id,uuid,use_case,version,status,model,model_version')
            ->latest('requested_at')
            ->limit(200)
            ->get()
            ->map(fn (AiReviewCase $case): array => $this->casePayload($case));

        return response()->json(['cases' => $cases]);
    }

    public function requestDraft(Request $request, Study $study, ClinicalAiAssistanceService $service): JsonResponse
    {
        $data = $request->validate([
            'use_case' => ['required', 'string', 'max:80'],
            'source_type' => ['required', 'string', 'max:80'],
            'source_id' => ['required', 'string', 'max:200'],
            'input_classification' => ['required', 'string', 'max:80'],
            'input_payload' => ['required', 'array'],
            'contains_direct_identifiers' => ['required', 'boolean', Rule::in([false, 0, '0'])],
        ]);
        $case = $service->requestDraft($study, $request->user(), $data);

        return response()->json($this->casePayload($case), 202);
    }

    public function review(Request $request, AiReviewCase $case, ClinicalAiAssistanceService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required', 'string', 'min:20', 'max:4000'],
        ]);

        return response()->json($this->casePayload(
            $service->review($case, $request->user(), $data['decision'], $data['reason']),
        ));
    }

    private function casePayload(AiReviewCase $case): array
    {
        return [
            'uuid' => $case->uuid,
            'use_case' => $case->use_case,
            'status' => $case->status,
            'source_type' => $case->source_type,
            'source_id' => $case->source_id,
            'input_sha256' => $case->input_sha256,
            'prompt_sha256' => $case->prompt_sha256,
            'output_sha256' => $case->output_sha256,
            'findings' => $case->findings,
            'confidence' => $case->confidence !== null ? (float) $case->confidence : null,
            'abstained' => $case->abstained,
            'decision' => $case->decision,
            'decision_sha256' => $case->decision_sha256,
            'requested_at' => $case->requested_at?->toIso8601String(),
            'generated_at' => $case->generated_at?->toIso8601String(),
            'reviewed_at' => $case->reviewed_at?->toIso8601String(),
            'human_review_required' => true,
            'autonomous_mutation' => false,
        ];
    }
}
