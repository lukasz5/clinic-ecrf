<?php

namespace App\Http\Controllers;

use App\Models\ProtocolAmendment;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyBuildReleaseService;
use App\Support\RegulatedTrustPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StudyBuildReleaseController extends Controller
{
    public function console(Request $request, Study $study, ClinicalAccessService $access, StudyBuildReleaseService $service): View
    {
        $access->assertStudy($request->user(), $study, 'form.manage');

        return view('studies.builds', [
            'study' => $study,
            'preparationPreview' => $service->preparationPreview($study),
            'releases' => StudyBuildRelease::query()->where('study_id', $study->id)
                ->with('protocolAmendment')->orderByDesc('version')->paginate(20),
            'hasPending' => $service->hasPending($study),
            'amendments' => ProtocolAmendment::query()->where('study_id', $study->id)
                ->whereIn('status', ['draft', 'test', 'uat'])
                ->whereNull('target_study_build_release_id')
                ->where('base_study_build_release_id', $study->active_study_build_release_id)
                ->orderByDesc('to_version')->get(['id', 'title', 'to_version']),
            'canGenerate' => RegulatedTrustPolicy::actorCanManageStudy($request->user()->id, $study->id),
            'canApprove' => $access->allowsStudy($request->user(), $study, 'study.manage')
                && RegulatedTrustPolicy::actorCanManageStudy($request->user()->id, $study->id),
        ]);
    }

    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        StudyBuildReleaseService $service,
    ): JsonResponse|RedirectResponse {
        $access->assertStudy($request->user(), $study, 'form.manage');
        $data = $request->validate(['protocol_amendment_id' => [
            'nullable',
            'integer',
            Rule::exists('protocol_amendments', 'id')->where('study_id', $study->id),
        ]]);
        $amendment = isset($data['protocol_amendment_id'])
            ? ProtocolAmendment::query()->where('study_id', $study->id)->findOrFail($data['protocol_amendment_id'])
            : null;
        $release = $service->generate($study, $request->user(), $request, $amendment);

        return $request->expectsJson()
            ? response()->json($release, 201)
            : redirect()->route('clinical-extensions.study-builds.console', $study)
                ->with('status', 'Pakiet konfiguracji utworzono do niezależnego przeglądu.');
    }

    public function approve(
        Request $request,
        StudyBuildRelease $release,
        ClinicalAccessService $access,
        StudyBuildReleaseService $service,
    ): JsonResponse|RedirectResponse {
        $release->loadMissing('study');
        $access->assertStudy($request->user(), $release->study, 'study.manage');
        $data = $request->validate(['password' => ['required', 'string', 'max:1000']]);

        $approved = $service->approve($release, $request->user(), $data['password'], $request);

        return $request->expectsJson()
            ? response()->json($approved)
            : redirect()->route('clinical-extensions.study-builds.console', $release->study)
                ->with('status', 'Pakiet konfiguracji zatwierdzono. Uruchomienie badania jest osobnym krokiem.');
    }
}
