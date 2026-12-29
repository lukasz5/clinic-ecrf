<?php

namespace App\Services\Clinical;

use App\Models\CrfForm;
use App\Models\CrfFormExpectation;
use App\Models\CrfFormExpectationEvent;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\User;
use App\Models\VisitTemplate;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Support\ClinicTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VisitExpectationService
{
    public function __construct(
        private readonly ActiveStudyBuildGate $builds,
        private readonly AuditTrailService $audit,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function materializeSubject(Subject $subject, ?User $actor = null, ?Request $request = null): array
    {
        $subject->loadMissing('study.tenant');
        $build = $this->builds->assertActive($subject->study);
        if ($build === null) {
            return [];
        }

        $result = [];
        foreach ($build->manifest['visits'] ?? [] as $visitDefinition) {
            if (! is_array($visitDefinition) || ! isset($visitDefinition['uuid'])) {
                continue;
            }
            $template = VisitTemplate::query()
                ->where('study_id', $subject->study_id)
                ->where('uuid', $visitDefinition['uuid'])
                ->first();
            if (! $template) {
                throw ValidationException::withMessages([
                    'study_build' => 'Pakiet konfiguracji zawiera nieistniejącą definicję wizyty.',
                ]);
            }
            $kind = ($visitDefinition['repeating'] ?? false) ? 'repeating' : 'scheduled';
            $result[] = $this->materializeOccurrence(
                $subject,
                $template,
                $visitDefinition,
                $kind,
                1,
                $actor,
                $request,
            );
        }

        return $result;
    }

    /** @param array<string, mixed> $visitDefinition */
    public function materializeOccurrence(
        Subject $subject,
        VisitTemplate $template,
        array $visitDefinition,
        string $kind,
        int $occurrenceNumber,
        ?User $actor = null,
        ?Request $request = null,
    ): array {
        if (! in_array($kind, ['scheduled', 'repeating'], true) || $occurrenceNumber < 1) {
            throw ValidationException::withMessages(['visit' => 'Nieprawidłowy typ lub numer wystąpienia wizyty.']);
        }
        $subject->loadMissing('study.tenant', 'site');
        $build = $this->builds->assertActive($subject->study);
        if ($build === null || $template->study_id !== $subject->study_id
            || ! $this->builds->containsVisit($build, $template->uuid)) {
            throw ValidationException::withMessages(['study_build' => 'Wizyta nie należy do aktywnego pakietu konfiguracji.']);
        }

        $anchor = $subject->enrolled_at ?? $subject->screened_at ?? now();
        $dayOffset = $visitDefinition['day_offset'] ?? $template->day_offset;
        $target = $dayOffset === null ? null : Carbon::parse($anchor)->setTimezone(ClinicTime::zone($subject->site))->startOfDay()->addDays((int) $dayOffset);
        $before = (int) ($visitDefinition['window_before_days'] ?? $template->window_before_days);
        $after = (int) ($visitDefinition['window_after_days'] ?? $template->window_after_days);
        $materializationKey = hash('sha256', CanonicalJson::encode([
            'subject_uuid' => $subject->uuid,
            'build_uuid' => $build->uuid,
            'visit_template_uuid' => $template->uuid,
            'occurrence_number' => $occurrenceNumber,
        ]));
        $definitionHash = hash('sha256', CanonicalJson::encode($visitDefinition));
        $code = $occurrenceNumber === 1 ? $template->code : $template->code.'-'.$occurrenceNumber;
        $baseSequence = (int) ($visitDefinition['sequence'] ?? $template->sequence);
        $sequence = $occurrenceNumber === 1 ? $baseSequence : ($baseSequence * 1000 + $occurrenceNumber);

        $visit = SubjectVisit::query()->where('materialization_key', $materializationKey)->first();
        if (! $visit) {
            $visit = SubjectVisit::query()->firstOrCreate(
                ['subject_id' => $subject->id, 'code' => $code],
                [
                    'uuid' => (string) Str::uuid(),
                    'study_id' => $subject->study_id,
                    'study_build_release_id' => $build->id,
                    'visit_template_id' => $template->id,
                    'name' => (string) ($visitDefinition['name'] ?? $template->name),
                    'sequence' => $sequence,
                    'visit_type' => $kind,
                    'occurrence_number' => $occurrenceNumber,
                    'schedule_source' => 'study_build',
                    'materialization_key' => $materializationKey,
                    'schedule_definition_sha256' => $definitionHash,
                    'status' => 'planned',
                    'target_date' => $target?->toDateString(),
                    'window_opens_at' => $target?->copy()->subDays($before)->toDateString(),
                    'window_closes_at' => $target?->copy()->addDays($after)->toDateString(),
                ],
            );
        }
        if ($visit->study_build_release_id !== $build->id || $visit->visit_template_id !== $template->id) {
            throw ValidationException::withMessages(['visit' => 'Uczestnik ma już wizytę o tym kodzie, utworzoną z innego pakietu konfiguracji.']);
        }

        $forms = [];
        foreach ($visitDefinition['forms'] ?? [] as $formDefinition) {
            if (! is_array($formDefinition) || ! isset($formDefinition['uuid'], $formDefinition['version'])) {
                continue;
            }
            $form = CrfForm::query()
                ->where('study_id', $subject->study_id)
                ->where('uuid', $formDefinition['uuid'])
                ->where('version', (int) $formDefinition['version'])
                ->first();
            if (! $form || ! $this->builds->containsForm($build, $form)) {
                throw ValidationException::withMessages(['study_build' => 'Pakiet konfiguracji zawiera nieistniejącą wersję formularza CRF.']);
            }
            $instance = CrfFormInstance::query()->firstOrCreate(
                ['subject_visit_id' => $visit->id, 'crf_form_id' => $form->id],
                [
                    'uuid' => (string) Str::uuid(),
                    'study_id' => $subject->study_id,
                    'study_build_release_id' => $build->id,
                    'status' => 'not_started',
                    'source' => 'manual',
                ],
            );
            $expectation = $this->expectInstance(
                $instance,
                (bool) ($formDefinition['required'] ?? true),
                $actor,
                $request,
            );
            $forms[] = [
                'form_code' => $form->code,
                'form_version' => $form->version,
                'instance_uuid' => $instance->uuid,
                'expectation_uuid' => $expectation->uuid,
                'required' => $expectation->required,
            ];
        }

        return [
            'visit_uuid' => $visit->uuid,
            'visit_code' => $visit->code,
            'visit_type' => $visit->visit_type,
            'occurrence_number' => $visit->occurrence_number,
            'target_date' => $visit->target_date?->toDateString(),
            'forms' => $forms,
        ];
    }

    public function expectInstance(
        CrfFormInstance $instance,
        ?bool $required = null,
        ?User $actor = null,
        ?Request $request = null,
    ): CrfFormExpectation {
        $instance->loadMissing('form', 'visit.subject.study.tenant', 'visit.template', 'studyBuildRelease');
        $this->builds->assertInstance($instance);
        if ($instance->study_build_release_id === null) {
            throw ValidationException::withMessages(['expectation' => 'Expectation wymaga build-bound CRF instance.']);
        }

        $required ??= $this->requiredFromManifest($instance);
        $key = hash('sha256', CanonicalJson::encode([
            'visit_uuid' => $instance->visit->uuid,
            'form_uuid' => $instance->form->uuid,
            'form_version' => $instance->form->version,
            'build_uuid' => $instance->studyBuildRelease->uuid,
        ]));
        $definition = [
            'expectation_key' => $key,
            'required' => $required,
            'visit_type' => $instance->visit->visit_type,
            'occurrence_number' => $instance->visit->occurrence_number,
            'window_opens_at' => $instance->visit->window_opens_at?->toDateString(),
            'target_date' => $instance->visit->target_date?->toDateString(),
            'window_closes_at' => $instance->visit->window_closes_at?->toDateString(),
        ];
        $initialStatus = $this->statusForDates($instance->visit->window_opens_at, $instance->visit->window_closes_at);
        $expectation = CrfFormExpectation::query()->firstOrCreate(
            ['expectation_key' => $key],
            [
                'uuid' => (string) Str::uuid(),
                'study_id' => $instance->study_id,
                'subject_id' => $instance->visit->subject_id,
                'subject_visit_id' => $instance->subject_visit_id,
                'study_build_release_id' => $instance->study_build_release_id,
                'crf_form_id' => $instance->crf_form_id,
                'crf_form_instance_id' => $instance->id,
                'required' => $required,
                'status' => $initialStatus,
                'window_opens_at' => $instance->visit->window_opens_at,
                'target_date' => $instance->visit->target_date,
                'window_closes_at' => $instance->visit->window_closes_at,
                'definition_sha256' => hash('sha256', CanonicalJson::encode($definition)),
            ],
        );
        if ($expectation->crf_form_instance_id === null) {
            $expectation->update(['crf_form_instance_id' => $instance->id]);
        }
        if ($expectation->crf_form_instance_id !== $instance->id) {
            throw ValidationException::withMessages(['expectation' => 'Expectation jest już powiązane z inną instancją CRF.']);
        }
        if ($expectation->wasRecentlyCreated) {
            $this->event($expectation, null, $initialStatus, 'materialized', 'Materialized from immutable study build', $actor);
            if ($actor) {
                $this->audit->record(
                    $instance->visit->subject->study->tenant,
                    $instance->visit->subject->study,
                    $actor,
                    'crf.expectation_materialized',
                    $expectation,
                    ['expectation_key' => $key, 'required' => $required, 'status' => $initialStatus],
                    'Idempotent materialization from active study build',
                    $request,
                );
            }
        }

        return $expectation->fresh();
    }

    public function assertCompletable(CrfFormInstance $instance): CrfFormExpectation
    {
        $expectation = $this->expectInstance($instance);
        if ($instance->revision === 0 && $expectation->documentsAbsence()) {
            throw ValidationException::withMessages([
                'expectation' => 'Ten formularz oznaczono jako pominięty lub niedotyczący, więc nie można go wypełnić. Dane z dodatkowego spotkania zapisz w wizycie poza harmonogramem.',
            ]);
        }

        return $expectation;
    }

    public function fulfill(CrfFormInstance $instance, ?User $actor = null, ?Request $request = null): CrfFormExpectation
    {
        return DB::transaction(function () use ($instance, $actor, $request): CrfFormExpectation {
            $expectation = $this->expectInstance($instance, null, $actor, $request);
            $locked = CrfFormExpectation::query()->whereKey($expectation->id)->lockForUpdate()->firstOrFail();
            if ($locked->fulfilled_at !== null) {
                return $locked;
            }
            $locked->update([
                'crf_form_instance_id' => $instance->id,
                'fulfilled_at' => now(),
                'status_changed_by' => $actor?->id,
                'status_changed_at' => now(),
            ]);
            $this->event($locked, $locked->status, $locked->status, 'form_completed', 'CRF completion fulfilled expectation', $actor);

            return $locked->fresh();
        }, 3);
    }

    public function assertVisitCompletable(SubjectVisit $visit): void
    {
        foreach ($visit->formInstances()->get() as $instance) {
            $this->expectInstance($instance);
        }
        $blocking = CrfFormExpectation::query()
            ->where('subject_visit_id', $visit->id)
            ->where('required', true)
            ->whereNull('fulfilled_at')
            ->where('status', '!=', 'not_applicable')
            ->exists();
        if ($blocking) {
            throw ValidationException::withMessages([
                'expectations' => 'Wizyta ma niewypełnione wymagane formularze. Wypełnij je albo oznacz jako niedotyczące i podaj powód.',
            ]);
        }
    }

    public function markVisitTerminal(
        SubjectVisit $visit,
        string $status,
        string $reasonCode,
        string $reasonText,
        ?User $actor,
        ?Request $request = null,
    ): void {
        if (! in_array($status, ['missed', 'not_applicable'], true)) {
            throw ValidationException::withMessages(['status' => 'Nieprawidłowy terminalny status expectation.']);
        }
        if ($visit->formInstances()->where('revision', '>', 0)->exists()) {
            throw ValidationException::withMessages([
                'target_status' => 'Wizyta ma już zapisane dane, więc się odbyła. Oznacz osobno formularze, które nie będą wypełnione, i zakończ wizytę.',
            ]);
        }
        foreach ($visit->formInstances()->get() as $instance) {
            $this->expectInstance($instance, null, $actor, $request);
        }
        CrfFormExpectation::query()
            ->where('subject_visit_id', $visit->id)
            ->whereNull('fulfilled_at')
            ->whereNotIn('status', ['missed', 'not_applicable'])
            ->get()
            ->each(fn (CrfFormExpectation $expectation) => $this->transition(
                $expectation,
                $status,
                $reasonCode,
                $reasonText,
                $actor,
                $request,
            ));
    }

    public function transition(
        CrfFormExpectation $expectation,
        string $status,
        string $reasonCode,
        ?string $reasonText,
        ?User $actor = null,
        ?Request $request = null,
    ): CrfFormExpectation {
        if (! in_array($status, CrfFormExpectation::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Nieprawidłowy status expectation.']);
        }

        return DB::transaction(function () use ($expectation, $status, $reasonCode, $reasonText, $actor, $request): CrfFormExpectation {
            if (in_array($status, CrfFormExpectation::ABSENCE_STATUSES, true)) {
                // Saving a form locks the same row, so data and a recorded absence cannot meet.
                $filledIn = CrfFormInstance::query()->whereKey($expectation->crf_form_instance_id)->lockForUpdate()->first();
                if ($filledIn !== null && $filledIn->revision > 0) {
                    throw ValidationException::withMessages([
                        'status' => 'Formularz ma już zapisane dane, więc nie można go oznaczyć jako pominięty ani niedotyczący. Dokończ go i podpisz.',
                    ]);
                }
            }
            $locked = CrfFormExpectation::query()->whereKey($expectation->id)->lockForUpdate()->firstOrFail();
            if ($locked->fulfilled_at !== null && $status !== $locked->status) {
                throw ValidationException::withMessages(['status' => 'Ukończone expectation nie może zmienić statusu.']);
            }
            if ($locked->status === $status) {
                return $locked;
            }
            $before = $locked->status;
            $locked->update([
                'status' => $status,
                'reason_code' => in_array($status, ['missed', 'not_applicable'], true) ? $reasonCode : null,
                'reason_text' => in_array($status, ['missed', 'not_applicable'], true) ? $reasonText : null,
                'status_changed_by' => $actor?->id,
                'status_changed_at' => now(),
            ]);
            $this->event($locked, $before, $status, $reasonCode, $reasonText, $actor);
            if ($actor) {
                $locked->loadMissing('study.tenant');
                $this->audit->record(
                    $locked->study->tenant,
                    $locked->study,
                    $actor,
                    'crf.expectation_status_changed',
                    $locked,
                    ['from_status' => $before, 'to_status' => $status, 'reason_code' => $reasonCode],
                    $reasonText,
                    $request,
                );
            }

            return $locked->fresh();
        }, 3);
    }

    public function refreshDueStatuses(Study $study, ?User $actor = null, ?Request $request = null): int
    {
        $changed = 0;
        CrfFormExpectation::query()
            ->where('study_id', $study->id)
            ->whereNull('fulfilled_at')
            ->whereNotIn('status', ['missed', 'not_applicable'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $expectations) use (&$changed, $actor, $request): void {
                foreach ($expectations as $expectation) {
                    $status = $this->statusForDates($expectation->window_opens_at, $expectation->window_closes_at);
                    if ($status !== $expectation->status) {
                        $this->transition($expectation, $status, 'calendar_state', 'Status derived from controlled visit window', $actor, $request);
                        $changed++;
                    }
                }
            });

        return $changed;
    }

    public function worklistQuery(Study $study, array $filters = []): Builder
    {
        return CrfFormExpectation::query()
            ->where('study_id', $study->id)
            ->when(isset($filters['status']), fn (Builder $query) => $query->whereIn('status', (array) $filters['status']))
            ->when(isset($filters['subject_id']), fn (Builder $query) => $query->where('subject_id', $filters['subject_id']))
            ->when(isset($filters['required']), fn (Builder $query) => $query->where('required', (bool) $filters['required']))
            ->when(($filters['outstanding'] ?? false), fn (Builder $query) => $query
                ->whereNull('fulfilled_at')->where('status', '!=', 'not_applicable'))
            ->with(['subject.site', 'visit', 'form', 'instance'])
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END', ['overdue', 'due', 'missed'])
            ->orderBy('target_date')
            ->orderBy('id');
    }

    private function requiredFromManifest(CrfFormInstance $instance): bool
    {
        if ($instance->visit->template === null) {
            return true;
        }
        $visit = collect($instance->studyBuildRelease->manifest['visits'] ?? [])->first(
            fn ($item): bool => is_array($item) && ($item['uuid'] ?? null) === $instance->visit->template->uuid,
        );
        $form = collect($visit['forms'] ?? [])->first(
            fn ($item): bool => is_array($item)
                && ($item['uuid'] ?? null) === $instance->form->uuid
                && (int) ($item['version'] ?? 0) === $instance->form->version,
        );

        return (bool) ($form['required'] ?? true);
    }

    private function statusForDates(mixed $opensAt, mixed $closesAt): string
    {
        $today = now()->startOfDay();
        $open = $opensAt ? Carbon::parse($opensAt)->startOfDay() : null;
        $close = $closesAt ? Carbon::parse($closesAt)->endOfDay() : null;
        if ($open?->isAfter($today)) {
            return 'not_due';
        }
        if ($close?->isBefore($today)) {
            return 'overdue';
        }
        if ($open?->lte($today)) {
            return 'due';
        }

        return 'expected';
    }

    private function event(
        CrfFormExpectation $expectation,
        ?string $from,
        string $to,
        string $reasonCode,
        ?string $reasonText,
        ?User $actor,
    ): void {
        $attributes = [
            'uuid' => (string) Str::uuid(),
            'study_id' => $expectation->study_id,
            'crf_form_expectation_id' => $expectation->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason_code' => $reasonCode,
            'reason_text' => $reasonText,
            'actor_id' => $actor?->id,
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ];
        CrfFormExpectationEvent::query()->create([
            ...$attributes,
            'evidence_sha256' => CrfFormExpectationEvent::evidenceHash($attributes),
        ]);
    }
}
