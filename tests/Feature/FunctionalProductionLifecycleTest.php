<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class FunctionalProductionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_lock_unlock_and_close_require_reauthentication_and_two_people(): void
    {
        $fixture = $this->fixture(subjectStatus: 'completed', instanceStatus: 'locked');
        $study = $fixture['study'];
        $dmOne = $fixture['dmOne'];
        $dmTwo = $fixture['dmTwo'];

        $this->actingAs($dmOne)->post("/studies/{$study->id}/database-lock", [
            'password' => 'wrong-password',
            'reason' => 'Formal database lock after final reconciliation',
        ])->assertSessionHasErrors('password');

        $this->actingAs($dmOne)->post("/studies/{$study->id}/database-lock", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Formal database lock after final reconciliation',
        ])->assertRedirect();
        $this->assertSame('database_locked', $study->fresh()->status->value);
        $this->assertSame(1, $study->fresh()->lock_generation);

        $this->actingAs($dmOne)->post("/studies/{$study->id}/database-unlock-requests", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Correction required after documented reconciliation finding',
        ])->assertRedirect();
        $unlock = $study->unlockRequests()->sole();

        $this->actingAs($dmOne)->postJson("/study-unlock-requests/{$unlock->id}/approve", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Self approval must remain prohibited',
        ])->assertUnprocessable()->assertJsonValidationErrors('approver');

        $this->actingAs($dmTwo)->post("/study-unlock-requests/{$unlock->id}/approve", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Independent impact assessment confirms controlled correction',
        ])->assertRedirect();
        $this->assertSame('approved', $unlock->fresh()->status);
        $this->assertSame('suspended', $study->fresh()->status->value);

        $this->actingAs($dmTwo)->post("/studies/{$study->id}/resume", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Correction window approved and operationally controlled',
        ])->assertRedirect();
        $this->actingAs($dmTwo)->post("/studies/{$study->id}/database-lock", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Database relocked after correction and reconciliation',
        ])->assertRedirect();
        $this->assertSame(2, $study->fresh()->lock_generation);

        $this->actingAs($dmTwo)->post("/studies/{$study->id}/close", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Study closeout completed with final database lock',
        ])->assertRedirect();
        $this->assertSame('closed', $study->fresh()->status->value);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.database_unlocked']);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.closed']);
    }

    public function test_schema_driven_browser_fields_are_normalized_to_typed_nested_data(): void
    {
        $fixture = $this->fixture(subjectStatus: 'active', instanceStatus: 'not_started');
        $instance = $fixture['instance'];
        $coordinator = $fixture['coordinator'];

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'expected_revision' => 0,
            'fields' => [
                ['path' => 'vitals.systolic', 'value' => '123'],
                ['path' => 'eligible', 'value' => '1'],
                ['path' => 'visit_time', 'value' => '2026-07-13T10:15'],
                ['path' => 'symptoms', 'values' => ['fatigue', 'nausea']],
            ],
        ])->assertOk()
            ->assertJsonPath('revision', 1)
            ->assertJsonPath('data.vitals.systolic', 123)
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.symptoms.0', 'fatigue')
            ->assertJsonPath('validation_errors', []);

        $saved = $instance->fresh()->data;
        $this->assertIsInt($saved['vitals']['systolic']);
        $this->assertIsBool($saved['eligible']);
        $this->assertStringContainsString('+02:00', $saved['visit_time']);
    }

    public function test_required_study_build_fails_closed_for_database_lock_and_close(): void
    {
        config(['clinic.release.require_active_study_build' => true]);
        $fixture = $this->fixture(subjectStatus: 'completed', instanceStatus: 'locked');
        $study = $fixture['study'];
        $dm = $fixture['dmOne'];

        $this->actingAs($dm)->post("/studies/{$study->id}/database-lock", [
            'password' => 'Clinical!Password2026',
            'reason' => 'A missing active build must block database lock.',
        ])->assertSessionHasErrors('study_build');
        $this->assertSame('active', $study->fresh()->status->value);

        $study->update(['status' => 'database_locked', 'lock_generation' => 1]);
        $this->actingAs($dm)->post("/studies/{$study->id}/close", [
            'password' => 'Clinical!Password2026',
            'reason' => 'A missing active build must block final close.',
        ])->assertSessionHasErrors('study_build');
        $this->assertSame('database_locked', $study->fresh()->status->value);
    }

    private function fixture(string $subjectStatus, string $instanceStatus): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Functional Production Tenant',
            'slug' => 'functional-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $dmOne = $this->user($tenant, 'dm-one-functional@example.test');
        $dmTwo = $this->user($tenant, 'dm-two-functional@example.test');
        $coordinator = $this->user($tenant, 'coordinator-functional@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'FUNC-'.Str::upper(Str::random(4)), 'protocol_number' => 'FUNC-PROT-'.Str::upper(Str::random(4)),
            'title' => 'Functional production lifecycle', 'sponsor_name' => 'Sponsor',
            'status' => 'active', 'released_at' => now()->subMonth(), 'released_by' => $dmOne->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'code' => 'PL01', 'name' => 'Site PL01', 'country_code' => 'PL',
            'status' => 'active', 'timezone' => 'Europe/Warsaw',
            'activated_at' => now()->subMonth(), 'activated_by' => $dmOne->id,
        ]);
        $this->membership($study, $dmOne, StudyRole::DataManager);
        $this->membership($study, $dmTwo, StudyRole::DataManager);
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);

        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001', 'status' => $subjectStatus,
            'screened_at' => now()->subMonth(), 'enrolled_at' => now()->subWeeks(3), 'created_by' => $coordinator->id,
        ]);
        $subject->consents()->create([
            'uuid' => (string) Str::uuid(), 'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('a', 64), 'status' => 'given', 'method' => 'paper',
            'decision_at' => now()->subMonth(), 'effective_at' => now()->subMonth(), 'recorded_by' => $coordinator->id,
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1,
            'status' => $instanceStatus === 'locked' ? 'completed' : 'in_progress',
        ]);
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [
            ['path' => 'vitals.systolic', 'label' => 'Systolic', 'type' => 'integer', 'required' => true],
            ['path' => 'eligible', 'label' => 'Eligible', 'type' => 'boolean', 'required' => true],
            ['path' => 'visit_time', 'label' => 'Visit time', 'type' => 'datetime', 'required' => true],
            ['path' => 'symptoms', 'label' => 'Symptoms', 'type' => 'multichoice', 'required' => false, 'options' => ['fatigue', 'nausea']],
        ]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'BASE', 'name' => 'Baseline',
            'version' => 1, 'status' => 'published', 'schema_definition' => $schema,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)), 'published_at' => now(), 'published_by' => $dmTwo->id,
        ]);
        $data = $instanceStatus === 'locked' ? [
            'vitals' => ['systolic' => 120], 'eligible' => true,
            'visit_time' => now()->subWeeks(2)->toIso8601String(), 'symptoms' => [],
        ] : null;
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => $instanceStatus, 'source' => 'manual',
            'revision' => $data ? 1 : 0, 'data' => $data,
            'data_sha256' => $data ? hash('sha256', CanonicalJson::encode($data)) : null,
            'validation_errors' => [], 'locked_at' => $instanceStatus === 'locked' ? now() : null,
        ]);

        return compact('tenant', 'dmOne', 'dmTwo', 'coordinator', 'study', 'site', 'subject', 'visit', 'form', 'instance');
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => 'member', 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null): void
    {
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_confirmed_by' => $user->id, 'training_expires_at' => now()->addYear(),
        ]);
    }
}
