<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\SubjectProcessingPurpose;
use App\Enums\TenantRole;
use App\Models\ProtocolDeviation;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\ClinicalAiAssistanceService;
use App\Services\Clinical\MedicalCodingService;
use App\Services\Clinical\OperationalGate;
use App\Services\DataManagement\ClinicalExportService;
use App\Services\Privacy\PrivacyPolicyService;
use App\Services\Privacy\PrivacyProcessingGuard;
use App\Services\Privacy\PrivacyRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SubjectProcessingRestrictionIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_restriction_blocks_research_review_ai_and_exports_but_not_safety_consent_or_rights(): void
    {
        [$tenant, $study, $subject, $maker, $checker] = $this->domain();
        config()->set([
            'clinic.ai.enabled' => true,
            'clinic.ai.broker_provider' => 'strefaankiet-ai-broker',
            'clinic.ai.broker_url' => 'http://ai-broker.test',
            'clinic.ai.broker_shared_secret' => 'test-broker-secret-with-sufficient-entropy',
            'clinic.ai.approved_broker_hosts' => ['ai-broker.test'],
            'clinic.ai.data_region' => 'eu',
            'clinic.ai.retention_mode' => 'zero_retention',
        ]);
        Queue::fake();

        $policies = app(PrivacyPolicyService::class);
        $policy = $policies->create($study, $this->policyDefinition(), $maker);
        $policies->approve($policy, $checker, 'secret-pass', CarbonImmutable::now('UTC'));

        $ai = app(ClinicalAiAssistanceService::class);
        $release = $ai->createRelease($study, $maker, [
            'use_case' => 'anomaly_triage',
            'intended_purpose' => 'Advisory triage of aggregate monitoring metrics.',
            'provider' => 'strefaankiet-ai-broker',
            'model' => 'approved-model',
            'model_version' => '1',
            'prompt_template_sha256' => str_repeat('a', 64),
            'validation_dataset_sha256' => str_repeat('b', 64),
            'allowed_input_classifications' => ['aggregate_metrics'],
            'allowed_source_types' => ['study_metrics'],
        ]);
        $ai->approveRelease($release, $checker, 'secret-pass');
        $case = $ai->requestDraft($study, $maker, $this->aiRequest('before-restriction'));

        $safetyEvent = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'event_number' => 'AE-001',
            'type' => 'ae',
            'term' => 'Severe headache after administration',
            'narrative' => 'Source safety note',
            'severity' => 'severe',
            'serious' => false,
            'onset_at' => now()->subHour(),
            'status' => 'open',
            'reported_by' => $maker->id,
        ]);
        $deviation = ProtocolDeviation::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $subject->study_site_id,
            'subject_id' => $subject->id,
            'deviation_number' => 'DEV-001',
            'category' => 'protocol_procedure',
            'title' => 'Procedure outside protocol window',
            'description' => 'Visit procedure occurred outside the protocol window.',
            'priority' => 'high',
            'status' => 'open',
            'detected_at' => now()->subHour(),
            'reported_by' => $maker->id,
        ]);
        $coding = app(MedicalCodingService::class);
        $terminology = $coding->importRelease($study, $maker, [
            'standard' => 'meddra',
            'version' => '29.0',
            'language' => 'en',
            'publisher' => 'Licensed terminology provider',
            'source_uri' => 'https://terminology.example.test/releases/29.0',
            'content_sha256' => str_repeat('e', 64),
            'license_evidence_reference' => 'LICENSE-CONTRACT-2026-0042',
        ]);
        $terminology = $coding->approveRelease($terminology, $checker, 'secret-pass');

        $requests = app(PrivacyRequestService::class);
        $privacyRequest = $requests->intake([
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_request_id' => 'restriction:'.Str::lower(Str::random(12)),
            'tenant_uuid' => $tenant->uuid,
            'study_uuid' => $study->uuid,
            'scope_type' => 'subject',
            'subject_uuid' => $subject->uuid,
            'user_uuid' => null,
            'request_type' => 'restriction',
            'purpose_code' => 'privacy_rights',
            'identity_assertion_sha256' => str_repeat('c', 64),
            'requested_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ], 'privacy-host');
        $requests->act($privacyRequest, 'restrict', [
            'reason_code' => 'accuracy_contested',
            'evidence_sha256' => str_repeat('d', 64),
        ], $checker, 'privacy-host');
        $this->assertTrue($subject->hasActiveProcessingRestriction());

        $guard = app(PrivacyProcessingGuard::class);
        $guard->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::StorageOnly);
        $guard->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::PrivacyRights);
        $guard->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::ConsentManagement);
        $guard->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::SafetyLegalObligation);

        $operational = app(OperationalGate::class);
        $this->expectPrivacyRestriction(fn () => $operational->assertReviewAllowed($subject));
        $operational->assertSafetyAllowed($subject);
        $operational->assertConsentAllowed($subject);

        $safetyCoding = $coding->propose($study, $terminology, $maker, [
            'source_type' => 'safety_event',
            'source_id' => $safetyEvent->id,
            'source_field' => 'term',
            'code' => '10019211',
            'preferred_term' => 'Headache',
            'code_metadata' => ['lookup_evidence_sha256' => str_repeat('f', 64)],
            'rationale' => 'Mandatory safety terminology reconciliation.',
        ]);
        $this->assertSame('proposed', $safetyCoding->status);
        $this->assertSame(
            'approved',
            $coding->review($safetyCoding, $checker, 'approved', 'secret-pass')->status,
        );
        $this->expectPrivacyRestriction(fn () => $coding->propose($study, $terminology, $maker, [
            'source_type' => 'protocol_deviation',
            'source_id' => $deviation->id,
            'source_field' => 'description',
            'code' => 'DEV-WINDOW',
            'preferred_term' => 'Protocol window deviation',
            'code_metadata' => ['lookup_evidence_sha256' => str_repeat('1', 64)],
            'rationale' => 'Ordinary research coding must stop under restriction.',
        ]));

        $exports = app(ClinicalExportService::class);
        $request = Request::create('/test', 'POST');
        $this->expectPrivacyRestriction(fn () => $exports->requestCertifiedCopy($subject, $maker, $request));
        $this->expectPrivacyRestriction(fn () => $exports->requestStudy($study, $maker, $request));

        $this->expectPrivacyRestriction(fn () => $ai->requestDraft($study, $maker, $this->aiRequest('after-restriction')));

        Http::fake();
        $this->expectPrivacyRestriction(fn () => $ai->generate($case->fresh()));
        Http::assertNothingSent();
        $this->assertSame('failed', $case->fresh()->status);
    }

    /** @return array{Tenant,Study,Subject,User,User} */
    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Restriction tenant',
            'slug' => 'restriction-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Owner',
            'email' => 'owner-'.Str::random(8).'@example.test',
            'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'REST-'.Str::upper(Str::random(5)),
            'protocol_number' => 'REST-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Processing restriction study',
            'sponsor_name' => 'Sponsor',
            'status' => 'active',
            'protocol_version' => 1,
            'released_at' => now(),
            'released_by' => $owner->id,
            'created_by' => $owner->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'SITE-1',
            'name' => 'Restriction Site',
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
            'activated_at' => now(),
            'activated_by' => $owner->id,
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => 'SUBJ-'.Str::upper(Str::random(8)),
            'status' => 'active',
            'created_by' => $owner->id,
        ]);
        $maker = $this->member($tenant, $study, StudyRole::DataManager);
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin);

        return [$tenant, $study, $subject, $maker, $checker];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => $role->value,
            'email' => $role->value.'-'.Str::random(8).'@example.test',
            'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
            'training_confirmed_at' => now()->subDay(),
            'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now()->subDay(),
            'access_review_due_at' => now()->addMonths(3),
        ]);

        return $user;
    }

    private function policyDefinition(): array
    {
        return ['processing_rules' => [
            [
                'purpose_code' => 'clinical_research',
                'article_6_basis' => 'public_task',
                'article_9_condition' => 'research_statistics',
                'record_classes' => ['clinical_export', 'clinical_source_data'],
                'recipients' => ['sponsor_authorized'],
                'transfers' => [],
            ],
            [
                'purpose_code' => 'privacy_rights',
                'article_6_basis' => 'legal_obligation',
                'article_9_condition' => 'legal_claims',
                'record_classes' => ['data_subject_rights'],
                'recipients' => ['data_subject_or_authorized_controller'],
                'transfers' => [],
            ],
        ]];
    }

    /** @return array<string, mixed> */
    private function aiRequest(string $sourceId): array
    {
        return [
            'use_case' => 'anomaly_triage',
            'source_type' => 'study_metrics',
            'source_id' => $sourceId,
            'input_classification' => 'aggregate_metrics',
            'input_payload' => [
                'scope' => 'study',
                'metrics' => [
                    ['metric_key' => 'open_queries', 'value' => 3],
                    ['metric_key' => 'site_count', 'value' => 2],
                ],
            ],
            'contains_direct_identifiers' => false,
        ];
    }

    private function expectPrivacyRestriction(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('privacy_restriction', $exception->errors());

            return;
        }

        $this->fail('Expected the central processing-restriction guard to deny this operation.');
    }
}
