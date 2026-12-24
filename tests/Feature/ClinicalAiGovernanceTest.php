<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Jobs\RunClinicalAiDraft;
use App\Models\AiReviewCase;
use App\Models\AiReviewEvent;
use App\Models\AiUseCaseRelease;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\ClinicalAiAssistanceService;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class ClinicalAiGovernanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set([
            'clinic.ai.enabled' => true,
            'clinic.ai.broker_provider' => 'strefaankiet-ai-broker',
            'clinic.ai.broker_url' => 'http://ai-broker.test',
            'clinic.ai.broker_shared_secret' => 'test-broker-secret-with-sufficient-entropy',
            'clinic.ai.approved_broker_hosts' => ['ai-broker.test'],
            'clinic.ai.data_region' => 'eu',
            'clinic.ai.retention_mode' => 'zero_retention',
        ]);
    }

    public function test_governed_ai_release_signed_broker_draft_and_independent_review_are_end_to_end(): void
    {
        [$tenant, $study] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::DataManager, 'ai-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'ai-checker@example.test');
        Queue::fake();

        $releasePayload = [
            'use_case' => 'form_lint',
            'intended_purpose' => 'Draft-only metadata linting for an independently reviewed CRF definition.',
            'provider' => 'strefaankiet-ai-broker',
            'model' => 'approved-model',
            'model_version' => '2026-07-13',
            'prompt_template_sha256' => str_repeat('a', 64),
            'validation_dataset_sha256' => str_repeat('b', 64),
            'allowed_input_classifications' => ['crf_metadata'],
            'allowed_source_types' => ['crf_form'],
        ];
        $this->actingAs($maker)->postJson("/clinical-ai/studies/{$study->id}/releases", $releasePayload)
            ->assertCreated()->assertJsonPath('status', 'draft');
        $release = AiUseCaseRelease::query()->sole();
        $this->actingAs($maker)->postJson("/clinical-ai/releases/{$release->id}/approve", ['password' => 'secret-pass'])
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/clinical-ai/releases/{$release->id}/approve", ['password' => 'secret-pass'])
            ->assertOk()->assertJsonPath('status', 'approved');

        $input = ['form_code' => 'VITALS', 'schema_version' => 'clinic-crf.v3', 'field_count' => 12];
        $this->actingAs($maker)->postJson("/clinical-ai/studies/{$study->id}/drafts", [
            'use_case' => 'form_lint', 'source_type' => 'crf_form', 'source_id' => 'FORM-UUID-OPAQUE',
            'input_classification' => 'crf_metadata', 'input_payload' => $input,
            'contains_direct_identifiers' => false,
        ])->assertAccepted()
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('autonomous_mutation', false);
        $case = AiReviewCase::query()->sole();
        Queue::assertPushed(RunClinicalAiDraft::class, fn (RunClinicalAiDraft $job): bool => $job->caseId === $case->id);
        $this->assertSame(hash('sha256', CanonicalJson::encode($input)), $case->input_sha256);
        $this->assertStringNotContainsString('VITALS', (string) DB::table('ai_review_cases')->where('id', $case->id)->value('input_manifest'));

        $brokerPayload = [
            'contract' => 'clinic-ai-broker.v1', 'case_uuid' => $case->uuid,
            'findings' => [['code' => 'FIELD_LABEL_AMBIGUOUS', 'path' => 'pulse', 'recommendation' => 'Clarify unit.']],
            'confidence' => 0.87, 'abstained' => false, 'provider_request_id' => 'req-secret-123',
            'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
        ];
        $raw = CanonicalJson::encode($brokerPayload);
        $signature = base64_encode(hash_hmac('sha256', $raw, (string) config('clinic.ai.broker_shared_secret'), true));
        Http::fake(['ai-broker.test/*' => Http::response($raw, 200, [
            'Content-Type' => 'application/json', 'X-Clinic-AI-Signature' => $signature,
        ])]);

        app(ClinicalAiAssistanceService::class)->generate($case);
        $case->refresh();
        $this->assertSame('pending_review', $case->status);
        $this->assertSame(hash('sha256', CanonicalJson::encode($brokerPayload['findings'])), $case->output_sha256);
        $this->assertSame(3, $case->events()->count());
        $this->assertNotSame('req-secret-123', $case->provider_request_sha256);

        $this->actingAs($maker)->postJson("/clinical-ai/cases/{$case->id}/review", [
            'decision' => 'approved', 'reason' => 'Maker must not approve the generated draft.',
        ])->assertUnprocessable()->assertJsonValidationErrors('review');
        $this->actingAs($checker)->postJson("/clinical-ai/cases/{$case->id}/review", [
            'decision' => 'approved', 'reason' => 'Reviewed against the approved form specification.',
        ])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('autonomous_mutation', false);
        $this->assertSame(4, $case->events()->count());
        $this->actingAs($checker)->get("/clinical-ai/studies/{$study->id}")
            ->assertOk()->assertSee('AI tworzy draft, człowiek podejmuje decyzję')
            ->assertSee('form_lint')->assertSee('approved');
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);

        $event = AiReviewEvent::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $event->update(['event_type' => 'tampered']);
    }

    public function test_dlp_and_kill_switch_fail_closed(): void
    {
        [$tenant, $study] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::DataManager, 'ai-dlp-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'ai-dlp-checker@example.test');
        $release = app(ClinicalAiAssistanceService::class)->createRelease($study, $maker, [
            'use_case' => 'form_lint',
            'intended_purpose' => 'Controlled metadata-only form linting with independent review.',
            'provider' => 'strefaankiet-ai-broker', 'model' => 'approved-model', 'model_version' => '1',
            'prompt_template_sha256' => str_repeat('c', 64),
            'validation_dataset_sha256' => str_repeat('d', 64),
            'allowed_input_classifications' => ['crf_metadata'], 'allowed_source_types' => ['crf_form'],
        ]);
        app(ClinicalAiAssistanceService::class)->approveRelease($release, $checker, 'secret-pass');

        $this->actingAs($maker)->postJson("/clinical-ai/studies/{$study->id}/drafts", [
            'use_case' => 'form_lint', 'source_type' => 'crf_form', 'source_id' => 'unsafe',
            'input_classification' => 'crf_metadata',
            'input_payload' => ['email' => 'participant@example.test', 'field_count' => 2],
            'contains_direct_identifiers' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('input_payload');
        $this->assertDatabaseCount('ai_review_cases', 0);

        $this->actingAs($maker)->postJson("/clinical-ai/studies/{$study->id}/drafts", [
            'use_case' => 'form_lint', 'source_type' => 'crf_form', 'source_id' => 'unsafe-narrative',
            'input_classification' => 'crf_metadata',
            'input_payload' => ['narrative' => 'Arbitrary untyped content cannot enter the AI boundary.'],
            'contains_direct_identifiers' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('input_payload');
        $this->assertDatabaseCount('ai_review_cases', 0);

        app(ClinicalAiAssistanceService::class)->suspendRelease(
            $release->fresh(), $checker, 'Emergency kill switch after a monitored model quality signal.',
        );
        $this->actingAs($maker)->postJson("/clinical-ai/studies/{$study->id}/drafts", [
            'use_case' => 'form_lint', 'source_type' => 'crf_form', 'source_id' => 'safe',
            'input_classification' => 'crf_metadata', 'input_payload' => ['field_count' => 2],
            'contains_direct_identifiers' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('release');
    }

    public function test_release_kill_switch_wins_a_race_with_an_in_flight_broker_response(): void
    {
        [$tenant, $study] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::DataManager, 'ai-race-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'ai-race-checker@example.test');
        Queue::fake();
        $service = app(ClinicalAiAssistanceService::class);
        $release = $service->createRelease($study, $maker, [
            'use_case' => 'form_lint',
            'intended_purpose' => 'Race-safe controlled metadata linting with independent review.',
            'provider' => 'strefaankiet-ai-broker', 'model' => 'approved-model', 'model_version' => '1',
            'prompt_template_sha256' => str_repeat('e', 64),
            'validation_dataset_sha256' => str_repeat('f', 64),
            'allowed_input_classifications' => ['crf_metadata'], 'allowed_source_types' => ['crf_form'],
        ]);
        $release = $service->approveRelease($release, $checker, 'secret-pass');
        $case = $service->requestDraft($study, $maker, [
            'use_case' => 'form_lint', 'source_type' => 'crf_form', 'source_id' => 'race-source',
            'input_classification' => 'crf_metadata',
            'input_payload' => ['form_code' => 'RACE', 'schema_version' => 'clinic-crf.v3', 'field_count' => 1],
            'contains_direct_identifiers' => false,
        ]);
        $brokerPayload = [
            'contract' => 'clinic-ai-broker.v1', 'case_uuid' => $case->uuid,
            'findings' => [['code' => 'SAFE_DRAFT', 'path' => 'field', 'recommendation' => 'Review.']],
            'confidence' => 0.8, 'abstained' => false,
        ];
        $raw = CanonicalJson::encode($brokerPayload);
        $signature = base64_encode(hash_hmac('sha256', $raw, (string) config('clinic.ai.broker_shared_secret'), true));
        Http::fake(function () use ($service, $release, $checker, $raw, $signature) {
            $service->suspendRelease(
                $release->fresh(),
                $checker,
                'Concurrent quality signal suspended the release before persistence.',
            );

            return Http::response($raw, 200, [
                'Content-Type' => 'application/json', 'X-Clinic-AI-Signature' => $signature,
            ]);
        });

        try {
            $service->generate($case);
            $this->fail('Expected the release kill switch to reject the in-flight broker result.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('kill switch changed', $exception->getMessage());
        }
        $this->assertSame('suspended', $release->fresh()->status);
        $this->assertSame('failed', $case->fresh()->status);
        $this->assertSame(3, $case->events()->count());
        $this->assertNull($case->fresh()->output_sha256);
    }

    public function test_sqlite_rejects_raw_ai_scope_state_and_evidence_bypasses(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite-specific AI integrity test.');
        }

        [$tenant, $study] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::DataManager, 'ai-sqlite-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'ai-sqlite-checker@example.test');
        $otherTenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Other AI tenant',
            'slug' => 'other-ai-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $outsider = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $otherTenant->id, 'name' => 'Outsider',
            'email' => 'ai-outsider-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
        $release = app(ClinicalAiAssistanceService::class)->createRelease($study, $maker, [
            'use_case' => 'form_lint', 'intended_purpose' => 'Raw SQL state and scope integrity fixture.',
            'provider' => 'strefaankiet-ai-broker', 'model' => 'approved-model', 'model_version' => '1',
            'prompt_template_sha256' => str_repeat('a', 64),
            'validation_dataset_sha256' => str_repeat('b', 64),
            'allowed_input_classifications' => ['crf_metadata'], 'allowed_source_types' => ['crf_form'],
        ]);
        $release = app(ClinicalAiAssistanceService::class)->approveRelease($release, $checker, 'secret-pass');
        $now = now();
        $case = [
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'ai_use_case_release_id' => $release->id, 'use_case' => 'form_lint', 'status' => 'queued',
            'source_type' => 'crf_form', 'source_id' => 'opaque', 'input_sha256' => str_repeat('c', 64),
            'input_classification' => 'crf_metadata', 'input_manifest' => 'encrypted-input',
            'dlp_summary' => 'encrypted-dlp', 'risk_level' => 'advisory',
            'provider' => 'strefaankiet-ai-broker', 'model' => 'approved-model@1',
            'prompt_sha256' => str_repeat('d', 64), 'abstained' => false, 'lifecycle_version' => 1,
            'requested_by' => $maker->id, 'requested_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ];

        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->insert(
            array_replace($case, ['requested_by' => $outsider->id]),
        ));
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->insert(
            array_replace($case, ['output_sha256' => str_repeat('e', 64), 'findings' => 'forged']),
        ));

        $caseId = DB::table('ai_review_cases')->insertGetId($case);
        DB::table('ai_review_events')->insert([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $caseId, 'event_type' => 'requested',
            'actor_id' => $maker->id, 'payload' => json_encode([]), 'occurred_at' => $now,
            'previous_hash' => null, 'event_hash' => str_repeat('1', 64), 'created_at' => $now,
        ]);
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->where('id', $caseId)->update([
            'status' => 'processing', 'output_sha256' => str_repeat('e', 64),
            'findings' => 'forged', 'lifecycle_version' => 2, 'updated_at' => $now,
        ]));
        DB::table('ai_review_cases')->where('id', $caseId)->update([
            'status' => 'processing', 'lifecycle_version' => 2, 'updated_at' => $now,
        ]);
        $this->assertQueryRejected(fn () => DB::table('ai_review_events')->insert([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $caseId,
            'event_type' => 'processing_started', 'actor_id' => $checker->id,
            'payload' => json_encode([]), 'occurred_at' => $now,
            'previous_hash' => str_repeat('1', 64), 'event_hash' => str_repeat('2', 64),
            'created_at' => $now,
        ]));
        $this->assertQueryRejected(fn () => DB::table('ai_review_cases')->where('id', $caseId)->delete());
    }

    private function assertQueryRejected(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the database to reject the raw AI evidence mutation.');
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'AI tenant',
            'slug' => 'ai-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => 'owner-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'AI-'.Str::upper(Str::random(5)), 'protocol_number' => 'AI-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Governed AI study', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'created_by' => $owner->id,
        ]);

        return [$tenant, $study];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $email): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $role->value,
            'email' => $email, 'password' => 'secret-pass', 'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'role' => $role,
            'is_active' => true, 'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now(), 'access_review_due_at' => now()->addMonths(3),
        ]);

        return $user;
    }
}
