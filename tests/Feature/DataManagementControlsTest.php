<?php

namespace Tests\Feature;

use App\Enums\FormStatus;
use App\Enums\StudyRole;
use App\Jobs\BuildClinicalExport;
use App\Models\AuditEvent;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\CrfSignature;
use App\Models\CrfUnlockRequest;
use App\Models\DataQuery;
use App\Models\DataReviewMark;
use App\Models\QueryEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Crf\CrfDataService;
use App\Services\Crf\CrfSignatureService;
use App\Services\DataManagement\ClinicalExportService;
use App\Services\DataManagement\ControlledUnlockService;
use App\Services\DataManagement\DataManagementDashboardService;
use App\Services\DataManagement\DataReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;
use ZipArchive;

class DataManagementControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sdv_mark_is_bound_to_revision_and_automatically_invalidated_after_change(): void
    {
        $fixture = $this->fixture();
        $request = Request::create('/test', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $mark = app(DataReviewService::class)->record(
            $fixture['instance'],
            $fixture['monitor'],
            'sdv',
            'vitals.systolic',
            'Confirmed against source worksheet',
            $request,
        );

        $this->assertSame(1, $mark->revision);
        $this->assertSame($fixture['instance']->data_sha256, $mark->data_sha256);
        $this->assertStringNotContainsString(
            'Confirmed against source worksheet',
            (string) DB::table('data_review_marks')->where('id', $mark->id)->value('notes'),
        );

        app(CrfDataService::class)->save(
            $fixture['instance'],
            ['vitals' => ['systolic' => 125]],
            1,
            'Corrected after source review',
            $fixture['dataManagerOne'],
            $request,
        );

        $this->assertSame('invalidated', $mark->fresh()->status);
        $this->assertSame(2, $mark->fresh()->invalidated_by_revision);
        $this->assertNotNull($mark->fresh()->invalidated_at);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'crf.reviews_invalidated']);
    }

    public function test_two_person_unlock_preserves_signatures_and_allows_new_signature_generation(): void
    {
        $fixture = $this->fixture();
        $instance = $fixture['instance'];
        $instance->update([
            'status' => FormStatus::Locked,
            'completed_at' => now()->subMinutes(3),
            'signed_at' => now()->subMinutes(2),
            'locked_at' => now()->subMinute(),
        ]);
        $this->signature($instance, $fixture['investigator'], 'investigator_approval', 1);
        $this->signature($instance, $fixture['dataManagerOne'], 'data_management_approval', 1);
        $request = Request::create('/test', 'POST');

        $service = app(ControlledUnlockService::class);
        $unlock = $service->requestUnlock(
            $instance,
            $fixture['dataManagerOne'],
            'Correction required after reconciliation review',
            $request,
        );

        $this->expectValidationException(function () use ($service, $unlock, $fixture, $request): void {
            $service->approve($unlock, $fixture['dataManagerOne'], 'Clinical!Password2026', 'Self approval is forbidden', $request);
        });

        $unlocked = $service->approve(
            $unlock,
            $fixture['dataManagerTwo'],
            'Clinical!Password2026',
            'Independent approval after impact assessment',
            $request,
        );
        $this->assertSame(FormStatus::InProgress, $unlocked->status);
        $this->assertSame(2, $unlocked->signature_generation);
        $this->assertDatabaseCount('crf_signatures', 2);
        $this->assertDatabaseCount('crf_signature_invalidations', 2);

        $unlocked->update(['status' => FormStatus::Completed, 'completed_at' => now()]);
        $signatures = app(CrfSignatureService::class);
        $signatures->sign($unlocked, $fixture['investigator'], 'Clinical!Password2026', 'investigator_approval', $request);
        $signatures->sign($unlocked->fresh(), $fixture['dataManagerTwo'], 'Clinical!Password2026', 'data_management_approval', $request);

        $this->assertDatabaseCount('crf_signatures', 4);
        $this->assertSame(2, CrfSignature::query()->where('generation', 2)->count());
        $this->assertDatabaseHas('audit_events', ['event_type' => 'crf.unlocked']);
    }

    public function test_certified_copy_and_study_export_have_verifiable_manifest_without_direct_identifiers(): void
    {
        Storage::fake('local');
        Queue::fake();
        $fixture = $this->fixture();
        $request = Request::create('/test', 'POST');
        $exports = app(ClinicalExportService::class);
        $otherSubject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $fixture['study']->id,
            'study_site_id' => $fixture['site']->id, 'subject_key' => 'PL01-9999',
            'status' => 'active', 'screened_at' => now(), 'created_by' => $fixture['dataManagerOne']->id,
        ]);
        app(AuditTrailService::class)->record(
            $fixture['tenant'], $fixture['study'], $fixture['dataManagerOne'],
            'subject.unrelated_secret', $otherSubject,
            ['cross_subject_secret' => 'MUST-NOT-LEAK-IN-CERTIFIED-COPY'],
            'Negative export isolation evidence',
        );
        app(AuditTrailService::class)->record(
            $fixture['tenant'], $fixture['study'], $fixture['dataManagerOne'],
            'subject.in_scope', $fixture['subject'],
            ['subject_marker' => 'IN-SCOPE-AUDIT-EVIDENCE'],
            'Positive export isolation evidence',
        );

        $certified = $exports->requestCertifiedCopy($fixture['subject'], $fixture['dataManagerOne'], $request);
        Queue::assertPushed(BuildClinicalExport::class, fn (BuildClinicalExport $job): bool => $job->clinicalExportId === $certified->id);
        $certified = $exports->build($certified);

        $this->assertSame('completed', $certified->status);
        Storage::disk('local')->assertExists($certified->artifact_path);
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path($certified->artifact_path)), $certified->artifact_sha256);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($certified->artifact_path)) === true);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $reconstruction = json_decode(
            (string) $zip->getFromName('clinical-reconstruction.v2.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $clinicalJson = (string) $zip->getFromName('clinical-data.json');
        $auditJson = (string) $zip->getFromName('audit-events.json');
        $this->assertSame('subject_certified_copy', $manifest['export_type']);
        $this->assertSame('clinic-reconstruction.v2', $manifest['interoperability']['reconstruction_contract']);
        $this->assertSame('clinic-reconstruction.v2', $reconstruction['contract']);
        $this->assertSame('subject', $reconstruction['scope']['type']);
        $this->assertSame(1, $reconstruction['datasets']['common.subjects']['record_count']);
        $this->assertSame(1, $manifest['record_counts']['subjects']);
        $this->assertSame('subject_record_graph', $manifest['audit_event_scope']);
        $this->assertSame('subject_record_graph', $manifest['audit_hash_index_scope']);
        $this->assertStringNotContainsString('identity-vault-secret', $clinicalJson);
        $this->assertStringNotContainsString('dm-one@example.test', $clinicalJson);
        $this->assertStringContainsString('IN-SCOPE-AUDIT-EVIDENCE', $auditJson);
        $this->assertStringNotContainsString('MUST-NOT-LEAK-IN-CERTIFIED-COPY', $auditJson);
        $this->assertStringNotContainsString('PL01-9999', $clinicalJson);
        foreach ($manifest['files'] as $name => $evidence) {
            $this->assertSame($evidence['sha256'], hash('sha256', (string) $zip->getFromName($name)));
        }
        $zip->close();

        $studyExport = $exports->requestStudy($fixture['study'], $fixture['dataManagerOne'], $request);
        $studyExport = $exports->build($studyExport);
        $this->assertSame('study_export', $studyExport->export_type);
        $this->assertSame(2, $studyExport->record_counts['subjects']);
    }

    public function test_data_management_dashboard_exposes_scoped_operational_tasks(): void
    {
        $fixture = $this->fixture();
        DataQuery::query()->create([
            'uuid' => (string) Str::uuid(),
            'crf_form_instance_id' => $fixture['instance']->id,
            'field_path' => 'vitals.systolic',
            'status' => 'open',
            'question' => 'Confirm value',
            'opened_by' => $fixture['monitor']->id,
            'opened_at' => now()->subDays(2),
        ]);
        DataReviewMark::query()->create([
            'uuid' => (string) Str::uuid(),
            'crf_form_instance_id' => $fixture['instance']->id,
            'review_type' => 'sdv',
            'scope_key' => '*',
            'revision' => 1,
            'data_sha256' => $fixture['instance']->data_sha256,
            'status' => 'invalidated',
            'reviewed_by' => $fixture['monitor']->id,
            'reviewed_at' => now()->subDay(),
            'invalidated_at' => now(),
            'invalidated_by_revision' => 2,
        ]);
        CrfUnlockRequest::query()->create([
            'uuid' => (string) Str::uuid(),
            'crf_form_instance_id' => $fixture['instance']->id,
            'generation' => 1,
            'status' => 'pending',
            'requested_by' => $fixture['dataManagerOne']->id,
            'request_reason' => 'Pending independent decision',
            'requested_at' => now(),
        ]);

        $data = app(DataManagementDashboardService::class)->build(
            $fixture['study'],
            $fixture['dataManagerOne'],
            app(ClinicalAccessService::class),
        );

        $this->assertSame(1, $data['metrics']['open_queries']);
        $this->assertSame(1, $data['metrics']['invalidated_reviews']);
        $this->assertSame(1, $data['metrics']['pending_unlocks']);
        $this->assertContains('query_response_required', $data['tasks']->pluck('type')->all());
        $this->assertContains('review_reverification_required', $data['tasks']->pluck('type')->all());
        $this->assertContains('unlock_decision_required', $data['tasks']->pluck('type')->all());
    }

    public function test_query_lifecycle_is_scoped_versioned_audited_and_append_only(): void
    {
        $fixture = $this->fixture();
        $dueAt = now()->addDays(5)->startOfMinute();

        $this->actingAs($fixture['monitor'])->postJson("/form-instances/{$fixture['instance']->id}/queries", [
            'field_path' => 'vitals.systolic',
            'question' => 'Please confirm the source value and measurement context.',
            'priority' => 'normal',
            'assigned_to' => $fixture['dataManagerOne']->id,
            'due_at' => $dueAt->toIso8601String(),
        ])->assertCreated()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('lifecycle_version', 1);
        $query = DataQuery::query()->sole();

        $this->actingAs($fixture['investigator'])->postJson("/queries/{$query->id}/respond", [
            'response' => 'Attempt by a user other than the assignee.',
            'expected_version' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('assignee');

        $this->actingAs($fixture['dataManagerOne'])->postJson("/queries/{$query->id}/respond", [
            'response' => 'The value was confirmed in the source worksheet.',
            'expected_version' => 1,
        ])->assertOk()->assertJsonPath('status', 'answered')->assertJsonPath('lifecycle_version', 2);

        $this->actingAs($fixture['dataManagerOne'])->postJson("/queries/{$query->id}/resolve", [
            'reason' => 'Self-acceptance must not be possible.',
            'expected_version' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('reviewer');

        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/resolve", [
            'reason' => 'Independent monitor accepted the documented response.',
            'expected_version' => 2,
        ])->assertOk()->assertJsonPath('status', 'resolved')->assertJsonPath('lifecycle_version', 3);

        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/assign", [
            'assigned_to' => $fixture['dataManagerTwo']->id,
            'reason' => 'Data Management owns final closure activities.',
            'expected_version' => 3,
        ])->assertOk()->assertJsonPath('lifecycle_version', 4);

        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/escalate", [
            'priority' => 'high',
            'due_at' => now()->addDay()->startOfMinute()->toIso8601String(),
            'reason' => 'Database lock milestone requires earlier closure.',
            'expected_version' => 4,
        ])->assertOk()
            ->assertJsonPath('priority', 'high')
            ->assertJsonPath('escalation_level', 1)
            ->assertJsonPath('lifecycle_version', 5);

        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/close", [
            'reason' => 'Resolution evidence and audit history are complete.',
            'expected_version' => 5,
        ])->assertOk()->assertJsonPath('status', 'closed')->assertJsonPath('lifecycle_version', 6);

        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/reopen", [
            'reason' => 'Stale client version must be rejected.',
            'expected_version' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->actingAs($fixture['monitor'])->postJson("/queries/{$query->id}/reopen", [
            'reason' => 'New source evidence requires another response cycle.',
            'expected_version' => 6,
        ])->assertOk()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('reopened_count', 1)
            ->assertJsonPath('lifecycle_version', 7);

        $this->assertSame(
            ['opened', 'answered', 'resolved', 'assigned', 'escalated', 'closed', 'reopened'],
            QueryEvent::query()->orderBy('lifecycle_version')->pluck('event_type')->all(),
        );
        $this->assertSame(range(1, 7), QueryEvent::query()->orderBy('lifecycle_version')->pluck('lifecycle_version')->all());
        $events = QueryEvent::query()->orderBy('lifecycle_version')->get();
        foreach ($events as $index => $event) {
            $this->assertSame($index === 0 ? null : $events[$index - 1]->event_hash, $event->previous_event_hash);
        }
        $this->assertSame(7, AuditEvent::query()->where('event_type', 'like', 'query.%')->count());

        $this->expectException(LogicException::class);
        $events->last()->update(['event_type' => 'tampered']);
    }

    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Data Management Tenant',
            'slug' => 'dm-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $users = [
            'dataManagerOne' => $this->user($tenant, 'dm-one@example.test'),
            'dataManagerTwo' => $this->user($tenant, 'dm-two@example.test'),
            'monitor' => $this->user($tenant, 'monitor@example.test'),
            'investigator' => $this->user($tenant, 'investigator@example.test'),
        ];
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'DM-'.Str::upper(Str::random(4)), 'protocol_number' => 'DM-PROT-'.Str::upper(Str::random(4)),
            'title' => 'Data Management Controls', 'sponsor_name' => 'Sponsor', 'status' => 'active',
            'released_at' => now(), 'released_by' => $users['dataManagerOne']->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Site PL01', 'country_code' => 'PL', 'status' => 'active',
            'timezone' => 'Europe/Warsaw', 'activated_at' => now(), 'activated_by' => $users['dataManagerOne']->id,
        ]);
        $this->membership($study, $users['dataManagerOne'], StudyRole::DataManager);
        $this->membership($study, $users['dataManagerTwo'], StudyRole::DataManager);
        $this->membership($study, $users['monitor'], StudyRole::Monitor, $site);
        $this->membership($study, $users['investigator'], StudyRole::Investigator, $site);

        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001', 'status' => 'active', 'identity_vault_reference' => 'identity-vault-secret',
            'screened_at' => now()->subDays(2), 'enrolled_at' => now()->subDay(), 'created_by' => $users['dataManagerOne']->id,
        ]);
        $subject->consents()->create([
            'uuid' => (string) Str::uuid(), 'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('a', 64), 'status' => 'given', 'method' => 'paper',
            'decision_at' => now()->subDays(2), 'effective_at' => now()->subDays(2), 'recorded_by' => $users['investigator']->id,
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1, 'status' => 'started',
        ]);
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [[
            'path' => 'vitals.systolic', 'label' => 'Systolic', 'type' => 'integer',
            'required' => true, 'min' => 40, 'max' => 300, 'unit' => 'mm[Hg]', 'source' => 'site',
        ]]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'VITALS',
            'name' => 'Vital signs', 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'published_at' => now(), 'published_by' => $users['dataManagerTwo']->id,
        ]);
        $data = ['vitals' => ['systolic' => 120]];
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => FormStatus::InProgress, 'source' => 'manual',
            'revision' => 1, 'signature_generation' => 1, 'data' => $data,
            'data_sha256' => hash('sha256', CanonicalJson::encode($data)), 'validation_errors' => [],
            'last_changed_by' => $users['dataManagerOne']->id, 'started_at' => now(),
        ]);

        return [...$users, ...compact('tenant', 'study', 'site', 'subject', 'visit', 'form', 'instance')];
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
        ]);
    }

    private function signature(CrfFormInstance $instance, User $signer, string $meaning, int $generation): void
    {
        CrfSignature::query()->create([
            'uuid' => (string) Str::uuid(), 'crf_form_instance_id' => $instance->id,
            'generation' => $generation, 'signer_id' => $signer->id, 'meaning' => $meaning,
            'statement' => 'Test signature statement', 'data_sha256' => $instance->data_sha256,
            'form_schema_sha256' => $instance->form->schema_sha256, 'signed_at' => now(),
        ]);
    }

    private function expectValidationException(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected validation exception was not thrown.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }
}
