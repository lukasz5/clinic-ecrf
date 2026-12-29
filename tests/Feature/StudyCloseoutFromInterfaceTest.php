<?php

namespace Tests\Feature;

use App\Enums\FormStatus;
use App\Enums\StudyStatus;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\StudyCloseoutService;
use App\Services\DataManagement\ClinicalReconstructionPackageService;
use App\Support\CloseoutBlockers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\Concerns\ReleasesStudy;
use Tests\Concerns\SubmitsRenderedForms;
use Tests\TestCase;

class StudyCloseoutFromInterfaceTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use RefreshDatabase;
    use ReleasesStudy;
    use SubmitsRenderedForms;

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml relaxes this gate; a real installation keeps it on.
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_a_study_with_a_missed_visit_and_a_withdrawn_participant_can_be_locked_and_closed(): void
    {
        $study = $this->releasedStudy('pl', ['V1', 'V2'], 'active', [
            ['path' => 'visit.pulse', 'type' => 'integer', 'label' => 'Tętno', 'required' => true],
        ]);
        $page = "/studies/{$study->id}/closeout";

        $first = $this->enrol($study);
        $this->lockForm($first, $this->form($first, 'V1'));
        $this->setVisit($first, 'V2', 'missed', 'Uczestnik nie zgłosił się na wizytę');
        $this->submitForm($this->investigator, $first, '#/subjects/\d+/status$#', ['reason' => 'Rozpoczęcie udziału w badaniu'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $first, '#/subjects/\d+/status$#', ['reason' => 'Zakończenie udziału w badaniu'])->assertSessionHasNoErrors();

        // The second participant withdraws after giving only one of two required answers.
        $second = $this->enrol($study);
        $partial = $this->form($second, 'V1');
        $this->actingAs($this->investigator)->putJson("/form-instances/{$partial->id}", ['data' => ['visit' => ['performed' => 'tak']], 'expected_revision' => 0])->assertOk();
        $this->submitForm($this->investigator, $second, '#/consents$#', ['status' => 'withdrawn'])->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $this->subject($second)->status->value);
        $this->actingAs($this->investigator)->get($second)->assertSee('Następny krok: dokończ dokumentację uczestnika');
        $this->assertAccessiblePage($this->actingAs($this->investigator)->get($second)->getContent());
        $this->setVisit($second, 'V2', 'not_done', 'Uczestnik wycofał zgodę przed wizytą');
        $this->actingAs($this->investigator)->get($second)->assertDontSee('· wykonano')
            ->assertDontSee('value="missed"', false)->assertDontSee('value="not_done"', false);

        $this->actingAs($this->manager)->get($page)->assertSee('Niezablokowane formularze: 1')->assertDontSee('Zablokuj bazę</button>', false);
        $this->assertFalse($this->hasForm($this->manager, $page, '#/closeout-snapshots$#'));

        $complete = "#/form-instances/{$partial->id}/complete$#";
        $this->submitForm($this->investigator, $second, $complete)->assertSessionHasErrors();
        $this->submitForm($this->investigator, $second, $complete, ['incomplete_reason' => 'Zgodę wycofano przed pomiarem tętna'])->assertSessionHasNoErrors();
        $this->signAndLock($second, $partial);
        $this->assertSame(['visit' => ['performed' => 'tak']], $partial->fresh()->data);
        $this->assertArrayHasKey('visit.pulse', $partial->fresh()->validation_errors);
        $this->actingAs($this->investigator)->get($second)->assertSee('Braki pozostawione przy zakończeniu formularza')
            ->assertDontSee('Do poprawy przed zakończeniem formularza');

        $screen = $this->actingAs($this->manager)->get($page)->assertDontSee('Co wstrzymuje zamknięcie')
            ->assertSee('Uczestnik nie zgłosił się na wizytę')->assertSee('Uczestnik wycofał zgodę przed wizytą')
            ->assertSee('Niepełny po wycofaniu zgody: Tętno')->assertSee('Zgodę wycofano przed pomiarem tętna');
        $this->assertAccessiblePage($screen->getContent());
        $this->submitForm($this->manager, $page, '#/closeout-snapshots$#', ['reason' => 'Zakończono zbieranie i kontrolę danych', 'password' => 'secret-pass'])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $snapshot = StudyCloseoutSnapshot::query()->sole();
        $this->assertSame([
            'subjects_withdrawn' => 1, 'visits_missed' => 1, 'visits_not_done' => 1,
            'forms_missed' => 1, 'forms_not_applicable' => 1, 'forms_incomplete_after_withdrawal' => 1,
        ], array_replace(array_flip(['subjects_withdrawn', 'visits_missed', 'visits_not_done', 'forms_missed', 'forms_not_applicable', 'forms_incomplete_after_withdrawal']), $snapshot->snapshot['documented_gaps']));

        $this->assertFalse($this->hasForm($this->manager, $page, '#/approve$#'), 'Autor podsumowania go nie zatwierdza.');
        $this->assertFalse($this->hasForm($this->manager, $page, '#/database-lock$#'), 'Bez drugiej osoby nie ma blokady.');
        $this->assertAccessiblePage($this->actingAs($this->admin)->get($page)->getContent());
        $this->submitForm($this->admin, $page, '#/approve$#', ['attestation' => 'Sprawdzono stan i wyjaśnienia braków', 'password' => 'secret-pass'])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/database-lock$#', ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::DatabaseLocked, $study->fresh()->status);

        $this->assertAccessiblePage($this->actingAs($this->manager)->get($page)->getContent());
        $this->submitForm($this->admin, $page, '#/studies/\d+/close$#', ['reason' => 'Badanie zakończone zgodnie z protokołem', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::Closed, $study->fresh()->status);
        $this->actingAs($this->admin)->get($page)->assertSee('Utwórz eksport')->assertSee('Przejdź do archiwizacji');
    }

    public function test_a_change_after_the_summary_requires_a_new_one(): void
    {
        [$study, $participant] = $this->studyReadyForSummary();
        $page = "/studies/{$study->id}/closeout";
        $prepare = function () use ($page) {
            $this->travel(2)->minutes(); // signatures are limited per minute

            return $this->submitForm($this->manager, $page, '#/closeout-snapshots$#', ['reason' => 'Zakończono zbieranie i kontrolę danych', 'password' => 'secret-pass'])->assertRedirect($page);
        };
        $prepare()->assertSessionHasNoErrors();
        $first = StudyCloseoutSnapshot::query()->sole();
        $this->actingAs($this->manager)->post("/studies/{$study->id}/closeout-snapshots", ['reason' => 'Drugie takie samo podsumowanie', 'password' => 'secret-pass'])
            ->assertSessionHasErrors('closeout');
        $this->submitForm($this->admin, $page, '#/approve$#', ['attestation' => 'Sprawdzono stan i wyjaśnienia braków', 'password' => 'secret-pass'])->assertSessionHasNoErrors();

        $form = $this->form($participant, 'V1');
        $this->submitForm($this->manager, $participant, "#/form-instances/{$form->id}/unlock-requests$#", ['reason' => 'Ponowna kontrola wartości'])->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $participant, '#/unlock-requests/\d+/approve$#', ['password' => 'secret-pass', 'reason' => 'Kontrola uzasadniona źródłem'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get($page)->assertSee('Nieaktualne')->assertSee('Niezablokowane formularze: 1');
        $this->actingAs($this->manager)->post("/studies/{$study->id}/database-lock", ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])
            ->assertSessionHasErrors();

        $this->submitForm($this->investigator, $participant, "#/form-instances/{$form->id}$#", ['fields[0][value]' => 'nie', 'reason' => 'Pomyłka przy wpisie'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $participant, "#/form-instances/{$form->id}/complete$#")->assertSessionHasNoErrors();
        $this->signAndLock($participant, $form);
        $this->assertSame(['visit' => ['performed' => 'nie']], $form->fresh()->data);
        $this->assertFalse($this->hasForm($this->manager, $page, '#/database-lock$#'), 'Stare podsumowanie nie wystarcza.');
        $prepare()->assertSessionHasNoErrors();
        $second = StudyCloseoutSnapshot::query()->whereKeyNot($first->id)->sole();
        $this->assertSame([1, 2], [$first->attempt, $second->attempt]);
        $this->actingAs($this->admin)->post("/closeout-snapshots/{$first->id}/approve", ['attestation' => 'Sprawdzono poprzednie podsumowanie', 'password' => 'secret-pass'])
            ->assertSessionHasErrors('closeout');
        $this->assertFalse($this->hasForm($this->manager, $page, '#/database-lock$#'), 'Nowe podsumowanie też wymaga drugiej osoby.');
        $this->submitForm($this->admin, $page, '#/approve$#', ['attestation' => 'Sprawdzono nowe podsumowanie', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/database-lock$#', ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])->assertSessionHasNoErrors();

        // Unlocking the database starts a new generation with its own summary.
        $this->submitForm($this->manager, $page, '#/database-unlock-requests$#', ['reason' => 'Korekta po dodatkowej kontroli', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->admin, $page, '#/studies/\d+/close$#'), 'Wniosek trzeba najpierw rozstrzygnąć.');
        $this->submitForm($this->admin, $page, '#/study-unlock-requests/\d+/approve$#', ['reason' => 'Korekta jest uzasadniona', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::Suspended, $study->fresh()->status);
        $prepare()->assertSessionHasNoErrors();
        $this->assertSame([2, 1], StudyCloseoutSnapshot::query()->latest('id')->get(['lock_generation', 'attempt'])->map(fn ($row) => [$row->lock_generation, $row->attempt])->first());
    }

    public function test_a_summary_approved_before_the_list_of_gaps_still_allows_the_lock(): void
    {
        [$study] = $this->studyReadyForSummary();
        $study = $study->fresh('tenant', 'activeBuildRelease');
        $closeout = app(StudyCloseoutService::class);
        $gate = $closeout->buildGateSnapshot($study, 'clinic-closeout-gate.v1');
        $this->assertArrayNotHasKey('documented_gaps', $gate);
        $package = app(ClinicalReconstructionPackageService::class)->buildForStudy($study);
        $hash = fn (array $value): string => hash('sha256', CanonicalJson::encode($value));
        $manifest = [
            'contract' => 'clinic-closeout-manifest.v1', 'study_uuid' => $study->uuid,
            'study_build_uuid' => $gate['study_build_uuid'], 'study_build_manifest_sha256' => $gate['study_build_manifest_sha256'],
            'lock_generation' => 1, 'gate_snapshot_sha256' => $hash($gate),
            'reconstruction_package_sha256' => $hash($package), 'reconstruction_manifest_sha256' => $package['manifest_sha256'],
        ];
        StudyCloseoutSnapshot::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_build_release_id' => $study->active_study_build_release_id,
            'lock_generation' => 1, 'snapshot' => $gate, 'snapshot_sha256' => $hash($gate), 'reconstruction_package' => $package,
            'reconstruction_sha256' => $hash($package), 'manifest' => $manifest, 'manifest_sha256' => $hash($manifest),
            'reason' => 'Podsumowanie z wersji 0.5.2', 'made_by' => $this->manager->id, 'made_at' => now(),
        ]);

        $page = "/studies/{$study->id}/closeout";
        $this->submitForm($this->admin, $page, '#/approve$#', ['attestation' => 'Sprawdzono stan badania', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/database-lock$#', ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::DatabaseLocked, $study->fresh()->status);
    }

    public function test_an_empty_form_needs_a_reason_and_collected_data_cannot_be_declared_absent(): void
    {
        $study = $this->releasedStudy('pl', ['V1', 'V2'], 'active');
        $page = $this->enrol($study);
        $filled = $this->form($page, 'V1');
        $empty = $this->form($page, 'V2');
        $this->submitForm($this->investigator, $page, "#/form-instances/{$filled->id}$#", ['fields[0][value]' => 'tak'])->assertSessionHasNoErrors();

        $this->actingAs($this->investigator)->post("/visits/{$filled->subject_visit_id}/status", ['target_status' => 'missed', 'reason' => 'Pomyłka w wyborze wizyty'])
            ->assertSessionHasErrors('target_status');
        $this->assertFalse($this->hasForm($this->investigator, $page, "#/visit-expectations/{$filled->expectation->id}/status$#"));
        $this->actingAs($this->investigator)->postJson("/visit-expectations/{$filled->expectation->id}/status", [
            'status' => 'not_applicable', 'reason_code' => 'pomylka', 'reason_text' => 'Pomyłka',
        ])->assertUnprocessable();

        $this->submitForm($this->investigator, $page, "#/visit-expectations/{$empty->expectation->id}/status$#", ['reason_text' => 'Badanie nie dotyczy tej grupy'])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $this->actingAs($this->investigator)->get($page)->assertSee('Formularz nie będzie wypełniony.')->assertSee('Badanie nie dotyczy tej grupy');
        $this->assertFalse($this->hasForm($this->investigator, $page, "#/form-instances/{$empty->id}$#"));
        $this->actingAs($this->investigator)->putJson("/form-instances/{$empty->id}", ['data' => ['visit' => ['performed' => 'tak']], 'expected_revision' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('expectation');
        $this->assertSame(0, $empty->fresh()->revision);
    }

    public function test_withdrawal_ends_data_collection_but_not_the_documentation(): void
    {
        $study = $this->releasedStudy('pl', ['V1', 'V2'], 'active');
        $page = $this->enrol($study);
        $filled = $this->form($page, 'V1');
        $this->submitForm($this->investigator, $page, "#/form-instances/{$filled->id}$#", ['fields[0][value]' => 'tak'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/consents$#', ['status' => 'withdrawn'])->assertSessionHasNoErrors();

        foreach ([$filled, $this->form($page, 'V2')] as $form) {
            $this->actingAs($this->investigator)->putJson("/form-instances/{$form->id}", [
                'data' => ['visit' => ['performed' => 'nie']], 'expected_revision' => $form->fresh()->revision, 'reason' => 'Zmiana po wycofaniu zgody',
            ])->assertUnprocessable();
        }
        $this->actingAs($this->investigator)->post("/visits/{$this->form($page, 'V2')->subject_visit_id}/status", ['target_status' => 'in_progress'])
            ->assertSessionHasErrors('target_status');
        $this->actingAs($this->investigator)->post("/form-instances/{$this->form($page, 'V2')->id}/complete", ['incomplete_reason' => 'Pusty formularz po wycofaniu'])
            ->assertSessionHasErrors();
        $this->submitForm($this->investigator, $page, "#/form-instances/{$filled->id}/complete$#")->assertSessionHasNoErrors();
        $this->signAndLock($page, $filled);
        $this->assertSame(['visit' => ['performed' => 'tak']], $filled->fresh()->data);
    }

    public function test_only_people_who_run_the_study_open_the_closeout_screen(): void
    {
        $study = $this->releasedStudy();
        $page = "/studies/{$study->id}/closeout";

        foreach ([$this->investigator, $this->monitor] as $actor) {
            $this->actingAs($actor)->get($page)->assertForbidden();
            $this->actingAs($actor)->get("/studies/{$study->id}")->assertOk()->assertDontSee($page);
        }
        $this->actingAs(User::factory()->for(Tenant::factory())->create(['tenant_role' => 'tenant_admin']))->get($page)->assertNotFound();
        $this->actingAs($this->manager)->get("/studies/{$study->id}")->assertOk()->assertSee($page);
        $this->actingAs($this->manager)->get($page)->assertOk()->assertSee('Rekrutacja nadal trwa')
            ->assertSee('Badanie nie ma żadnego zablokowanego formularza');

        $study->memberships()->where('user_id', $this->admin->id)->sole()->update(['training_confirmed_at' => null]);
        $this->actingAs($this->manager)->get($page)->assertSee('Potrzebne są dwie uprawnione osoby.');
    }

    public function test_every_reason_that_stops_the_closeout_has_a_name(): void
    {
        $study = $this->releasedStudy();
        $this->assertSame([], array_diff(array_keys(app(StudyCloseoutService::class)->gateCounts($study)), CloseoutBlockers::keys()));
    }

    public function test_without_the_configuration_requirement_the_lock_needs_no_summary(): void
    {
        [$study] = $this->studyReadyForSummary();
        config(['clinic.release.require_active_study_build' => false]);
        $page = "/studies/{$study->id}/closeout";

        $this->assertFalse($this->hasForm($this->manager, $page, '#/closeout-snapshots$#'));
        $this->submitForm($this->manager, $page, '#/database-lock$#', ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::DatabaseLocked, $study->fresh()->status);
    }

    /** @return array{Study, string} a study whose only participant has finished */
    private function studyReadyForSummary(): array
    {
        $study = $this->releasedStudy('pl', ['V1'], 'active');
        $participant = $this->enrol($study);
        $this->lockForm($participant, $this->form($participant, 'V1'));
        $this->submitForm($this->investigator, $participant, '#/subjects/\d+/status$#', ['reason' => 'Rozpoczęcie udziału w badaniu'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $participant, '#/subjects/\d+/status$#', ['reason' => 'Zakończenie udziału w badaniu'])->assertSessionHasNoErrors();

        return [$study, $participant];
    }

    private function subject(string $page): Subject
    {
        return Subject::query()->findOrFail((int) basename($page));
    }

    private function setVisit(string $page, string $code, string $status, string $reason): void
    {
        $visit = SubjectVisit::query()->where('subject_id', (int) basename($page))->where('code', $code)->sole();
        $this->submitForm($this->investigator, $page, "#/visits/{$visit->id}/status$#", ['target_status' => $status, 'reason' => $reason])->assertSessionHasNoErrors();
    }

    private function enrol(Study $study): string
    {
        $this->travel(5)->minutes();
        $page = $this->register($study);
        $this->submitForm($this->investigator, $page, '#/consents$#')->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/eligibility-assessments$#', ['attestation' => 'Kryteria sprawdzono w dokumentacji'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, '#/enroll$#')->assertSessionHasNoErrors();

        return $page;
    }

    private function form(string $page, string $visitCode): CrfFormInstance
    {
        return CrfFormInstance::query()->whereHas('visit', fn ($query) => $query
            ->where('code', $visitCode)->where('subject_id', (int) basename($page)))->sole();
    }

    private function lockForm(string $page, CrfFormInstance $form): void
    {
        $values = ['fields[0][value]' => 'tak', ...(count($form->form->schema_definition['fields']) > 1 ? ['fields[1][value]' => '72'] : [])];
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}$#", $values)->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}/complete$#")->assertSessionHasNoErrors();
        $this->signAndLock($page, $form);
    }

    private function signAndLock(string $page, CrfFormInstance $form): void
    {
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}/sign$#", ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, "#/form-instances/{$form->id}/sign$#", ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, "#/form-instances/{$form->id}/lock$#", ['reason' => 'Dane sprawdzone i kompletne'])->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::Locked, $form->fresh()->status);
    }
}
