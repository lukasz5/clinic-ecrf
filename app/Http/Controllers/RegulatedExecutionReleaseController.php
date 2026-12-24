<?php

namespace App\Http\Controllers;

use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedPlanVersion;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Services\Regulated\RegulatedExecutionReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RegulatedExecutionReleaseController extends Controller
{
    public function store(Request $request, Study $study, RegulatedExecutionReleaseService $service): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer', Rule::exists('regulated_plan_versions', 'id')->where('study_id', $study->id)],
            'study_build_release_id' => ['required', 'integer', Rule::exists('study_build_releases', 'id')->where('study_id', $study->id)],
        ]);
        $plan = RegulatedPlanVersion::query()->findOrFail($data['plan_version_id']);
        $build = StudyBuildRelease::query()->findOrFail($data['study_build_release_id']);

        return response()->json($service->draft($study, $plan, $build, $request->user(), $request), 201);
    }

    public function approve(
        Request $request,
        RegulatedExecutionRelease $release,
        RegulatedExecutionReleaseService $service,
    ): JsonResponse {
        return response()->json($service->approve($release, $request->user(), $request));
    }
}
