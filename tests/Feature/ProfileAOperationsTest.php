<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormExpectation;
use App\Models\CrfFormInstance;
use App\Models\EligibilityAssessment;
use App\Models\RegulatedSafetyCase;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VisitTemplate;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Clinical\LegacyStudyBuildBindingService;
use App\Services\Clinical\StudyBuildReleaseService;
use App\Services\Clinical\StudyCloseoutService;
use App\Services\Clinical\SubjectEnrollmentService;
use App\Services\Clinical\VisitExpectationService;
use App\Services\Crf\CrfDataService;
use App\Services\Crf\CrfSignatureService;
use App\Services\DataManagement\ClinicalReconstructionPackageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProfileAOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_build_scoped_icf_materialization_expectations_signature_v2_and_closeout_round_trip(): void
    {
        [$study, $site, $subject, $investigator, $dataManager, $sponsor, $form] = $this->fixture();
        $consent = $this->consent($subject, $investigator);
        $this->assertNotNull($consent->decision_evidence_sha256);
        EligibilityAssessment::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'criteria_version' => 'v1',
            'eligible' => true,
            'responses' => [],
            'attestation' => 'Eligibility confirmed',
            'assessed_by' => $investigator->id,
            'assessed_at' => now(),
        ]);

        app(SubjectEnrollmentService::class)->enroll($subject, $investigator, $this->request($investigator));
        $subject->refresh();
        $visits = SubjectVisit::query()->where('subject_id', $subject->id)->get();
        $this->assertCount(1, $visits);
        $this->assertSame('scheduled', $visits->first()->visit_type);
        $this->assertNotNull($visits->first()->materialization_key);
        $this->assertDatabaseCount('crf_form_expectations', 1);
        app(VisitExpectationService::class)->materializeSubject($subject, $investigator, $this->request($investigator));
        $this->assertDatabaseCount('subject_visits', 1);
        $this->assertDatabaseCount('crf_form_expectations', 1);

        $instance = CrfFormInstance::query()->where('crf_form_id', $form->id)->firstOrFail();
        $this->expectValidation(
            fn () => app(VisitExpectationService::class)->assertVisitCompletable($visits->first()),
            'expectations',
        );
        $request = $this->request($investigator);
        $instance = app(CrfDataService::class)->save($instance, ['value' => 7], 0, null, $investigator, $request);
        $instance = app(CrfDataService::class)->complete($instance, $investigator, $request);
        $expectation = CrfFormExpectation::query()->firstOrFail();
        $this->assertNotNull($expectation->fulfilled_at);
        app(VisitExpectationService::class)->assertVisitCompletable($visits->first());

        $signature = app(CrfSignatureService::class)->sign(
            $instance,
            $investigator,
            'secret-pass',
            'investigator_approval',
            $this->request($investigator),
        );
        $this->assertSame(2, $signature->signature_version);
        $this->assertSame($investigator->uuid, $signature->signer_uuid_snapshot);
        $this->assertSame($site->uuid, $signature->signer_site_uuid_snapshot);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature->signature_sha256);
        app(CrfSignatureService::class)->sign(
            $instance->fresh(),
            $dataManager,
            'secret-pass',
            'data_management_approval',
            $this->request($dataManager),
        );
        $instance = app(CrfDataService::class)->lock(
            $instance->fresh(),
            $dataManager,
            'Data review and signatures complete',
            $this->request($dataManager),
        );
        $this->assertSame('locked', $instance->status->value);

        $closeout = app(StudyCloseoutService::class);
        $snapshot = $closeout->prepare(
            $study->fresh(),
            $dataManager,
            'secret-pass',
            'All controlled closeout prerequisites were verified',
            $this->request($dataManager),
        );
        foreach ([
            'integration_reconciliation_pending_or_exception',
            'participant_evidence_staged_or_quarantined',
            'medical_coding_proposed',
            'safety_cases_initial_not_finalized',
            'safety_cases_missing_canonical_version',
            'safety_followups_missing_canonical_version',
            'safety_versions_missing_assessment_pair',
            'safety_versions_missing_approved_medical_review',
            'safety_versions_missing_susar_decision',
            'susar_decisions_missing_acknowledged_e2b',
            'e2b_transmissions_not_acknowledged',
            'e2b_outbox_not_delivered',
            'pv_reconciliations_unapproved',
            'pv_v2_open_items',
            'imp_shipments_quarantined',
            'imp_reconciliations_unapproved',
            'blind_break_retrospective_reviews_pending',
            'mdr_reportability_pending',
            'mdr_capas_open',
            'ivdr_result_sources_pending',
            'ivdr_analysis_snapshots_draft',
            'monitoring_findings_not_closed',
            'monitoring_capas_not_verified',
        ] as $emptyCrossProfileGate) {
            $this->assertSame(0, $snapshot->snapshot['counts'][$emptyCrossProfileGate]);
        }
        $approval = $closeout->approve(
            $snapshot,
            $sponsor,
            'secret-pass',
            'I independently attest that the immutable closeout manifest is complete.',
            $this->request($sponsor),
        );
        $this->assertNotSame($snapshot->made_by, $approval->approved_by);
        $this->assertSame($snapshot->id, $closeout->assertApprovedForLock($study->fresh())->id);

        $packages = app(ClinicalReconstructionPackageService::class);
        $package = $packages->buildForStudy($study->fresh());
        $this->assertTrue($packages->verify($package)['valid']);
        $import = $packages->stage($study->tenant, $study, $package, $sponsor);
        $this->assertSame('verified', $import->status);
        $otherStudy = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $study->tenant_id,
            'code' => 'OTHER-'.Str::upper(Str::random(5)),
            'protocol_number' => 'OTHER-PROT-'.Str::upper(Str::random(5)),
            'title' => 'Other reconstruction target', 'sponsor_name' => 'Sponsor',
            'status' => 'draft', 'protocol_version' => 1, 'created_by' => $sponsor->id,
        ]);
        $wrongTarget = $packages->stage($study->tenant, $otherStudy, $package, $sponsor);
        $this->assertSame('rejected', $wrongTarget->status);
        $this->assertContains(
            'Reconstruction package belongs to another target study.',
            $wrongTarget->verification_result['errors'],
        );
        $this->assertDatabaseCount('crf_form_instances', 1);
    }

    public function test_current_effective_icf_and_open_reconsent_fail_closed(): void
    {
        [$study, , $subject, $investigator] = $this->fixture();
        $this->expectValidation(
            fn () => app(ActiveConsentGate::class)->assertActive($subject),
            'consent',
        );
        $this->consent($subject, $investigator);
        $this->assertNotNull(app(ActiveConsentGate::class)->assertActive($subject));

        $amendmentId = DB::table('protocol_amendments')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'sequence' => 1,
            'from_version' => 1, 'to_version' => 2, 'title' => 'A2', 'summary' => 'A2',
            'base_snapshot' => '{}', 'proposed_snapshot' => '{}', 'diff' => '{}', 'impact_analysis' => '{}',
            'risk_level' => 'medium', 'requires_reconsent' => false, 'reconsent_due_days' => 30,
            'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $requirement = app(ActiveConsentGate::class)->currentRequirement($subject);
        DB::table('reconsent_tasks')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'protocol_amendment_id' => $amendmentId, 'subject_id' => $subject->id,
            'consent_document_id' => $requirement->consent_document_id, 'status' => 'pending',
            'due_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->expectValidation(
            fn () => app(ActiveConsentGate::class)->assertActive($subject->fresh()),
            'consent',
        );
    }

    public function test_raw_sql_fabricated_closeout_cannot_authorize_database_lock(): void
    {
        [$study, , , , $dataManager, $sponsor] = $this->fixture();
        $build = $study->activeBuildRelease()->firstOrFail();
        $now = now('UTC')->startOfSecond();
        $fakeGate = [];
        $fakePackage = [];
        $snapshotSha = hash('sha256', CanonicalJson::encode($fakeGate));
        $reconstructionSha = hash('sha256', CanonicalJson::encode($fakePackage));
        $manifest = [
            'contract' => 'clinic-closeout-manifest.v1',
            'study_uuid' => $study->uuid,
            'study_build_uuid' => $build->uuid,
            'study_build_manifest_sha256' => $build->manifest_sha256,
            'lock_generation' => 1,
            'gate_snapshot_sha256' => $snapshotSha,
            'reconstruction_package_sha256' => $reconstructionSha,
            'reconstruction_manifest_sha256' => str_repeat('d', 64),
        ];
        $manifestSha = hash('sha256', CanonicalJson::encode($manifest));
        $snapshotId = DB::table('study_closeout_snapshots')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $build->id, 'lock_generation' => 1,
            'snapshot' => Crypt::encryptString(CanonicalJson::encode($fakeGate)),
            'snapshot_sha256' => $snapshotSha,
            'reconstruction_package' => Crypt::encryptString(CanonicalJson::encode($fakePackage)),
            'reconstruction_sha256' => $reconstructionSha,
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'manifest_sha256' => $manifestSha,
            'reason' => 'Raw SQL fabrication must never authorize a clinical lock.',
            'made_by' => $dataManager->id, 'made_at' => $now, 'created_at' => $now,
        ]);
        DB::table('study_closeout_approvals')->insert([
            'uuid' => (string) Str::uuid(), 'study_closeout_snapshot_id' => $snapshotId,
            'study_id' => $study->id, 'approved_by' => $sponsor->id,
            'authentication_method' => 'password_reauthentication', 'authenticated_at' => $now,
            'attestation' => 'A forged terminal hash must be recomputed before it can be consumed.',
            'snapshot_sha256' => $snapshotSha, 'manifest_sha256' => $manifestSha,
            'approval_sha256' => str_repeat('e', 64), 'approved_at' => $now, 'created_at' => $now,
        ]);

        $this->expectValidation(
            fn () => app(StudyCloseoutService::class)->assertApprovedForLock($study->fresh()),
            'closeout',
        );
    }

    public function test_incomplete_safety_case_state_graph_blocks_closeout_before_e2b_exists(): void
    {
        [$study, , $subject, , $dataManager] = $this->fixture();
        $event = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'event_number' => 'SAE-CLOSEOUT-1', 'type' => 'sae', 'term' => 'Serious event',
            'narrative' => 'Controlled safety fixture', 'severity' => 'severe', 'serious' => true,
            'seriousness_criteria' => ['hospitalization'], 'causality' => 'possible',
            'expectedness' => 'unexpected', 'outcome' => 'recovering', 'onset_at' => now()->subDay(),
            'reported_at' => now()->subDay(), 'status' => 'open', 'reported_by' => $dataManager->id,
        ]);
        RegulatedSafetyCase::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'safety_event_id' => $event->id,
            'subject_id' => $subject->id, 'case_number' => 'CASE-CLOSEOUT-1', 'classification' => 'sae',
            'causality' => 'possible', 'expectedness' => 'unexpected', 'outcome' => 'recovering',
            'seriousness_criteria' => ['hospitalization'], 'sponsor_awareness_at' => now()->subDay(),
            'initial_due_at' => now()->addDay(), 'deadline_policy_version' => 'fixture-v1',
            'status' => 'open', 'version' => 1, 'initial_snapshot' => ['case' => 'incomplete'],
            'payload_sha256' => hash('sha256', CanonicalJson::encode(['case' => 'incomplete'])),
            'created_by' => $dataManager->id,
        ]);

        try {
            app(StudyCloseoutService::class)->prepare(
                $study->fresh(), $dataManager, 'secret-pass',
                'Incomplete safety workflow must block closeout.', $this->request($dataManager),
            );
            $this->fail('Expected incomplete safety workflow to block closeout.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['closeout'][0] ?? '';
            $this->assertStringContainsString('safety_cases_initial_not_finalized=1', $message);
            $this->assertStringContainsString('safety_cases_missing_canonical_version=1', $message);
        }
    }

    public function test_reconstruction_package_contains_deterministic_cross_profile_evidence_manifests(): void
    {
        [$study, $site, $subject, , $dataManager, $sponsor] = $this->fixture();
        $pvReconciliationId = DB::table('regulated_pv_reconciliations')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'period_from' => now()->subMonth()->toDateString(), 'period_to' => now()->toDateString(),
            'external_source' => 'safety-database', 'edc_case_count' => 0, 'external_case_count' => 0,
            'discrepancies' => json_encode([], JSON_THROW_ON_ERROR), 'status' => 'matched',
            'evidence_sha256' => str_repeat('b', 64), 'performed_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('regulated_pv_reconciliations')->where('id', $pvReconciliationId)->update([
            'status' => 'approved', 'approved_by' => $sponsor->id, 'approved_at' => now(), 'updated_at' => now(),
        ]);
        $deviceId = DB::table('regulated_devices')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'device_identifier' => 'DEVICE-EVIDENCE-1', 'name' => 'Investigational device',
            'manufacturer' => 'Manufacturer', 'status' => 'active', 'registered_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('regulated_device_incidents')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'device_id' => $deviceId,
            'subject_id' => $subject->id, 'study_site_id' => $site->id, 'incident_number' => 'INC-EVIDENCE-1',
            'type' => 'malfunction', 'description' => 'Closed non-reportable incident', 'severity' => 'minor',
            'serious' => false, 'causality' => 'unlikely', 'reportability' => 'not_reportable',
            'occurred_at' => now()->subDay(), 'awareness_at' => now()->subDay(),
            'deadline_policy_version' => 'mdr-v1', 'status' => 'closed', 'reported_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('regulated_specimens')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'study_site_id' => $site->id, 'accession_number' => 'SPEC-EVIDENCE-1', 'specimen_type' => 'plasma',
            'collected_at' => now()->subHour(), 'status' => 'received', 'custody_hash' => str_repeat('d', 64),
            'created_by' => $dataManager->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $monitoringPlanId = $this->monitoringPlan($study, $dataManager, $sponsor);
        $findingId = DB::table('monitoring_findings')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'monitoring_plan_release_id' => $monitoringPlanId, 'finding_number' => 'MON-EVIDENCE-1',
            'category' => 'protocol', 'severity' => 'low', 'status' => 'open',
            'title' => 'Evidence-index finding', 'description' => 'Open evidence indexed without payload disclosure.',
            'owner_id' => $dataManager->id, 'due_at' => now()->addWeek(), 'lifecycle_version' => 1,
            'opened_by' => $dataManager->id, 'opened_at' => now(), 'last_event_hash' => str_repeat('e', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('monitoring_finding_events')->insert([
            'uuid' => (string) Str::uuid(), 'monitoring_finding_id' => $findingId, 'sequence' => 1,
            'action' => 'opened', 'status_after' => 'open', 'lifecycle_version' => 1,
            'actor_id' => $dataManager->id, 'reason' => 'Evidence index test',
            'payload' => json_encode(['finding_number' => 'MON-EVIDENCE-1'], JSON_THROW_ON_ERROR),
            'occurred_at' => now(), 'event_hash' => str_repeat('e', 64), 'created_at' => now(),
        ]);

        $service = app(ClinicalReconstructionPackageService::class);
        $package = $service->buildForStudy($study->fresh());
        $secondPackage = $service->buildForStudy($study->fresh());

        $this->assertSame($package, $secondPackage);
        $this->assertSame('clinic-reconstruction.v2', $package['contract']);
        $this->assertSame($package['datasets_root_sha256'], $package['manifest']['datasets_root_sha256']);
        $this->assertSame('approved', $package['datasets']['b.regulated_pv_reconciliations']['records'][0]['state']['status']);
        $this->assertSame(str_repeat('b', 64), $package['datasets']['b.regulated_pv_reconciliations']['records'][0]['payload']['evidence_sha256']);
        $this->assertSame('not_reportable', $package['datasets']['c.regulated_device_incidents']['records'][0]['payload']['reportability']);
        $this->assertSame(
            DB::table('regulated_devices')->where('id', $deviceId)->value('uuid'),
            $package['datasets']['c.regulated_device_incidents']['records'][0]['refs']['device_uuid'],
        );
        $this->assertSame(str_repeat('d', 64), $package['datasets']['d.regulated_specimens']['records'][0]['payload']['custody_hash']);
        $this->assertSame('open', $package['datasets']['common.monitoring_findings']['records'][0]['state']['status']);
        $this->assertTrue($service->verify($package)['valid']);

        $tampered = $package;
        $tampered['datasets']['b.regulated_pv_reconciliations']['records'][0]['state']['status'] = 'open';
        $verification = $service->verify($tampered);
        $this->assertFalse($verification['valid']);
        $this->assertContains(
            'Reconstruction record hash mismatch for b.regulated_pv_reconciliations.',
            $verification['errors'],
        );
    }

    public function test_cross_profile_unresolved_records_block_closeout_with_explicit_counts(): void
    {
        [$study, $site, $subject, , $dataManager, $sponsor] = $this->fixture();
        DB::table('regulated_pv_reconciliations')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'period_from' => now()->subMonth()->toDateString(), 'period_to' => now()->toDateString(),
            'external_source' => 'safety-database', 'edc_case_count' => 1, 'external_case_count' => 1,
            'discrepancies' => json_encode([], JSON_THROW_ON_ERROR), 'status' => 'open',
            'evidence_sha256' => str_repeat('1', 64), 'performed_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('regulated_imp_reconciliations')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'reconciliation_type' => 'closeout',
            'cutoff_at' => now(), 'counts_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'unresolved_items' => json_encode([], JSON_THROW_ON_ERROR), 'unresolved_count' => 0,
            'snapshot_sha256' => str_repeat('2', 64), 'status' => 'ready', 'prepared_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $deviceId = DB::table('regulated_devices')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'device_identifier' => 'DEVICE-BLOCK-1', 'name' => 'Investigational device',
            'manufacturer' => 'Manufacturer', 'status' => 'active', 'registered_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('regulated_device_incidents')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'device_id' => $deviceId,
            'subject_id' => $subject->id, 'study_site_id' => $site->id, 'incident_number' => 'INC-BLOCK-1',
            'type' => 'malfunction', 'description' => 'Pending reportability', 'severity' => 'major',
            'serious' => true, 'causality' => 'possible', 'reportability' => 'pending_assessment',
            'occurred_at' => now()->subDay(), 'awareness_at' => now()->subDay(),
            'deadline_policy_version' => 'mdr-v1', 'status' => 'open', 'reported_by' => $dataManager->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $monitoringPlanId = $this->monitoringPlan($study, $dataManager, $sponsor);
        $findingId = DB::table('monitoring_findings')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'monitoring_plan_release_id' => $monitoringPlanId, 'finding_number' => 'MON-BLOCK-1',
            'category' => 'protocol', 'severity' => 'critical', 'status' => 'open',
            'title' => 'Blocking monitoring finding', 'description' => 'Must be closed before closeout.',
            'owner_id' => $dataManager->id, 'due_at' => now(), 'lifecycle_version' => 1,
            'opened_by' => $dataManager->id, 'opened_at' => now(), 'last_event_hash' => str_repeat('3', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('monitoring_finding_events')->insert([
            'uuid' => (string) Str::uuid(), 'monitoring_finding_id' => $findingId, 'sequence' => 1,
            'action' => 'opened', 'status_after' => 'open', 'lifecycle_version' => 1,
            'actor_id' => $dataManager->id, 'reason' => 'Closeout blocker test',
            'payload' => json_encode(['finding_number' => 'MON-BLOCK-1'], JSON_THROW_ON_ERROR),
            'occurred_at' => now(), 'event_hash' => str_repeat('3', 64), 'created_at' => now(),
        ]);

        try {
            app(StudyCloseoutService::class)->buildGateSnapshot($study->fresh());
            $this->fail('Expected cross-profile closeout blockers.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['closeout'][0];
            $this->assertStringContainsString('pv_reconciliations_unapproved=1', $message);
            $this->assertStringContainsString('imp_reconciliations_unapproved=1', $message);
            $this->assertStringContainsString('mdr_reportability_pending=1', $message);
            $this->assertStringContainsString('monitoring_findings_not_closed=1', $message);
        }
    }

    public function test_legacy_binding_plan_is_hashed_approved_and_applies_only_unambiguous_bindings(): void
    {
        [$study, , $subject, $investigator, $dataManager, $sponsor, $form, $template] = $this->fixture(false);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'visit_template_id' => $template->id, 'code' => 'LEGACY-V1', 'name' => 'Legacy visit',
            'sequence' => 50, 'visit_type' => 'scheduled', 'status' => 'planned',
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'subject_visit_id' => $visit->id, 'crf_form_id' => $form->id,
            'status' => 'not_started', 'source' => 'manual',
        ]);
        $this->activateBuild($study, $dataManager, $sponsor);

        $service = app(LegacyStudyBuildBindingService::class);
        $plan = $service->generate($study->fresh());
        $this->assertSame(0, $plan->issue_count);
        $this->assertSame(2, $plan->binding_count);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plan->plan_sha256);
        $this->expectValidation(fn () => $service->apply($plan), 'plan');
        $plan = $service->approve($plan, $sponsor);
        $plan = $service->apply($plan);
        $this->assertSame('applied', $plan->status);
        $this->assertNotNull($visit->fresh()->study_build_release_id);
        $this->assertSame($visit->fresh()->study_build_release_id, $instance->fresh()->study_build_release_id);
    }

    protected function fixture(bool $activate = true): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Profile A operations',
            'slug' => 'profile-a-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $investigator = $this->user($tenant, 'investigator');
        $dataManager = $this->user($tenant, 'data-manager');
        $sponsor = $this->user($tenant, 'sponsor');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'OPS-'.Str::upper(Str::random(5)), 'protocol_number' => 'OPS-001',
            'title' => 'Profile A operational study', 'phase' => 'III', 'therapeutic_area' => 'Cardiology',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'protocol_version' => 1,
            'created_by' => $investigator->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL-01',
            'name' => 'Site PL', 'country_code' => 'PL', 'timezone' => 'Europe/Warsaw',
            'status' => 'active', 'activated_at' => now(), 'principal_investigator_id' => $investigator->id,
        ]);
        $this->membership($study, $investigator, $site, 'investigator');
        $this->membership($study, $dataManager, null, 'data_manager');
        $this->membership($study, $sponsor, null, 'sponsor_admin');
        $schema = [
            'version' => 'clinic-crf.v1',
            'fields' => [['path' => 'value', 'label' => 'Value', 'type' => 'integer', 'required' => true]],
        ];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'VITALS',
            'name' => 'Vitals', 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'created_by' => $investigator->id, 'published_by' => $investigator->id, 'published_at' => now(),
        ]);
        $template = VisitTemplate::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'V1',
            'name' => 'Visit 1', 'sequence' => 1, 'day_offset' => 0,
            'window_before_days' => 0, 'window_after_days' => 1,
            'required' => true, 'repeating' => false, 'active' => true, 'created_by' => $investigator->id,
        ]);
        $template->forms()->attach($form->id, ['required' => true, 'display_order' => 1]);
        ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'country_code' => 'PL', 'language_code' => 'pl', 'consent_type' => 'main_icf',
            'version' => '1.0', 'title' => 'Main ICF PL', 'document_sha256' => str_repeat('a', 64),
            'status' => 'approved', 'requires_reconsent' => false, 'effective_from' => now()->subDay(),
            'created_by' => $investigator->id, 'approved_by' => $sponsor->id, 'approved_at' => now()->subDay(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUB-001', 'status' => 'screened', 'screened_at' => now()->subDay(),
            'attributes' => ['consent_language' => 'pl'], 'created_by' => $investigator->id,
        ]);
        if ($activate) {
            $this->activateBuild($study, $dataManager, $sponsor);
        }

        return [$study->fresh(), $site, $subject, $investigator, $dataManager, $sponsor, $form, $template];
    }

    protected function activateBuild(Study $study, User $maker, User $checker): void
    {
        $builds = app(StudyBuildReleaseService::class);
        $build = $builds->generate($study, $maker, $this->request($maker));
        $builds->approve($build, $checker, 'secret-pass', $this->request($checker));
        $study->refresh()->update(['status' => 'active', 'released_at' => now(), 'released_by' => $checker->id]);
    }

    protected function consent(Subject $subject, User $actor): SubjectConsent
    {
        $gate = app(ActiveConsentGate::class);
        $requirement = $gate->currentRequirement($subject, 'main_icf', 'pl', now(), $actor);
        $evidence = $gate->decisionEvidence($subject, $requirement, 'given', 'paper', now(), null);

        return SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'study_build_release_id' => $requirement->study_build_release_id,
            'study_build_consent_requirement_id' => $requirement->id,
            'consent_document_id' => $requirement->consent_document_id,
            'study_site_id' => $subject->study_site_id, 'country_code' => 'PL', 'language_code' => 'pl',
            'consent_type' => 'main_icf', 'document_version' => $requirement->document_version,
            'document_sha256' => $requirement->document_sha256, 'status' => 'given', 'method' => 'paper',
            'authentication_method' => 'identity_verified', 'authenticated_at' => now(),
            'decision_at' => now(), 'effective_at' => now(), 'recorded_by' => $actor->id,
            'decision_evidence' => $evidence,
            'decision_evidence_sha256' => hash('sha256', CanonicalJson::encode($evidence)),
        ]);
    }

    protected function membership(Study $study, User $user, ?StudySite $site, string $role): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addYear(),
        ]);
    }

    protected function user(Tenant $tenant, string $name): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'name' => $name, 'email' => $name.'-'.Str::random(5).'@example.test',
            'password' => 'secret-pass', 'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
    }

    protected function request(User $user): Request
    {
        $request = Request::create('/test', 'POST', ['reason' => 'Controlled Profile A operation']);
        $request->setUserResolver(fn (): User => $user);

        return $request;
    }

    protected function monitoringPlan(Study $study, User $maker, User $checker): int
    {
        $strategy = ['objective' => 'Closeout risk oversight', 'review_frequency_days' => 14];
        $metrics = [['key' => 'open_findings', 'warning_threshold' => 1, 'critical_threshold' => 1]];
        $planHash = hash('sha256', CanonicalJson::encode([
            'study_uuid' => $study->uuid,
            'study_build_release_id' => $study->active_study_build_release_id,
            'version' => 1,
            'strategy' => $strategy,
            'metric_definitions' => $metrics,
        ]));
        $planId = DB::table('monitoring_plan_releases')->insertGetId([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'study_build_release_id' => $study->active_study_build_release_id,
            'version' => 1, 'status' => 'draft',
            'strategy' => json_encode($strategy, JSON_THROW_ON_ERROR),
            'metric_definitions' => json_encode($metrics, JSON_THROW_ON_ERROR),
            'plan_sha256' => $planHash, 'created_by' => $maker->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('monitoring_plan_releases')->where('id', $planId)->update([
            'status' => 'approved', 'approved_by' => $checker->id, 'approved_at' => now(), 'updated_at' => now(),
        ]);

        return $planId;
    }

    protected function expectValidation(callable $operation, string $key): void
    {
        try {
            $operation();
            $this->fail('Expected validation error for '.$key.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }
}
