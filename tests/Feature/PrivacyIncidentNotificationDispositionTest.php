<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Privacy\PersonalDataIncidentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrivacyIncidentNotificationDispositionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_article_34_3_exception_requires_exact_mapping_and_independent_approval(): void
    {
        [$tenant, $study, $maker, $checker] = $this->domain();
        $service = app(PersonalDataIncidentService::class);
        $incident = $this->highRiskContainedIncident($service, $tenant, $study);

        $this->expectValidation(fn () => $service->proposeSubjectNotificationDisposition($incident, [
            'disposition' => 'exempt_protected',
            'exception_code' => '34_3_b',
            'evidence_sha256' => str_repeat('1', 64),
        ], $maker, 'secret-pass'), 'disposition');

        $incident = $service->proposeSubjectNotificationDisposition($incident, [
            'disposition' => 'exempt_protected',
            'exception_code' => '34_3_a',
            'evidence_sha256' => str_repeat('2', 64),
        ], $maker, 'secret-pass');
        $this->assertSame('exempt_protected', $incident->subject_notification_disposition);
        $this->assertNull($incident->subject_notification_approved_at);

        $this->expectValidation(fn () => $service->approveSubjectNotificationDisposition($incident, [
            'evidence_sha256' => str_repeat('3', 64),
        ], $maker, 'secret-pass'), 'approval');

        $incident = $service->approveSubjectNotificationDisposition($incident, [
            'evidence_sha256' => str_repeat('4', 64),
        ], $checker, 'secret-pass');
        $this->assertSame('34_3_a', $incident->subject_notification_exception_code);
        $this->assertSame($checker->id, $incident->subject_notification_approved_by);
        $this->assertNotNull($incident->subject_notification_satisfied_at);
        $this->assertNotNull($incident->data_subjects_notified_at);

        // A rejected statement aborts PostgreSQL's outer RefreshDatabase
        // transaction; PostgreSQL raw-bypass coverage runs in the integrity
        // suite without an enclosing test transaction.
        if (DB::getDriverName() !== 'pgsql') {
            $this->expectQueryRejected(fn () => DB::table('personal_data_incidents')
                ->where('id', $incident->id)
                ->update(['subject_notification_exception_code' => '34_3_b']));
        }

        $incident = $service->act($incident, 'resolved', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'resolution_code' => 'contained_no_residual_risk',
            'evidence_sha256' => str_repeat('5', 64),
        ], $checker, 'application');
        $this->assertSame('resolved', $incident->status);
        $this->assertSame('contained_no_residual_risk', $incident->resolution_code);
        $this->assertDatabaseHas('personal_data_incident_events', [
            'personal_data_incident_id' => $incident->id,
            'event_type' => 'subject_notification_duty_satisfied',
        ]);
    }

    public function test_public_communication_requires_approval_and_proof_before_resolution(): void
    {
        [$tenant, $study, $maker, $checker] = $this->domain();
        $service = app(PersonalDataIncidentService::class);
        $incident = $this->highRiskContainedIncident($service, $tenant, $study, 'incident-public');
        $incident = $service->proposeSubjectNotificationDisposition($incident, [
            'disposition' => 'public_communication',
            'exception_code' => '34_3_c',
            'evidence_sha256' => str_repeat('6', 64),
        ], $maker, 'secret-pass');

        $this->expectValidation(fn () => $service->recordPublicCommunication($incident, [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('7', 64),
        ], $maker, 'secret-pass'), 'public_communication');

        $incident = $service->approveSubjectNotificationDisposition($incident, [
            'evidence_sha256' => str_repeat('8', 64),
        ], $checker, 'secret-pass');
        $this->expectValidation(fn () => $service->act($incident, 'resolved', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'resolution_code' => 'communication_pending',
            'evidence_sha256' => str_repeat('9', 64),
        ]), 'status');

        $incident = $service->recordPublicCommunication($incident, [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('a', 64),
        ], $maker, 'secret-pass');
        $this->assertSame('public_communication', $incident->subject_notification_disposition);
        $this->assertNotNull($incident->public_communication_at);
        $this->assertNotNull($incident->subject_notification_satisfied_at);

        $incident = $service->act($incident, 'resolved', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'resolution_code' => 'public_communication_completed',
            'evidence_sha256' => str_repeat('b', 64),
        ], $checker, 'application');
        $this->assertSame('resolved', $incident->status);
    }

    public function test_direct_notification_records_canonical_disposition_and_resolution_evidence(): void
    {
        [$tenant, $study] = $this->domain();
        $service = app(PersonalDataIncidentService::class);
        $incident = $this->highRiskContainedIncident($service, $tenant, $study, 'incident-direct');
        $incident = $service->act($incident, 'data_subjects_notified', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('1', 64),
        ]);

        $this->assertSame('direct', $incident->subject_notification_disposition);
        $this->assertNull($incident->subject_notification_exception_code);
        $this->assertNotNull($incident->subject_notification_satisfied_at);

        $incident = $service->act($incident, 'resolved', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'resolution_code' => 'direct_notice_completed',
            'evidence_sha256' => str_repeat('2', 64),
        ]);
        $this->assertSame(str_repeat('2', 64), $incident->resolution_evidence_sha256);
    }

    private function highRiskContainedIncident(
        PersonalDataIncidentService $service,
        Tenant $tenant,
        Study $study,
        string $externalId = 'incident-exception',
    ) {
        $incident = $service->intake([
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_incident_id' => $externalId,
            'tenant_uuid' => $tenant->uuid,
            'study_uuid' => $study->uuid,
            'category' => 'confidentiality',
            'severity' => 'critical',
            'affected_data_categories' => ['clinical_source_data'],
            'affected_subjects_count' => 10,
            'affected_records_count' => 50,
            'detected_at' => '2026-07-13T08:00:00Z',
            'aware_at' => '2026-07-13T09:00:00Z',
            'evidence_sha256' => str_repeat('c', 64),
        ]);
        $incident = $service->act($incident, 'triage', [
            'risk_to_rights' => 'high',
            'authority_notification_required' => true,
            'data_subject_notification_required' => true,
            'decision_code' => 'high_risk_confirmed',
            'evidence_sha256' => str_repeat('d', 64),
        ]);
        $incident = $service->act($incident, 'contained', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('e', 64),
        ]);
        $incident = $service->act($incident, 'processor_notified', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('f', 64),
        ]);

        return $service->act($incident, 'authority_notified', [
            'occurred_at' => '2026-07-13T10:00:00Z',
            'evidence_sha256' => str_repeat('0', 64),
        ]);
    }

    private function domain(): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13T10:00:00Z'));
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Privacy incident tenant',
            'slug' => 'incident-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => 'incident-owner-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'INC-'.Str::upper(Str::random(5)), 'protocol_number' => 'INC-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Privacy incident study', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'created_by' => $owner->id,
        ]);
        $maker = $this->member($tenant, $study, StudyRole::DataManager);
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin);

        return [$tenant, $study, $maker, $checker];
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
