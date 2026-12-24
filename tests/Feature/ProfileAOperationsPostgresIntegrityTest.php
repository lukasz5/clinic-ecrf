<?php

namespace Tests\Feature;

use App\Models\EligibilityAssessment;
use App\Models\Subject;
use App\Services\Clinical\SubjectEnrollmentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProfileAOperationsPostgresIntegrityTest extends ProfileAOperationsTest
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity tests require the PostgreSQL CI service.');
        }
    }

    public function test_profile_a_operation_triggers_are_installed(): void
    {
        $triggers = DB::table('pg_trigger')
            ->where('tgisinternal', false)
            ->pluck('tgname')
            ->all();

        foreach ([
            'crf_form_expectations_protected',
            'crf_form_expectation_events_append_only',
            'study_build_consent_requirements_append_only',
            'subject_consents_v2_validated',
            'crf_signatures_v2_validated',
            'study_closeout_snapshots_append_only',
            'study_closeout_approvals_append_only',
            'clinical_reconstruction_imports_append_only',
            'legacy_binding_plans_protected',
            'legacy_binding_plan_items_append_only',
        ] as $trigger) {
            $this->assertContains($trigger, $triggers);
        }
    }

    public function test_direct_sql_cannot_cross_scope_or_mutate_expectation_and_consent_ledgers(): void
    {
        [$study, $site, $subject, $investigator] = $this->fixture();
        $this->consent($subject, $investigator);
        EligibilityAssessment::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'criteria_version' => 'v1', 'eligible' => true, 'responses' => [],
            'attestation' => 'Eligible', 'assessed_by' => $investigator->id, 'assessed_at' => now(),
        ]);
        app(SubjectEnrollmentService::class)
            ->enroll($subject, $investigator, $this->request($investigator));
        $other = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUB-OTHER', 'status' => 'screened', 'screened_at' => now(),
            'created_by' => $investigator->id,
        ]);
        $expectation = DB::table('crf_form_expectations')->first();
        $event = DB::table('crf_form_expectation_events')->first();
        $requirement = DB::table('study_build_consent_requirements')->first();

        $this->assertDirectSqlRejected(fn () => DB::table('crf_form_expectations')
            ->where('id', $expectation->id)->update(['subject_id' => $other->id]));
        $this->assertDirectSqlRejected(fn () => DB::table('crf_form_expectation_events')
            ->where('id', $event->id)->update(['reason_code' => 'tampered']));
        $this->assertDirectSqlRejected(fn () => DB::table('study_build_consent_requirements')
            ->where('id', $requirement->id)->update(['required' => false]));
    }

    private function assertDirectSqlRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected PostgreSQL trigger to reject direct SQL mutation.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }
}
