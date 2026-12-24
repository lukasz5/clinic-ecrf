<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\VisitTemplate;
use App\Services\Audit\CanonicalJson;
use App\Services\Crf\CrfDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationalReleaseAndAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_and_site_activation_gate_screening_until_checklists_and_trained_pi_are_ready(): void
    {
        [$tenant, $admin, $study, $site] = $this->domain();
        $coordinator = $this->user($tenant, 'coordinator-gate@example.test');
        $investigator = $this->user($tenant, 'investigator-gate@example.test');
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);
        $this->membership($study, $investigator, StudyRole::Investigator, $site, false);
        $form = $this->publishedForm($study, $admin);
        $this->protocolReady($study, $admin, $form);

        $subjectPayload = [
            'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001',
            'screening_number' => 'SCR-0001',
        ];
        $this->actingAs($coordinator)->postJson("/studies/{$study->id}/subjects", $subjectPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('operational_state');

        $this->actingAs($admin)->postJson("/studies/{$study->id}/release", [
            'target_status' => 'recruiting',
            'checklist' => [...$this->releaseChecklist(), 'metadata_approved' => 0],
        ])->assertUnprocessable()->assertJsonValidationErrors('checklist.metadata_approved');

        $this->actingAs($admin)->post("/studies/{$study->id}/release", [
            'target_status' => 'recruiting',
            'checklist' => $this->releaseChecklist(),
        ])->assertRedirect();
        $this->assertSame('recruiting', $study->fresh()->status->value);
        $this->assertNotNull($study->fresh()->released_at);

        $this->actingAs($admin)->postJson("/sites/{$site->id}/activate", [
            'principal_investigator_id' => $investigator->id,
            'checklist' => $this->activationChecklist(),
        ])->assertUnprocessable()->assertJsonValidationErrors('principal_investigator_id');

        $investigatorMembership = StudyMembership::query()
            ->where('study_id', $study->id)->where('user_id', $investigator->id)->sole();
        $investigatorMembership->update([
            'training_confirmed_at' => now(),
            'training_confirmed_by' => $admin->id,
            'training_expires_at' => now()->addYear(),
        ]);
        $this->actingAs($admin)->post("/sites/{$site->id}/activate", [
            'principal_investigator_id' => $investigator->id,
            'checklist' => $this->activationChecklist(),
        ])->assertRedirect();
        $this->assertSame('active', $site->fresh()->status->value);
        $this->assertSame($investigator->id, $site->fresh()->principal_investigator_id);
        $this->assertNotNull($site->fresh()->activated_at);

        $this->actingAs($coordinator)->post("/studies/{$study->id}/subjects", $subjectPayload)->assertRedirect();
        $this->assertDatabaseHas('subjects', ['study_id' => $study->id, 'subject_key' => 'PL01-0001']);
        $this->actingAs($admin)->get("/studies/{$study->id}")
            ->assertOk()->assertSee('Kontrolowane uruchomienie zbierania danych')->assertSee('Użytkownicy, role i szkolenia');
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.operationally_released']);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'site.operationally_activated']);
    }

    public function test_database_lock_blocks_capture_but_preserves_safety_reporting_exception(): void
    {
        [$tenant, $admin, $study, $site] = $this->domain(released: true);
        $investigator = $this->user($tenant, 'investigator-safety@example.test');
        $coordinator = $this->user($tenant, 'coordinator-capture@example.test');
        $this->membership($study, $investigator, StudyRole::Investigator, $site);
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);
        $subject = $this->subject($study, $site, $admin);
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id, 'consent_type' => 'main_icf',
            'document_version' => '1.0', 'document_sha256' => str_repeat('a', 64), 'status' => 'given',
            'method' => 'paper', 'decision_at' => now()->subHour(), 'effective_at' => now()->subHour(),
            'recorded_by' => $investigator->id,
        ]);
        $form = $this->publishedForm($study, $admin);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1, 'status' => 'planned',
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => 'not_started', 'source' => 'manual',
        ]);
        $study->update(['status' => 'database_locked']);

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'data' => [], 'expected_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('operational_state');

        $this->actingAs($investigator)->postJson("/subjects/{$subject->id}/safety-events", [
            'event_number' => 'AE-001', 'type' => 'ae', 'term' => str_repeat('A', 400),
            'severity' => 'mild', 'serious' => false, 'onset_at' => now()->subMinute()->toIso8601String(),
        ])->assertCreated();
        $this->assertDatabaseHas('safety_events', ['subject_id' => $subject->id, 'event_number' => 'AE-001']);
    }

    public function test_secure_invitation_acceptance_and_audited_delegation_administration(): void
    {
        [$tenant, $admin, $study, $site] = $this->domain();

        $response = $this->actingAs($admin)->post('/tenant/invitations', [
            'name' => 'New Investigator',
            'email' => 'new-investigator@example.test',
        ])->assertRedirect()->assertSessionHas('invitation_url');
        $invitationUrl = (string) $response->getSession()->get('invitation_url');
        $token = basename((string) parse_url($invitationUrl, PHP_URL_PATH));
        $this->assertSame(64, strlen($token));
        $invitation = UserInvitation::query()->sole();
        $this->assertNotSame($token, $invitation->token_hash);

        $this->post('/logout')->assertRedirect();
        $this->post("/invitations/{$token}", [
            'password' => 'Individual!Clinical2026',
            'password_confirmation' => 'Individual!Clinical2026',
        ])->assertRedirect('/dashboard');
        $newUser = User::query()->where('email', 'new-investigator@example.test')->sole();
        $this->assertAuthenticatedAs($newUser);
        $this->assertTrue(Hash::check('Individual!Clinical2026', $newUser->password));
        $this->assertNotNull($invitation->fresh()->accepted_at);

        $this->actingAs($admin)->post("/studies/{$study->id}/memberships", [
            'user_id' => $newUser->id,
            'role' => StudyRole::Investigator->value,
            'study_site_id' => $site->id,
            'training_confirmed' => 1,
            'training_expires_at' => now()->addYear()->toDateString(),
        ])->assertRedirect();
        $delegation = StudyMembership::query()->where('user_id', $newUser->id)->sole();
        $this->assertTrue($delegation->hasCurrentTraining());
        $this->assertSame($admin->id, $delegation->training_confirmed_by);
        $this->assertTrue(AuditEvent::query()->where('event_type', 'access.user_invited')->exists());
        $this->assertTrue(AuditEvent::query()->where('event_type', 'access.invitation_accepted')->exists());
        $this->assertTrue(AuditEvent::query()->where('event_type', 'access.delegation_created')->exists());
    }

    public function test_all_optional_form_can_complete_with_canonical_empty_payload_hash(): void
    {
        [$tenant, $admin, $study, $site] = $this->domain(released: true);
        $subject = $this->subject($study, $site, $admin);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'OPTIONAL', 'name' => 'Optional', 'sequence' => 1, 'status' => 'planned',
        ]);
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'OPTIONAL', 'name' => 'Optional form',
            'version' => 1, 'status' => 'published',
            'schema_definition' => ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'comment', 'label' => 'Comment', 'type' => 'string', 'required' => false]]],
            'schema_sha256' => str_repeat('b', 64), 'published_at' => now(), 'published_by' => $admin->id,
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => 'not_started', 'source' => 'manual',
        ]);

        $completed = app(CrfDataService::class)->complete($instance, $admin, Request::create('/test', 'POST'));

        $this->assertSame('completed', $completed->status->value);
        $this->assertSame([], $completed->data);
        $this->assertSame(hash('sha256', CanonicalJson::encode([])), $completed->data_sha256);
    }

    public function test_long_clinical_titles_use_text_columns(): void
    {
        $this->assertSame('text', Schema::getColumnType('studies', 'title'));
        $this->assertSame('text', Schema::getColumnType('safety_events', 'term'));
    }

    private function domain(bool $released = false): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Operational Tenant',
            'slug' => 'operational-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $admin = $this->user($tenant, 'operational-admin@example.test', TenantRole::TenantAdmin);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'OPS-'.Str::upper(Str::random(5)), 'protocol_number' => 'OPS-'.Str::upper(Str::random(8)),
            'title' => str_repeat('Operational readiness ', 20), 'sponsor_name' => 'Operational Sponsor',
            'status' => $released ? 'active' : 'draft', 'released_at' => $released ? now() : null,
            'released_by' => $released ? $admin->id : null, 'created_by' => $admin->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01', 'name' => 'Site PL01',
            'country_code' => 'PL', 'status' => $released ? 'active' : 'startup', 'timezone' => 'Europe/Warsaw',
            'activated_at' => $released ? now() : null, 'activated_by' => $released ? $admin->id : null,
        ]);
        $this->membership($study, $admin, StudyRole::SponsorAdmin);

        return [$tenant, $admin, $study, $site];
    }

    private function user(Tenant $tenant, string $email, TenantRole $role = TenantRole::Member): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => $role, 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null, bool $trained = true): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => $trained ? now() : null,
            'training_confirmed_by' => $trained ? $user->id : null,
            'training_expires_at' => $trained ? now()->addYear() : null,
        ]);
    }

    private function publishedForm(Study $study, User $user): CrfForm
    {
        return CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'FORM-'.Str::upper(Str::random(4)),
            'name' => 'Released form', 'version' => 1, 'status' => 'published',
            'schema_definition' => ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'value', 'label' => 'Value', 'type' => 'string']]],
            'schema_sha256' => str_repeat('a', 64), 'created_by' => $user->id,
            'published_by' => $user->id, 'published_at' => now(),
        ]);
    }

    private function protocolReady(Study $study, User $user, CrfForm $form): void
    {
        ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'consent_type' => 'main_icf', 'version' => '1.0', 'title' => 'Main ICF',
            'document_sha256' => str_repeat('c', 64), 'status' => 'approved',
            'created_by' => $user->id, 'approved_by' => $user->id,
            'approved_at' => now(), 'effective_from' => now()->subDay(),
        ]);
        $template = VisitTemplate::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1,
            'day_offset' => 0, 'window_before_days' => 1, 'window_after_days' => 1,
            'required' => true, 'active' => true, 'created_by' => $user->id,
        ]);
        $template->forms()->attach($form->id, ['required' => true, 'display_order' => 1]);
    }

    private function subject(Study $study, StudySite $site, User $user): Subject
    {
        return Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-'.Str::upper(Str::random(5)), 'status' => 'enrolled',
            'screened_at' => now()->subDay(), 'enrolled_at' => now(), 'created_by' => $user->id,
        ]);
    }

    private function releaseChecklist(): array
    {
        return [
            'protocol_approved' => 1, 'ethics_regulatory_ready' => 1, 'metadata_approved' => 1,
            'access_and_training_ready' => 1, 'privacy_and_security_ready' => 1,
        ];
    }

    private function activationChecklist(): array
    {
        return [
            'local_approval_ready' => 1, 'contract_and_budget_ready' => 1,
            'delegation_log_ready' => 1, 'staff_training_ready' => 1, 'facilities_ready' => 1,
        ];
    }
}
