<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Jobs\BuildClinicalExport;
use App\Models\LegalHold;
use App\Models\PrivacyActionReceipt;
use App\Models\PrivacyDispositionItem;
use App\Models\PrivacyDispositionPlan;
use App\Models\PrivacyHostOutbox;
use App\Models\PrivacyIncidentActionReceipt;
use App\Models\RecordRetentionPolicy;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DataManagement\ClinicalExportService;
use App\Services\Privacy\PersonalDataIncidentService;
use App\Services\Privacy\PrivacyActionIdempotencyService;
use App\Services\Privacy\PrivacyDiscoveryService;
use App\Services\Privacy\PrivacyHostOutboxService;
use App\Services\Privacy\PrivacyPolicyService;
use App\Services\Privacy\PrivacyRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class PrivacyActionDeliveryDispositionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_request_and_incident_action_receipts_are_exactly_idempotent_and_raw_immutable(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        [$tenant, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        $requests = app(PrivacyRequestService::class);
        $request = $requests->intake($this->requestPayload($study, $subject, 'action-request-1', 'access'), 'privacy-host');
        $idempotency = app(PrivacyActionIdempotencyService::class);

        $first = $idempotency->executeRequest(
            $request,
            'action:discover:1',
            'discover',
            [],
            fn ($locked) => $requests->act($locked, 'discover', []),
        );
        $this->assertFalse($first['replayed']);
        $this->assertSame('in_progress', $first['payload']['status']);
        $this->assertDatabaseCount('privacy_action_receipts', 1);
        $this->assertDatabaseCount('privacy_request_events', 2);

        $called = false;
        $retry = $idempotency->executeRequest(
            $request,
            'action:discover:1',
            'discover',
            [],
            function ($locked) use (&$called, $requests) {
                $called = true;

                return $requests->act($locked, 'discover', []);
            },
        );
        $this->assertTrue($retry['replayed']);
        $this->assertFalse($called);
        $this->assertSame($first['payload'], $retry['payload']);
        $this->assertDatabaseCount('privacy_request_events', 2);
        $this->expectValidation(
            fn () => $idempotency->executeRequest(
                $request,
                'action:discover:1',
                'discover',
                ['different' => true],
                fn ($locked) => $requests->act($locked, 'discover', []),
            ),
            'external_action_id',
        );
        $receipt = PrivacyActionReceipt::query()->sole();
        $this->expectQueryRejected(fn () => DB::table('privacy_action_receipts')->where('id', $receipt->id)->update([
            'result_request_status' => 'completed',
        ]));
        $this->expectQueryRejected(fn () => DB::table('privacy_action_receipts')->insert([
            'uuid' => (string) Str::uuid(),
            'privacy_request_id' => $request->id,
            'external_action_id' => 'action:discover:1',
            'action' => 'discover',
            'action_sha256' => str_repeat('a', 64),
            'state' => 'processing',
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $incidents = app(PersonalDataIncidentService::class);
        $incident = $incidents->intake($this->incidentPayload($tenant, $study));
        $incidentFirst = $idempotency->executeIncident(
            $incident,
            'incident:evidence:1',
            'evidence',
            ['evidence_sha256' => str_repeat('b', 64)],
            fn ($locked) => $incidents->act($locked, 'evidence', ['evidence_sha256' => str_repeat('b', 64)]),
        );
        $incidentRetry = $idempotency->executeIncident(
            $incident,
            'incident:evidence:1',
            'evidence',
            ['evidence_sha256' => str_repeat('b', 64)],
            fn ($locked) => $incidents->act($locked, 'evidence', ['evidence_sha256' => str_repeat('b', 64)]),
        );
        $this->assertFalse($incidentFirst['replayed']);
        $this->assertTrue($incidentRetry['replayed']);
        $this->assertSame($incidentFirst['payload'], $incidentRetry['payload']);
        $this->assertDatabaseCount('privacy_incident_action_receipts', 1);
        $incidentReceipt = PrivacyIncidentActionReceipt::query()->sole();
        $this->expectQueryRejected(fn () => DB::table('privacy_incident_action_receipts')->where('id', $incidentReceipt->id)->delete());
    }

    public function test_subject_and_staff_exports_are_ready_before_signed_delivery_completion_and_generic_download_is_blocked(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        Storage::fake('local');
        Queue::fake();
        [, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        $requests = app(PrivacyRequestService::class);
        $subjectRequest = $requests->intake($this->requestPayload($study, $subject, 'delivery-subject-1', 'access'), 'privacy-host');
        $subjectRequest = $requests->act($subjectRequest, 'export', [
            'recipient_code' => 'data_subject_or_authorized_controller',
        ]);
        $export = $subjectRequest->clinicalExport()->firstOrFail();
        $export = app(ClinicalExportService::class)->build($export);
        $ready = $subjectRequest->fresh();

        $this->assertSame('in_progress', $ready->status);
        $this->assertNotNull($ready->artifact_ready_at);
        $this->assertNull($ready->completed_at);
        $this->assertNull($ready->delivered_at);
        $this->assertNull($ready->artifact_sha256);
        $this->assertSame($export->artifact_sha256, $ready->artifact_ready_sha256);
        $this->assertSame('artifact_ready', $ready->events()->reorder('sequence', 'desc')->first()->event_type);

        CarbonImmutable::setTestNow('2026-07-13T10:05:00Z');
        $delivered = $requests->act($ready, 'acknowledge_delivery', [
            'recipient_code' => 'data_subject_or_authorized_controller',
            'delivered_at' => '2026-07-13T10:05:00Z',
            'evidence_sha256' => str_repeat('c', 64),
        ]);
        $this->assertSame('completed', $delivered->status);
        $this->assertSame($delivered->artifact_ready_sha256, $delivered->artifact_sha256);
        $this->assertSame('2026-07-13T10:05:00+00:00', $delivered->delivered_at->toIso8601String());
        $this->expectQueryRejected(fn () => DB::table('privacy_requests')->where('id', $delivered->id)->update([
            'delivery_evidence_sha256' => str_repeat('d', 64),
        ]));
        $this->actingAs($maker)->get(route('clinical-exports.download', $export))->assertForbidden();

        $staffRequest = $requests->intake($this->staffRequestPayload($study, $maker, 'delivery-staff-1'), 'privacy-host');
        $staffReady = $requests->act($staffRequest, 'export', [
            'recipient_code' => 'data_subject_or_authorized_controller',
        ]);
        $this->assertSame('in_progress', $staffReady->status);
        $this->assertNotNull($staffReady->artifact_ready_at);
        $this->assertNull($staffReady->completed_at);
        $this->assertNull($staffReady->delivered_at);
        Storage::disk('local')->assertExists($staffReady->artifact_ready_path);
    }

    public function test_privacy_export_failure_appends_evidence_and_keeps_retry_or_reject_worklist(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        Queue::fake();
        [, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        $requests = app(PrivacyRequestService::class);
        $request = $requests->intake($this->requestPayload($study, $subject, 'failure-request-1', 'access'), 'privacy-host');
        $request = $requests->act($request, 'export', [
            'recipient_code' => 'data_subject_or_authorized_controller',
        ]);
        $export = $request->clinicalExport()->firstOrFail();
        app(ClinicalExportService::class)->recordPrivacyExportFailure($export, new RuntimeException('Synthetic storage outage'));

        $failed = $request->fresh();
        $this->assertSame('in_progress', $failed->status);
        $this->assertNotNull($failed->artifact_failed_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $failed->artifact_failure_evidence_sha256);
        $this->assertNull($failed->completed_at);
        $this->assertSame('export_failed', $failed->events()->reorder('sequence', 'desc')->first()->event_type);
        $outbox = PrivacyHostOutbox::query()->latest('id')->firstOrFail();
        $this->assertSame($failed->artifact_failure_evidence_sha256, $outbox->payload['artifact_failure_evidence_sha256']);

        $rejected = $requests->act($failed, 'reject', [
            'resolution_code' => 'artifact_generation_failed_after_review',
            'evidence_sha256' => str_repeat('e', 64),
        ]);
        $this->assertSame('rejected', $rejected->status);
    }

    public function test_privacy_export_transient_failure_is_only_recorded_after_queue_attempts_are_exhausted(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        Queue::fake();
        [, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        $requests = app(PrivacyRequestService::class);
        $request = $requests->intake($this->requestPayload($study, $subject, 'failure-retry-1', 'access'), 'privacy-host');
        $request = $requests->act($request, 'export', [
            'recipient_code' => 'data_subject_or_authorized_controller',
        ]);
        $export = $request->clinicalExport()->firstOrFail();
        $exception = new RuntimeException('Transient object storage outage');
        $buildService = $this->createMock(ClinicalExportService::class);
        $buildService->expects($this->once())
            ->method('build')
            ->willReturnCallback(function ($attemptedExport) use ($exception): never {
                $attemptedExport->update([
                    'status' => 'running',
                    'started_at' => now(),
                    'failure_message' => null,
                ]);

                throw $exception;
            });
        $job = new BuildClinicalExport($export->id);

        try {
            $job->handle($buildService);
            $this->fail('Expected the transient build exception to be rethrown for a queue retry.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame('running', $export->fresh()->status);
        $this->assertNull($request->fresh()->artifact_failed_at);
        $this->assertDatabaseMissing('privacy_request_events', [
            'privacy_request_id' => $request->id,
            'event_type' => 'export_failed',
        ]);

        $job->failed($exception);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame('Transient object storage outage', $export->fresh()->failure_message);
        $this->assertNotNull($request->fresh()->artifact_failed_at);
        $this->assertDatabaseHas('privacy_request_events', [
            'privacy_request_id' => $request->id,
            'event_type' => 'export_failed',
        ]);
    }

    public function test_disposition_plan_is_itemized_policy_exact_hold_scoped_immutable_and_non_destructive(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        [, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        DB::table('subjects')->where('id', $subject->id)->update([
            'screened_at' => '2010-01-01 00:00:00',
            'created_at' => '2010-01-01 00:00:00',
            'updated_at' => '2010-01-01 00:00:00',
        ]);
        $this->retentionPolicy($study, $maker, $checker, 'clinical_data_archive', 'review_then_destroy', 1);
        $this->retentionPolicy($study, $maker, $checker, 'audit_evidence', 'permanent_archive', 50);
        $subjectDiscovery = app(PrivacyDiscoveryService::class)->forSubject($subject->fresh());
        $this->assertSame(
            '2010-01-01T00:00:00+00:00',
            $subjectDiscovery['record_groups']['subject']['records'][0]['screened_at'] ?? null,
            json_encode($subjectDiscovery['record_groups']['subject']['records'][0], JSON_THROW_ON_ERROR),
        );
        $requests = app(PrivacyRequestService::class);
        $request = $requests->intake($this->requestPayload($study, $subject, 'disposition-1', 'disposition'), 'privacy-host');
        $completed = $requests->act($request, 'disposition_decision', [
            'reason_code' => 'verified_disposition_assessment',
            'evidence_sha256' => str_repeat('f', 64),
        ]);

        $plan = PrivacyDispositionPlan::query()->with('items')->where('privacy_request_id', $request->id)->firstOrFail();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('finalized', $plan->state);
        $this->assertSame($plan->expected_item_count, $plan->items->count());
        $clinicalDisposition = $plan->items->firstWhere('record_class', 'clinical_data_archive');
        $this->assertSame('delete', $clinicalDisposition->decision, json_encode($clinicalDisposition->toArray(), JSON_THROW_ON_ERROR));
        $this->assertSame('retain', $plan->items->firstWhere('record_class', 'audit_evidence')->decision);
        $this->assertFalse($plan->snapshot['physical_delete_performed']);
        $this->assertFalse($plan->snapshot['executor_authorized']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plan->snapshot_sha256);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plan->verification_sha256);
        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
        $item = $plan->items->first();
        $this->expectQueryRejected(fn () => DB::table('privacy_disposition_items')->where('id', $item->id)->update([
            'decision' => 'block',
        ]));
        $this->expectQueryRejected(fn () => DB::table('privacy_disposition_plans')->where('id', $plan->id)->update([
            'snapshot_sha256' => str_repeat('0', 64),
        ]));

        $hold = LegalHold::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $study->tenant_id,
            'study_id' => $study->id,
            'subject_id' => null,
            'scope_type' => 'study',
            'scope_id' => null,
            'reason' => 'Regulatory inspection preservation hold',
            'status' => 'active',
            'placed_by' => $maker->id,
            'placed_at' => now(),
        ]);
        $blockedRequest = $requests->intake($this->requestPayload($study, $subject, 'disposition-2', 'disposition'), 'privacy-host');
        $requests->act($blockedRequest, 'disposition_decision', [
            'reason_code' => 'legal_hold_scope_verified',
            'evidence_sha256' => str_repeat('1', 64),
        ]);
        $blockedPlan = PrivacyDispositionPlan::query()->with('items')
            ->where('privacy_request_id', $blockedRequest->id)->firstOrFail();
        $this->assertTrue($blockedPlan->items->every(fn (PrivacyDispositionItem $planItem): bool => $planItem->decision === 'block'));
        $this->assertTrue($blockedPlan->items->every(
            fn (PrivacyDispositionItem $planItem): bool => in_array($hold->uuid, $planItem->legal_hold_uuids, true),
        ));
    }

    public function test_runtime_egress_rejects_config_drift_and_never_follows_redirects(): void
    {
        CarbonImmutable::setTestNow('2026-07-13T10:00:00Z');
        [, $study, $subject, $maker, $checker] = $this->domain();
        $this->approvePrivacyPolicy($study, $maker, $checker);
        $requests = app(PrivacyRequestService::class);
        $requests->intake($this->requestPayload($study, $subject, 'egress-1', 'access'), 'privacy-host');
        $this->configurePrivacyHost();
        config(['clinic.privacy.host.endpoint' => 'https://privacy-host.internal.test/drifted']);
        Http::fake(fn () => Http::response('', 302, [
            'Location' => 'https://attacker.invalid/collect',
        ]));

        $drift = app(PrivacyHostOutboxService::class)->dispatchBatch(1);
        $this->assertSame(1, $drift['retried']);
        Http::assertNothingSent();
        $this->assertStringContainsString('exact HTTPS host, port and path policy', PrivacyHostOutbox::query()->first()->last_error);

        CarbonImmutable::setTestNow('2026-07-13T10:01:00Z');
        $requests->intake($this->requestPayload($study, $subject, 'egress-2', 'access'), 'privacy-host');
        $this->configurePrivacyHost();
        $redirect = app(PrivacyHostOutboxService::class)->dispatchBatch(1);
        $this->assertSame(1, $redirect['retried']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://privacy-host.internal.test/events');
        $errors = PrivacyHostOutbox::query()->pluck('last_error')->filter()->values();
        $this->assertTrue(
            $errors->contains(fn (string $error): bool => str_contains($error, 'HTTP 302')),
            json_encode($errors->all(), JSON_THROW_ON_ERROR),
        );
    }

    private function configurePrivacyHost(): void
    {
        config([
            'clinic.privacy.adapter.identifier' => 'privacy-host-adapter',
            'clinic.privacy.adapter.shared_secret' => str_repeat('s', 64),
            'clinic.privacy.host.endpoint' => 'https://privacy-host.internal.test/events',
            'clinic.privacy.host.approved_host' => 'privacy-host.internal.test',
            'clinic.privacy.host.approved_port' => 443,
            'clinic.privacy.host.approved_path' => '/events',
            'clinic.privacy.host.timeout_seconds' => 5,
            'clinic.privacy.host.max_attempts' => 3,
            'clinic.privacy.host.retry_base_seconds' => 1,
        ]);
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Privacy P1 tenant',
            'slug' => 'privacy-p1-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => 'privacy-owner-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'P1-'.Str::upper(Str::random(5)), 'protocol_number' => 'P1-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Privacy P1 study', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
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

    private function approvePrivacyPolicy(Study $study, User $maker, User $checker): void
    {
        $service = app(PrivacyPolicyService::class);
        $policy = $service->create($study, ['processing_rules' => [[
            'purpose_code' => 'privacy_rights',
            'article_6_basis' => 'legal_obligation',
            'article_9_condition' => 'legal_claims',
            'record_classes' => ['data_subject_rights'],
            'recipients' => ['data_subject_or_authorized_controller'],
            'transfers' => [],
        ]]], $maker);
        $service->approve($policy, $checker, 'secret-pass', CarbonImmutable::now('UTC'));
    }

    private function retentionPolicy(
        Study $study,
        User $maker,
        User $checker,
        string $recordClass,
        string $action,
        int $years,
    ): RecordRetentionPolicy {
        return RecordRetentionPolicy::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $study->tenant_id,
            'study_id' => $study->id,
            'record_class' => $recordClass,
            'retention_years' => $years,
            'disposition_action' => $action,
            'worm_required' => true,
            'status' => 'approved',
            'effective_from' => CarbonImmutable::now('UTC')->subYears(20),
            'created_by' => $maker->id,
            'approved_by' => $checker->id,
            'approved_at' => CarbonImmutable::now('UTC')->subYears(20),
        ]);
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

    private function staffRequestPayload(Study $study, User $staff, string $externalId): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1', 'external_request_id' => $externalId,
            'tenant_uuid' => $study->tenant->uuid, 'study_uuid' => $study->uuid,
            'scope_type' => 'staff', 'subject_uuid' => null, 'user_uuid' => $staff->uuid,
            'request_type' => 'access', 'purpose_code' => 'privacy_rights',
            'identity_assertion_sha256' => str_repeat('8', 64),
            'requested_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];
    }

    private function incidentPayload(Tenant $tenant, Study $study): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_incident_id' => 'incident-action-1',
            'tenant_uuid' => $tenant->uuid,
            'study_uuid' => $study->uuid,
            'category' => 'confidentiality',
            'severity' => 'medium',
            'affected_data_categories' => ['clinical_source_data'],
            'affected_subjects_count' => 1,
            'affected_records_count' => 1,
            'detected_at' => '2026-07-13T08:00:00Z',
            'aware_at' => '2026-07-13T09:00:00Z',
            'evidence_sha256' => str_repeat('7', 64),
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
            // PostgreSQL marks the current transaction failed after a trigger or
            // unique-constraint rejection. A nested transaction creates a
            // savepoint so the expected integrity error does not poison the
            // RefreshDatabase transaction used by the rest of this test.
            DB::transaction(fn () => $operation());
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected database integrity controls to reject the raw mutation.');
    }
}
