<?php

namespace App\Services\Clinical;

use App\Enums\SubjectStatus;
use App\Models\CrfFormInstance;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Support\ClinicTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubjectEnrollmentService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly ActiveConsentGate $consents,
        private readonly VisitExpectationService $expectations,
    ) {}

    public function enroll(Subject $subject, User $actor, Request $request): Subject
    {
        return DB::transaction(function () use ($subject, $actor, $request): Subject {
            $locked = Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant', 'site');
            if ($this->studyBuilds->required() && $locked->study->active_study_build_release_id !== null) {
                $this->consents->assertActive($locked, 'main_icf', $locked->consentLanguage());
            } elseif (! $locked->hasActiveMainConsent()) {
                throw ValidationException::withMessages([
                    'consent' => 'Aktywna zgoda główna jest wymagana przed włączeniem uczestnika.',
                ]);
            }
            $eligibility = $locked->eligibilityAssessments()->latest('assessed_at')->latest('id')->first();
            if (! $eligibility?->eligible) {
                throw ValidationException::withMessages([
                    'eligibility' => 'Przed włączeniem wymagana jest aktualna, pozytywna ocena kryteriów kwalifikacji.',
                ]);
            }
            if ($locked->status !== SubjectStatus::Screened) {
                throw ValidationException::withMessages(['status' => 'Aktualny status nie pozwala na włączenie uczestnika.']);
            }

            $before = $locked->status->value;
            $enrolledAt = now();
            $locked->update(['status' => SubjectStatus::Enrolled, 'enrolled_at' => $enrolledAt]);
            $build = $this->studyBuilds->assertActive($locked->study);
            $instantiated = $build
                ? $this->expectations->materializeSubject($locked, $actor, $request)
                : $this->materializeLegacySchedule($locked, $enrolledAt);
            $this->audit->record(
                $locked->study->tenant,
                $locked->study,
                $actor,
                'subject.enrolled',
                $locked,
                [
                    'before_status' => $before,
                    'after_status' => SubjectStatus::Enrolled->value,
                    'eligibility_assessment_uuid' => $eligibility->uuid,
                    'study_build_uuid' => $build?->uuid,
                    'study_build_manifest_sha256' => $build?->manifest_sha256,
                    'instantiated_schedule' => $instantiated,
                ],
                $request->string('reason')->toString() ?: 'Eligibility and consent confirmed',
                $request,
            );

            return $locked->fresh();
        }, 3);
    }

    /** @return array<int, array<string, mixed>> */
    private function materializeLegacySchedule(Subject $subject, mixed $enrolledAt): array
    {
        $subject->loadMissing('study.visitTemplates.forms');
        $instantiated = [];
        foreach ($subject->study->visitTemplates->where('active', true) as $template) {
            $targetDate = $template->day_offset === null
                ? null
                : $enrolledAt->copy()->setTimezone(ClinicTime::zone($subject->site))->startOfDay()->addDays($template->day_offset);
            $visit = SubjectVisit::query()->firstOrCreate(
                ['subject_id' => $subject->id, 'code' => $template->code],
                [
                    'uuid' => (string) Str::uuid(),
                    'study_id' => $subject->study_id,
                    'visit_template_id' => $template->id,
                    'name' => $template->name,
                    'sequence' => $template->sequence,
                    'visit_type' => 'scheduled',
                    'status' => 'planned',
                    'target_date' => $targetDate?->toDateString(),
                    'window_opens_at' => $targetDate?->copy()->subDays($template->window_before_days)->toDateString(),
                    'window_closes_at' => $targetDate?->copy()->addDays($template->window_after_days)->toDateString(),
                ],
            );
            foreach ($template->forms as $form) {
                CrfFormInstance::query()->firstOrCreate(
                    ['subject_visit_id' => $visit->id, 'crf_form_id' => $form->id],
                    [
                        'uuid' => (string) Str::uuid(),
                        'study_id' => $subject->study_id,
                        'status' => 'not_started',
                        'source' => 'manual',
                    ],
                );
            }
            $instantiated[] = [
                'visit_code' => $visit->code,
                'target_date' => $visit->target_date?->toDateString(),
                'forms' => $template->forms->map(fn ($form): string => "{$form->code}:{$form->version}")->all(),
            ];
        }

        return $instantiated;
    }
}
