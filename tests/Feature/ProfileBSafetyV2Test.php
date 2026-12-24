<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\E2bOutbox;
use App\Models\E2bTransmission;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedReportingPackage;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\RegulatedStudyProfile;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SusarSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\E2bTransmissionService;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use App\Services\Regulated\SafetyCaseV2Service;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class ProfileBSafetyV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_susar_and_e2b_outbox_vertical_is_independent_immutable_and_acknowledged(): void
    {
        $this->travelTo('2026-07-13 12:00:00');
        config()->set('services.e2b_adapter.identifier', 'qualified-pv-adapter-test');
        config()->set('services.e2b_adapter.shared_secret', str_repeat('profile-b-secret-', 3));
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'investigator-v2@example.test', $site);
        $sponsor = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'sponsor-v2@example.test');
        $reviewer = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'medical-v2@example.test');
        $submitter = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'submitter-v2@example.test');
        $this->profile($study);
        $this->grant($study, $investigator, RegulatedAccessService::PV_CASE, $grantor, $site);
        foreach ([$sponsor, $reviewer, $submitter] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::PV_CASE, $grantor);
        }
        foreach ([$sponsor, $submitter] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::PV_TRANSMIT, $grantor);
        }
        $case = $this->safetyCase($study, $subject, $submitter);

        $versionResponse = $this->actingAs($investigator)
            ->postJson("/regulated/safety-cases/{$case->id}/versions", $this->versionPayload())
            ->assertCreated()
            ->assertJsonPath('version', 1)
            ->assertJsonPath('schema_version', 'clinic-safety.v2')
            ->assertJsonMissingPath('canonical_payload');
        $version = RegulatedSafetyCaseVersion::query()->findOrFail($versionResponse->json('id'));

        $investigatorAssessment = [
            'assessment_type' => 'investigator',
            'serious' => true,
            'seriousness_criteria' => ['life_threatening'],
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'rationale' => 'Temporal relationship and clinical course support a possible causal relationship.',
        ];
        $sponsorAssessment = [
            'assessment_type' => 'sponsor',
            'serious' => true,
            'seriousness_criteria' => ['life_threatening'],
            'causality' => 'probable',
            'expectedness' => 'unexpected',
            'rationale' => 'Sponsor medical assessment confirms seriousness, causality and unexpectedness.',
        ];
        $this->actingAs($sponsor)
            ->postJson("/regulated/safety-case-versions/{$version->id}/assessments", $investigatorAssessment)
            ->assertForbidden();
        $this->actingAs($investigator)
            ->postJson("/regulated/safety-case-versions/{$version->id}/assessments", $investigatorAssessment)
            ->assertCreated()
            ->assertJsonMissingPath('rationale');
        $this->actingAs($sponsor)
            ->postJson("/regulated/safety-case-versions/{$version->id}/assessments", $sponsorAssessment)
            ->assertCreated()
            ->assertJsonMissingPath('rationale');

        $this->actingAs($sponsor)->postJson("/regulated/safety-case-versions/{$version->id}/medical-reviews", [
            'decision' => 'approved',
            'notes' => 'The sponsor assessor cannot independently perform the medical review.',
        ])->assertUnprocessable()->assertJsonValidationErrors('review');
        $this->actingAs($reviewer)->postJson("/regulated/safety-case-versions/{$version->id}/medical-reviews", [
            'decision' => 'approved',
            'notes' => 'Independent medical review confirms the frozen evidence and assessment rationale.',
        ])->assertCreated()->assertJsonMissingPath('notes');

        $snapshotResponse = $this->actingAs($reviewer)
            ->postJson("/regulated/safety-case-versions/{$version->id}/susar-snapshot")
            ->assertCreated()
            ->assertJsonPath('decision', 'susar')
            ->assertJsonPath('fatal_or_life_threatening', true)
            ->assertJsonMissingPath('snapshot_payload');
        $snapshot = SusarSnapshot::query()->findOrFail($snapshotResponse->json('id'));
        $this->assertSame(7.0, $snapshot->clock_started_at->diffInDays($snapshot->initial_due_at));
        $this->assertSame(8.0, $snapshot->initial_due_at->diffInDays($snapshot->follow_up_due_at));

        $draftResponse = $this->actingAs($submitter)->postJson("/regulated/susar-snapshots/{$snapshot->id}/e2b", [
            'receiver_identifier' => 'EVHUMAN',
        ])->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('validation_status', 'local_structural_only')
            ->assertJsonMissingPath('payload_xml');
        $transmission = E2bTransmission::query()->findOrFail($draftResponse->json('id'));
        $this->assertFalse($transmission->validation_report['official_ich_xsd_validated']);
        $this->assertFalse($transmission->validation_report['eudravigilance_gateway_qualified']);
        $this->assertSame($snapshot->payload_sha256, $transmission->source_snapshot_sha256);
        $this->actingAs($submitter)->postJson("/regulated/susar-snapshots/{$snapshot->id}/e2b", [
            'receiver_identifier' => 'EVHUMAN',
        ])->assertCreated()->assertJsonPath('id', $transmission->id);
        $this->assertSame(1, E2bTransmission::query()->where('susar_snapshot_id', $snapshot->id)->count());

        $this->actingAs($submitter)->postJson("/regulated/e2b/{$transmission->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($sponsor)->postJson("/regulated/e2b/{$transmission->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($sponsor)->postJson("/regulated/e2b/{$transmission->id}/queue")
            ->assertOk()->assertJsonPath('status', 'queued');
        $outbox = E2bOutbox::query()->sole();
        $reportingCutoff = now('UTC');
        $this->travel(1)->minute();

        $claimNonce = 'claim_'.Str::random(24);
        $claim = $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [], $claimNonce)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('contract', 'clinic-e2b-adapter-claim.v1')
            ->assertJsonPath('official_eudravigilance_gateway', false)
            ->assertJsonPath('outbox_uuid', $outbox->uuid)
            ->assertJsonPath('attempt', 1);
        $bodyHash = hash('sha256', (string) $claim->getContent());
        $this->assertSame($bodyHash, $claim->headers->get('X-E2B-Response-Body-SHA256'));
        $this->assertSame(
            base64_encode(hash_hmac(
                'sha256',
                $claim->headers->get('X-E2B-Response-Timestamp')."\n".$bodyHash,
                (string) config('services.e2b_adapter.shared_secret'),
                true,
            )),
            $claim->headers->get('X-E2B-Response-Signature'),
        );
        $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [], $claimNonce)->assertConflict();
        $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertNoContent();

        $resultPath = "/api/regulated-adapter/e2b/outbox/{$outbox->id}/transport-result";
        $this->signedAdapterPost($resultPath, [
            'claim_token' => str_repeat('x', 64),
            'accepted_by_gateway' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('claim_token');
        $this->signedAdapterPost($resultPath, [
            'claim_token' => $claim->json('claim_token'),
            'accepted_by_gateway' => true,
        ])->assertOk()->assertJsonPath('status', 'awaiting_ack');
        $this->assertSame('delivered', $outbox->fresh()->status);

        $ackXml = str_replace(
            'E2B-1-PV20260001-V1-ABCDEF1234567890',
            $transmission->message_identifier,
            file_get_contents(base_path('tests/Fixtures/e2b/ack-aa.xml')),
        );
        $this->signedAdapterPost("/api/regulated-adapter/e2b/{$transmission->id}/acknowledgement", [
            'ack_xml' => $ackXml,
        ])->assertOk()->assertJsonPath('status', 'ack')->assertJsonPath('ack_code', 'ACK');

        $packageResponse = $this->actingAs($submitter)->postJson("/regulated/studies/{$study->id}/reporting-packages", [
            'package_type' => 'dsur', 'reporting_period_from' => '2026-07-01',
            'reporting_period_to' => '2026-07-13', 'data_cutoff_at' => $reportingCutoff->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $package = RegulatedReportingPackage::query()->findOrFail($packageResponse->json('id'));
        $messageAtCutoff = $package->listing_snapshot['cases'][0]['messages'][0];
        $this->assertSame(1, $package->counts_snapshot['e2b_messages']);
        $this->assertSame(0, $package->counts_snapshot['e2b_acknowledged']);
        $this->assertSame('queued', $messageAtCutoff['status']);
        $this->assertNull($messageAtCutoff['ack_code']);
        $this->assertSame([], $messageAtCutoff['receipt_hashes']);
        $this->assertSame([], $package->source_hashes['e2b_receipts']);
        $this->assertSame(0, $package->listing_snapshot['_snapshot_boundary']['e2b_receipt_id']);

        [, $otherStudy] = $this->domain();
        $investigatorAssessmentRow = DB::table('regulated_safety_assessments')
            ->where('safety_case_version_id', $version->id)->where('assessment_type', 'investigator')->first();
        $medicalReviewRow = DB::table('regulated_safety_medical_reviews')
            ->where('safety_case_version_id', $version->id)->first();
        $this->assertNotNull($investigatorAssessmentRow);
        $this->assertNotNull($medicalReviewRow);

        $this->assertRawInsertRejected('regulated_safety_case_versions', $version->id, [
            'uuid' => (string) Str::uuid(), 'version' => 3,
            'payload_sha256' => hash('sha256', 'raw-version-gap'),
        ], 'invalid canonical safety version insert sequence or source scope');
        $this->assertRawInsertRejected('regulated_safety_case_versions', $version->id, [
            'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id, 'version' => 2,
            'version_type' => 'correction', 'payload_sha256' => hash('sha256', 'raw-cross-study-version'),
        ], 'safety version');
        $this->assertRawInsertRejected('regulated_safety_assessments', $investigatorAssessmentRow->id, [
            'uuid' => (string) Str::uuid(), 'assessment_type' => 'sponsor',
            'payload_sha256' => hash('sha256', 'raw-duplicate-assessor'),
        ], 'invalid or non-independent safety assessment insert');
        $this->assertRawInsertRejected('regulated_safety_medical_reviews', $medicalReviewRow->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => 2, 'decision' => 'rework',
            'reviewed_by' => $investigator->id, 'payload_sha256' => hash('sha256', 'raw-non-independent-review'),
        ], 'invalid or non-independent safety medical review insert');
        $this->assertRawInsertRejected('regulated_susar_snapshots', $snapshot->id, [
            'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id,
            'payload_sha256' => hash('sha256', 'raw-cross-study-susar'),
        ], 'invalid SUSAR snapshot source state or study scope');
        $this->assertRawInsertRejected('regulated_e2b_transmissions', $transmission->id, [
            'uuid' => (string) Str::uuid(), 'message_identifier' => 'RAW-TERMINAL-E2B',
            'payload_sha256' => hash('sha256', 'raw-terminal-e2b'),
        ], 'invalid E2B transmission insert state or safety source scope');
        $this->assertRawInsertRejected('regulated_e2b_transmissions', $transmission->id, [
            'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id,
            'message_identifier' => 'RAW-CROSS-STUDY-E2B', 'status' => 'draft', 'attempts' => 0,
            'next_attempt_at' => null, 'last_error' => null, 'ack_code' => null, 'ack_message' => null,
            'acknowledged_at' => null, 'approved_by' => null, 'approved_at' => null,
            'queued_by' => null, 'queued_at' => null, 'payload_sha256' => hash('sha256', 'raw-cross-study-e2b'),
        ], 'invalid E2B transmission insert state or safety source scope');
        $this->assertRawInsertRejected('regulated_e2b_outbox', $outbox->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => 2, 'idempotency_key' => (string) Str::uuid(),
        ], 'invalid E2B outbox insert state or sequence');

        $otherRunId = DB::table('regulated_pv_reconciliation_runs')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id,
            'period_from' => '2026-07-01', 'period_to' => '2026-07-12', 'source_system' => 'RAW-OTHER-PV',
            'source_snapshot' => '{}', 'source_snapshot_sha256' => hash('sha256', 'raw-other-study-run'),
            'signing_key_id' => 'raw-test', 'signature_algorithm' => 'ed25519', 'detached_signature' => 'raw-signature',
            'line_count' => 1, 'unresolved_count' => 1, 'status' => 'open', 'performed_by' => $submitter->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertRawWriteRejected(fn () => DB::table('regulated_pv_reconciliation_items')->insert([
            'uuid' => (string) Str::uuid(), 'reconciliation_run_id' => $otherRunId, 'sequence' => 1,
            'case_number' => $case->case_number, 'safety_case_version_id' => $version->id,
            'e2b_transmission_id' => $transmission->id, 'external_message_identifier' => $transmission->message_identifier,
            'external_ack_code' => 'ACK', 'local_ack_code' => 'ACK', 'discrepancy_type' => 'cross_study_source',
            'status' => 'open', 'owner_id' => $submitter->id, 'due_at' => now()->addDay(),
            'source_line_snapshot' => '{}', 'source_line_sha256' => hash('sha256', 'raw-cross-study-pv-item'),
            'created_at' => now(), 'updated_at' => now(),
        ]), 'invalid PV reconciliation item insert state, sequence or study scope');

        try {
            DB::table('regulated_safety_case_versions')->where('id', $version->id)->update([
                'payload_sha256' => str_repeat('0', 64),
            ]);
            $this->fail('Expected database-level append-only safety evidence protection.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_outbox_retries_with_a_lease_and_moves_to_dead_letter_at_the_attempt_limit(): void
    {
        $this->travelTo('2026-07-13 12:00:00');
        config()->set('services.e2b_adapter.identifier', 'qualified-pv-adapter-test');
        config()->set('services.e2b_adapter.shared_secret', str_repeat('profile-b-secret-', 3));
        config()->set('services.e2b_adapter.max_attempts', 2);
        config()->set('services.e2b_adapter.retry_base_seconds', 5);
        config()->set('services.e2b_adapter.claim_lease_seconds', 30);
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'retry-investigator@example.test', $site);
        $sponsor = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'retry-sponsor@example.test');
        $reviewer = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'retry-reviewer@example.test');
        $submitter = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'retry-submitter@example.test');
        $this->profile($study);
        $this->grant($study, $investigator, RegulatedAccessService::PV_CASE, $grantor, $site);
        foreach ([$sponsor, $reviewer, $submitter] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::PV_CASE, $grantor);
        }
        foreach ([$sponsor, $submitter] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::PV_TRANSMIT, $grantor);
        }
        $case = $this->safetyCase($study, $subject, $submitter);
        $version = app(SafetyCaseV2Service::class)
            ->createVersion($case, $investigator, $this->versionPayload());
        app(SafetyCaseV2Service::class)->assess($version, $investigator, [
            'assessment_type' => 'investigator', 'serious' => true,
            'seriousness_criteria' => ['hospitalization'], 'causality' => 'possible',
            'expectedness' => 'unexpected', 'rationale' => 'The investigator considers the event possibly related and unexpected.',
        ]);
        app(SafetyCaseV2Service::class)->assess($version, $sponsor, [
            'assessment_type' => 'sponsor', 'serious' => true,
            'seriousness_criteria' => ['hospitalization'], 'causality' => 'probable',
            'expectedness' => 'unexpected', 'rationale' => 'The sponsor considers the event probably related and unexpected.',
        ]);
        app(SafetyCaseV2Service::class)->medicalReview($version, $reviewer, [
            'decision' => 'approved', 'notes' => 'Independent medical review approves the frozen case for reporting.',
        ]);
        $snapshot = app(SafetyCaseV2Service::class)->finalizeSusar($version, $reviewer);
        $service = app(E2bTransmissionService::class);
        $transmission = $service->draftFromSusar($snapshot, $submitter, 'EVHUMAN-RETRY');
        $service->approve($transmission, $sponsor);
        $service->queue($transmission, $sponsor);
        $outbox = E2bOutbox::query()->sole();

        $claim = $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertOk();
        $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertNoContent();
        $path = "/api/regulated-adapter/e2b/outbox/{$outbox->id}/transport-result";
        $this->signedAdapterPost($path, [
            'claim_token' => $claim->json('claim_token'),
            'accepted_by_gateway' => false,
            'error' => 'Gateway timeout before acceptance.',
        ])->assertOk()->assertJsonPath('status', 'queued');
        $this->assertSame('pending', $outbox->fresh()->status);

        $this->travel(6)->seconds();
        $secondClaim = $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertOk()
            ->assertJsonPath('outbox_uuid', $outbox->uuid)
            ->assertJsonPath('attempt', 2);
        $this->signedAdapterPost($path, [
            'claim_token' => $secondClaim->json('claim_token'),
            'accepted_by_gateway' => false,
            'error' => 'Gateway rejected delivery after the final retry.',
        ])->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame('dead_letter', $outbox->fresh()->status);
        $this->assertNotNull($outbox->fresh()->dead_lettered_at);

        config()->set('services.e2b_adapter.max_attempts', 1);
        $service->queue($transmission->fresh(), $sponsor);
        $crashedClaim = E2bOutbox::query()->where('transmission_id', $transmission->id)
            ->latest('sequence')->firstOrFail();
        $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertOk()
            ->assertJsonPath('outbox_uuid', $crashedClaim->uuid)
            ->assertJsonPath('attempt', 1);
        $this->travel(31)->seconds();
        $this->signedAdapterPost('/api/regulated-adapter/e2b/outbox/claim', [])->assertNoContent();
        $this->assertSame('dead_letter', $crashedClaim->fresh()->status);
        $this->assertNotNull($crashedClaim->fresh()->dead_lettered_at);
    }

    #[Group('postgres')]
    public function test_postgres_rejects_raw_mutation_of_a_canonical_safety_version(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity test.');
        }
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'pg-safety-v2@example.test', $site);
        $this->profile($study);
        $this->grant($study, $investigator, RegulatedAccessService::PV_CASE, $grantor, $site);
        $case = $this->safetyCase($study, $subject, $grantor);
        $version = app(SafetyCaseV2Service::class)->createVersion($case, $investigator, $this->versionPayload());

        $this->expectException(QueryException::class);
        DB::table('regulated_safety_case_versions')->where('id', $version->id)->update([
            'payload_sha256' => str_repeat('0', 64),
        ]);
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Safety v2 Sponsor',
            'slug' => 'safety-v2-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $grantor = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Grant Approver',
            'email' => Str::lower(Str::random(8)).'@grantor.test', 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'PV2-'.Str::upper(Str::random(5)), 'protocol_number' => 'PV2-'.Str::upper(Str::random(8)),
            'title' => 'Safety v2 test', 'sponsor_name' => 'Safety v2 Sponsor',
            'status' => 'active', 'released_at' => now(), 'created_by' => $grantor->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $grantor->id, 'study_site_id' => null,
            'role' => StudyRole::SponsorAdmin, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Site PL01', 'country_code' => 'PL', 'status' => 'active',
            'timezone' => 'Europe/Warsaw', 'activated_at' => now(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-001', 'status' => 'active', 'screened_at' => now()->subMonth(),
            'enrolled_at' => now()->subMonth(), 'created_by' => $grantor->id,
        ]);

        return [$tenant, $study, $site, $subject, $grantor];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $email, ?StudySite $site = null): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::Member, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);

        return $user;
    }

    private function profile(Study $study): RegulatedStudyProfile
    {
        [$configurer, $approver] = $this->trustManagers($study);
        $profile = app(RegulatedProfileService::class)->configure($study, $configurer, 'B', [
            'ctr_pv' => true, 'e2b_r3' => true, 'rtms' => false,
            'imp_accountability' => false, 'mdr' => false, 'ivdr' => false,
        ]);

        return app(RegulatedProfileService::class)->activate($profile, $approver);
    }

    private function grant(Study $study, User $user, string $scope, User $grantor, ?StudySite $site = null): RegulatedAccessGrant
    {
        [$requester, $approver] = $this->trustManagers($study);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $user, $requester, [
            'study_site_id' => $site?->id, 'scope' => $scope,
            'training_evidence_reference' => 'test-lms:'.$user->id.':'.$scope,
            'expires_at' => now()->addYear(),
        ]);

        return app(RegulatedProfileService::class)->approveGrant($grant, $approver, 'Clinical!Password2026');
    }

    /** @return array{User,User} */
    private function trustManagers(Study $study): array
    {
        $managers = StudyMembership::query()->with('user')->where('study_id', $study->id)
            ->whereNull('study_site_id')->where('is_active', true)
            ->whereIn('role', [StudyRole::SponsorAdmin, StudyRole::DataManager])->get()->pluck('user');
        if ($managers->count() < 2) {
            $managers->push($this->member(
                Tenant::query()->findOrFail($study->tenant_id),
                $study,
                StudyRole::DataManager,
                'trust-manager-'.Str::random(8).'@example.test',
            ));
        }

        return [$managers->values()[0], $managers->values()[1]];
    }

    private function safetyCase(Study $study, Subject $subject, User $creator): RegulatedSafetyCase
    {
        $event = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id, 'event_number' => 'SAE-001',
            'type' => 'sae', 'term' => 'Anaphylactic reaction',
            'narrative' => 'Acute reaction following administration of the investigational product.',
            'severity' => 'severe', 'serious' => true, 'seriousness_criteria' => ['life_threatening'],
            'causality' => 'possible', 'expectedness' => 'unexpected', 'outcome' => 'recovering',
            'onset_at' => now()->subDay(), 'reported_at' => now()->subHours(2), 'status' => 'open',
        ]);
        $awarenessAt = now('UTC')->subHours(2);
        $initial = [
            'case_number' => 'PV-2026-0001', 'subject_key' => $subject->subject_key,
            'classification' => 'sae', 'causality' => 'possible', 'expectedness' => 'unexpected',
            'outcome' => 'recovering', 'sponsor_awareness_at' => $awarenessAt->toIso8601String(),
        ];

        return RegulatedSafetyCase::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'safety_event_id' => $event->id,
            'subject_id' => $subject->id, 'case_number' => 'PV-2026-0001', 'classification' => 'sae',
            'causality' => 'possible', 'expectedness' => 'unexpected', 'outcome' => 'recovering',
            'seriousness_criteria' => ['life_threatening'], 'sponsor_awareness_at' => $awarenessAt,
            'initial_due_at' => $awarenessAt->copy()->addDay(), 'deadline_policy_version' => 'legacy-source-v1',
            'status' => 'open', 'version' => 1, 'initial_snapshot' => $initial,
            'payload_sha256' => hash('sha256', CanonicalJson::encode($initial)), 'created_by' => $creator->id,
        ]);
    }

    private function versionPayload(): array
    {
        return [
            'patient' => ['sex' => 'F', 'age' => 42, 'age_unit' => 'a'],
            'reporter' => ['qualification' => 'physician', 'country_code' => 'PL'],
            'reaction' => [
                'narrative' => 'Acute anaphylactic reaction after administration with clinically documented recovery.',
                'meddra_code' => '10002198', 'meddra_version' => '27.1',
            ],
            'suspect_products' => [[
                'product_name' => 'Investigational Product A', 'active_substance' => 'Substance A',
                'product_code' => 'IMP-A', 'dose' => 50, 'dose_unit' => 'mg',
                'route' => 'oral', 'action_taken' => 'drug_withdrawn',
            ]],
            'source_references' => ['source-note:SAE-001'],
        ];
    }

    private function signedAdapterPost(string $path, array $payload, ?string $nonce = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now('UTC')->getTimestamp();
        $nonce ??= 'e2b_'.Str::random(24);
        $signed = implode("\n", [$timestamp, $nonce, 'POST', $path, hash('sha256', $body)]);
        $signature = base64_encode(hash_hmac(
            'sha256',
            $signed,
            (string) config('services.e2b_adapter.shared_secret'),
            true,
        ));

        return $this->call('POST', $path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_E2B_ADAPTER_ID' => (string) config('services.e2b_adapter.identifier'),
            'HTTP_X_E2B_TIMESTAMP' => $timestamp,
            'HTTP_X_E2B_NONCE' => $nonce,
            'HTTP_X_E2B_SIGNATURE' => $signature,
        ], $body);
    }

    private function assertRawInsertRejected(string $table, int $sourceId, array $overrides, string $message): void
    {
        $row = (array) DB::table($table)->where('id', $sourceId)->first();
        unset($row['id']);
        $this->assertRawWriteRejected(
            fn () => DB::table($table)->insert(array_replace($row, $overrides)),
            $message,
        );
    }

    private function assertRawWriteRejected(callable $write, string $message): void
    {
        try {
            DB::transaction(function () use ($write): void {
                $write();
            });
            $this->fail('Expected a database insert gate to reject the raw write.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
