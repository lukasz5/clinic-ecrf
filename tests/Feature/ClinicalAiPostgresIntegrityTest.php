<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClinicalAiPostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgresql_ai_evidence_triggers_exist(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific AI integrity test.');
        }

        $triggers = DB::table('pg_trigger')
            ->whereIn('tgname', [
                'ai_events_no_update', 'ai_event_insert_gate', 'ai_case_event_chain_complete',
                'ai_case_lifecycle', 'ai_case_insert_gate', 'ai_release_lifecycle',
                'ai_release_insert_gate',
            ])
            ->where('tgisinternal', false)
            ->pluck('tgname')
            ->all();

        $this->assertContains('ai_events_no_update', $triggers);
        $this->assertContains('ai_event_insert_gate', $triggers);
        $this->assertContains('ai_case_event_chain_complete', $triggers);
        $this->assertContains('ai_case_lifecycle', $triggers);
        $this->assertContains('ai_case_insert_gate', $triggers);
        $this->assertContains('ai_release_lifecycle', $triggers);
        $this->assertContains('ai_release_insert_gate', $triggers);
    }

    public function test_postgresql_rejects_ai_event_mutation(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific AI integrity test.');
        }

        $now = now();
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(), 'name' => 'AI PG tenant', 'slug' => 'ai-pg-'.Str::lower(Str::random(8)),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $userId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => 'AI PG user',
            'email' => Str::random(8).'@example.test', 'password' => 'hash', 'tenant_role' => 'tenant_admin',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $checkerId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => 'AI PG checker',
            'email' => Str::random(8).'@example.test', 'password' => 'hash', 'tenant_role' => 'tenant_admin',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $studyUuid = (string) Str::uuid();
        $studyId = DB::table('studies')->insertGetId([
            'uuid' => $studyUuid, 'tenant_id' => $tenantId, 'code' => 'AIPG',
            'protocol_number' => 'AIPG-'.Str::upper(Str::random(6)), 'title' => 'AI PG study',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'protocol_version' => 1,
            'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $releaseId = DB::table('ai_use_case_releases')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'study_id' => $studyId,
            'scope_key' => $studyUuid, 'use_case' => 'form_lint', 'version' => 1, 'status' => 'draft',
            'intended_purpose' => 'PostgreSQL integrity trigger fixture.', 'provider' => 'broker',
            'model' => 'model', 'model_version' => '1', 'prompt_template_sha256' => str_repeat('a', 64),
            'validation_dataset_sha256' => str_repeat('b', 64),
            'allowed_input_classifications' => json_encode(['crf_metadata']),
            'allowed_source_types' => json_encode(['crf_form']), 'policy_snapshot' => json_encode(['contract' => 'v1']),
            'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('ai_use_case_releases')->where('id', $releaseId)->update([
            'status' => 'approved', 'approved_by' => $checkerId, 'approved_at' => $now, 'updated_at' => $now,
        ]);
        $caseId = DB::table('ai_review_cases')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'study_id' => $studyId,
            'ai_use_case_release_id' => $releaseId, 'use_case' => 'form_lint', 'status' => 'queued',
            'source_type' => 'crf_form', 'source_id' => 'fixture', 'input_sha256' => str_repeat('c', 64),
            'input_classification' => 'crf_metadata', 'input_manifest' => 'encrypted-input-fixture',
            'dlp_summary' => 'encrypted-dlp-fixture', 'provider' => 'broker', 'model' => 'model@1',
            'prompt_sha256' => str_repeat('e', 64), 'lifecycle_version' => 1,
            'requested_by' => $userId, 'requested_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $eventId = DB::table('ai_review_events')->insertGetId([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $caseId, 'event_type' => 'requested',
            'actor_id' => $userId, 'payload' => json_encode([]), 'occurred_at' => $now,
            'event_hash' => str_repeat('d', 64), 'created_at' => $now,
        ]);

        $this->expectException(QueryException::class);
        DB::table('ai_review_events')->where('id', $eventId)->update(['event_type' => 'tampered']);
    }

    public function test_postgresql_rejects_terminal_insert_cross_scope_and_incomplete_event_chain(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific AI integrity test.');
        }

        $now = now();
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(), 'name' => 'AI raw SQL tenant',
            'slug' => 'ai-raw-'.Str::lower(Str::random(8)), 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $makerId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => 'AI maker',
            'email' => Str::random(8).'@example.test', 'password' => 'hash',
            'tenant_role' => 'tenant_admin', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $checkerId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => 'AI checker',
            'email' => Str::random(8).'@example.test', 'password' => 'hash',
            'tenant_role' => 'tenant_admin', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $studyUuid = (string) Str::uuid();
        $studyId = DB::table('studies')->insertGetId([
            'uuid' => $studyUuid, 'tenant_id' => $tenantId, 'code' => 'AI-RAW',
            'protocol_number' => 'AI-RAW-'.Str::upper(Str::random(6)), 'title' => 'AI raw SQL study',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'protocol_version' => 1,
            'created_by' => $makerId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherStudyId = DB::table('studies')->insertGetId([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => 'AI-OTHER',
            'protocol_number' => 'AI-OTHER-'.Str::upper(Str::random(6)), 'title' => 'AI other study',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'protocol_version' => 1,
            'created_by' => $makerId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $release = [
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'study_id' => $studyId,
            'scope_key' => $studyUuid, 'use_case' => 'form_lint', 'version' => 1, 'status' => 'draft',
            'intended_purpose' => 'Raw SQL integrity fixture.', 'provider' => 'broker',
            'model' => 'model', 'model_version' => '1',
            'prompt_template_sha256' => str_repeat('a', 64),
            'validation_dataset_sha256' => str_repeat('b', 64),
            'allowed_input_classifications' => json_encode(['crf_metadata']),
            'allowed_source_types' => json_encode(['crf_form']),
            'policy_snapshot' => json_encode(['contract' => 'clinic-ai-policy.v1']),
            'created_by' => $makerId, 'created_at' => $now, 'updated_at' => $now,
        ];

        $this->assertQueryRejected(function () use ($release, $checkerId, $now): void {
            DB::table('ai_use_case_releases')->insert(array_replace($release, [
                'status' => 'approved', 'approved_by' => $checkerId, 'approved_at' => $now,
            ]));
        });

        $releaseId = DB::table('ai_use_case_releases')->insertGetId($release);
        DB::table('ai_use_case_releases')->where('id', $releaseId)->update([
            'status' => 'approved', 'approved_by' => $checkerId, 'approved_at' => $now,
            'updated_at' => $now,
        ]);
        $case = [
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'study_id' => $studyId,
            'ai_use_case_release_id' => $releaseId, 'use_case' => 'form_lint', 'status' => 'queued',
            'source_type' => 'crf_form', 'source_id' => 'opaque', 'input_sha256' => str_repeat('c', 64),
            'input_classification' => 'crf_metadata', 'input_manifest' => 'encrypted-input',
            'dlp_summary' => 'encrypted-dlp', 'provider' => 'broker', 'model' => 'model@1',
            'prompt_sha256' => str_repeat('d', 64), 'lifecycle_version' => 1,
            'requested_by' => $makerId, 'requested_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ];
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->insert(
            array_replace($case, ['study_id' => $otherStudyId]),
        ));
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->insert(
            array_replace($case, [
                'status' => 'approved', 'decision' => 'approved', 'decision_reason' => 'bypass',
                'decision_sha256' => str_repeat('e', 64), 'reviewed_by' => $checkerId,
                'reviewed_at' => $now, 'output_sha256' => str_repeat('f', 64),
                'findings' => 'forged', 'generated_at' => $now,
            ]),
        ));
        $this->assertQueryRejected(function () use ($case): void {
            DB::table('ai_review_cases')->insert($case);
            DB::statement('SET CONSTRAINTS ai_case_event_chain_complete IMMEDIATE');
        });
        DB::statement('SET CONSTRAINTS ai_case_event_chain_complete DEFERRED');

        $caseId = DB::table('ai_review_cases')->insertGetId($case);
        DB::table('ai_review_events')->insert([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $caseId,
            'event_type' => 'requested', 'actor_id' => $makerId, 'payload' => json_encode([]),
            'occurred_at' => $now, 'previous_hash' => null, 'event_hash' => str_repeat('1', 64),
            'created_at' => $now,
        ]);
        $this->assertQueryRejected(fn () => DB::table('ai_review_events')->insert([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $caseId,
            'event_type' => 'requested', 'actor_id' => $makerId, 'payload' => json_encode([]),
            'occurred_at' => $now, 'previous_hash' => str_repeat('0', 64),
            'event_hash' => str_repeat('2', 64), 'created_at' => $now,
        ]));
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->where('id', $caseId)->delete());
    }

    private function assertQueryRejected(callable $operation): void
    {
        DB::statement('SAVEPOINT ai_integrity_guard');
        try {
            $operation();
        } catch (QueryException) {
            DB::statement('ROLLBACK TO SAVEPOINT ai_integrity_guard');
            DB::statement('RELEASE SAVEPOINT ai_integrity_guard');
            $this->addToAssertionCount(1);

            return;
        }
        DB::statement('ROLLBACK TO SAVEPOINT ai_integrity_guard');
        DB::statement('RELEASE SAVEPOINT ai_integrity_guard');
        $this->fail('Expected PostgreSQL to reject the raw AI evidence mutation.');
    }
}
