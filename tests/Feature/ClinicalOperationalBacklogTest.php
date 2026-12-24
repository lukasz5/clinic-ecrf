<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\PrivacyHostOutbox;
use App\Models\PvReconciliationItem;
use App\Models\PvReconciliationRun;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Operations\ClinicalOperationalBacklog;
use App\Services\Privacy\PersonalDataIncidentService;
use App\Services\Privacy\PrivacyPolicyService;
use App\Services\Privacy\PrivacyRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClinicalOperationalBacklogTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_privacy_backlog_counts_only_open_due_duties_and_dead_letters(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01T10:00:00Z'));
        [$tenant, $study, $subject, $maker, $checker] = $this->domain();
        $policies = app(PrivacyPolicyService::class);
        $policy = $policies->create($study, $this->policyDefinition(), $maker);
        $policies->approve($policy, $checker, 'secret-pass');
        $requests = app(PrivacyRequestService::class);
        $open = $requests->intake($this->requestPayload($study, $subject, 'open-dsar'), 'privacy-host');
        $closed = $requests->intake($this->requestPayload($study, $subject, 'closed-dsar'), 'privacy-host');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13T10:00:00Z'));
        $requests->act($closed, 'reject', [
            'resolution_code' => 'identity_scope_not_confirmed',
            'evidence_sha256' => str_repeat('a', 64),
        ], $checker, 'application');

        $incidents = app(PersonalDataIncidentService::class);
        $exempt = $incidents->intake($this->incidentPayload($tenant, $study, 'incident-exempt', '2026-07-08T09:00:00Z'));
        $exempt = $incidents->act($exempt, 'triage', [
            'risk_to_rights' => 'unlikely',
            'authority_notification_required' => false,
            'data_subject_notification_required' => false,
            'decision_code' => 'risk_unlikely_confirmed',
            'evidence_sha256' => str_repeat('b', 64),
        ]);
        $exempt = $incidents->act($exempt, 'contained', [
            'occurred_at' => '2026-07-08T10:00:00Z',
            'evidence_sha256' => str_repeat('c', 64),
        ]);
        $exempt = $incidents->act($exempt, 'processor_notified', [
            'occurred_at' => '2026-07-08T10:05:00Z',
            'evidence_sha256' => str_repeat('d', 64),
        ]);
        $incidents->act($exempt, 'false_positive', [
            'occurred_at' => '2026-07-08T10:10:00Z',
            'resolution_code' => 'verified_no_personal_data_breach',
            'evidence_sha256' => str_repeat('e', 64),
        ]);

        $required = $incidents->intake($this->incidentPayload($tenant, $study, 'incident-required', '2026-07-09T09:00:00Z'));
        $required = $incidents->act($required, 'triage', [
            'risk_to_rights' => 'likely',
            'authority_notification_required' => true,
            'data_subject_notification_required' => false,
            'decision_code' => 'risk_likely_confirmed',
            'evidence_sha256' => str_repeat('f', 64),
        ]);
        $incidents->act($required, 'processor_notified', [
            'occurred_at' => '2026-07-09T10:00:00Z',
            'evidence_sha256' => str_repeat('1', 64),
        ]);

        $outbox = PrivacyHostOutbox::query()
            ->where('privacy_request_id', $open->id)
            ->where('status', 'pending')
            ->firstOrFail();
        $outbox->forceFill([
            'status' => 'claimed',
            'attempts' => 1,
            'claimed_at' => CarbonImmutable::now('UTC'),
            'lease_expires_at' => CarbonImmutable::now('UTC')->addMinute(),
            'claim_token_sha256' => hash('sha256', 'test-claim-token'),
        ])->save();
        $outbox->forceFill([
            'status' => 'dead_letter',
            'lease_expires_at' => null,
            'claim_token_sha256' => null,
            'last_error' => 'controlled_test_delivery_failure',
            'dead_lettered_at' => CarbonImmutable::now('UTC'),
        ])->save();

        $this->assertSame([
            'privacy_dead_letters' => 1,
            'overdue_privacy_requests' => 1,
            'processor_notices_overdue' => 0,
            'controller_72h_clocks_overdue' => 1,
            'critical_total' => 3,
        ], app(ClinicalOperationalBacklog::class)->privacy());
    }

    public function test_regulated_backlog_counts_only_open_overdue_pv_items(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13T10:00:00Z'));
        [, $study, , $maker] = $this->domain();
        $run = PvReconciliationRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'period_from' => '2026-07-01',
            'period_to' => '2026-07-19',
            'source_system' => 'qualified-pv-source',
            'source_snapshot' => ['line_count' => 2],
            'source_snapshot_sha256' => hash('sha256', 'pv-source-snapshot'),
            'signing_key_id' => 'test-ed25519-key',
            'signature_algorithm' => 'ed25519',
            'detached_signature' => 'test-detached-signature',
            'line_count' => 2,
            'unresolved_count' => 2,
            'status' => 'open',
            'performed_by' => $maker->id,
        ]);
        foreach ([
            ['case' => 'PV-OVERDUE', 'due_at' => CarbonImmutable::now('UTC')->subMinute()],
            ['case' => 'PV-FUTURE', 'due_at' => CarbonImmutable::now('UTC')->addMinute()],
        ] as $index => $item) {
            PvReconciliationItem::query()->create([
                'uuid' => (string) Str::uuid(),
                'reconciliation_run_id' => $run->id,
                'sequence' => $index + 1,
                'case_number' => $item['case'],
                'external_message_identifier' => 'EXT-'.$item['case'],
                'external_ack_code' => 'ACK',
                'local_ack_code' => 'NACK',
                'discrepancy_type' => 'ack_mismatch',
                'status' => 'open',
                'owner_id' => $maker->id,
                'due_at' => $item['due_at'],
                'source_line_snapshot' => ['case' => $item['case']],
                'source_line_sha256' => hash('sha256', $item['case']),
            ]);
        }

        $backlog = app(ClinicalOperationalBacklog::class)->regulated();
        $this->assertSame(1, $backlog['pv_discrepancies_overdue']);
        $this->assertSame(0, $backlog['e2b_dead_letters']);
        $this->assertSame(0, $backlog['susar_initial_ack_overdue']);
        $this->assertSame(0, $backlog['ctis_notifications_overdue']);
        $this->assertSame(1, $backlog['critical_total']);
    }

    /** @return array{Tenant,Study,Subject,User,User} */
    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Operational backlog tenant',
            'slug' => 'ops-'.Str::lower(Str::random(8)),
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
            'code' => 'OPS-'.Str::upper(Str::random(5)),
            'protocol_number' => 'OPS-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Operational backlog study',
            'sponsor_name' => 'Sponsor',
            'status' => 'draft',
            'protocol_version' => 1,
            'created_by' => $owner->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'SITE-1',
            'name' => 'Operational Site',
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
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
            'training_confirmed_at' => '2026-01-01 00:00:00',
            'training_expires_at' => '2035-01-01 00:00:00',
            'last_access_reviewed_at' => '2026-01-01 00:00:00',
            'access_review_due_at' => '2035-01-01 00:00:00',
        ]);

        return $user;
    }

    /** @return array<string, mixed> */
    private function policyDefinition(): array
    {
        return ['processing_rules' => [[
            'purpose_code' => 'privacy_rights',
            'article_6_basis' => 'legal_obligation',
            'article_9_condition' => 'legal_claims',
            'record_classes' => ['data_subject_rights'],
            'recipients' => ['data_subject_or_authorized_controller'],
            'transfers' => [],
        ]]];
    }

    /** @return array<string, mixed> */
    private function requestPayload(Study $study, Subject $subject, string $externalId): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_request_id' => $externalId,
            'tenant_uuid' => $study->tenant->uuid,
            'study_uuid' => $study->uuid,
            'scope_type' => 'subject',
            'subject_uuid' => $subject->uuid,
            'user_uuid' => null,
            'request_type' => 'access',
            'purpose_code' => 'privacy_rights',
            'identity_assertion_sha256' => str_repeat('9', 64),
            'requested_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function incidentPayload(Tenant $tenant, Study $study, string $externalId, string $awareAt): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_incident_id' => $externalId,
            'tenant_uuid' => $tenant->uuid,
            'study_uuid' => $study->uuid,
            'category' => 'confidentiality',
            'severity' => 'high',
            'affected_data_categories' => ['clinical_source_data'],
            'affected_subjects_count' => 1,
            'affected_records_count' => 1,
            'detected_at' => CarbonImmutable::parse($awareAt)->subHour()->toIso8601String(),
            'aware_at' => $awareAt,
            'evidence_sha256' => hash('sha256', $externalId),
        ];
    }
}
