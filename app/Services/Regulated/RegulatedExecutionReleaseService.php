<?php

namespace App\Services\Regulated;

use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedPlanVersion;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegulatedExecutionReleaseService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function draft(
        Study $study,
        RegulatedPlanVersion $plan,
        StudyBuildRelease $studyBuild,
        User $actor,
        ?Request $request = null,
    ): RegulatedExecutionRelease {
        $this->access->assertProfileManager($actor, $study);
        $this->assertSources($study, $plan, $studyBuild);

        return DB::transaction(function () use ($study, $plan, $studyBuild, $actor, $request): RegulatedExecutionRelease {
            $lockedStudy = Study::query()->with('tenant')->lockForUpdate()->findOrFail($study->id);
            $lockedPlan = RegulatedPlanVersion::query()->with(['profile', 'endpoints'])->lockForUpdate()->findOrFail($plan->id);
            $lockedBuild = StudyBuildRelease::query()->lockForUpdate()->findOrFail($studyBuild->id);
            $this->assertSources($lockedStudy, $lockedPlan, $lockedBuild);

            $releases = RegulatedExecutionRelease::query()
                ->where('study_id', $lockedStudy->id)
                ->where('plan_type', $lockedPlan->plan_type)
                ->lockForUpdate()
                ->get();
            if ($releases->contains('status', 'draft')) {
                throw ValidationException::withMessages([
                    'execution_release' => 'Dla tego typu planu istnieje już execution release oczekujący na akceptację.',
                ]);
            }

            $manifest = $this->manifest($lockedPlan, $lockedBuild);
            $release = RegulatedExecutionRelease::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $lockedStudy->id,
                'plan_version_id' => $lockedPlan->id,
                'study_build_release_id' => $lockedBuild->id,
                'plan_type' => $lockedPlan->plan_type,
                'version' => ((int) $releases->max('version')) + 1,
                'status' => 'draft',
                'manifest' => $manifest,
                'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
                'created_by' => $actor->id,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'regulated.execution_release_drafted', $release, [
                'release_uuid' => $release->uuid,
                'plan_type' => $release->plan_type,
                'plan_version' => $lockedPlan->version,
                'study_build_version' => $lockedBuild->version,
                'endpoint_count' => $lockedPlan->endpoints->count(),
                'manifest_sha256' => $release->manifest_sha256,
            ], 'Immutable execution release binds approved plan, endpoints and study build', $request);

            return $release;
        }, 3);
    }

    public function approve(RegulatedExecutionRelease $release, User $actor, ?Request $request = null): RegulatedExecutionRelease
    {
        $release->loadMissing('study.tenant');
        $this->access->assertProfileManager($actor, $release->study);
        if ($release->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Execution release wymaga niezależnego zatwierdzającego.']);
        }

        return DB::transaction(function () use ($release, $actor, $request): RegulatedExecutionRelease {
            $releases = RegulatedExecutionRelease::query()
                ->where('study_id', $release->study_id)
                ->where('plan_type', $release->plan_type)
                ->lockForUpdate()
                ->get();
            $locked = $releases->firstWhere('id', $release->id);
            if (! $locked || $locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Execution release nie oczekuje na niezależne zatwierdzenie.']);
            }
            $locked->loadMissing(['study.tenant', 'plan.profile', 'plan.endpoints', 'studyBuild']);
            $this->assertSources($locked->study, $locked->plan, $locked->studyBuild);
            $manifest = $this->manifest($locked->plan, $locked->studyBuild);
            $hash = hash('sha256', CanonicalJson::encode($manifest));
            if (! hash_equals($locked->manifest_sha256, $hash)
                || ! hash_equals($locked->manifest_sha256, hash('sha256', CanonicalJson::encode($locked->manifest)))) {
                throw ValidationException::withMessages(['manifest' => 'Źródła execution release zmieniły się lub integralność manifestu jest naruszona.']);
            }

            $previous = $releases->firstWhere('status', 'active');
            if ($previous) {
                $previous->update([
                    'status' => 'superseded',
                    'superseded_by_id' => $locked->id,
                    'superseded_at' => now(),
                ]);
            }
            $locked->update([
                'status' => 'active',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'regulated.execution_release_activated', $locked, [
                'release_uuid' => $locked->uuid,
                'plan_type' => $locked->plan_type,
                'manifest_sha256' => $locked->manifest_sha256,
                'superseded_release_uuid' => $previous?->uuid,
            ], 'Independent activation of regulated execution release', $request);

            return $locked->fresh();
        }, 3);
    }

    public function manifest(RegulatedPlanVersion $plan, StudyBuildRelease $studyBuild): array
    {
        $plan->loadMissing(['profile', 'endpoints']);

        return [
            'contract' => 'clinic-regulated-execution-release.v1',
            'study_id' => $plan->study_id,
            'profile_id' => $plan->regulated_study_profile_id,
            'profile_version' => $plan->profile?->version,
            'plan' => [
                'uuid' => $plan->uuid,
                'type' => $plan->plan_type,
                'version' => $plan->version,
                'definition_sha256' => $plan->definition_sha256,
            ],
            'study_build' => [
                'uuid' => $studyBuild->uuid,
                'version' => $studyBuild->version,
                'manifest_sha256' => $studyBuild->manifest_sha256,
            ],
            'endpoints' => $plan->endpoints
                ->sortBy('endpoint_code')
                ->map(fn (RegulatedPlanEndpoint $endpoint): array => [
                    'uuid' => $endpoint->uuid,
                    'code' => $endpoint->endpoint_code,
                    'role' => $endpoint->endpoint_role,
                    'domain' => $endpoint->endpoint_domain,
                    'unit' => $endpoint->unit,
                    'definition_sha256' => $endpoint->definition_sha256,
                ])->values()->all(),
        ];
    }

    private function assertSources(Study $study, RegulatedPlanVersion $plan, StudyBuildRelease $studyBuild): void
    {
        $plan->loadMissing(['profile', 'endpoints']);
        if ($plan->study_id !== $study->id || $studyBuild->study_id !== $study->id) {
            abort(404);
        }
        if ($plan->status !== 'approved' || $studyBuild->status !== 'approved') {
            throw ValidationException::withMessages([
                'sources' => 'Execution release wymaga zatwierdzonego CIP/PSP i zatwierdzonego study build.',
            ]);
        }
        if ($plan->profile?->status !== 'active'
            || $plan->regulated_study_profile_id !== $studyBuild->regulated_profile_id) {
            throw ValidationException::withMessages([
                'regulated_profile' => 'CIP/PSP i study build muszą wskazywać tę samą aktywną wersję profilu.',
            ]);
        }
        if ($plan->endpoints->isEmpty()) {
            throw ValidationException::withMessages(['endpoints' => 'Execution release nie może zostać utworzony bez endpointów.']);
        }
    }
}
