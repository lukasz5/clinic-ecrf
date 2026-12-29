<?php

namespace Tests\Concerns;

use App\Enums\FormStatus;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\Subject;
use App\Models\SubjectVisit;

/** Takes participants of a released study from enrolment to signed, locked forms. */
trait CompletesParticipants
{
    /** @return array{Study, string} a study whose only participant has finished */
    protected function studyReadyForSummary(): array
    {
        $study = $this->releasedStudy('pl', ['V1'], 'active');
        $participant = $this->enrol($study);
        $this->lockForm($participant, $this->form($participant, 'V1'));
        $this->submitForm($this->investigator, $participant, '#/subjects/\d+/status$#', ['reason' => 'Rozpoczęcie udziału w badaniu'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $participant, '#/subjects/\d+/status$#', ['reason' => 'Zakończenie udziału w badaniu'])->assertSessionHasNoErrors();

        return [$study, $participant];
    }

    protected function subject(string $page): Subject
    {
        return Subject::query()->findOrFail((int) basename($page));
    }

    protected function setVisit(string $page, string $code, string $status, string $reason): void
    {
        $visit = SubjectVisit::query()->where('subject_id', (int) basename($page))->where('code', $code)->sole();
        $this->submitForm($this->investigator, $page, "#/visits/{$visit->id}/status$#", ['target_status' => $status, 'reason' => $reason])->assertSessionHasNoErrors();
    }

    protected function enrol(Study $study): string
    {
        $this->travel(5)->minutes();
        $page = $this->register($study);
        $this->submitForm($this->investigator, $page, '#/consents$#')->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/enroll$#')->assertSessionHasNoErrors();

        return $page;
    }

    protected function form(string $page, string $visitCode): CrfFormInstance
    {
        return CrfFormInstance::query()->whereHas('visit', fn ($query) => $query
            ->where('code', $visitCode)->where('subject_id', (int) basename($page)))->sole();
    }

    protected function lockForm(string $page, CrfFormInstance $form): void
    {
        $values = ['fields[0][value]' => 'tak', ...(count($form->form->schema_definition['fields']) > 1 ? ['fields[1][value]' => '72'] : [])];
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}$#", $values)->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}/complete$#")->assertSessionHasNoErrors();
        $this->signAndLock($page, $form);
    }

    protected function signAndLock(string $page, CrfFormInstance $form): void
    {
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}/sign$#", ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, "#/form-instances/{$form->id}/sign$#", ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, "#/form-instances/{$form->id}/lock$#", ['reason' => 'Dane sprawdzone i kompletne'])->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::Locked, $form->fresh()->status);
    }
}
