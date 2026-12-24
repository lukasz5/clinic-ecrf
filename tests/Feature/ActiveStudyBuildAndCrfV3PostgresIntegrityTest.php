<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Models\CrfRuleExecution;
use App\Models\Study;
use App\Models\StudyBuildActivation;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ActiveStudyBuildAndCrfV3PostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL build-binding integrity test.');
        }
    }

    public function test_profile_a_build_and_v3_integrity_triggers_are_installed(): void
    {
        $names = DB::table('pg_trigger')->whereIn('tgname', [
            'study_build_activations_append_only',
            'study_build_amendment_validated',
            'protocol_amendment_builds_validated',
            'studies_active_build_validated',
            'subject_visits_build_validated',
            'crf_form_instances_build_validated',
            'crf_repeating_group_rows_protected',
            'crf_rule_executions_append_only',
        ])->where('tgenabled', '<>', 'D')->pluck('tgname')->all();

        $this->assertEqualsCanonicalizing([
            'study_build_activations_append_only',
            'study_build_amendment_validated',
            'protocol_amendment_builds_validated',
            'studies_active_build_validated',
            'subject_visits_build_validated',
            'crf_form_instances_build_validated',
            'crf_repeating_group_rows_protected',
            'crf_rule_executions_append_only',
        ], $names);
    }

    public function test_raw_sql_cannot_mutate_build_activation(): void
    {
        [$study, $user, $build] = $this->fixture();
        $activation = StudyBuildActivation::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'sequence' => 1,
            'build_manifest_sha256' => $build->manifest_sha256, 'reason' => 'Initial build',
            'activated_by' => $user->id, 'activated_at' => now(),
        ]);

        $this->expectQueryFailure(fn () => DB::table('study_build_activations')->where('id', $activation->id)
            ->update(['reason' => 'rewritten']));
    }

    public function test_raw_sql_cannot_mutate_rule_execution(): void
    {
        [$study, $user, $build, $form, $instance] = $this->fixture();
        $execution = CrfRuleExecution::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'crf_form_instance_id' => $instance->id, 'study_build_release_id' => $build->id,
            'crf_form_id' => $form->id, 'instance_revision' => 1, 'trigger' => 'save',
            'scope' => 'form', 'rule_id' => 'r1', 'status' => 'passed', 'severity' => 'error',
            'engine_version' => 'clinic-rule-engine.v1', 'input_snapshot' => ['value' => 1],
            'output_snapshot' => ['passed' => true],
            'input_sha256' => hash('sha256', CanonicalJson::encode(['value' => 1])),
            'schema_sha256' => $form->schema_sha256,
            'output_sha256' => hash('sha256', CanonicalJson::encode(['passed' => true])),
            'executed_by' => $user->id, 'executed_at' => now(),
        ]);

        $this->expectQueryFailure(fn () => DB::table('crf_rule_executions')->where('id', $execution->id)
            ->update(['status' => 'failed']));
    }

    public function test_raw_sql_cannot_delete_repeating_row(): void
    {
        [$study, $user, $build, , $instance] = $this->fixture();
        $row = $this->row($study, $user, $build, $instance);

        $this->expectQueryFailure(fn () => DB::table('crf_repeating_group_rows')->where('id', $row->id)->delete());
    }

    public function test_raw_sql_cannot_bind_a_form_outside_the_build(): void
    {
        [$study, $user, $build, , $instance] = $this->fixture();
        $outsideSchema = ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'x', 'label' => 'X', 'type' => 'number']]];
        $outside = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'OUTSIDE',
            'name' => 'Outside', 'version' => 1, 'status' => 'published',
            'schema_definition' => $outsideSchema,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($outsideSchema)),
            'created_by' => $user->id, 'published_by' => $user->id, 'published_at' => now(),
        ]);
        $this->expectQueryFailure(fn () => DB::table('crf_form_instances')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_visit_id' => $instance->subject_visit_id,
            'crf_form_id' => $outside->id, 'status' => 'not_started', 'source' => 'manual',
            'revision' => 0, 'signature_generation' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    public function test_position_constraint_serializes_duplicate_row_allocation(): void
    {
        [$study, $user, $build, , $instance] = $this->fixture();
        $this->row($study, $user, $build, $instance);
        $this->expectQueryFailure(fn () => CrfRepeatingGroupRow::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'crf_form_instance_id' => $instance->id, 'study_build_release_id' => $build->id,
            'group_path' => 'rows', 'position' => 1, 'revision' => 1, 'status' => 'active',
            'data' => ['value' => 2],
            'data_sha256' => hash('sha256', CanonicalJson::encode(['value' => 2])),
            'created_by' => $user->id, 'last_changed_by' => $user->id,
        ]));
    }

    private function row(
        Study $study,
        User $user,
        StudyBuildRelease $build,
        CrfFormInstance $instance,
    ): CrfRepeatingGroupRow {
        return CrfRepeatingGroupRow::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'crf_form_instance_id' => $instance->id, 'study_build_release_id' => $build->id,
            'group_path' => 'rows', 'position' => 1, 'revision' => 1, 'status' => 'active',
            'data' => ['value' => 1], 'data_sha256' => hash('sha256', CanonicalJson::encode(['value' => 1])),
            'created_by' => $user->id, 'last_changed_by' => $user->id,
        ]);
    }

    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'PG build tenant',
            'slug' => 'pg-build-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'PG user',
            'email' => 'pg-build-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $checker = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'PG checker',
            'email' => 'pg-build-checker-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'PG-'.Str::upper(Str::random(5)), 'protocol_number' => 'PG-P-001',
            'title' => 'PG build', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'created_by' => $user->id,
        ]);
        foreach ([[$user, StudyRole::DataManager], [$checker, StudyRole::SponsorAdmin]] as [$member, $role]) {
            StudyMembership::query()->create([
                'study_id' => $study->id, 'user_id' => $member->id, 'study_site_id' => null,
                'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
                'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
                'access_review_due_at' => now()->addMonths(6),
            ]);
        }
        $schema = [
            'version' => 'clinic-crf.v3',
            'fields' => [['path' => 'total', 'label' => 'Total', 'type' => 'number']],
            'groups' => [[
                'path' => 'rows', 'label' => 'Rows',
                'fields' => [['path' => 'value', 'label' => 'Value', 'type' => 'number']],
            ]],
        ];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'FORM',
            'name' => 'Form', 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'created_by' => $user->id, 'published_by' => $user->id, 'published_at' => now(),
        ]);
        $manifest = [
            'contract' => 'clinic-study-build.v1',
            'forms' => [[
                'uuid' => $form->uuid, 'code' => $form->code, 'version' => 1,
                'schema_sha256' => $form->schema_sha256,
            ]],
        ];
        $build = StudyBuildRelease::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'version' => 1,
            'protocol_version' => 1, 'status' => 'draft', 'manifest' => $manifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
            'generated_by' => $user->id,
        ]);
        $build->update(['status' => 'approved', 'approved_by' => $checker->id, 'approved_at' => now()]);
        $study->update(['active_study_build_release_id' => $build->id]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Site', 'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PG-SUBJECT', 'status' => 'active', 'created_by' => $user->id,
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_id' => $subject->id,
            'code' => 'V1', 'name' => 'Visit', 'sequence' => 1, 'status' => 'planned',
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => 'in_progress', 'source' => 'manual', 'revision' => 1,
        ]);

        return [$study, $user, $build, $form, $instance];
    }

    private function expectQueryFailure(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected PostgreSQL integrity rejection.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }
}
