<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\CrfRuleExecution;
use App\Models\Study;
use App\Models\StudyBuildActivation;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitTemplate;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ProtocolAmendmentService;
use App\Services\Clinical\StudyBuildReleaseService;
use App\Services\Crf\CrfRecordSnapshotService;
use App\Services\Crf\CrfRepeatingGroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class ActiveStudyBuildAndCrfV3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_active_build_is_required_and_amendment_promotes_only_its_approved_target(): void
    {
        [$study, $maker, $checker] = $this->studyDefinition();
        $this->expectValidation(fn () => app(ActiveStudyBuildGate::class)->assertActive($study), 'study_build');

        $request = $this->request($maker);
        $service = app(StudyBuildReleaseService::class);
        $initial = $service->generate($study, $maker, $request);
        $service->approve($initial, $checker, 'secret-pass', $this->request($checker));
        $study->refresh();
        $this->assertSame($initial->id, $study->active_study_build_release_id);
        $this->assertNotEmpty($initial->fresh()->manifest['forms'][0]['uuid']);
        $this->assertCount(1, StudyBuildActivation::all());

        $study->update(['status' => 'active', 'released_at' => now(), 'released_by' => $checker->id]);
        $amendment = app(ProtocolAmendmentService::class)->create($study, [
            'to_version' => 2,
            'title' => 'Protocol amendment 2',
            'summary' => 'Controlled metadata change',
            'proposed_snapshot' => [
                'protocol_number' => $study->protocol_number,
                'protocol_version' => 2,
                'title' => 'Study protocol version 2',
                'phase' => $study->phase,
                'therapeutic_area' => $study->therapeutic_area,
                'settings' => ['design' => 'adaptive'],
            ],
            'impact_analysis' => ['data' => 'New build required'],
            'risk_level' => 'medium',
            'requires_reconsent' => false,
        ], $maker, $request);
        $this->assertSame($initial->id, $amendment->base_study_build_release_id);
        $amendments = app(ProtocolAmendmentService::class);
        $amendments->transition($amendment, 'test', $maker, 'Test evidence accepted', $request);
        $amendments->transition($amendment->fresh(), 'uat', $checker, 'UAT accepted', $this->request($checker));
        $this->expectValidation(
            fn () => $amendments->transition($amendment->fresh(), 'production', $checker, 'Production promotion', $this->request($checker), 'secret-pass'),
            'study_build',
        );

        $target = $service->generate($study->fresh(), $maker, $request, $amendment->fresh());
        $service->approve($target, $checker, 'secret-pass', $this->request($checker));
        $amendments->transition($amendment->fresh(), 'production', $checker, 'Production promotion', $this->request($checker), 'secret-pass');

        $study->refresh();
        $this->assertSame(2, $study->protocol_version);
        $this->assertSame($target->id, $study->active_study_build_release_id);
        $this->assertSame('superseded', $initial->fresh()->status);
        $this->assertSame('approved', $target->fresh()->status);
        $this->assertCount(2, StudyBuildActivation::all());
    }

    public function test_v3_rows_have_stable_identity_tombstones_aggregate_hash_and_immutable_rule_ledger(): void
    {
        [$study, $maker, $checker, $targetForm, $baselineForm, $visitTemplate, $document] = $this->studyDefinition(true);
        $builds = app(StudyBuildReleaseService::class);
        $build = $builds->generate($study, $maker, $this->request($maker));
        $builds->approve($build, $checker, 'secret-pass', $this->request($checker));
        $study->update(['status' => 'active', 'released_at' => now(), 'released_by' => $checker->id]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL-01',
            'name' => 'Site', 'country_code' => 'PL', 'timezone' => 'Europe/Warsaw',
            'status' => 'active', 'activated_at' => now(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUB-001', 'status' => 'active', 'screened_at' => now()->subDay(),
            'enrolled_at' => now()->subHours(20), 'created_by' => $maker->id,
        ]);
        $consentGate = app(ActiveConsentGate::class);
        $requirement = $consentGate->currentRequirement($subject, 'main_icf', 'pl');
        $evidence = $consentGate->decisionEvidence($subject, $requirement, 'given', 'paper', now()->subHour(), null);
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'consent_document_id' => $document->id, 'consent_type' => 'main_icf',
            'document_version' => $requirement->document_version, 'document_sha256' => $document->document_sha256,
            'status' => 'given', 'method' => 'paper', 'decision_at' => now()->subHour(),
            'effective_at' => now()->subHour(), 'recorded_by' => $maker->id,
            'study_build_release_id' => $requirement->study_build_release_id,
            'study_build_consent_requirement_id' => $requirement->id,
            'study_site_id' => $site->id, 'country_code' => 'PL', 'language_code' => 'pl',
            'decision_evidence' => $evidence, 'decision_evidence_sha256' => hash('sha256', CanonicalJson::encode($evidence)),
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_id' => $subject->id,
            'visit_template_id' => $visitTemplate->id, 'code' => 'V1', 'name' => 'Visit 1',
            'sequence' => 1, 'visit_type' => 'scheduled', 'status' => 'in_progress',
        ]);
        $baseline = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $baselineForm->id, 'status' => 'in_progress', 'source' => 'manual',
            'revision' => 1, 'data' => ['expected_total' => 3],
            'data_sha256' => hash('sha256', CanonicalJson::encode(['expected_total' => 3])),
            'last_changed_by' => $maker->id, 'started_at' => now(),
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $targetForm->id, 'status' => 'not_started', 'source' => 'manual',
            'data' => ['reported_total' => 3],
        ]);

        $rows = app(CrfRepeatingGroupService::class);
        $row = $rows->create($instance, 'doses', ['amount' => 3], 0, null, $maker, $this->request($maker));
        $instance->refresh();
        $this->assertSame(1, $row->revision);
        $this->assertSame(1, $row->position);
        $this->assertSame(3, $instance->data['calculated_total']);
        $this->assertSame([], $instance->validation_errors);
        $this->assertTrue(CrfRuleExecution::query()->where('scope', 'cross_form')->where('status', 'passed')->exists());

        $uuid = $row->uuid;
        $row = $rows->update($row, ['amount' => 4], 1, 1, 'Corrected source dose', $maker, $this->request($maker));
        $instance->refresh();
        $this->assertSame($uuid, $row->uuid);
        $this->assertSame(2, $row->revision);
        $this->assertArrayHasKey('calculated_total', $instance->validation_errors);
        $this->expectValidation(
            fn () => $rows->update($row, ['amount' => 5], 1, 2, 'Stale correction', $maker, $this->request($maker)),
            'expected_row_revision',
        );

        $row = $rows->tombstone($row->fresh(), 2, 2, 'Source row entered in error', $maker, $this->request($maker));
        $instance->refresh();
        $this->assertSame($uuid, $row->uuid);
        $this->assertSame('tombstoned', $row->status);
        $this->assertSame(3, $row->revision);
        $this->assertArrayHasKey('doses', $instance->validation_errors);
        $this->assertSame(app(CrfRecordSnapshotService::class)->hash($instance), $instance->data_sha256);

        $execution = CrfRuleExecution::query()->firstOrFail();
        $this->assertSame(hash('sha256', CanonicalJson::encode($execution->input_snapshot)), $execution->input_sha256);
        $this->assertSame(hash('sha256', CanonicalJson::encode($execution->output_snapshot)), $execution->output_sha256);
        try {
            $execution->update(['status' => 'failed']);
            $this->fail('Expected immutable execution ledger.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        $this->assertSame(1, $baseline->revision);
    }

    private function studyDefinition(bool $fullV3 = false): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Build tenant',
            'slug' => 'build-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $maker = $this->user($tenant, 'maker-'.Str::random(6).'@example.test');
        $checker = $this->user($tenant, 'checker-'.Str::random(6).'@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'BUILD-'.Str::upper(Str::random(5)), 'protocol_number' => 'PROT-001',
            'title' => 'Controlled build', 'phase' => 'III', 'therapeutic_area' => 'Cardiology',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'protocol_version' => 1,
            'settings' => ['design' => 'parallel'], 'created_by' => $maker->id,
        ]);
        foreach ([[$maker, StudyRole::SponsorAdmin], [$checker, StudyRole::DataManager]] as [$manager, $role]) {
            StudyMembership::query()->create([
                'study_id' => $study->id,
                'user_id' => $manager->id,
                'study_site_id' => null,
                'role' => $role,
                'is_active' => true,
                'training_confirmed_at' => now()->subDay(),
                'training_expires_at' => now()->addYear(),
                'last_access_reviewed_at' => now()->subDay(),
                'access_review_due_at' => now()->addMonths(6),
            ]);
        }
        $targetSchema = $fullV3 ? $this->v3Schema() : [
            'version' => 'clinic-crf.v1',
            'fields' => [['path' => 'value', 'label' => 'Value', 'type' => 'number']],
        ];
        $target = $this->form($study, $maker, 'DOSING', $targetSchema);
        $baseline = $fullV3 ? $this->form($study, $maker, 'BASELINE', [
            'version' => 'clinic-crf.v1',
            'fields' => [['path' => 'expected_total', 'label' => 'Expected total', 'type' => 'number']],
        ]) : null;
        $template = VisitTemplate::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'V1',
            'name' => 'Visit 1', 'sequence' => 1, 'required' => true, 'repeating' => false,
            'active' => true, 'created_by' => $maker->id,
        ]);
        $template->forms()->attach($target->id, ['required' => true, 'display_order' => 1]);
        if ($baseline) {
            $template->forms()->attach($baseline->id, ['required' => true, 'display_order' => 2]);
        }
        $document = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'consent_type' => 'main_icf',
            'version' => 1, 'title' => 'Main ICF', 'document_sha256' => str_repeat('a', 64),
            'status' => 'approved', 'requires_reconsent' => false, 'effective_from' => now()->subDay(),
            'created_by' => $maker->id, 'approved_by' => $checker->id, 'approved_at' => now()->subDay(),
        ]);

        return $fullV3
            ? [$study, $maker, $checker, $target, $baseline, $template, $document]
            : [$study, $maker, $checker];
    }

    private function v3Schema(): array
    {
        return [
            'version' => 'clinic-crf.v3',
            'fields' => [
                ['path' => 'reported_total', 'label' => 'Reported total', 'type' => 'number'],
                ['path' => 'calculated_total', 'label' => 'Calculated total', 'type' => 'number', 'source' => 'derived'],
            ],
            'groups' => [[
                'path' => 'doses', 'label' => 'Doses', 'min_rows' => 1, 'max_rows' => 10,
                'fields' => [['path' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true, 'min' => 0]],
            ]],
            'calculations' => [[
                'id' => 'sum-doses', 'target' => 'calculated_total',
                'expression' => ['group' => 'doses', 'aggregate' => 'sum', 'field' => 'amount'],
            ]],
            'cross_form_rules' => [[
                'id' => 'reported-baseline', 'path' => 'calculated_total',
                'message' => 'Reported total differs from baseline.', 'source_form_code' => 'BASELINE',
                'source_field' => 'expected_total', 'operator' => 'eq', 'severity' => 'error',
            ]],
        ];
    }

    private function form(Study $study, User $actor, string $code, array $schema): CrfForm
    {
        return CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => $code,
            'name' => $code, 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'created_by' => $actor->id, 'published_by' => $actor->id, 'published_at' => now(),
        ]);
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => 'secret-pass', 'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active',
        ]);
    }

    private function request(User $user): Request
    {
        $request = Request::create('/test', 'POST', ['reason' => 'Controlled test operation']);
        $request->setUserResolver(fn (): User => $user);

        return $request;
    }

    private function expectValidation(callable $operation, string $key): void
    {
        try {
            $operation();
            $this->fail('Expected validation error for '.$key.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }
}
