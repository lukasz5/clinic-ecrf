<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\PrivacyHostOutbox;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Privacy\PersonalDataIncidentService;
use App\Services\Privacy\PrivacyPolicyService;
use App\Services\Privacy\PrivacyRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrivacyOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_policy_rules_are_per_purpose_immutable_and_independently_approved(): void
    {
        [$tenant, $study, , $maker, $checker] = $this->domain();
        $service = app(PrivacyPolicyService::class);
        $policy = $service->create($study, $this->policyDefinition(), $maker);

        $this->assertCount(2, $policy->processingRules);
        $this->expectValidation(
            fn () => $service->approve($policy, $maker, 'secret-pass'),
            'approval',
        );
        $policy = $service->approve($policy->fresh(), $checker, 'secret-pass');
        $this->assertSame('approved', $policy->status);
        $service->assertAllows($policy, 'privacy_rights', 'data_subject_rights', 'data_subject_or_authorized_controller');
        $this->expectValidation(
            fn () => $service->assertAllows($policy, 'privacy_rights', 'data_subject_rights', 'sponsor_authorized'),
            'privacy_policy',
        );

        $this->expectQueryRejected(fn () => DB::table('privacy_policy_processing_rules')
            ->where('privacy_policy_release_id', $policy->id)
            ->where('purpose_code', 'privacy_rights')
            ->update(['recipients' => json_encode(['sponsor_authorized'], JSON_THROW_ON_ERROR)]));
        $this->assertSame($tenant->id, $policy->tenant_id);
    }

    public function test_dsar_calendar_idempotency_action_matrix_and_outbox_guards(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2024-01-31T10:00:00Z'));
        [, $study, $subject, $maker, $checker] = $this->domain();
        $policies = app(PrivacyPolicyService::class);
        $policy = $policies->create($study, $this->policyDefinition(), $maker);
        $policies->approve($policy, $checker, 'secret-pass', CarbonImmutable::now('UTC'));
        $service = app(PrivacyRequestService::class);
        $payload = $this->requestPayload($study, $subject, 'request-opaque:001', 'access');
        $request = $service->intake($payload, 'privacy-host');

        $this->assertSame('2024-02-29', $request->due_at->toDateString());
        $this->assertSame($request->id, $service->intake($payload, 'privacy-host')->id);
        $this->expectValidation(
            fn () => $service->validateIntakePayload(array_replace($payload, ['external_request_id' => 'Jan Kowalski / 123'])),
            'external_request_id',
        );
        $this->expectValidation(
            fn () => $service->act($request, 'complete', [
                'resolution_code' => 'manual_complete', 'evidence_sha256' => str_repeat('a', 64),
            ]),
            'action',
        );

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2024-02-28T10:00:00Z'));
        $request = $service->act($request->fresh(), 'extend_due', [
            'new_due_at' => '2024-04-30T10:00:00Z',
            'notice_at' => '2024-02-28T09:00:00Z',
            'reason_code' => 'complex_request',
            'evidence_sha256' => str_repeat('b', 64),
        ]);
        $this->assertSame('2024-04-30', $request->due_at->toDateString());
        $this->expectValidation(
            fn () => $service->act($request, 'extend_due', [
                'new_due_at' => '2024-05-01T10:00:00Z',
                'notice_at' => '2024-02-28T09:30:00Z',
                'reason_code' => 'second_extension',
                'evidence_sha256' => str_repeat('c', 64),
            ]),
            'new_due_at',
        );

        $outbox = PrivacyHostOutbox::query()->firstOrFail();
        $this->expectQueryRejected(fn () => DB::table('privacy_host_outbox')->where('id', $outbox->id)->update([
            'status' => 'acknowledged', 'acknowledged_at' => now(),
        ]));
    }

    public function test_incident_canonical_idempotency_future_clock_and_exact_risk_mapping(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13T10:00:00Z'));
        [$tenant, $study] = $this->domain();
        $service = app(PersonalDataIncidentService::class);
        $payload = [
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_incident_id' => 'incident-opaque:001',
            'tenant_uuid' => $tenant->uuid,
            'study_uuid' => $study->uuid,
            'category' => 'confidentiality',
            'severity' => 'high',
            'affected_data_categories' => ['clinical_source_data'],
            'affected_subjects_count' => 2,
            'affected_records_count' => 5,
            'detected_at' => '2026-07-13T08:00:00Z',
            'aware_at' => '2026-07-13T09:00:00Z',
            'evidence_sha256' => str_repeat('d', 64),
        ];
        $incident = $service->intake($payload);
        $this->assertSame($incident->id, $service->intake($payload)->id);
        $this->expectValidation(
            fn () => $service->intake(array_replace($payload, ['category' => 'integrity'])),
            'external_incident_id',
        );
        $this->expectValidation(
            fn () => $service->intake(array_replace($payload, [
                'external_incident_id' => 'incident-future', 'aware_at' => '2026-07-13T11:00:00Z',
            ])),
            'aware_at',
        );
        $this->expectValidation(
            fn () => $service->act($incident, 'triage', [
                'risk_to_rights' => 'likely',
                'authority_notification_required' => false,
                'data_subject_notification_required' => false,
                'decision_code' => 'risk_likely',
                'evidence_sha256' => str_repeat('e', 64),
            ]),
            'risk_to_rights',
        );
        $incident = $service->act($incident->fresh(), 'triage', [
            'risk_to_rights' => 'likely',
            'authority_notification_required' => true,
            'data_subject_notification_required' => false,
            'decision_code' => 'risk_likely',
            'evidence_sha256' => str_repeat('f', 64),
        ]);
        $this->expectValidation(
            fn () => $service->act($incident, 'data_subjects_notified', [
                'occurred_at' => '2026-07-13T10:00:00Z', 'evidence_sha256' => str_repeat('1', 64),
            ]),
            'action',
        );
        $this->expectValidation(
            fn () => $service->act($incident, 'authority_notified_late', [
                'occurred_at' => '2026-07-13T10:00:00Z', 'delay_reason_code' => 'system_outage',
                'delay_evidence_sha256' => str_repeat('2', 64), 'evidence_sha256' => str_repeat('3', 64),
            ]),
            'delay_reason_code',
        );
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Privacy tenant',
            'slug' => 'privacy-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => 'privacy-owner-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'PRIV-'.Str::upper(Str::random(5)), 'protocol_number' => 'PRIV-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Privacy operations study', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'created_by' => $owner->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'SITE-1',
            'name' => 'Privacy Site', 'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUBJ-'.Str::upper(Str::random(8)), 'status' => 'active', 'created_by' => $owner->id,
        ]);
        $maker = $this->member($tenant, $study, StudyRole::DataManager);
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin);

        return [$tenant, $study, $subject, $maker, $checker];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $role->value,
            'email' => $role->value.'-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'role' => $role,
            'is_active' => true, 'training_confirmed_at' => '2026-01-01 00:00:00',
            'training_expires_at' => '2035-01-01 00:00:00', 'last_access_reviewed_at' => '2026-01-01 00:00:00',
            'access_review_due_at' => '2035-01-01 00:00:00',
        ]);

        return $user;
    }

    private function policyDefinition(): array
    {
        return ['processing_rules' => [
            [
                'purpose_code' => 'clinical_research', 'article_6_basis' => 'public_task',
                'article_9_condition' => 'research_statistics',
                'record_classes' => ['clinical_export', 'clinical_source_data'],
                'recipients' => ['sponsor_authorized'], 'transfers' => [],
            ],
            [
                'purpose_code' => 'privacy_rights', 'article_6_basis' => 'legal_obligation',
                'article_9_condition' => 'legal_claims', 'record_classes' => ['data_subject_rights'],
                'recipients' => ['data_subject_or_authorized_controller'], 'transfers' => [],
            ],
        ]];
    }

    private function requestPayload(Study $study, Subject $subject, string $externalId, string $type): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1', 'external_request_id' => $externalId,
            'tenant_uuid' => $study->tenant->uuid, 'study_uuid' => $study->uuid,
            'scope_type' => 'subject', 'subject_uuid' => $subject->uuid, 'user_uuid' => null,
            'request_type' => $type, 'purpose_code' => 'privacy_rights',
            'identity_assertion_sha256' => str_repeat('9', 64),
            'requested_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];
    }

    private function expectValidation(callable $operation, string $key): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());

            return;
        }
        $this->fail("Expected validation error for {$key}.");
    }

    private function expectQueryRejected(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected database integrity controls to reject the raw mutation.');
    }
}
