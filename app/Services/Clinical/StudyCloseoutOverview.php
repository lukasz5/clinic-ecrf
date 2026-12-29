<?php

namespace App\Services\Clinical;

use App\Enums\FormStatus;
use App\Enums\StudyStatus;
use App\Enums\SubjectStatus;
use App\Models\AuditEvent;
use App\Models\CrfFormExpectation;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Models\Subject;
use App\Support\ClinicalLabels;
use App\Support\CloseoutBlockers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What the closeout screen shows. It only describes the study; preparing,
 * approving, locking and closing keep their own server-side gates.
 */
class StudyCloseoutOverview
{
    private const LIST_LIMIT = 50;

    private const LOCKED = [StudyStatus::DatabaseLocked, StudyStatus::Closed, StudyStatus::Archived];

    public function __construct(
        private readonly StudyCloseoutService $closeout,
        private readonly ActiveStudyBuildGate $builds,
        private readonly SubjectWorkflowGuide $guide,
    ) {}

    /** @return array<string, mixed> */
    public function build(Study $study): array
    {
        $locked = in_array($study->status, self::LOCKED, true);
        $needsSummary = $this->builds->required();
        $blockers = $locked ? [] : $this->blockers($study);
        $snapshot = $this->closeout->latestSnapshot($study, $study->lock_generation + ($locked ? 0 : 1))
            ?->load('maker', 'approval.approver');
        $current = $snapshot !== null && $this->closeout->isCurrent($snapshot, $study);
        $approved = $current && $snapshot->approval !== null;
        $delegations = $this->closeout->closeoutDelegations($study);

        return [
            'locked' => $locked,
            'needsSummary' => $needsSummary,
            'blockers' => $blockers,
            'unfinishedSubjects' => $locked ? collect() : $this->unfinishedSubjects($study)->with('site')->orderBy('subject_key')->limit(self::LIST_LIMIT)->get(),
            'pendingForms' => $locked ? collect() : $this->pendingForms($study),
            'gaps' => $this->closeout->documentedGaps($study),
            'gapForms' => $this->gapForms($study),
            'snapshot' => $snapshot,
            'snapshotCurrent' => $current,
            'snapshotApproved' => $approved,
            'earlierSnapshots' => $this->earlierSnapshots($study, $snapshot),
            'delegations' => $delegations,
            'enoughPeople' => $delegations->count() >= 2,
            'pendingUnlock' => $study->unlockRequests()->where('status', 'pending')->with('requester')->first(),
            'readyToPrepare' => ! $locked && $needsSummary && $blockers === [] && ! $current,
            'readyToLock' => ! $locked && $blockers === [] && ($approved || ! $needsSummary),
            'steps' => $this->steps($study, $locked, $needsSummary, $blockers === [], $current, $approved),
            'listLimit' => self::LIST_LIMIT,
        ];
    }

    /** @return list<array{label: string, hint: string, count: int|null, url: string|null}> */
    private function blockers(Study $study): array
    {
        $page = route('studies.show', $study);
        $blockers = [];
        if ($study->released_at === null) {
            $blockers[] = ['label' => 'Badanie nie zostało jeszcze uruchomione', 'hint' => 'Najpierw dokończ przygotowanie badania.', 'count' => null, 'url' => $page];
        } elseif ($study->status === StudyStatus::Recruiting) {
            $blockers[] = ['label' => 'Rekrutacja nadal trwa', 'hint' => 'Na stronie badania zmień etap na „Aktywne badanie”.', 'count' => null, 'url' => $page.'#uruchomienie'];
        }
        try {
            if ($this->builds->required()) {
                $this->builds->assertActive($study);
            }
        } catch (ValidationException $exception) {
            $blockers[] = ['label' => 'Brak ważnego pakietu konfiguracji', 'hint' => $exception->getMessage(), 'count' => null, 'url' => route('clinical-extensions.study-builds.console', $study)];
        }
        $unfinished = $this->unfinishedSubjects($study)->count();
        if ($unfinished > 0) {
            $blockers[] = ['label' => 'Uczestnicy, których udział jeszcze trwa', 'hint' => 'Każdy uczestnik kończy ze statusem: ukończony, wycofany albo niezakwalifikowany.', 'count' => $unfinished, 'url' => '#uczestnicy'];
        }
        if (! CrfFormInstance::query()->where('study_id', $study->id)->where('status', FormStatus::Locked)->exists()) {
            $blockers[] = ['label' => 'Badanie nie ma żadnego zablokowanego formularza', 'hint' => 'Zablokowanie bazy wymaga co najmniej jednego wypełnionego formularza CRF.', 'count' => null, 'url' => null];
        }
        foreach (array_filter($this->closeout->gateCounts($study)) as $key => $count) {
            $route = CloseoutBlockers::routeName($key);
            $blockers[] = [
                'label' => CloseoutBlockers::label($key),
                'hint' => CloseoutBlockers::hint($key),
                'count' => $count,
                'url' => $route === null ? null : route($route, $study),
            ];
        }

        return $blockers;
    }

    private function unfinishedSubjects(Study $study): Builder
    {
        return $study->subjects()->whereNotIn('status', ['screen_failed', 'withdrawn', 'completed'])->getQuery();
    }

    /** @return Collection<int, array{instance: CrfFormInstance, hint: string}> */
    private function pendingForms(Study $study): Collection
    {
        return CrfFormInstance::query()->where('study_id', $study->id)->awaitingLock()
            ->with(['form', 'visit.subject', 'queries', 'signatures.invalidation', 'expectation'])
            ->orderBy('id')->limit(self::LIST_LIMIT)->get()
            ->map(fn (CrfFormInstance $instance): array => ['instance' => $instance, 'hint' => $this->guide->formHint($instance, $instance->visit->subject->status === SubjectStatus::Withdrawn)]);
    }

    /**
     * What the approving person has to judge: every form left empty or
     * incomplete, with the reason given by the site.
     *
     * @return Collection<int, array{subject: Subject, form: string, kind: string, reason: string}>
     */
    private function gapForms(Study $study): Collection
    {
        $absent = CrfFormExpectation::query()->where('study_id', $study->id)
            ->whereIn('status', CrfFormExpectation::ABSENCE_STATUSES)->whereNull('fulfilled_at')
            ->with(['subject', 'visit', 'form'])->orderBy('id')->limit(self::LIST_LIMIT)->get()
            ->map(fn (CrfFormExpectation $expectation): array => [
                'subject' => $expectation->subject,
                'form' => "{$expectation->visit->code} / {$expectation->form->code}",
                'kind' => ClinicalLabels::formAbsence($expectation->status),
                'reason' => (string) $expectation->reason_text,
            ]);

        $incomplete = CrfFormInstance::query()->where('study_id', $study->id)->closedIncomplete()
            ->with(['form', 'visit.subject'])->orderBy('id')->limit(self::LIST_LIMIT)->get();
        $reasons = AuditEvent::query()->where('study_id', $study->id)->where('event_type', 'crf.completed')
            ->where('entity_type', CrfFormInstance::class)->whereIn('entity_id', $incomplete->modelKeys())
            ->orderBy('id')->pluck('reason', 'entity_id');

        return $absent->toBase()->merge($incomplete->toBase()->map(function (CrfFormInstance $instance) use ($reasons): array {
            $labels = collect($instance->form->schema_definition['fields'] ?? [])->pluck('label', 'path');

            return [
                'subject' => $instance->visit->subject,
                'form' => "{$instance->visit->code} / {$instance->form->code}",
                'kind' => 'Niepełny po wycofaniu zgody: '.collect(array_keys($instance->validation_errors ?? []))
                    ->map(fn (string $path): string => (string) $labels->get($path, $path))->implode(', '),
                'reason' => (string) $reasons->get($instance->id),
            ];
        }));
    }

    /** @return Collection<int, StudyCloseoutSnapshot> */
    private function earlierSnapshots(Study $study, ?StudyCloseoutSnapshot $latest): Collection
    {
        return StudyCloseoutSnapshot::query()->where('study_id', $study->id)
            ->when($latest, fn ($query) => $query->whereKeyNot($latest->id))
            ->with('maker', 'approval.approver')->orderByDesc('id')
            ->get(['id', 'study_id', 'lock_generation', 'attempt', 'made_by', 'made_at', 'reason']);
    }

    /** @return list<array{title: string, hint: string, done: bool}> */
    private function steps(Study $study, bool $locked, bool $needsSummary, bool $clear, bool $current, bool $approved): array
    {
        $closed = in_array($study->status, [StudyStatus::Closed, StudyStatus::Archived], true);

        return [
            ['title' => 'Rozwiąż sprawy, które wstrzymują zamknięcie', 'hint' => 'Każda pozycja na liście ma podpowiedź, co zrobić.', 'done' => $locked || $clear],
            ...($needsSummary ? [
                ['title' => 'Przygotuj podsumowanie', 'hint' => 'Program zapisze stan badania z sumami kontrolnymi.', 'done' => $locked || $current],
                ['title' => 'Zatwierdź podsumowanie', 'hint' => 'Robi to inna osoba niż ta, która je przygotowała.', 'done' => $locked || $approved],
            ] : []),
            ['title' => 'Zablokuj bazę', 'hint' => 'Od tej chwili danych nie można zmieniać.', 'done' => $locked],
            ['title' => 'Zamknij badanie', 'hint' => 'Badanie pozostaje dostępne tylko do odczytu.', 'done' => $closed],
            ['title' => 'Zarchiwizuj dane', 'hint' => 'Potrzebny jest eksport całego badania utworzony po zamknięciu.', 'done' => $study->status === StudyStatus::Archived],
        ];
    }
}
