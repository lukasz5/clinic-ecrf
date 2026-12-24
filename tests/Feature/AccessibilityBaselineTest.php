<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\TestCase;

class AccessibilityBaselineTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use RefreshDatabase;

    public function test_login_screen_has_named_controls_landmarks_and_unique_ids(): void
    {
        $response = $this->get('/login')->assertOk();

        [$document, $xpath] = $this->parseDocument($response->getContent());

        $this->assertDocumentBaseline($document, $xpath);
        $this->assertControlsHaveAccessibleNames($xpath);
        $this->assertLabelsReferenceControls($xpath);
        $this->assertSame(1, $xpath->query('//main')->length, 'Ekran logowania musi mieć jeden główny landmark.');
        $this->assertGreaterThanOrEqual(1, $xpath->query('//h1 | //h2')->length, 'Ekran logowania musi mieć opisujący go nagłówek.');
    }

    public function test_login_error_is_announced_and_related_to_the_email_field(): void
    {
        $this->from('/login')->post('/login', [
            'email' => 'unknown@example.test',
            'password' => 'invalid-password',
        ])->assertRedirect('/login');

        $response = $this->get('/login')->assertOk();
        [, $xpath] = $this->parseDocument($response->getContent());

        $this->assertSame(1, $xpath->query('//*[@id="login-error" and @role="alert" and @aria-live="assertive" and @aria-atomic="true"]')->length);
        $this->assertSame(1, $xpath->query('//input[@id="email" and @aria-invalid="true" and @aria-describedby="login-error"]')->length);
    }

    public function test_authenticated_shell_exposes_skip_link_current_navigation_and_keyboard_menu(): void
    {
        $user = $this->tenantAdmin();
        $response = $this->actingAs($user)->get('/dashboard')->assertOk();

        [$document, $xpath] = $this->parseDocument($response->getContent());

        $this->assertDocumentBaseline($document, $xpath);
        $this->assertControlsHaveAccessibleNames($xpath);
        $this->assertLabelsReferenceControls($xpath);
        $this->assertSame(1, $xpath->query('//a[@href="#main-content" and contains(concat(" ", normalize-space(@class), " "), " skip-link ")]')->length);
        $this->assertSame(1, $xpath->query('//main[@id="main-content" and @tabindex="-1"]')->length);
        $this->assertGreaterThanOrEqual(2, $xpath->query('//nav[@aria-label]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(concat(" ", normalize-space(@class), " "), " mobile-menu ")]/summary[@aria-label]')->length);
        $this->assertGreaterThanOrEqual(2, $xpath->query('//a[@aria-current="page"]')->length, 'Aktywny link powinien być oznaczony w nawigacji desktopowej i mobilnej.');
    }

    public function test_validation_errors_are_announced_as_an_atomic_error_summary(): void
    {
        $user = $this->tenantAdmin();

        $this->actingAs($user)
            ->from('/studies')
            ->post('/studies', [])
            ->assertRedirect('/studies');

        $response = $this->actingAs($user)->get('/studies')->assertOk();
        [, $xpath] = $this->parseDocument($response->getContent());

        $this->assertControlsHaveAccessibleNames($xpath);
        $this->assertLabelsReferenceControls($xpath);
        $this->assertSame(1, $xpath->query('//*[@id="error-summary" and @role="alert" and @aria-live="assertive" and @aria-atomic="true" and @tabindex="-1"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="error-summary-heading"]')->length);
        $this->assertGreaterThanOrEqual(1, $xpath->query('//*[@id="error-summary"]//li')->length);
        $this->assertSame(1, $xpath->query('//input[@id="study-code" and @aria-invalid="true" and @aria-describedby="error-summary"]')->length);
        $this->assertSame(1, $xpath->query('//*[@role="region" and @aria-labelledby="studies-list-heading" and @tabindex="0"]')->length);
    }

    public function test_rendered_crf_controls_keep_programmatic_names_and_unique_ids(): void
    {
        $instance = (object) [
            'id' => 77,
            'data' => ['vitals' => ['temperature' => 37.2]],
            'validation_errors' => ['notes' => ['Pole wymaga uzupełnienia.']],
            'form' => (object) [
                'schema_definition' => [
                    'fields' => [
                        ['path' => 'vitals.temperature', 'label' => 'Temperatura', 'type' => 'number', 'required' => true, 'unit' => '°C', 'precision' => 1],
                        ['path' => 'status', 'label' => 'Status', 'type' => 'choice', 'options' => ['stabilny', 'niestabilny']],
                        ['path' => 'symptoms', 'label' => 'Objawy', 'type' => 'multichoice', 'options' => ['ból', 'gorączka']],
                        ['path' => 'notes', 'label' => 'Notatki', 'type' => 'text'],
                    ],
                ],
            ],
        ];

        $fields = view('crf._fields', ['instance' => $instance, 'siteTimezone' => 'Europe/Warsaw'])->render();
        [, $xpath] = $this->parseDocument('<!doctype html><html lang="pl"><head><title>CRF</title></head><body><main><form aria-label="Formularz CRF">'.$fields.'</form></main></body></html>');

        $this->assertControlsHaveAccessibleNames($xpath);
        $this->assertLabelsReferenceControls($xpath);
        $this->assertUniqueIds($xpath);
        $this->assertSame(5, $xpath->query('//input[not(@type="hidden")] | //select | //textarea')->length);
        $this->assertSame(1, $xpath->query('//textarea[@id="crf-77-3" and @aria-invalid="true" and @aria-describedby="crf-77-3-errors"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="crf-77-3-errors" and @role="alert"]')->length);
        $this->assertSame(1, $xpath->query('//input[@id="crf-77-0" and @required and @aria-required="true"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="crf-77-2" and @role="group" and @aria-labelledby="crf-77-2-label"]')->length);
    }

    public function test_account_and_study_screens_name_every_control(): void
    {
        $admin = $this->tenantAdmin();
        User::factory()->for($admin->tenant)->create();
        $this->actingAs($admin)->get('/dashboard')->assertSee('Utwórz pierwsze badanie');
        $this->actingAs($admin)->post('/studies', [
            'code' => 'DEMO-1', 'protocol_number' => 'P-1', 'title' => 'Badanie', 'sponsor_name' => 'Sponsor',
        ])->assertSessionHasNoErrors();

        foreach (['/dashboard', '/studies', '/studies/'.Study::query()->sole()->id, '/administration/users'] as $page) {
            $this->assertAccessiblePage($this->actingAs($admin)->get($page)->assertOk()->getContent());
        }
    }

    public function test_rejected_invitation_password_is_announced(): void
    {
        $admin = $this->tenantAdmin();
        $this->actingAs($admin)->from('/administration/users')->post('/tenant/invitations', [
            'name' => 'Osoba Testowa', 'email' => 'osoba@example.test',
        ])->assertRedirect('/administration/users')->assertSessionHasNoErrors();
        $page = parse_url((string) session('invitation_url'), PHP_URL_PATH);
        $this->post('/logout');

        $this->from($page)->post($page, ['password' => 'krótkie', 'password_confirmation' => 'inne'])->assertRedirect($page);
        $html = $this->get($page)->assertOk()->getContent();
        [, $xpath] = $this->parseDocument($html);
        $this->assertAccessiblePage($html);
        $this->assertSame(1, $xpath->query('//*[@id="invitation-error" and @role="alert"]')->length);
        $this->assertSame(1, $xpath->query('//input[@id="password" and @aria-invalid="true"]')->length);
    }

    private function tenantAdmin(): User
    {
        $tenant = Tenant::factory()->create();

        return User::factory()->for($tenant)->create([
            'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active',
        ]);
    }
}
