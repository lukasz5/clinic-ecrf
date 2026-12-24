<?php

namespace Tests\Feature;

use App\Enums\SiteStatus;
use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\SubmitsRenderedForms;
use Tests\TestCase;

class StudySetupFromInterfaceTest extends TestCase
{
    use RefreshDatabase;
    use SubmitsRenderedForms;

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml relaxes this gate; a real installation keeps it on.
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_a_new_installation_can_configure_and_release_a_study_with_rendered_forms_only(): void
    {
        [$admin, $manager, $investigator] = $this->team();

        $this->submitForm($admin, '/studies', '#/studies$#', [
            'code' => 'DEMO-1', 'protocol_number' => 'P-1', 'title' => 'Badanie demonstracyjne', 'sponsor_name' => 'Sponsor syntetyczny',
        ])->assertSessionHasNoErrors();
        $study = Study::query()->sole();
        $page = "/studies/{$study->id}";

        $this->assertNextStep($admin, $page, 'Dodaj ośrodek');
        $this->submitForm($admin, $page, '#/sites$#', ['code' => 'PL01', 'name' => 'Ośrodek testowy'])->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Zaproś zespół i potwierdź szkolenia');
        foreach ([[$manager, 'data_manager'], [$investigator, 'investigator']] as [$user, $role]) {
            $this->submitForm($admin, $page, '#/studies/\d+/memberships$#', [
                'user_id' => $user->id, 'role' => $role, 'training_confirmed' => 1,
            ])->assertSessionHasNoErrors();
        }
        $own = StudyMembership::query()->where('user_id', $admin->id)->sole();
        $this->submitForm($manager, $page, "#/memberships/{$own->id}$#", ['training_confirmed' => 1])->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Opublikuj formularz CRF');
        $this->submitForm($admin, $page, '#/studies/\d+/forms$#', ['code' => 'BASELINE', 'name' => 'Wizyta bazowa'])->assertSessionHasNoErrors();
        $this->submitForm($manager, $page, '#/forms/\d+/publish$#')->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Zatwierdź główny dokument świadomej zgody');
        $this->submitForm($admin, $page, '#/consent-documents$#', [
            'version' => '1.0', 'title' => 'Zgoda główna', 'document_sha256' => str_repeat('a', 64),
        ])->assertSessionHasNoErrors();
        $this->assertSame('pl', ConsentDocument::query()->sole()->language_code);
        $this->submitForm($manager, $page, '#/consent-documents/\d+/approve$#')->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Dodaj harmonogram wizyt');
        $this->submitForm($admin, $page, '#/visit-templates$#', [
            'code' => 'V1', 'name' => 'Wizyta bazowa', 'form_ids[]' => [CrfForm::query()->sole()->id],
        ])->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Utwórz i zatwierdź pakiet konfiguracji');
        $console = "/clinical-extensions/studies/{$study->id}/study-builds";
        $this->submitForm($admin, $console, '#/study-builds$#')->assertRedirect($console)->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($admin, $console, '#/approve$#'), 'Autor pakietu nie może go zatwierdzić.');
        $this->submitForm($manager, $console, '#/approve$#', ['password' => 'secret-pass'])->assertRedirect($console)->assertSessionHasNoErrors();
        $this->assertSame(StudyBuildRelease::query()->sole()->id, $study->fresh()->active_study_build_release_id);

        $this->assertNextStep($admin, $page, 'Uruchom badanie');
        $this->submitForm($admin, $page, '#/release$#', $this->checklist([
            'protocol_approved', 'ethics_regulatory_ready', 'metadata_approved', 'access_and_training_ready', 'privacy_and_security_ready',
        ]))->assertSessionHasNoErrors();

        $this->assertNextStep($admin, $page, 'Aktywuj ośrodek');
        $this->assertFalse($this->hasForm($investigator, $page, '#/subjects$#'), 'Rejestracja przed aktywacją ośrodka zawsze kończy się odmową.');
        $this->submitForm($admin, $page, '#/activate$#', ['principal_investigator_id' => $investigator->id, ...$this->checklist([
            'local_approval_ready', 'contract_and_budget_ready', 'delegation_log_ready', 'staff_training_ready', 'facilities_ready',
        ])])->assertSessionHasNoErrors();

        $this->assertSame(SiteStatus::Active, $study->sites()->sole()->status);
        $this->actingAs($admin)->get($page)->assertDontSee('id="setup-guide"', false);
        $this->assertFalse($this->hasForm($admin, $page, '#/subjects$#'), 'Administrator organizacji nie rejestruje uczestników.');
        $this->assertTrue($this->hasForm($investigator, $page, '#/subjects$#'));
    }

    public function test_an_untrained_manager_gets_an_explanation_instead_of_a_server_error(): void
    {
        [$admin, $manager] = $this->team();
        $study = $this->study($admin);
        $console = "/clinical-extensions/studies/{$study->id}/study-builds";

        $this->actingAs($admin)->get($console)->assertOk()
            ->assertSee('Szkolenie potwierdza inna osoba')
            ->assertDontSee('Utwórz pakiet konfiguracji');
        $this->actingAs($admin)->from($console)->post($console)->assertRedirect($console)->assertSessionHasErrors('approval');
        $this->assertSame(0, StudyBuildRelease::query()->count());

        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $manager->id, 'role' => StudyRole::DataManager,
            'is_active' => true, 'training_confirmed_at' => now(), 'access_review_due_at' => now()->addYear(),
        ]);
        $this->actingAs($manager)->from($console)->post($console)->assertSessionHasNoErrors();
        $release = StudyBuildRelease::query()->sole();
        $this->actingAs($admin)->from($console)->post("/clinical-extensions/study-builds/{$release->id}/approve", ['password' => 'secret-pass'])
            ->assertRedirect($console)->assertSessionHasErrors('approval');
        $this->assertSame('draft', $release->fresh()->status);
    }

    public function test_people_outside_configuration_cannot_open_the_build_console(): void
    {
        [$admin, , $investigator] = $this->team();
        $study = $this->study($admin);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $investigator->id, 'role' => StudyRole::Investigator,
            'is_active' => true, 'training_confirmed_at' => now(), 'access_review_due_at' => now()->addYear(),
        ]);
        $stranger = User::factory()->for(Tenant::factory())->create(['tenant_role' => TenantRole::TenantAdmin]);

        $this->actingAs($investigator)->get("/clinical-extensions/studies/{$study->id}/study-builds")->assertForbidden();
        $this->actingAs($stranger)->get("/clinical-extensions/studies/{$study->id}/study-builds")->assertNotFound();
        $this->actingAs($investigator)->get("/studies/{$study->id}")->assertOk()->assertDontSee('/study-builds');
    }

    public function test_rejected_input_returns_only_to_the_form_that_sent_it(): void
    {
        [$admin] = $this->team();
        $study = $this->study($admin);
        $page = "/studies/{$study->id}";

        $this->submitForm($admin, $page, '#/consent-documents$#', [
            'version' => '2.7', 'title' => 'Zgoda poprawiana', 'document_sha256' => 'za-krotka',
        ])->assertSessionHasErrors('document_sha256');
        $xpath = $this->renderedPage($admin, $page);

        $this->assertSame('Zgoda poprawiana', $xpath->evaluate('string(//input[@id="study-control-4"]/@value)'));
        $this->assertSame('1', $xpath->evaluate('string(//input[@id="study-control-42"]/@value)'), 'Wersja CRF nie może przejąć wersji zgody.');

        $this->submitForm($admin, $page, '#/studies/\d+/forms$#', [
            'code' => 'BASELINE', 'name' => 'Formularz poprawiany', 'schema_definition' => '{"version": zle',
        ])->assertSessionHasErrors();
        $xpath = $this->renderedPage($admin, $page);

        $this->assertSame('Formularz poprawiany', $xpath->evaluate('string(//input[@id="study-control-43"]/@value)'));
        $this->assertStringContainsString('{"version": zle', $xpath->evaluate('string(//textarea[@id="study-control-44"])'));
        $this->assertSame('', $xpath->evaluate('string(//input[@id="study-control-3"]/@value)'));
    }

    public function test_a_visit_code_that_differs_only_in_letter_case_is_reported_as_taken(): void
    {
        [$admin] = $this->team();
        $study = $this->study($admin);
        $form = $study->forms()->create([
            'uuid' => (string) str()->uuid(), 'code' => 'BASELINE', 'name' => 'Wizyta bazowa', 'version' => 1, 'status' => 'published',
            'schema_definition' => ['version' => 'clinic-crf.v2', 'fields' => []], 'schema_sha256' => str_repeat('a', 64), 'created_by' => $admin->id,
        ]);
        $visit = ['name' => 'Screening', 'window_before_days' => 0, 'window_after_days' => 0, 'form_ids' => [$form->id]];

        $this->actingAs($admin)->post("/studies/{$study->id}/visit-templates", ['code' => 'SCR', 'sequence' => 1, ...$visit])->assertSessionHasNoErrors();
        $this->actingAs($admin)->from("/studies/{$study->id}")->post("/studies/{$study->id}/visit-templates", ['code' => 'scr', 'sequence' => 2, ...$visit])
            ->assertRedirect("/studies/{$study->id}")->assertSessionHasErrors('code');
        $this->assertSame(['SCR'], $study->visitTemplates()->pluck('code')->all());
    }

    public function test_the_study_page_does_not_query_once_per_site(): void
    {
        [$admin, , $investigator] = $this->team();
        $study = $this->study($admin);
        $study->update(['status' => 'recruiting', 'released_at' => now()]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $investigator->id, 'role' => StudyRole::Investigator,
            'is_active' => true, 'training_confirmed_at' => now(), 'access_review_due_at' => now()->addYear(),
        ]);

        $counts = [];
        foreach ([1, 2, 12] as $target) {
            for ($number = $study->sites()->count() + 1; $number <= $target; $number++) {
                $study->sites()->create([
                    'uuid' => (string) str()->uuid(), 'code' => sprintf('PL%02d', $number), 'name' => "Ośrodek {$number}",
                    'country_code' => 'PL', 'status' => SiteStatus::Active, 'activated_at' => now(),
                ]);
            }
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($investigator)->get("/studies/{$study->id}")->assertOk();
            $counts[] = count(DB::getQueryLog());
        }

        $this->assertSame($counts[1], $counts[2]);
    }

    /** @return array{User, User, User} */
    private function team(): array
    {
        $tenant = Tenant::factory()->create();
        $user = fn (string $role): User => User::factory()->for($tenant)->create([
            'tenant_role' => $role, 'status' => 'active', 'password' => Hash::make('secret-pass'),
        ]);

        return [$user('tenant_admin'), $user('member'), $user('member')];
    }

    private function study(User $admin): Study
    {
        $this->actingAs($admin)->post('/studies', [
            'code' => 'DEMO-1', 'protocol_number' => 'P-1', 'title' => 'Badanie demonstracyjne', 'sponsor_name' => 'Sponsor syntetyczny',
        ])->assertSessionHasNoErrors();

        return Study::query()->sole();
    }

    private function assertNextStep(User $actor, string $page, string $title): void
    {
        $this->assertSame(
            "Następny krok: {$title}",
            $this->renderedPage($actor, $page)->evaluate('string(//*[@id="setup-guide-title"])'),
        );
    }

    /** @param list<string> $items @return array<string, int> */
    private function checklist(array $items): array
    {
        return array_fill_keys(array_map(fn (string $item): string => "checklist[{$item}]", $items), 1);
    }
}
