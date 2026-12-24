<?php

namespace App\Services\Regulated;

use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedPlanEndpoint;
use App\Models\Study;
use App\Services\Audit\CanonicalJson;
use Illuminate\Validation\ValidationException;

class RegulatedExecutionGate
{
    public function active(Study $study, string $planType): RegulatedExecutionRelease
    {
        $release = RegulatedExecutionRelease::query()
            ->where('study_id', $study->id)
            ->where('plan_type', $planType)
            ->where('status', 'active')
            ->with(['plan.profile', 'plan.endpoints', 'studyBuild'])
            ->first();
        if (! $release) {
            throw ValidationException::withMessages([
                'execution_release' => 'Wykonanie wymaga aktywnego, niezależnie zatwierdzonego regulated execution release.',
            ]);
        }
        if ($release->plan?->status !== 'approved'
            || $release->studyBuild?->status !== 'approved'
            || $release->plan?->profile?->status !== 'active'
            || $release->plan_version_id !== $release->plan?->id
            || $release->study_build_release_id !== $release->studyBuild?->id) {
            throw ValidationException::withMessages(['execution_release' => 'Źródła aktywnego execution release nie są już aktywne.']);
        }
        $expected = app(RegulatedExecutionReleaseService::class)->manifest($release->plan, $release->studyBuild);
        if (! hash_equals($release->manifest_sha256, hash('sha256', CanonicalJson::encode($expected)))
            || ! hash_equals($release->manifest_sha256, hash('sha256', CanonicalJson::encode($release->manifest)))) {
            throw ValidationException::withMessages(['execution_release' => 'Integralność execution release nie została potwierdzona.']);
        }

        return $release;
    }

    public function endpoint(RegulatedExecutionRelease $release, int $endpointId): RegulatedPlanEndpoint
    {
        $endpoint = RegulatedPlanEndpoint::query()
            ->where('study_id', $release->study_id)
            ->where('plan_version_id', $release->plan_version_id)
            ->find($endpointId);
        if (! $endpoint) {
            throw ValidationException::withMessages(['plan_endpoint_id' => 'Endpoint nie należy do aktywnego execution release.']);
        }

        return $endpoint;
    }
}
