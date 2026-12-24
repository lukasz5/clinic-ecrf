<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\DeviceIncident;
use App\Models\E2bOutbox;
use App\Models\E2bReceipt;
use App\Models\ImpAccountabilityEntry;
use App\Models\PvReconciliation;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedDevice;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedStudyProfile;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\SafetyEvent;
use App\Models\SpecimenCustodyEvent;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\IvdrWorkflowService;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedExecutionReleaseService;
use App\Services\Regulated\RegulatedProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class RegulatedWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_regulated_access_requires_independent_request_approval_and_consistent_role_scope_site(): void
    {
        [$tenant, $study, $site] = $this->domain();
        $requester = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'access-requester@example.test');
        $approver = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'access-approver@example.test');
        $target = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'access-target@example.test');
        $readOnly = $this->member($tenant, $study, StudyRole::ReadOnly, 'access-readonly@example.test', $site);
        $this->profile($study, ['ctr_pv' => true, 'e2b_r3' => true]);

        $payload = [
            'user_id' => $target->id,
            'scope' => RegulatedAccessService::PV_TRANSMIT,
            'training_evidence_reference' => 'LMS:PV-E2B:certificate-2026-0001',
            'expires_at' => now()->addYear()->toIso8601String(),
        ];
        $this->actingAs($requester)->postJson("/regulated/studies/{$study->id}/access-grants", $payload)
            ->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('is_active', false)
            ->assertJsonMissingPath('training_evidence_reference');
        $grant = RegulatedAccessGrant::query()->sole();
        $this->assertFalse(app(RegulatedAccessService::class)->allowsScope(
            $target,
            $study,
            'e2b_r3',
            RegulatedAccessService::PV_TRANSMIT,
        ));
        $this->assertNotSame(
            $payload['training_evidence_reference'],
            \DB::table('regulated_access_grants')->where('id', $grant->id)->value('training_evidence_reference'),
        );

        $this->actingAs($requester)->postJson("/regulated/access-grants/{$grant->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        try {
            app(RegulatedProfileService::class)->approveGrant($grant, $target, 'Clinical!Password2026');
            $this->fail('Expected target-user approval rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $this->actingAs($target)->postJson("/regulated/access-grants/{$grant->id}/approve")
            ->assertForbidden();
        $this->actingAs($approver)->postJson("/regulated/access-grants/{$grant->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('is_active', true);
        $this->assertSame($approver->id, $grant->fresh()->training_confirmed_by);
        $this->assertTrue(app(RegulatedAccessService::class)->allowsScope(
            $target,
            $study,
            'e2b_r3',
            RegulatedAccessService::PV_TRANSMIT,
        ));

        $this->actingAs($requester)->postJson("/regulated/studies/{$study->id}/access-grants", [
            'user_id' => $readOnly->id,
            'study_site_id' => $site->id,
            'scope' => RegulatedAccessService::PV_CASE,
            'training_evidence_reference' => 'LMS:PV:certificate-readonly',
        ])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->actingAs($requester)->postJson("/regulated/studies/{$study->id}/access-grants", [
            ...$payload,
            'study_site_id' => $site->id,
            'training_evidence_reference' => 'LMS:PV-E2B:site-scope-invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors('study_site_id');

        $targetMembership = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $target->id)
            ->sole();
        $targetMembership->update(['role' => StudyRole::Monitor]);
        $this->assertFalse(app(RegulatedAccessService::class)->allowsScope(
            $target,
            $study,
            'e2b_r3',
            RegulatedAccessService::PV_TRANSMIT,
        ), 'A grant must stop working immediately after a role downgrade.');

        $targetMembership->update(['role' => StudyRole::SafetyOfficer, 'study_site_id' => $site->id]);
        $this->assertFalse(app(RegulatedAccessService::class)->allowsScope(
            $target,
            $study,
            'e2b_r3',
            RegulatedAccessService::PV_TRANSMIT,
        ), 'A global regulated grant requires a current global delegation.');

        $targetMembership->update(['study_site_id' => null, 'is_active' => false]);
        $this->assertFalse(app(RegulatedAccessService::class)->allowsScope(
            $target,
            $study,
            'e2b_r3',
            RegulatedAccessService::PV_TRANSMIT,
        ), 'A grant must stop working immediately after delegation revocation.');

        try {
            $grant->fresh()->update(['expires_at' => now()->addYears(2)]);
            $this->fail('Expected immutable active grant exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
    }

    public function test_ctr_pv_e2b_and_reconciliation_are_fail_closed_and_human_controlled(): void
    {
        [$tenant, $study, $site, $subject] = $this->domain();
        $configurer = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'configurer@example.test');
        $approver = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'approver@example.test');
        $pvA = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pv-a@example.test');
        $pvB = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pv-b@example.test');
        $event = $this->safetyEvent($subject);
        config()->set('services.e2b_adapter.identifier', 'qualified-pv-adapter-test');
        config()->set('services.e2b_adapter.shared_secret', str_repeat('e2b-test-secret-', 4));

        $this->actingAs($pvA)->postJson("/regulated/safety-events/{$event->id}/cases", $this->safetyCasePayload())
            ->assertUnprocessable()->assertJsonValidationErrors('regulated_profile');

        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/profile", [
            'profile_code' => 'B',
            'features' => ['ctr_pv' => true, 'e2b_r3' => true, 'rtms' => false, 'imp_accountability' => false],
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $profile = RegulatedStudyProfile::query()->sole();
        $this->actingAs($configurer)->postJson("/regulated/profiles/{$profile->id}/activate")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/profiles/{$profile->id}/activate")
            ->assertOk()->assertJsonPath('status', 'active');

        $this->actingAs($pvA)->postJson("/regulated/safety-events/{$event->id}/cases", $this->safetyCasePayload())
            ->assertForbidden();

        foreach ([$pvA, $pvB] as $user) {
            foreach ([RegulatedAccessService::PV_CASE, RegulatedAccessService::PV_TRANSMIT] as $scope) {
                $this->grant($study, $user, $scope, $approver);
            }
        }

        $this->actingAs($pvA)->postJson("/regulated/safety-events/{$event->id}/cases", $this->safetyCasePayload())
            ->assertCreated()->assertJsonPath('classification', 'sae');
        $case = RegulatedSafetyCase::query()->sole();
        $this->assertSame(24.0, $case->sponsor_awareness_at->diffInHours($case->initial_due_at));

        $this->actingAs($pvA)->postJson("/regulated/safety-cases/{$case->id}/finalize")
            ->assertOk()->assertJsonPath('status', 'follow_up');
        $this->actingAs($pvA)->postJson("/regulated/safety-cases/{$case->id}/follow-ups", [
            'information_received_at' => now()->subHour()->toIso8601String(),
            'narrative' => 'Dodatkowe informacje kliniczne zweryfikowane ze źródłem.',
            'causality' => 'probable', 'expectedness' => 'unexpected', 'outcome' => 'recovering',
            'source_references' => ['source-note:42'], 'follow_up_clock_hours' => 999,
        ])->assertCreated()->assertJsonPath('sequence', 1);
        $this->assertSame(48.0, $case->followups()->sole()->information_received_at->diffInHours($case->followups()->sole()->due_at));

        $this->actingAs($pvA)->postJson("/regulated/safety-cases/{$case->id}/e2b", [
            'receiver_identifier' => 'PV-GATEWAY-TEST',
        ])->assertUnprocessable()->assertJsonValidationErrors('legacy_workflow');
        $followup = $case->followups()->sole();
        $this->actingAs($pvA)->postJson("/regulated/safety-cases/{$case->id}/e2b", [
            'safety_followup_id' => $followup->id,
            'receiver_identifier' => 'PV-GATEWAY-TEST',
        ])->assertUnprocessable()->assertJsonValidationErrors('legacy_workflow');
        $this->assertSame(0, $case->transmissions()->count());
        $this->assertSame(0, E2bOutbox::query()->count());
        $this->assertSame(0, E2bReceipt::query()->count());

        $this->actingAs($pvA)->postJson("/regulated/studies/{$study->id}/pv-reconciliations", [
            'period_from' => today()->subDay()->toDateString(), 'period_to' => today()->toDateString(),
            'external_source' => 'Qualified PV database', 'external_case_numbers' => ['PV-2026-0001'],
        ])->assertUnprocessable()->assertJsonValidationErrors('legacy_workflow');
        $this->assertSame(0, PvReconciliation::query()->count());

        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/profile", [
            'profile_code' => 'B',
            'features' => ['ctr_pv' => true, 'e2b_r3' => true, 'rtms' => false, 'imp_accountability' => false],
        ])->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('status', 'draft');
        $replacement = RegulatedStudyProfile::query()->where('version', 2)->sole();
        $this->assertSame('active', $profile->fresh()->status);
        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/profile", [
            'profile_code' => 'B',
            'features' => ['ctr_pv' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('regulated_profile');
        $this->actingAs($approver)->postJson("/regulated/profiles/{$replacement->id}/activate")
            ->assertOk()->assertJsonPath('version', 2)->assertJsonPath('status', 'active');
        $this->assertSame('superseded', $profile->fresh()->status);

        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
    }

    public function test_rtms_keeps_treatment_arm_hidden_and_rejects_legacy_unscheduled_allocation(): void
    {
        [$tenant, $study, $site, $subject] = $this->domain();
        $blinded = $this->member($tenant, $study, StudyRole::Investigator, 'blinded@example.test', $site);
        $unblinded = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'unblinded@example.test');
        $profile = $this->profile($study, ['ctr_pv' => true, 'rtms' => true, 'imp_accountability' => true]);
        $this->grant($study, $blinded, RegulatedAccessService::RTSM_BLINDED, $unblinded, $site);
        $this->grant($study, $unblinded, RegulatedAccessService::RTSM_UNBLINDED, $unblinded);

        $this->actingAs($unblinded)->postJson("/regulated/studies/{$study->id}/rtms-kits", [
            'study_site_id' => $site->id, 'kit_code' => 'KIT-001', 'blinded_label' => 'Treatment pack 001',
            'treatment_arm' => 'Active 50 mg', 'lot_number' => 'LOT-A', 'expires_at' => today()->addYear()->toDateString(),
        ])->assertCreated()->assertJsonMissingPath('treatment_arm');
        $kit = RtmsKit::query()->sole();
        $this->assertNotSame('Active 50 mg', \DB::table('regulated_rtms_kits')->where('id', $kit->id)->value('treatment_arm'));

        $this->actingAs($blinded)->postJson("/regulated/subjects/{$subject->id}/allocate-kit", [
            'allocation_reference' => 'ALLOC-0001', 'stratification' => ['age_group' => 'adult'],
            'reason' => 'Protocol eligibility and consent confirmed.',
        ])->assertUnprocessable()->assertJsonValidationErrors('legacy_workflow');
        $this->assertSame(0, RtmsRandomization::query()->count());
        $this->assertSame('available', $kit->fresh()->status);
        $this->assertSame(1, ImpAccountabilityEntry::query()->where('kit_id', $kit->id)->count());
        $this->assertSame('active', $profile->status);
    }

    public function test_mdr_and_ivdr_workflows_enforce_vigilance_provenance_validity_and_custody(): void
    {
        [$tenant, $study, $site, $subject] = $this->domain();
        $specialist = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'device-lab@example.test');
        $labReviewer = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'device-lab-reviewer@example.test');
        $releaseApprover = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'device-release-approver@example.test');
        $profile = $this->profile($study, ['mdr' => true, 'ivdr' => true], 'MIXED');
        $this->grant($study, $specialist, RegulatedAccessService::MDR_VIGILANCE, $specialist);
        $this->grant($study, $specialist, RegulatedAccessService::IVDR_LABORATORY, $specialist);
        $this->grant($study, $labReviewer, RegulatedAccessService::IVDR_LABORATORY, $specialist);
        $execution = $this->activateDeviceExecutionReleases(
            $study,
            $profile,
            User::query()->findOrFail($study->created_by),
            $releaseApprover,
        );

        $this->actingAs($specialist)->postJson("/regulated/studies/{$study->id}/devices", [
            'study_site_id' => $site->id,
            'device_identifier' => 'DEV-001', 'udi_di' => '08712345678901', 'name' => 'Investigational sensor',
            'model' => 'S-2', 'version' => '2.1', 'manufacturer' => 'Device Sponsor', 'risk_class' => 'IIb',
        ])->assertCreated();
        $device = RegulatedDevice::query()->sole();
        $incident = [
            'subject_id' => $subject->id, 'incident_number' => 'INC-001', 'type' => 'device_deficiency',
            'description' => 'Signal loss during the protocol measurement.', 'severity' => 'moderate',
            'serious' => false, 'causality' => 'possible', 'reportability' => 'reportable',
            'occurred_at' => now()->subHours(3)->toIso8601String(), 'awareness_at' => now()->subHours(2)->toIso8601String(),
        ];
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/incidents", [...$incident, 'vigilance_clock_hours' => 2160])
            ->assertCreated()->assertJsonPath('reportability', 'reportable');
        $deviceIncident = DeviceIncident::query()->sole();
        $this->assertSame(72.0, $deviceIncident->awareness_at->diffInHours($deviceIncident->vigilance_due_at));
        $this->assertSame('conservative-operational-v1', $deviceIncident->deadline_policy_version);
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/accountability", [
            'study_site_id' => $site->id, 'unit_identifier' => 'UNIT-001', 'action' => 'assigned', 'occurred_at' => now()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('unit_identifier');
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/accountability", [
            'study_site_id' => $site->id, 'unit_identifier' => 'UNIT-001', 'action' => 'received', 'occurred_at' => now()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/units", [
            'unit_identifier' => 'UNIT-001', 'serial_number' => 'SN-UNIT-001',
            'role' => 'investigational', 'received_at' => now()->subMinute()->toIso8601String(),
            'condition_notes' => 'Packaging intact on receipt.',
        ])->assertCreated()->assertJsonPath('event_sequence', 1);
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/accountability", [
            'study_site_id' => $site->id, 'unit_identifier' => 'UNIT-001', 'action' => 'assigned', 'occurred_at' => now()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('subject_id');
        $this->actingAs($specialist)->postJson("/regulated/devices/{$device->id}/accountability", [
            'study_site_id' => $site->id, 'subject_id' => $subject->id, 'unit_identifier' => 'UNIT-001',
            'action' => 'assigned', 'occurred_at' => now()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('sequence', 2);
        $this->assertDatabaseCount('regulated_device_accountability', 0);
        $this->assertDatabaseCount('regulated_device_unit_events', 2);

        $this->actingAs($specialist)->postJson("/regulated/studies/{$study->id}/analyzers", [
            'study_site_id' => $site->id, 'analyzer_identifier' => 'AN-001', 'manufacturer' => 'IVD Labs',
            'model' => 'Analyzer X', 'software_version' => '4.2.1', 'last_calibrated_at' => now()->subDay()->toIso8601String(),
            'calibration_evidence_sha256' => str_repeat('a', 64), 'status' => 'qualified',
        ])->assertCreated();
        $analyzer = RegulatedAnalyzer::query()->sole();
        $this->actingAs($specialist)->postJson("/regulated/subjects/{$subject->id}/specimens", [
            'accession_number' => 'ACC-001', 'specimen_type' => 'plasma', 'collected_at' => now()->subHours(2)->toIso8601String(),
            'container_type' => 'EDTA tube', 'additive' => 'EDTA', 'initial_volume' => 10, 'volume_unit' => 'mL',
            'location' => 'Site collection room', 'custodian' => 'Site lab technician', 'temperature_c' => 4.2,
        ])->assertCreated()->assertJsonPath('status', 'collected');
        $specimen = RegulatedSpecimen::query()->sole();
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/custody", [
            'event_type' => 'analyzed', 'from_location' => 'Site collection room',
            'to_location' => 'Analyzer bench', 'custodian' => 'Analyst', 'occurred_at' => now()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('event_type');
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/custody", [
            'event_type' => 'received', 'from_location' => 'Wrong location', 'to_location' => 'Central lab',
            'custodian' => 'Central lab accessioner', 'occurred_at' => now()->subHour()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('from_location');
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/custody", [
            'event_type' => 'received', 'from_location' => 'Site collection room', 'to_location' => 'Central lab',
            'custodian' => 'Central lab accessioner', 'occurred_at' => now()->subHours(3)->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/custody", [
            'event_type' => 'received', 'from_location' => 'Site collection room', 'to_location' => 'Central lab',
            'custodian' => 'Central lab accessioner', 'temperature_c' => 3.8, 'occurred_at' => now()->subHour()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('event_type', 'received');

        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/custody", [
            'event_type' => 'in_analysis', 'from_location' => 'Central lab', 'to_location' => 'Analyzer bench',
            'custodian' => 'Analyst', 'occurred_at' => now()->subMinutes(10)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('event_type', 'in_analysis');
        $this->actingAs($specialist)->postJson("/regulated/studies/{$study->id}/assays", [
            'plan_endpoint_id' => $execution['psp_endpoint']->id, 'assay_code' => 'ASSAY-LEGACY',
            'name' => 'Index assay', 'version' => 1, 'unit' => 'index',
            'reference_method' => 'Protocol-approved reference method.',
        ])->assertCreated();
        $assayId = \DB::table('regulated_assays')->value('id');
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/lab-runs", [
            'analyzer_id' => $analyzer->id, 'assay_id' => $assayId, 'run_number' => 'RUN-LEGACY-001',
            'control_lot' => 'QC-LEGACY', 'started_at' => now()->subMinutes(9)->toIso8601String(),
        ])->assertCreated();
        $run = RegulatedLabRun::query()->sole();
        $this->actingAs($specialist)->postJson("/regulated/lab-runs/{$run->id}/qc-results", [
            'control_name' => 'Positive control', 'observed_value' => 100,
            'expected_min' => 90, 'expected_max' => 110, 'occurred_at' => now()->subMinutes(5)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('passed', true);
        $this->actingAs($specialist)->postJson("/regulated/lab-runs/{$run->id}/qc-decisions", [
            'decision' => 'accepted', 'reason' => 'All protocol-defined controls passed.',
        ])->assertCreated()->assertJsonPath('decision', 'accepted');

        $source = '{"lis":"result","value":"below-quantification"}';
        $this->actingAs($specialist)->postJson("/regulated/lab-runs/{$run->id}/result-sources", [
            'source_mode' => 'manual', 'external_identifier' => 'LIS-MSG-001',
            'source_payload' => $source, 'source_payload_sha256' => hash('sha256', $source),
            'proposed_value' => 'below-quantification', 'proposed_unit' => 'index',
        ])->assertCreated()->assertJsonPath('status', 'pending');
        $resultSource = RegulatedIvdrResultSource::query()->where('lab_run_id', $run->id)->sole();
        $this->actingAs($labReviewer)->postJson("/regulated/ivdr-result-sources/{$resultSource->id}/review", [
            'decision' => 'approved', 'reason' => 'Controlled manual source reconciled independently.',
        ])->assertOk()->assertJsonPath('status', 'approved');
        $baseResult = [
            'lab_run_id' => $run->id, 'result_source_id' => $resultSource->id,
            'validity' => 'indeterminate', 'source_message_identifier' => 'LIS-MSG-001', 'source_payload' => $source,
            'source_payload_sha256' => hash('sha256', $source), 'measured_at' => now()->subMinutes(4)->toIso8601String(),
        ];
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/results", $baseResult)
            ->assertUnprocessable()->assertJsonValidationErrors('invalid_reason');
        $this->actingAs($specialist)->postJson("/regulated/specimens/{$specimen->id}/results", [...$baseResult, 'invalid_reason' => 'Control result outside acceptance range'])
            ->assertCreated()->assertJsonPath('validity', 'indeterminate');

        $this->assertTrue(app(IvdrWorkflowService::class)->verifyCustody($specimen));

        $this->actingAs($specialist)->get("/regulated/studies/{$study->id}")
            ->assertOk()->assertSee('Łańcuch przekazania próbek')->assertSee('INC-001')->assertDontSee('Signal loss during');
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);

        $this->expectException(LogicException::class);
        SpecimenCustodyEvent::query()->latest()->firstOrFail()->update(['to_location' => 'tampered']);
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create(['uuid' => (string) Str::uuid(), 'name' => 'Regulated Sponsor', 'slug' => 'regulated-'.Str::lower(Str::random(6)), 'status' => 'active']);
        $creator = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Creator',
            'email' => Str::lower(Str::random(6)).'@creator.test', 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'REG-'.Str::upper(Str::random(5)),
            'protocol_number' => 'P-'.Str::upper(Str::random(8)), 'title' => 'Regulated workflow test',
            'sponsor_name' => 'Regulated Sponsor', 'status' => 'active', 'released_at' => now(), 'created_by' => $creator->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $creator->id, 'study_site_id' => null,
            'role' => StudyRole::DataManager, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01', 'name' => 'Site PL01',
            'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw', 'activated_at' => now(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-001', 'status' => 'active', 'screened_at' => now(), 'enrolled_at' => now(), 'created_by' => $creator->id,
        ]);
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('c', 64), 'status' => 'given', 'method' => 'paper',
            'decision_at' => now()->subDay(), 'effective_at' => now()->subDay(), 'recorded_by' => $creator->id,
        ]);

        return [$tenant, $study, $site, $subject];
    }

    private function activateDeviceExecutionReleases(
        Study $study,
        RegulatedStudyProfile $profile,
        User $creator,
        User $approver,
    ): array {
        $manifest = ['contract' => 'clinic-study-build.v1', 'profile_id' => $profile->id, 'forms' => []];
        $build = StudyBuildRelease::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'regulated_profile_id' => $profile->id,
            'version' => 1, 'protocol_version' => 1, 'status' => 'draft', 'manifest' => $manifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
            'generated_by' => $creator->id,
        ]);
        $build->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()]);
        $result = [];
        foreach ([
            ['cip', 'CIP-LEGACY', 'PERFORMANCE-LEGACY', 'performance', '%'],
            ['psp', 'PSP-LEGACY', 'SENSITIVITY', 'analytical_performance', 'index'],
        ] as [$type, $reference, $endpointCode, $domain, $unit]) {
            $definition = ['objective' => $reference, 'design' => ['type' => 'confirmatory']];
            $plan = RegulatedPlanVersion::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
                'regulated_study_profile_id' => $profile->id, 'version' => 1, 'plan_type' => $type,
                'reference_code' => $reference, 'title' => $reference, 'definition' => $definition,
                'definition_sha256' => hash('sha256', CanonicalJson::encode([
                    'plan_type' => $type, 'reference_code' => $reference, 'title' => $reference, 'definition' => $definition,
                ])),
                'status' => 'draft', 'created_by' => $creator->id,
            ]);
            $endpointDefinition = ['objective' => $endpointCode, 'acceptance_criteria' => ['operator' => '>=', 'value' => 0]];
            $endpoint = RegulatedPlanEndpoint::query()->create([
                'uuid' => (string) Str::uuid(), 'plan_version_id' => $plan->id, 'study_id' => $study->id,
                'endpoint_code' => $endpointCode, 'endpoint_role' => 'primary', 'endpoint_domain' => $domain,
                'unit' => $unit, 'definition' => $endpointDefinition,
                'definition_sha256' => hash('sha256', CanonicalJson::encode([
                    'endpoint_code' => $endpointCode, 'endpoint_role' => 'primary', 'endpoint_domain' => $domain,
                    'unit' => $unit, 'definition' => $endpointDefinition,
                ])),
                'created_by' => $creator->id,
            ]);
            $plan->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()]);
            $release = app(RegulatedExecutionReleaseService::class)->draft($study, $plan, $build, $creator);
            app(RegulatedExecutionReleaseService::class)->approve($release, $approver);
            $result[$type] = $plan;
            $result[$type.'_endpoint'] = $endpoint;
        }

        return $result;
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
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
        ]);

        return $user;
    }

    private function profile(Study $study, array $features, string $code = 'B'): RegulatedStudyProfile
    {
        [$configurer, $approver] = $this->trustManagers($study);
        $profile = app(RegulatedProfileService::class)->configure($study, $configurer, $code, array_merge([
            'ctr_pv' => false, 'e2b_r3' => false, 'rtms' => false,
            'imp_accountability' => false, 'mdr' => false, 'ivdr' => false,
        ], $features));

        return app(RegulatedProfileService::class)->activate($profile, $approver);
    }

    private function grant(Study $study, User $user, string $scope, User $grantor, ?StudySite $site = null): RegulatedAccessGrant
    {
        [$requester, $approver] = $this->trustManagers($study);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $user, $requester, [
            'study_site_id' => $site?->id, 'scope' => $scope,
            'training_evidence_reference' => 'test-lms:evidence:'.$user->id.':'.$scope,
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
        foreach ([StudyRole::SponsorAdmin, StudyRole::DataManager] as $role) {
            if ($managers->count() >= 2) {
                break;
            }
            $manager = $this->member(
                Tenant::query()->findOrFail($study->tenant_id),
                $study,
                $role,
                'trust-manager-'.Str::random(8).'@example.test',
            );
            $managers->push($manager);
        }

        return [$managers->values()[0], $managers->values()[1]];
    }

    private function safetyEvent(Subject $subject): SafetyEvent
    {
        return SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id, 'event_number' => 'AE-001',
            'type' => 'sae', 'term' => 'Hospitalisation', 'narrative' => 'Clinical narrative',
            'severity' => 'severe', 'serious' => true, 'seriousness_criteria' => ['hospitalization'],
            'causality' => 'possible', 'expectedness' => 'unexpected', 'outcome' => 'not_recovered',
            'onset_at' => now()->subDay(), 'reported_at' => now()->subHours(2), 'status' => 'open',
        ]);
    }

    private function safetyCasePayload(): array
    {
        return [
            'case_number' => 'PV-2026-0001', 'classification' => 'sae', 'causality' => 'possible',
            'expectedness' => 'unexpected', 'outcome' => 'not_recovered',
            'seriousness_criteria' => ['hospitalization'], 'sponsor_awareness_at' => now()->subHours(2)->toIso8601String(),
            'initial_clock_hours' => 700, 'follow_up_clock_hours' => 900,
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
}
