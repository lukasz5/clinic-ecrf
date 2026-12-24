<?php

namespace App\Services\Clinical;

use App\Models\CrfFormInstance;
use App\Models\LegacyStudyBuildBindingPlan;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\SubjectVisit;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class LegacyStudyBuildBindingService
{
    public function __construct(private readonly ActiveStudyBuildGate $builds) {}

    public function generate(?Study $study = null): LegacyStudyBuildBindingPlan
    {
        $analysis = $this->analyze($study);
        $planHash = hash('sha256', CanonicalJson::encode($analysis));
        $existing = LegacyStudyBuildBindingPlan::query()->where('plan_sha256', $planHash)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($study, $analysis, $planHash): LegacyStudyBuildBindingPlan {
            $plan = LegacyStudyBuildBindingPlan::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study?->id,
                'status' => 'generated',
                'plan' => $analysis,
                'plan_sha256' => $planHash,
                'binding_count' => count($analysis['bindings']),
                'issue_count' => count($analysis['issues']),
                'generated_at' => now(),
            ]);
            foreach ($analysis['bindings'] as $binding) {
                $item = [
                    'entity_type' => $binding['entity_type'],
                    'entity_id' => (int) $binding['entity_id'],
                    'target_study_build_release_id' => (int) $binding['target_study_build_release_id'],
                ];
                DB::table('legacy_study_build_binding_plan_items')->insert([
                    'legacy_study_build_binding_plan_id' => $plan->id,
                    ...$item,
                    'item_sha256' => hash('sha256', CanonicalJson::encode($item)),
                    'created_at' => now(),
                ]);
            }

            return $plan;
        }, 3);
    }

    public function approve(LegacyStudyBuildBindingPlan $plan, User $approver): LegacyStudyBuildBindingPlan
    {
        if ($approver->status !== 'active' || ! $this->canApprove($plan, $approver)) {
            throw ValidationException::withMessages([
                'approved_by' => 'Plan może zatwierdzić aktywny tenant admin lub sponsor admin właściwego badania.',
            ]);
        }

        return DB::transaction(function () use ($plan, $approver): LegacyStudyBuildBindingPlan {
            $locked = LegacyStudyBuildBindingPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'generated') {
                throw ValidationException::withMessages(['plan' => 'Tylko wygenerowany plan może zostać zatwierdzony.']);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            return $locked->fresh();
        }, 3);
    }

    public function apply(LegacyStudyBuildBindingPlan $plan): LegacyStudyBuildBindingPlan
    {
        return DB::transaction(function () use ($plan): LegacyStudyBuildBindingPlan {
            $locked = LegacyStudyBuildBindingPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved' || $locked->approved_by === null || $locked->approved_at === null) {
                throw ValidationException::withMessages(['plan' => 'Apply wymaga jawnie zatwierdzonego planu.']);
            }
            if ($locked->issue_count > 0) {
                throw ValidationException::withMessages([
                    'plan' => 'Plan zawiera niejednoznaczności; żadna zmiana nie została zastosowana.',
                ]);
            }
            $study = $locked->study_id ? Study::query()->findOrFail($locked->study_id) : null;
            $current = $this->analyze($study);
            if (! hash_equals((string) $locked->plan['state_sha256'], (string) $current['state_sha256'])) {
                throw ValidationException::withMessages([
                    'plan' => 'Stan danych zmienił się od wygenerowania planu; wygeneruj nowy dry-run.',
                ]);
            }
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SELECT set_config('clinic.legacy_binding_plan_sha256', ?, true)", [$locked->plan_sha256]);
            }

            $applied = [];
            foreach ($locked->plan['bindings'] as $binding) {
                if ($binding['entity_type'] !== 'subject_visit') {
                    continue;
                }
                $affected = DB::table('subject_visits')
                    ->where('id', $binding['entity_id'])
                    ->whereNull('study_build_release_id')
                    ->update(['study_build_release_id' => $binding['target_study_build_release_id']]);
                if ($affected !== 1) {
                    throw new RuntimeException('Visit binding changed during apply; transaction rolled back.');
                }
                $applied[] = $binding;
            }
            foreach ($locked->plan['bindings'] as $binding) {
                if ($binding['entity_type'] !== 'crf_form_instance') {
                    continue;
                }
                $affected = DB::table('crf_form_instances')
                    ->where('id', $binding['entity_id'])
                    ->whereNull('study_build_release_id')
                    ->update(['study_build_release_id' => $binding['target_study_build_release_id']]);
                if ($affected !== 1) {
                    throw new RuntimeException('CRF instance binding changed during apply; transaction rolled back.');
                }
                $applied[] = $binding;
            }
            $resultHash = hash('sha256', CanonicalJson::encode([
                'plan_sha256' => $locked->plan_sha256,
                'bindings' => $applied,
            ]));
            $locked->update([
                'status' => 'applied',
                'applied_at' => now(),
                'result_sha256' => $resultHash,
            ]);

            return $locked->fresh();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function analyze(?Study $scope = null): array
    {
        $visits = SubjectVisit::query()
            ->whereNull('study_build_release_id')
            ->when($scope, fn ($query) => $query->where('study_id', $scope->id))
            ->with(['subject.study.activeBuildRelease', 'template'])
            ->orderBy('id')
            ->get();
        $bindings = [];
        $issues = [];
        $visitTargets = [];

        foreach ($visits as $visit) {
            $study = $visit->subject->study;
            $build = $study->activeBuildRelease;
            if (! $build || $build->status !== 'approved') {
                $issues[] = $this->issue('subject_visit', $visit->id, 'missing_active_approved_build');

                continue;
            }
            if (! $visit->template || ! $this->builds->containsVisit($build, $visit->template->uuid)) {
                $issues[] = $this->issue('subject_visit', $visit->id, 'visit_template_not_unambiguously_in_active_build');

                continue;
            }
            $binding = $this->binding('subject_visit', $visit->id, $build->id, $study->id);
            $bindings[] = $binding;
            $visitTargets[$visit->id] = $build->id;
        }

        $instances = CrfFormInstance::query()
            ->whereNull('study_build_release_id')
            ->when($scope, fn ($query) => $query->where('study_id', $scope->id))
            ->with(['visit.template', 'visit.studyBuildRelease', 'form'])
            ->orderBy('id')
            ->get();
        foreach ($instances as $instance) {
            $targetBuildId = $instance->visit->study_build_release_id ?? ($visitTargets[$instance->subject_visit_id] ?? null);
            $build = $targetBuildId ? StudyBuildRelease::query()->find($targetBuildId) : null;
            if (! $build || ! $this->builds->containsFormForVisit($build, $instance->visit, $instance->form)) {
                $issues[] = $this->issue('crf_form_instance', $instance->id, 'form_not_unambiguously_in_visit_build');

                continue;
            }
            $bindings[] = $this->binding('crf_form_instance', $instance->id, $build->id, $instance->study_id);
        }

        $mismatches = CrfFormInstance::query()
            ->whereNotNull('study_build_release_id')
            ->when($scope, fn ($query) => $query->where('study_id', $scope->id))
            ->whereHas('visit', fn ($query) => $query->whereColumn(
                'subject_visits.study_build_release_id',
                '!=',
                'crf_form_instances.study_build_release_id',
            ))
            ->pluck('id');
        foreach ($mismatches as $id) {
            $issues[] = $this->issue('crf_form_instance', (int) $id, 'existing_cross_build_mismatch_requires_manual_investigation');
        }

        $bindings = collect($bindings)->sortBy(fn (array $item): string => $item['entity_type'].':'.str_pad((string) $item['entity_id'], 20, '0', STR_PAD_LEFT))->values()->all();
        $issues = collect($issues)->sortBy(fn (array $item): string => $item['entity_type'].':'.str_pad((string) $item['entity_id'], 20, '0', STR_PAD_LEFT))->values()->all();
        $state = ['bindings' => $bindings, 'issues' => $issues];

        return [
            'contract' => 'clinic-study-build-binding-plan.v1',
            'scope_study_uuid' => $scope?->uuid,
            'state_sha256' => hash('sha256', CanonicalJson::encode($state)),
            ...$state,
        ];
    }

    private function canApprove(LegacyStudyBuildBindingPlan $plan, User $user): bool
    {
        if ($user->canAdministerTenant()) {
            return true;
        }
        if ($plan->study_id === null) {
            return false;
        }

        return $user->studyMemberships()
            ->where('study_id', $plan->study_id)
            ->where('role', 'sponsor_admin')
            ->where('is_active', true)
            ->exists();
    }

    /** @return array<string, int|string> */
    private function binding(string $entityType, int $entityId, int $buildId, int $studyId): array
    {
        return [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'study_id' => $studyId,
            'expected_current_study_build_release_id' => 0,
            'target_study_build_release_id' => $buildId,
        ];
    }

    /** @return array<string, int|string> */
    private function issue(string $entityType, int $entityId, string $reason): array
    {
        return ['entity_type' => $entityType, 'entity_id' => $entityId, 'reason' => $reason];
    }
}
