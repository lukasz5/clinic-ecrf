<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\DataQuery;
use App\Models\EligibilityAssessment;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitTemplate;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class ClinicalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_controlled_crf_workflow_reaches_signature_lock_and_valid_audit_chain(): void
    {
        config()->set('clinic.release.require_independent_approval', true);
        $tenant = $this->tenant('Acme Clinical', 'acme-clinical');
        $admin = $this->user($tenant, TenantRole::TenantAdmin, 'admin@example.test');
        $designer = $this->user($tenant, TenantRole::Member, 'designer@example.test');
        $publisher = $this->user($tenant, TenantRole::Member, 'publisher@example.test');
        $coordinator = $this->user($tenant, TenantRole::Member, 'coordinator@example.test');
        $monitor = $this->user($tenant, TenantRole::Member, 'monitor@example.test');
        $investigator = $this->user($tenant, TenantRole::Member, 'investigator@example.test');

        $this->actingAs($admin)->post('/studies', [
            'code' => 'ONCO-001',
            'protocol_number' => 'SA-ONC-2026-01',
            'title' => 'Badanie kontrolowane end to end',
            'short_title' => 'ONCO E2E',
            'phase' => 'III',
            'therapeutic_area' => 'Onkologia',
            'sponsor_name' => 'Acme Sponsor',
        ])->assertRedirect();
        $study = Study::query()->sole();

        $this->actingAs($admin)->post("/studies/{$study->id}/sites", [
            'code' => 'PL01',
            'name' => 'Uniwersytecki Ośrodek Kliniczny',
            'country_code' => 'PL',
            'timezone' => 'Europe/Warsaw',
        ])->assertRedirect();
        $site = StudySite::query()->sole();
        $this->membership($study, $designer, StudyRole::DataManager);
        $this->membership($study, $publisher, StudyRole::DataManager);
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);
        $this->membership($study, $monitor, StudyRole::Monitor, $site);
        $this->membership($study, $investigator, StudyRole::Investigator, $site);

        $schema = [
            'version' => 'clinic-crf.v1',
            'fields' => [
                ['path' => 'vitals.systolic', 'label' => 'Ciśnienie skurczowe', 'type' => 'integer', 'required' => true, 'min' => 40, 'max' => 300, 'unit' => 'mm[Hg]', 'source' => 'site'],
                ['path' => 'eligible', 'label' => 'Kryteria spełnione', 'type' => 'boolean', 'required' => true, 'source' => 'site'],
            ],
        ];
        $this->actingAs($designer)->post("/studies/{$study->id}/forms", [
            'code' => 'BASELINE', 'name' => 'Wizyta bazowa', 'version' => 1, 'schema_definition' => $schema,
        ])->assertRedirect();
        $form = CrfForm::query()->sole();
        $this->actingAs($publisher)->post("/forms/{$form->id}/publish")->assertRedirect();
        $this->assertSame('published', $form->fresh()->status);

        $consentDocument = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'consent_type' => 'main_icf',
            'version' => '1.0',
            'title' => 'Main informed consent',
            'document_sha256' => str_repeat('a', 64),
            'status' => 'approved',
            'created_by' => $designer->id,
            'approved_by' => $publisher->id,
            'approved_at' => now(),
            'effective_from' => now()->subDay(),
        ]);
        $visitTemplate = VisitTemplate::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'code' => 'BASE', 'name' => 'Wizyta bazowa', 'sequence' => 1,
            'day_offset' => 0, 'window_before_days' => 2, 'window_after_days' => 2,
            'required' => true, 'active' => true, 'created_by' => $designer->id,
        ]);
        $visitTemplate->forms()->attach($form->id, ['required' => true, 'display_order' => 1]);
        $releaseChecklist = [
            'protocol_approved' => 1,
            'ethics_regulatory_ready' => 1,
            'metadata_approved' => 1,
            'access_and_training_ready' => 1,
            'privacy_and_security_ready' => 1,
        ];
        $this->actingAs($admin)->post("/studies/{$study->id}/release", [
            'target_status' => 'active',
            'checklist' => $releaseChecklist,
        ])->assertRedirect();
        $activationChecklist = [
            'local_approval_ready' => 1,
            'contract_and_budget_ready' => 1,
            'delegation_log_ready' => 1,
            'staff_training_ready' => 1,
            'facilities_ready' => 1,
        ];
        $this->actingAs($admin)->post("/sites/{$site->id}/activate", [
            'principal_investigator_id' => $investigator->id,
            'checklist' => $activationChecklist,
        ])->assertRedirect();

        $this->actingAs($coordinator)->post("/studies/{$study->id}/subjects", [
            'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001',
            'screening_number' => 'SCR-0001',
            'year_month_of_birth' => '1980-01',
            'sex_at_birth' => 'female',
        ])->assertRedirect();
        $subject = Subject::query()->sole();

        EligibilityAssessment::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'criteria_version' => '1.0',
            'eligible' => true,
            'responses' => ['all_criteria_met' => true],
            'attestation' => 'All protocol eligibility criteria confirmed.',
            'assessed_by' => $investigator->id,
            'assessed_at' => now(),
        ]);

        $this->actingAs($coordinator)->postJson("/subjects/{$subject->id}/enroll", [
            'reason' => 'Eligibility confirmed',
        ])->assertUnprocessable()->assertJsonValidationErrors('consent');

        $this->actingAs($coordinator)->post("/subjects/{$subject->id}/consents", [
            'consent_document_id' => $consentDocument->id,
            'status' => 'given',
            'method' => 'paper',
            'decision_at' => now()->subMinute()->toIso8601String(),
            'effective_at' => now()->subMinute()->toIso8601String(),
        ])->assertRedirect();
        $this->actingAs($coordinator)->post("/subjects/{$subject->id}/enroll", [
            'reason' => 'Eligibility and consent confirmed',
        ])->assertRedirect();
        $this->assertSame('enrolled', $subject->fresh()->status->value);

        $visit = SubjectVisit::query()->sole();
        $instance = CrfFormInstance::query()->sole();

        $invalidResponse = $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'expected_revision' => 0,
            'data' => ['vitals' => ['systolic' => 500], 'eligible' => true],
        ])->assertOk()->assertJsonPath('revision', 1);
        $this->assertSame('Wartość jest większa niż 300.', $invalidResponse->json('validation_errors')['vitals.systolic'][0]);

        $this->actingAs($coordinator)->postJson("/form-instances/{$instance->id}/complete")
            ->assertUnprocessable()->assertJsonValidationErrors('data');
        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'expected_revision' => 1,
            'reason' => 'Transcription corrected against source document',
            'data' => ['vitals' => ['systolic' => 125], 'eligible' => true],
        ])->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('validation_errors', []);

        $this->actingAs($monitor)->postJson("/form-instances/{$instance->id}/queries", [
            'field_path' => 'vitals.systolic',
            'question' => 'Proszę potwierdzić wartość w dokumentacji źródłowej.',
        ])->assertCreated()->assertJsonPath('status', 'open');
        $query = DataQuery::query()->sole();
        $this->actingAs($coordinator)->postJson("/queries/{$query->id}/respond", [
            'response' => 'Potwierdzono 125 mmHg w karcie źródłowej.',
        ])->assertOk()->assertJsonPath('status', 'answered');
        $this->actingAs($monitor)->postJson("/queries/{$query->id}/resolve", [
            'reason' => 'Source confirmation accepted by monitor',
        ])->assertOk()->assertJsonPath('status', 'resolved');

        $this->actingAs($coordinator)->postJson("/form-instances/{$instance->id}/complete")
            ->assertOk()->assertJsonPath('status', 'completed');
        $this->actingAs($investigator)->postJson("/form-instances/{$instance->id}/sign", [
            'password' => 'Clinical!Password2026',
            'meaning' => 'investigator_approval',
        ])->assertCreated()->assertJsonPath('meaning', 'investigator_approval');
        $this->assertSame('signed', $instance->fresh()->status->value);
        $this->actingAs($publisher)->get("/subjects/{$subject->id}")
            ->assertOk()->assertSee('Niezależne zatwierdzenie danych');

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'expected_revision' => 2,
            'reason' => 'Attempt after signature',
            'data' => ['vitals' => ['systolic' => 130], 'eligible' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->actingAs($publisher)->postJson("/form-instances/{$instance->id}/sign", [
            'password' => 'Clinical!Password2026',
            'meaning' => 'data_management_approval',
        ])->assertCreated()->assertJsonPath('meaning', 'data_management_approval');
        $this->actingAs($publisher)->get("/subjects/{$subject->id}")
            ->assertOk()->assertSee('Zablokuj formularz');

        $this->actingAs($publisher)->postJson("/form-instances/{$instance->id}/lock", [
            'reason' => 'Form reviewed, signed and ready for database lock',
        ])->assertOk()->assertJsonPath('status', 'locked');

        $auditPayload = AuditEvent::query()->where('event_type', 'crf.data_changed')->sole()->payload;
        $this->assertSame(500, $auditPayload['old_value']['vitals']['systolic']);
        $this->assertSame(125, $auditPayload['new_value']['vitals']['systolic']);
        $this->assertSame('Transcription corrected against source document', AuditEvent::query()->where('event_type', 'crf.data_changed')->sole()->reason);
        $this->assertDatabaseCount('crf_signatures', 2);
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
        $this->actingAs($publisher)->getJson("/studies/{$study->id}/audit-trail/verify")
            ->assertOk()->assertJsonPath('valid', true);
    }

    public function test_published_form_requires_independent_approver_and_is_immutable(): void
    {
        config()->set('clinic.release.require_independent_approval', true);
        $tenant = $this->tenant('Independent Approval', 'independent-approval');
        $admin = $this->user($tenant, TenantRole::TenantAdmin, 'admin-approval@example.test');
        $study = $this->study($tenant, $admin);
        $definition = ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'ok', 'label' => 'OK', 'type' => 'boolean']]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'SCR', 'name' => 'Screening',
            'version' => 1, 'status' => 'draft', 'schema_definition' => $definition,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($definition)), 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->postJson("/forms/{$form->id}/publish")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        config()->set('clinic.release.require_independent_approval', false);
        $this->actingAs($admin)->post("/forms/{$form->id}/publish")->assertRedirect();

        $this->expectException(LogicException::class);
        $form->fresh()->update(['schema_definition' => ['version' => 'changed', 'fields' => []]]);
    }

    public function test_tenant_boundary_returns_not_found_for_foreign_subject(): void
    {
        $tenantA = $this->tenant('Tenant A', 'tenant-a');
        $tenantB = $this->tenant('Tenant B', 'tenant-b');
        $adminA = $this->user($tenantA, TenantRole::TenantAdmin, 'admin-a@example.test');
        $adminB = $this->user($tenantB, TenantRole::TenantAdmin, 'admin-b@example.test');
        $study = $this->study($tenantA, $adminA);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'A01', 'name' => 'A01',
            'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'A01-0001', 'status' => 'screened', 'screened_at' => now(), 'created_by' => $adminA->id,
        ]);

        $this->actingAs($adminB)->get("/subjects/{$subject->id}")->assertNotFound();
    }

    public function test_audit_event_model_rejects_mutation(): void
    {
        $tenant = $this->tenant('Immutable', 'immutable');
        $event = app(AuditTrailService::class)
            ->record($tenant, null, null, 'test', 'test');

        $this->expectException(LogicException::class);
        $event->update(['reason' => 'forbidden']);
    }

    private function tenant(string $name, string $slug): Tenant
    {
        return Tenant::query()->create(['uuid' => (string) Str::uuid(), 'name' => $name, 'slug' => $slug, 'status' => 'active']);
    }

    private function user(Tenant $tenant, TenantRole $role, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => $role, 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    private function study(Tenant $tenant, User $creator): Study
    {
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'TEST-'.Str::upper(Str::random(4)),
            'protocol_number' => 'PROT-'.Str::upper(Str::random(6)), 'title' => 'Test study', 'sponsor_name' => 'Test sponsor',
            'status' => 'draft', 'created_by' => $creator->id,
        ]);
        $this->membership($study, $creator, StudyRole::SponsorAdmin);

        return $study;
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
        ]);
    }
}
