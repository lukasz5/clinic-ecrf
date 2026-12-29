<?php

namespace Tests\Feature;

use App\Enums\FormStatus;
use App\Enums\QueryStatus;
use App\Enums\SubjectStatus;
use App\Models\ClinicalExport;
use App\Models\CrfFormInstance;
use App\Models\DataQuery;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectVisit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\Concerns\ReleasesStudy;
use Tests\Concerns\SubmitsRenderedForms;
use Tests\TestCase;

class SubjectWorkflowFromInterfaceTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use RefreshDatabase;
    use ReleasesStudy;
    use SubmitsRenderedForms;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_a_participant_can_be_taken_from_registration_to_a_corrected_and_locked_form(): void
    {
        $this->travelTo('2026-03-10 21:30:00');
        $study = $this->releasedStudy();
        $this->travel(5)->minutes();
        $page = $this->register($study);

        $this->assertNextStep($page, 'zapisz decyzję o świadomej zgodzie');
        $this->assertAccessiblePage($this->actingAs($this->investigator)->get($page)->getContent());
        $this->submitForm($this->investigator, $page, '#/consents$#')->assertSessionHasNoErrors();
        $this->assertNextStep($page, 'oceń kryteria kwalifikacji');
        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji'])
            ->assertSessionHasNoErrors();
        $this->assertNextStep($page, 'włącz uczestnika do badania');
        $this->submitForm($this->investigator, $page, '#/enroll$#')->assertSessionHasNoErrors();
        $this->assertNextStep($page, 'rozpocznij wizytę V1');

        $visit = SubjectVisit::query()->sole();
        $this->submitForm($this->investigator, $page, "#/visits/{$visit->id}/status$#")->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/subjects/\d+/visits$#', [
            'code' => 'UNS-1', 'name' => 'Wizyta dodatkowa', 'reason' => 'Zgłoszone objawy',
        ])->assertSessionHasNoErrors();

        $form = CrfFormInstance::query()->sole();
        $capture = "#/form-instances/{$form->id}$#";
        $this->submitForm($this->investigator, $page, $capture, ['fields[0][value]' => 'tak'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, $capture, ['fields[0][value]' => 'nie', 'reason' => 'Pomyłka przy wpisie'])->assertSessionHasNoErrors();
        $this->assertSame(2, $form->fresh()->revision);

        $this->submitForm($this->monitor, $page, "#/form-instances/{$form->id}/queries$#", [
            'field_path' => 'visit.performed', 'question' => 'Proszę potwierdzić wartość',
        ])->assertSessionHasNoErrors();
        $query = DataQuery::query()->sole();
        foreach ([$this->investigator, $this->monitor] as $reader) {
            $this->assertAccessiblePage($this->actingAs($reader)->get($page)->getContent());
        }
        $this->submitForm($this->investigator, $page, "#/queries/{$query->id}/respond$#", ['response' => 'Potwierdzam'])->assertSessionHasNoErrors();
        $this->submitForm($this->monitor, $page, "#/queries/{$query->id}/resolve$#")->assertSessionHasNoErrors();
        $this->submitForm($this->monitor, $page, "#/queries/{$query->id}/close$#", ['reason' => 'Zgodne ze źródłem'])->assertSessionHasNoErrors();
        $this->assertSame(QueryStatus::Closed, $query->fresh()->status);
        // A closed query no longer blocks a new one for the same field.
        $this->submitForm($this->monitor, $page, "#/queries/{$query->id}/reopen$#", ['reason' => 'Nowe informacje'])->assertSessionHasNoErrors();
        $this->submitForm($this->monitor, $page, "#/queries/{$query->id}/resolve$#")->assertSessionHasNoErrors();

        $this->submitForm($this->investigator, $page, '#/complete$#')->assertSessionHasNoErrors();
        $this->submitForm($this->monitor, $page, '#/reviews$#')->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/sign$#', ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/sign$#', ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/lock$#', ['reason' => 'Dane sprawdzone i kompletne'])->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::Locked, $form->fresh()->status);

        $this->submitForm($this->manager, $page, '#/unlock-requests$#', ['reason' => 'Korekta wartości źródłowej'])->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->manager, $page, '#/unlock-requests/\d+/approve$#'), 'Wnioskodawca nie decyduje o własnym wniosku.');
        $this->submitForm($this->admin, $page, '#/unlock-requests/\d+/approve$#', ['password' => 'secret-pass', 'reason' => 'Korekta uzasadniona źródłem'])
            ->assertSessionHasNoErrors();
        $this->assertNotSame(FormStatus::Locked, $form->fresh()->status);
    }

    public function test_an_automatic_participant_key_skips_keys_already_in_use(): void
    {
        $study = $this->releasedStudy();
        $this->register($study, ['subject_key' => 'PL01-0002']);
        $this->register($study);
        $this->register($study);

        $this->assertSame(['PL01-0002', 'PL01-0003', 'PL01-0004'], Subject::query()->orderBy('id')->pluck('subject_key')->all());
    }

    public function test_people_see_only_the_participant_forms_their_role_can_use(): void
    {
        $study = $this->releasedStudy();
        $page = $this->register($study);

        foreach (['consents', 'eligibility-assessments', 'enroll', 'safety-events'] as $action) {
            $this->assertTrue($this->hasForm($this->investigator, $page, "#/{$action}$#"), $action);
            $this->assertFalse($this->hasForm($this->monitor, $page, "#/{$action}$#"), $action);
        }
    }

    public function test_times_are_entered_and_shown_in_the_zone_of_the_site(): void
    {
        $this->travelTo('2026-03-10 22:55:00');
        $study = $this->releasedStudy();
        $this->travelTo('2026-03-10 23:30:00');
        $page = $this->register($study);

        // 00:30 on 11 March in Warsaw is 23:30 on 10 March in UTC.
        $this->actingAs($this->investigator)->get($page)->assertSee('value="2026-03-11T00:30"', false)->assertSee('Europe/Warsaw');
        $this->submitForm($this->investigator, $page, '#/consents$#', [
            'decision_at' => '2026-03-11T00:31', 'effective_at' => '2026-03-11T00:31',
        ])->assertSessionHasErrors('decision_at');
        $this->submitForm($this->investigator, $page, '#/consents$#', [
            'decision_at' => '2026-03-11T00:20', 'effective_at' => '2026-03-11T00:20',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-03-10 23:20:00', SubjectConsent::query()->sole()->decision_at->format('Y-m-d H:i:s'));

        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji']);
        $this->submitForm($this->investigator, $page, '#/enroll$#')->assertSessionHasNoErrors();
        $this->assertSame('2026-03-11', SubjectVisit::query()->sole()->target_date->toDateString());
    }

    public function test_an_integration_still_sends_utc(): void
    {
        $this->travelTo('2026-03-10 21:30:00');
        $study = $this->releasedStudy();
        $page = $this->register($study);
        $subject = Subject::query()->sole();
        $event = [
            'event_number' => 'AE-1', 'type' => 'ae', 'term' => 'Ból głowy', 'severity' => 'mild', 'serious' => false,
        ];

        $this->actingAs($this->investigator)->postJson("{$page}/safety-events", [...$event, 'onset_at' => '2026-03-10 20:00'])->assertCreated();
        $this->assertSame('2026-03-10 20:00:00', $subject->safetyEvents()->sole()->onset_at->format('Y-m-d H:i:s'));
    }

    public function test_a_study_with_only_a_foreign_language_consent_can_enrol(): void
    {
        $study = $this->releasedStudy('en');
        $this->travel(5)->minutes();
        $page = $this->register($study);

        $this->submitForm($this->investigator, $page, '#/consents$#')->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji']);
        $this->submitForm($this->investigator, $page, '#/enroll$#')->assertSessionHasNoErrors();
        $this->assertSame(SubjectStatus::Enrolled, Subject::query()->sole()->status);
    }

    public function test_a_data_task_leads_to_the_participant(): void
    {
        $study = $this->releasedStudy();
        $this->travel(5)->minutes();
        $page = $this->register($study);
        $this->submitForm($this->investigator, $page, '#/consents$#');
        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji']);
        $this->submitForm($this->investigator, $page, '#/enroll$#');
        $this->submitForm($this->investigator, $page, '#/form-instances/\d+$#', ['fields[0][value]' => 'tak'])->assertSessionHasNoErrors();

        $links = $this->renderedPage($this->manager, "/studies/{$study->id}/data-management")->query("//td//a[contains(@href, '{$page}')]");
        $this->assertGreaterThan(0, $links->length);
        $this->assertSame(0, ClinicalExport::query()->count());
    }

    private function assertNextStep(string $page, string $title): void
    {
        $this->assertSame("Następny krok: {$title}", $this->renderedPage($this->investigator, $page)->evaluate('string(//*[@id="subject-next-step"])'));
    }
}
