<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\DeviceIncident;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedIvdrAnalysisSnapshot;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Regulated\IvdrWorkflowService;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedExecutionReleaseService;
use App\Services\Regulated\RegulatedProfileService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfilesCdExecutionCoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_is_fail_closed_and_release_binds_approved_plan_endpoints_and_study_build(): void
    {
        $domain = $this->domain();

        $this->actingAs($domain['operator'])->postJson("/regulated/subjects/{$domain['subject']->id}/specimens", $this->specimenPayload('ACC-BLOCKED'))
            ->assertUnprocessable()->assertJsonValidationErrors('execution_release');

        $this->actingAs($domain['creator'])->postJson("/device-regulatory/studies/{$domain['study']->id}/execution-releases", [
            'plan_version_id' => $domain['psp']->id,
            'study_build_release_id' => $domain['build']->id,
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $release = RegulatedExecutionRelease::query()->sole();
        $this->actingAs($domain['creator'])->postJson("/device-regulatory/execution-releases/{$release->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($domain['approver'])->postJson("/device-regulatory/execution-releases/{$release->id}/approve")
            ->assertOk()->assertJsonPath('status', 'active');

        $manifest = $release->fresh()->manifest;
        $this->assertSame($domain['psp']->uuid, $manifest['plan']['uuid']);
        $this->assertSame($domain['build']->uuid, $manifest['study_build']['uuid']);
        $this->assertSame($domain['pspEndpoint']->uuid, $manifest['endpoints'][0]['uuid']);
        $this->assertSame(hash('sha256', CanonicalJson::encode($manifest)), $release->fresh()->manifest_sha256);

        $outsider = $this->user($domain['tenant'], 'execution-outsider@example.test', TenantRole::Member);
        $rawManifest = $release->fresh()->getRawOriginal('manifest');
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_execution_releases')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'plan_version_id' => $domain['psp']->id, 'study_build_release_id' => $domain['build']->id,
            'plan_type' => 'psp', 'version' => 2, 'status' => 'draft',
            'manifest' => $rawManifest, 'manifest_sha256' => $release->manifest_sha256,
            'created_by' => $outsider->id, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_execution_releases')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'plan_version_id' => $domain['cip']->id, 'study_build_release_id' => $domain['build']->id,
            'plan_type' => 'cip', 'version' => 1, 'status' => 'active',
            'manifest' => $rawManifest, 'manifest_sha256' => $release->manifest_sha256,
            'created_by' => $domain['creator']->id, 'approved_by' => $domain['approver']->id,
            'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $tamperedManifest = app(RegulatedExecutionReleaseService::class)
            ->manifest($domain['cip'], $domain['build']);
        $tamperedManifest['endpoints'][0]['definition_sha256'] = str_repeat('f', 64);
        $tamperedManifestJson = CanonicalJson::encode($tamperedManifest);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_execution_releases')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'plan_version_id' => $domain['cip']->id, 'study_build_release_id' => $domain['build']->id,
            'plan_type' => 'cip', 'version' => 1, 'status' => 'draft',
            'manifest' => $tamperedManifestJson, 'manifest_sha256' => hash('sha256', $tamperedManifestJson),
            'created_by' => $domain['creator']->id, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->actingAs($domain['operator'])->postJson("/regulated/subjects/{$domain['subject']->id}/specimens", $this->specimenPayload('ACC-ALLOWED'))
            ->assertCreated()->assertJsonPath('volume_balance', '10.0000');
    }

    public function test_physical_device_units_have_controlled_hash_chained_accountability(): void
    {
        $domain = $this->domain();
        $release = $this->activateRelease($domain, $domain['cip']);

        $this->actingAs($domain['operator'])->postJson("/regulated/studies/{$domain['study']->id}/devices", [
            'study_site_id' => $domain['site']->id,
            'device_identifier' => 'DEV-P0', 'udi_di' => '08712345678901', 'name' => 'P0 sensor',
            'model' => 'S-1', 'version' => '1.0', 'manufacturer' => 'Sponsor', 'risk_class' => 'IIb',
        ])->assertCreated();
        $device = RegulatedDevice::query()->sole();
        $outsider = $this->user($domain['tenant'], 'device-outsider@example.test', TenantRole::Member);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_device_units')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id, 'device_id' => $device->id,
            'study_site_id' => $domain['site']->id, 'execution_release_id' => $release->id,
            'unit_identifier' => 'RAW-UNSCOPED-UNIT', 'serial_number' => 'RAW-001',
            'role' => 'investigational', 'status' => 'received', 'event_sequence' => 0,
            'ledger_hash' => str_repeat('0', 64), 'registered_by' => $outsider->id,
            'registered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_device_units')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id, 'device_id' => $device->id,
            'study_site_id' => $domain['site']->id, 'execution_release_id' => $release->id,
            'unit_identifier' => 'RAW-TERMINAL-UNIT', 'serial_number' => 'RAW-002',
            'role' => 'investigational', 'status' => 'destroyed', 'event_sequence' => 99,
            'ledger_hash' => str_repeat('a', 64), 'registered_by' => $domain['operator']->id,
            'registered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['operator'])->postJson("/regulated/devices/{$device->id}/units", [
            'unit_identifier' => 'UNIT-P0-001', 'udi_pi' => 'SERIAL:0001', 'serial_number' => '0001',
            'lot_number' => 'LOT-A', 'role' => 'investigational',
            'received_at' => now()->subMinutes(5)->toIso8601String(), 'condition_notes' => 'Packaging intact.',
        ])->assertCreated()->assertJsonPath('status', 'received')->assertJsonPath('event_sequence', 1);
        $unit = RegulatedDeviceUnit::query()->sole();

        $this->actingAs($domain['operator'])->postJson("/regulated/device-units/{$unit->id}/events", [
            'action' => 'assigned', 'subject_id' => $domain['subject']->id,
            'occurred_at' => now()->subMinutes(4)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('sequence', 2);
        $this->actingAs($domain['operator'])->postJson("/regulated/device-units/{$unit->id}/events", [
            'action' => 'used', 'subject_id' => $domain['subject']->id,
            'occurred_at' => now()->subMinutes(3)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('sequence', 3);
        $this->actingAs($domain['operator'])->postJson("/regulated/device-units/{$unit->id}/events", [
            'action' => 'destroyed', 'reason' => 'Controlled destruction after use.',
            'occurred_at' => now()->subMinute()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('action');

        $events = $unit->events()->orderBy('sequence')->get();
        $this->assertCount(3, $events);
        $this->assertNull($events[0]->previous_hash);
        $this->assertSame($events[0]->event_hash, $events[1]->previous_hash);
        $this->assertSame($events[1]->event_hash, $events[2]->previous_hash);
        $this->assertSame($events[2]->event_hash, $unit->fresh()->ledger_hash);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_device_unit_events')->insert([
            'uuid' => (string) Str::uuid(), 'device_unit_id' => $unit->id,
            'study_id' => $domain['study']->id, 'study_site_id' => $domain['site']->id,
            'execution_release_id' => $release->id, 'sequence' => 99, 'action' => 'returned',
            'reason' => 'Attempted ledger gap.', 'occurred_at' => now(),
            'recorded_by' => $domain['operator']->id, 'previous_hash' => $unit->fresh()->ledger_hash,
            'event_hash' => hash('sha256', 'invalid-gap-'.Str::random()),
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->expectException(QueryException::class);
        \DB::table('regulated_device_unit_events')->where('id', $events[0]->id)->update(['action' => 'tampered']);
    }

    public function test_ivdr_aliquot_volume_qc_override_and_result_are_bound_to_active_psp(): void
    {
        $domain = $this->domain();
        $release = $this->activateRelease($domain, $domain['psp']);

        $this->actingAs($domain['operator'])->postJson("/regulated/studies/{$domain['study']->id}/analyzers", [
            'study_site_id' => $domain['site']->id, 'analyzer_identifier' => 'AN-P0',
            'manufacturer' => 'IVD Labs', 'model' => 'Analyzer P0', 'software_version' => '1.0',
            'last_calibrated_at' => now()->subDay()->toIso8601String(),
            'calibration_evidence_sha256' => str_repeat('a', 64), 'status' => 'qualified',
        ])->assertCreated();
        $analyzerId = \DB::table('regulated_analyzers')->value('id');

        $this->actingAs($domain['operator'])->postJson("/regulated/studies/{$domain['study']->id}/assays", [
            'plan_endpoint_id' => $domain['pspEndpoint']->id, 'assay_code' => 'ASSAY-P0',
            'name' => 'Index assay', 'version' => 1, 'unit' => 'index',
            'reference_method' => 'Protocol-approved reference method.',
        ])->assertCreated()->assertJsonPath('execution_release_id', $release->id);
        $assayId = \DB::table('regulated_assays')->value('id');
        $outsider = $this->user($domain['tenant'], 'ivdr-outsider@example.test', TenantRole::Member);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_assays')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'execution_release_id' => $release->id, 'plan_version_id' => $domain['psp']->id,
            'plan_endpoint_id' => $domain['pspEndpoint']->id, 'assay_code' => 'RAW-UNSCOPED',
            'name' => 'Raw unscoped assay', 'version' => 1, 'unit' => 'index',
            'definition_sha256' => hash('sha256', 'raw-unscoped-assay'), 'status' => 'active',
            'created_by' => $outsider->id, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->actingAs($domain['operator'])->postJson("/regulated/subjects/{$domain['subject']->id}/specimens", $this->specimenPayload('ACC-PARENT'))
            ->assertCreated();
        $parent = RegulatedSpecimen::query()->where('accession_number', 'ACC-PARENT')->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$parent->id}/custody", [
            'event_type' => 'received', 'from_location' => 'Site lab', 'to_location' => 'Central lab',
            'custodian' => 'Lab operator', 'occurred_at' => now()->subMinutes(20)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$parent->id}/aliquots", [
            'accession_number' => 'ACC-ALIQUOT', 'volume' => 3, 'volume_unit' => 'mL',
            'container_type' => 'cryovial', 'location' => 'Aliquot bench', 'custodian' => 'Lab operator',
            'aliquoted_at' => now()->subMinutes(15)->toIso8601String(), 'reason' => 'Protocol-defined analytical aliquot.',
        ])->assertCreated()->assertJsonPath('parent_specimen_id', $parent->id)->assertJsonPath('volume_balance', '3.0000');
        $child = RegulatedSpecimen::query()->where('accession_number', 'ACC-ALIQUOT')->sole();
        $this->assertSame($release->id, $parent->execution_release_id);
        $this->assertSame($release->id, $child->execution_release_id);
        $this->assertSame($release->id, $child->custodyEvents()->latest('id')->value('execution_release_id'));
        $this->assertSame($release->id, $child->volumeEvents()->latest('sequence')->value('execution_release_id'));
        $this->assertSame('7.0000', $parent->fresh()->volume_balance);
        $this->assertTrue(app(IvdrWorkflowService::class)->verifyVolumeLedger($parent));
        $this->assertTrue(app(IvdrWorkflowService::class)->verifyVolumeLedger($child));

        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$child->id}/custody", [
            'event_type' => 'in_analysis', 'from_location' => 'Aliquot bench', 'to_location' => 'Analyzer bench',
            'custodian' => 'Analyst', 'occurred_at' => now()->subMinutes(10)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$child->id}/lab-runs", [
            'analyzer_id' => $analyzerId, 'assay_id' => $assayId, 'run_number' => 'RUN-P0-001',
            'reagent_lot' => 'R-1', 'control_lot' => 'QC-1', 'started_at' => now()->subMinutes(9)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'open');
        $run = RegulatedLabRun::query()->sole();
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_lab_runs')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'study_site_id' => $domain['site']->id, 'specimen_id' => $child->id,
            'analyzer_id' => $analyzerId, 'assay_id' => $assayId, 'execution_release_id' => $release->id,
            'run_number' => 'RAW-TERMINAL-RUN', 'started_at' => now()->subMinutes(8),
            'completed_at' => now(), 'status' => 'accepted', 'recorded_by' => $domain['operator']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$run->id}/qc-results", [
            'control_name' => 'Positive control', 'observed_value' => 105,
            'expected_min' => 90, 'expected_max' => 110, 'occurred_at' => now()->subMinutes(5)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('passed', true);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_lab_qc_results')->insert([
            'uuid' => (string) Str::uuid(), 'lab_run_id' => $run->id, 'study_id' => $domain['study']->id,
            'sequence' => 2, 'control_name' => 'Tampered control', 'observed_value' => 100,
            'expected_min' => 90, 'expected_max' => 110, 'passed' => false,
            'occurred_at' => now(), 'recorded_by' => $domain['operator']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        try {
            \DB::transaction(fn () => \DB::table('regulated_performance_results')->insert([
                'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
                'study_site_id' => $domain['site']->id, 'specimen_id' => $child->id,
                'analyzer_id' => $analyzerId, 'lab_run_id' => $run->id,
                'plan_endpoint_id' => $domain['pspEndpoint']->id, 'qc_decision_id' => null,
                'endpoint_code' => 'ANALYTICAL-P0', 'replicate' => 99, 'assay_name' => 'Index assay',
                'result_value' => 'blocked', 'unit' => 'index', 'validity' => 'valid',
                'source_payload_sha256' => str_repeat('b', 64), 'measured_at' => now(),
                'recorded_by' => $domain['operator']->id, 'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->fail('A performance result without an accepted QC decision must be rejected by the database.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$run->id}/qc-decisions", [
            'decision' => 'accepted', 'reason' => 'All protocol-defined controls passed.',
        ])->assertCreated()->assertJsonPath('decision', 'accepted');
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_ivdr_result_sources')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id, 'study_site_id' => $domain['site']->id,
            'execution_release_id' => $release->id, 'plan_version_id' => $domain['psp']->id,
            'plan_endpoint_id' => $domain['pspEndpoint']->id, 'lab_run_id' => $run->id, 'specimen_id' => $child->id,
            'source_mode' => 'manual', 'external_identifier' => 'RAW-UNSCOPED-SOURCE',
            'source_payload_sha256' => hash('sha256', 'raw-source'), 'snapshot_payload' => '{}',
            'snapshot_sha256' => hash('sha256', 'raw-source-snapshot'), 'status' => 'pending',
            'staged_by' => $outsider->id, 'staged_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));

        $source = '{"lis":"result","value":"1.2"}';
        $formSchema = ['version' => 'clinic-crf.v3', 'fields' => [[
            'path' => 'labs.index', 'label' => 'Laboratory index', 'type' => 'number', 'unit' => 'index',
        ]]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id, 'code' => 'LIS-STAGING',
            'name' => 'Controlled LIS staging mapping', 'version' => 1, 'status' => 'draft',
            'schema_definition' => $formSchema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($formSchema)),
            'created_by' => $domain['creator']->id,
        ]);
        $integration = ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $domain['tenant']->id,
            'study_id' => $domain['study']->id, 'study_site_id' => $domain['site']->id,
            'name' => 'Authenticated LIS', 'type' => 'fhir_r4', 'key_id' => 'lis-'.Str::lower(Str::random(10)),
            'shared_secret' => Str::random(64), 'status' => 'active', 'allowed_resource_types' => ['Observation'],
        ]);
        $message = $integration->messages()->create([
            'uuid' => (string) Str::uuid(), 'nonce' => 'nonce_'.Str::random(24),
            'external_message_id' => 'LIS-P0-001', 'transport' => 'fhir_r4',
            'fhir_resource_type' => 'Observation', 'message_type' => 'Observation',
            'status' => 'received', 'validation_status' => 'locally_validated', 'validation_errors' => [],
            'payload_sha256' => hash('sha256', $source), 'canonical_sha256' => hash('sha256', 'canonical-'.$source),
            'payload' => ['resourceType' => 'Observation', 'valueString' => '1.2'],
            'normalized_payload' => ['observations' => [['value' => '1.2', 'unit' => 'index']]],
            'received_at' => now(), 'purge_after' => now()->addDay(),
        ]);
        $mapping = ClinicalMappingVersion::query()->create([
            'uuid' => (string) Str::uuid(), 'clinical_integration_id' => $integration->id,
            'study_id' => $domain['study']->id, 'crf_form_id' => $form->id, 'version' => 1,
            'name' => 'LIS index v1', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value', 'target_field_path' => 'labs.index',
            'transform_definition' => ['type' => 'number'], 'definition_sha256' => hash('sha256', 'lis-index-v1'),
            'status' => 'approved', 'created_by' => $domain['operator']->id,
            'approved_by' => $domain['reviewer']->id, 'approved_at' => now(), 'effective_from' => now()->subMinute(),
        ]);
        $draftMapping = ClinicalMappingVersion::query()->create([
            'uuid' => (string) Str::uuid(), 'clinical_integration_id' => $integration->id,
            'study_id' => $domain['study']->id, 'crf_form_id' => $form->id, 'version' => 2,
            'name' => 'Unapproved LIS index', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value', 'target_field_path' => 'labs.index',
            'transform_definition' => ['type' => 'number'], 'definition_sha256' => hash('sha256', 'lis-index-draft'),
            'status' => 'draft', 'created_by' => $domain['operator']->id,
        ]);
        try {
            \DB::transaction(fn () => \DB::table('regulated_ivdr_result_sources')->insert([
                'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id, 'study_site_id' => $domain['site']->id,
                'execution_release_id' => $release->id, 'plan_version_id' => $domain['psp']->id,
                'plan_endpoint_id' => $domain['pspEndpoint']->id, 'lab_run_id' => $run->id, 'specimen_id' => $child->id,
                'source_mode' => 'authenticated_inbound', 'clinical_integration_id' => $integration->id,
                'inbound_clinical_message_id' => $message->id, 'clinical_mapping_version_id' => $draftMapping->id,
                'mapping_crf_form_id' => $form->id, 'external_identifier' => 'LIS-DRAFT-MAPPING',
                'source_payload_sha256' => hash('sha256', $source), 'proposed_value' => '1.2', 'proposed_unit' => 'index',
                'snapshot_payload' => '{}', 'snapshot_sha256' => hash('sha256', 'draft-mapping-'.Str::random()),
                'status' => 'pending', 'staged_by' => $domain['operator']->id, 'staged_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->fail('Database gate must reject authenticated inbound evidence using a draft mapping.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$run->id}/result-sources", [
            'source_mode' => 'authenticated_inbound', 'clinical_integration_id' => $integration->id,
            'inbound_clinical_message_id' => $message->id, 'clinical_mapping_version_id' => $mapping->id,
            'source_payload' => $source, 'source_payload_sha256' => hash('sha256', $source),
            'proposed_value' => '1.2', 'proposed_unit' => 'index',
        ])->assertCreated()->assertJsonPath('source_mode', 'authenticated_inbound')->assertJsonPath('status', 'pending');
        $resultSource = RegulatedIvdrResultSource::query()->where('lab_run_id', $run->id)->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/ivdr-result-sources/{$resultSource->id}/review", [
            'decision' => 'approved', 'reason' => 'Attempted inbound maker self-review.',
        ])->assertUnprocessable()->assertJsonValidationErrors('reviewer');
        $this->actingAs($domain['reviewer'])->postJson("/regulated/ivdr-result-sources/{$resultSource->id}/review", [
            'decision' => 'approved', 'reason' => 'Authenticated inbound message and approved mapping reconciled.',
        ])->assertOk()->assertJsonPath('status', 'approved');
        $otherStudy = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $domain['tenant']->id,
            'code' => 'CD-X-'.Str::upper(Str::random(5)), 'protocol_number' => 'CD-X-'.Str::upper(Str::random(6)),
            'title' => 'Cross-scope rejection fixture', 'sponsor_name' => $domain['tenant']->name,
            'status' => 'active', 'released_at' => now(), 'created_by' => $domain['creator']->id,
        ]);
        try {
            \DB::transaction(fn () => \DB::table('regulated_ivdr_result_sources')->insert([
                'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id, 'study_site_id' => $domain['site']->id,
                'execution_release_id' => $release->id, 'plan_version_id' => $domain['psp']->id,
                'plan_endpoint_id' => $domain['pspEndpoint']->id, 'lab_run_id' => $run->id, 'specimen_id' => $child->id,
                'source_mode' => 'manual', 'external_identifier' => 'CROSS-SCOPE',
                'source_payload_sha256' => hash('sha256', $source), 'proposed_value' => '1.2', 'proposed_unit' => 'index',
                'snapshot_payload' => '{}', 'snapshot_sha256' => hash('sha256', 'cross-scope-'.Str::random()),
                'status' => 'pending', 'staged_by' => $domain['operator']->id, 'staged_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->fail('Composite IVDR lineage keys must reject a result source crossing study scope.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$child->id}/results", [
            'lab_run_id' => $run->id, 'result_source_id' => $resultSource->id,
            'result_value' => '1.2', 'unit' => 'index', 'validity' => 'valid',
            'source_message_identifier' => 'LIS-P0-001', 'source_payload' => $source,
            'source_payload_sha256' => hash('sha256', $source), 'measured_at' => now()->subMinutes(4)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('endpoint_code', 'ANALYTICAL-P0')->assertJsonPath('lab_run_id', $run->id);
        $performanceResultId = (int) \DB::table('regulated_performance_results')->where('specimen_id', $child->id)->value('id');
        $this->assertSame($release->id, (int) \DB::table('regulated_performance_results')->where('id', $performanceResultId)->value('execution_release_id'));
        $this->actingAs($domain['operator'])->postJson("/regulated/studies/{$domain['study']->id}/ivdr-analysis-snapshots", [
            'plan_endpoint_id' => $domain['pspEndpoint']->id,
            'included_result_ids' => [$performanceResultId],
            'exclusions' => [['specimen_id' => $parent->id, 'reason' => 'Parent specimen reserved from the analytical population.']],
        ])->assertCreated()->assertJsonPath('denominator', 2)->assertJsonPath('included_count', 1)->assertJsonPath('excluded_count', 1);
        $analysis = RegulatedIvdrAnalysisSnapshot::query()->sole();
        $this->assertSame(2, \DB::table('regulated_ivdr_analysis_population')->where('analysis_snapshot_id', $analysis->id)->count());
        $this->assertRawWriteRejected(function () use ($domain, $release): void {
            $rawId = \DB::table('regulated_ivdr_analysis_snapshots')->insertGetId([
                'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
                'execution_release_id' => $release->id, 'plan_version_id' => $domain['psp']->id,
                'plan_endpoint_id' => $domain['pspEndpoint']->id, 'version' => 2,
                'denominator' => 1, 'included_count' => 1, 'excluded_count' => 0,
                'valid_count' => 1, 'invalid_count' => 0, 'indeterminate_count' => 0,
                'snapshot_payload' => '{}', 'snapshot_sha256' => hash('sha256', 'population-bypass'),
                'status' => 'building', 'created_by' => $domain['operator']->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            \DB::table('regulated_ivdr_analysis_snapshots')->where('id', $rawId)->update(['status' => 'draft']);
        });
        $this->actingAs($domain['operator'])->postJson("/regulated/ivdr-analysis-snapshots/{$analysis->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($domain['reviewer'])->postJson("/regulated/ivdr-analysis-snapshots/{$analysis->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($domain['reviewer'])->getJson("/regulated/ivdr-analysis-snapshots/{$analysis->id}/package")
            ->assertOk()->assertJsonPath('schema_version', 'clinic-ivdr-performance-report.v1')
            ->assertJsonPath('counts.denominator', 2)->assertJsonPath('snapshot_sha256', $analysis->snapshot_sha256);

        $this->actingAs($domain['operator'])->postJson("/regulated/subjects/{$domain['subject']->id}/specimens", $this->specimenPayload('ACC-OVERRIDE'))
            ->assertCreated();
        $overrideSpecimen = RegulatedSpecimen::query()->where('accession_number', 'ACC-OVERRIDE')->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$overrideSpecimen->id}/custody", [
            'event_type' => 'received', 'from_location' => 'Site lab', 'to_location' => 'Central lab',
            'custodian' => 'Lab operator', 'occurred_at' => now()->subMinutes(20)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$overrideSpecimen->id}/custody", [
            'event_type' => 'in_analysis', 'from_location' => 'Central lab', 'to_location' => 'Analyzer bench',
            'custodian' => 'Analyst', 'occurred_at' => now()->subMinutes(10)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$overrideSpecimen->id}/lab-runs", [
            'analyzer_id' => $analyzerId, 'assay_id' => $assayId, 'run_number' => 'RUN-P0-OVERRIDE',
            'reagent_lot' => 'R-2', 'control_lot' => 'QC-2', 'started_at' => now()->subMinutes(9)->toIso8601String(),
        ])->assertCreated();
        $overrideRun = RegulatedLabRun::query()->where('run_number', 'RUN-P0-OVERRIDE')->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$overrideRun->id}/qc-results", [
            'control_name' => 'Positive control', 'observed_value' => 75,
            'expected_min' => 90, 'expected_max' => 110, 'occurred_at' => now()->subMinutes(5)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('passed', false);
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$overrideRun->id}/qc-decisions", [
            'decision' => 'accepted', 'reason' => 'This must fail because the control is outside range.',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$overrideRun->id}/qc-decisions", [
            'decision' => 'override_requested', 'reason' => 'Documented analyzer investigation supports exceptional release.',
        ])->assertCreated()->assertJsonPath('decision', 'pending_override');
        $overrideDecision = RegulatedLabQcDecision::query()->where('lab_run_id', $overrideRun->id)->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-qc-decisions/{$overrideDecision->id}/approve-override")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($domain['reviewer'])->postJson("/regulated/lab-qc-decisions/{$overrideDecision->id}/approve-override")
            ->assertOk()->assertJsonPath('decision', 'override_accepted');
        $this->assertSame('accepted', $overrideRun->fresh()->status);

        $overrideSource = '{"lis":"override-result","value":"1.4"}';
        $approvedOverrideSource = $this->approvedResultSource($domain, $overrideRun, $overrideSource, 'LIS-P0-OVERRIDE', '1.4');
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$overrideSpecimen->id}/results", [
            'lab_run_id' => $overrideRun->id, 'result_source_id' => $resultSource->id,
            'result_value' => '1.4', 'unit' => 'index', 'validity' => 'valid',
            'source_message_identifier' => 'LIS-CROSS-RUN', 'source_payload' => $source,
            'source_payload_sha256' => hash('sha256', $source), 'measured_at' => now()->subMinutes(4)->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('result_source_id');
        $this->actingAs($domain['operator'])->postJson("/regulated/specimens/{$overrideSpecimen->id}/results", [
            'lab_run_id' => $overrideRun->id, 'result_source_id' => $approvedOverrideSource->id,
            'result_value' => '1.4', 'unit' => 'index', 'validity' => 'valid',
            'source_message_identifier' => 'LIS-P0-OVERRIDE', 'source_payload' => $overrideSource,
            'source_payload_sha256' => hash('sha256', $overrideSource), 'measured_at' => now()->subMinutes(4)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('qc_decision_id', $overrideDecision->id);

        try {
            \DB::transaction(fn () => \DB::table('regulated_ivdr_analysis_snapshots')->where('id', $analysis->id)
                ->update(['snapshot_sha256' => str_repeat('f', 64)]));
            $this->fail('Approved analysis lineage must be immutable at the database boundary.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_mdr_safety_reportability_and_capa_require_independent_execution_evidence(): void
    {
        $domain = $this->domain();
        $release = $this->activateRelease($domain, $domain['cip']);
        $this->actingAs($domain['operator'])->postJson("/regulated/studies/{$domain['study']->id}/devices", [
            'study_site_id' => $domain['site']->id, 'device_identifier' => 'DEV-SAFETY',
            'udi_di' => '08712345678999', 'name' => 'Safety sensor', 'manufacturer' => 'Sponsor', 'risk_class' => 'III',
        ])->assertCreated();
        $device = RegulatedDevice::query()->where('device_identifier', 'DEV-SAFETY')->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/devices/{$device->id}/units", [
            'unit_identifier' => 'UNIT-SAFETY-001', 'serial_number' => 'SAFETY-001', 'role' => 'investigational',
            'received_at' => now()->subHours(3)->toIso8601String(), 'condition_notes' => 'Receipt inspection complete.',
        ])->assertCreated();
        $unit = RegulatedDeviceUnit::query()->where('unit_identifier', 'UNIT-SAFETY-001')->sole();
        $this->actingAs($domain['operator'])->postJson("/regulated/devices/{$device->id}/incidents", [
            'subject_id' => $domain['subject']->id, 'incident_number' => 'MDR-SAFETY-001',
            'type' => 'serious_adverse_device_effect', 'description' => 'Unexpected serious device-related clinical deterioration.',
            'severity' => 'severe', 'serious' => true, 'causality' => 'probable',
            'reportability' => 'pending_assessment', 'occurred_at' => now()->subHours(2)->toIso8601String(),
            'awareness_at' => now()->subHour()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('execution_release_id', $release->id);
        $incident = DeviceIncident::query()->where('incident_number', 'MDR-SAFETY-001')->sole();
        $outsider = $this->user($domain['tenant'], 'mdr-outsider@example.test', TenantRole::Member);
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_mdr_safety_versions')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'study_site_id' => $domain['site']->id, 'execution_release_id' => $release->id,
            'device_incident_id' => $incident->id, 'device_id' => $device->id, 'device_unit_id' => $unit->id,
            'version' => 1, 'version_type' => 'initial', 'classification' => 'usade',
            'schema_version' => 'clinic-mdr-safety.v1', 'canonical_payload' => '{}',
            'payload_sha256' => hash('sha256', 'raw-unscoped-mdr'), 'created_by' => $outsider->id,
            'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['operator'])->postJson("/regulated/device-incidents/{$incident->id}/safety-versions", [
            'device_unit_id' => $unit->id, 'classification' => 'usade',
            'clinical_narrative' => 'Clinical review identifies an unanticipated serious adverse device effect.',
            'source_references' => ['Source worksheet MDR-SAFETY-001'],
        ])->assertCreated()->assertJsonPath('version', 1)->assertJsonPath('classification', 'usade');
        $versionId = (int) \DB::table('regulated_mdr_safety_versions')->value('id');
        $this->actingAs($domain['investigator'])->postJson("/regulated/mdr-safety-versions/{$versionId}/assessments", [
            'assessment_type' => 'investigator', 'serious' => true,
            'seriousness_criteria' => ['hospitalization'], 'causality' => 'probable',
            'expectedness' => 'unexpected', 'rationale' => 'Investigator assessment based on the source medical record.',
        ])->assertCreated();
        $this->actingAs($domain['investigator'])->postJson("/regulated/mdr-safety-versions/{$versionId}/assessments", [
            'assessment_type' => 'sponsor', 'serious' => true, 'seriousness_criteria' => ['hospitalization'],
            'causality' => 'probable', 'expectedness' => 'unexpected', 'rationale' => 'Attempted dual assessment by one person.',
        ])->assertForbidden();
        $this->actingAs($domain['reviewer'])->postJson("/regulated/mdr-safety-versions/{$versionId}/assessments", [
            'assessment_type' => 'sponsor', 'serious' => true,
            'seriousness_criteria' => ['hospitalization'], 'causality' => 'definite',
            'expectedness' => 'unexpected', 'rationale' => 'Sponsor medical assessment independently confirms the relationship.',
        ])->assertCreated();
        $this->actingAs($domain['reviewer'])->postJson("/regulated/mdr-safety-versions/{$versionId}/reportability-snapshot", [
            'reportability' => 'reportable', 'owner_id' => $domain['operator']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('finalizer');
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_mdr_reportability_snapshots')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
            'study_site_id' => $domain['site']->id, 'execution_release_id' => $release->id,
            'mdr_safety_version_id' => $versionId, 'device_incident_id' => $incident->id,
            'classification' => 'usade', 'reportability' => 'reportable', 'owner_id' => $domain['operator']->id,
            'clock_started_at' => $incident->awareness_at, 'initial_due_at' => now()->addDay(),
            'deadline_policy_version' => 'conservative-operational-v1', 'snapshot_payload' => '{}',
            'payload_sha256' => hash('sha256', 'raw-dependent-finalizer'),
            'finalized_by' => $domain['reviewer']->id, 'finalized_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['finalizer'])->postJson("/regulated/mdr-safety-versions/{$versionId}/reportability-snapshot", [
            'reportability' => 'reportable', 'owner_id' => $domain['operator']->id,
            'follow_up_due_at' => now()->addDays(2)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('deadline_policy_version', 'conservative-operational-v1');
        $snapshotId = (int) \DB::table('regulated_mdr_reportability_snapshots')->value('id');
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-reportability/{$snapshotId}/capas", [
            'root_cause' => 'Connector tolerance drift was not covered by the incoming inspection sampling plan.',
            'root_cause_method' => 'five_whys', 'owner_id' => $domain['operator']->id,
            'target_close_date' => now()->addDays(30)->toDateString(),
        ])->assertCreated()->assertJsonPath('status', 'open');
        $capaId = (int) \DB::table('regulated_mdr_capas')->value('id');
        try {
            \DB::transaction(fn () => \DB::table('regulated_mdr_capas')->where('id', $capaId)->update([
                'status' => 'closed', 'accepted_by' => $domain['finalizer']->id, 'accepted_at' => now(),
            ]));
            $this->fail('Database lifecycle must reject CAPA close without completed actions and effectiveness review.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-capas/{$capaId}/actions", [
            'action_type' => 'corrective', 'description' => 'Extend incoming inspection and quarantine affected device lots.',
            'owner_id' => $domain['operator']->id, 'due_date' => now()->addDays(10)->toDateString(),
        ])->assertCreated();
        $actionId = (int) \DB::table('regulated_mdr_capa_actions')->value('id');
        $this->actingAs($domain['finalizer'])->postJson("/regulated/mdr-capas/{$capaId}/close")
            ->assertUnprocessable()->assertJsonValidationErrors('closure');
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-capa-actions/{$actionId}/complete", [
            'evidence' => 'Inspection procedure and quarantine work instruction were approved and deployed.',
        ])->assertOk()->assertJsonPath('status', 'completed');
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-capas/{$capaId}/effectiveness", [
            'outcome' => 'effective', 'evidence' => 'Maker attempted to review own CAPA.',
        ])->assertUnprocessable()->assertJsonValidationErrors('reviewer');
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_mdr_capa_effectiveness_reviews')->insert([
            'uuid' => (string) Str::uuid(), 'capa_id' => $capaId, 'study_id' => $domain['study']->id,
            'sequence' => 1, 'outcome' => 'effective', 'evidence' => 'Raw dependent review.',
            'payload_sha256' => hash('sha256', 'raw-dependent-review'),
            'reviewed_by' => $domain['operator']->id, 'reviewed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['reviewer'])->postJson("/regulated/mdr-capas/{$capaId}/effectiveness", [
            'outcome' => 'effective', 'evidence' => 'Three consecutive lots passed expanded inspection without recurrence.',
        ])->assertCreated();
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-capas/{$capaId}/actions", [
            'action_type' => 'preventive', 'description' => 'Attempted action after effective review.',
            'owner_id' => $domain['operator']->id, 'due_date' => now()->addDays(5)->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('capa');
        $this->actingAs($domain['reviewer'])->postJson("/regulated/mdr-capas/{$capaId}/close")
            ->assertUnprocessable()->assertJsonValidationErrors('closure');
        $this->actingAs($domain['finalizer'])->postJson("/regulated/mdr-capas/{$capaId}/close")
            ->assertOk()->assertJsonPath('status', 'closed');
        $this->assertRawWriteRejected(fn () => \DB::table('regulated_mdr_capa_actions')->insert([
            'uuid' => (string) Str::uuid(), 'capa_id' => $capaId, 'study_id' => $domain['study']->id,
            'sequence' => 2, 'action_type' => 'preventive', 'description' => 'Late raw action.',
            'owner_id' => $domain['operator']->id, 'due_date' => now()->addDays(5)->toDateString(),
            'created_by' => $domain['operator']->id, 'status' => 'open',
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($domain['operator'])->postJson("/regulated/mdr-capas/{$capaId}/actions", [
            'action_type' => 'preventive', 'description' => 'Attempted action after closure.',
            'owner_id' => $domain['operator']->id, 'due_date' => now()->addDays(5)->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('capa');

        try {
            \DB::transaction(fn () => \DB::table('regulated_mdr_safety_versions')->where('id', $versionId)
                ->update(['classification' => 'ae']));
            $this->fail('MDR safety version must remain immutable at the database boundary.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_postgresql_keeps_one_active_release_when_competing_writes_bypass_the_service(): void
    {
        if (\DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific concurrency invariant.');
        }

        $domain = $this->domain();
        $release = $this->activateRelease($domain, $domain['psp']);
        $this->assertGreaterThanOrEqual(14, (int) \DB::scalar(<<<'SQL'
            SELECT count(*)
            FROM pg_trigger
            WHERE NOT tgisinternal
              AND tgname IN (
                'regulated_execution_releases_lifecycle',
                'regulated_device_unit_events_append_only',
                'regulated_specimen_volume_events_append_only',
                'regulated_assays_append_only',
                'regulated_lab_qc_results_append_only',
                'regulated_performance_results_qc_gate',
                'regulated_mdr_safety_versions_append_only',
                'regulated_mdr_capas_controlled',
                'regulated_ivdr_result_sources_controlled',
                'regulated_ivdr_analysis_snapshots_controlled',
                'regulated_specimen_chain_release_gate',
                'regulated_mdr_safety_release_gate',
                'regulated_lab_runs_controlled',
                'regulated_device_units_controlled'
              )
            SQL));

        try {
            \DB::transaction(fn () => \DB::table('regulated_execution_releases')->insert([
                'uuid' => (string) Str::uuid(), 'study_id' => $domain['study']->id,
                'plan_version_id' => $domain['psp']->id, 'study_build_release_id' => $domain['build']->id,
                'plan_type' => 'psp', 'version' => 2, 'status' => 'active',
                'manifest' => \DB::table('regulated_execution_releases')->where('id', $release->id)->value('manifest'),
                'manifest_sha256' => $release->manifest_sha256, 'created_by' => $domain['creator']->id,
                'approved_by' => $domain['approver']->id, 'approved_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->fail('The partial unique index must serialize competing active releases.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, RegulatedExecutionRelease::query()
            ->where('study_id', $domain['study']->id)->where('plan_type', 'psp')->where('status', 'active')->count());
    }

    private function activateRelease(array $domain, RegulatedPlanVersion $plan): RegulatedExecutionRelease
    {
        $this->actingAs($domain['creator'])->postJson("/device-regulatory/studies/{$domain['study']->id}/execution-releases", [
            'plan_version_id' => $plan->id, 'study_build_release_id' => $domain['build']->id,
        ])->assertCreated();
        $release = RegulatedExecutionRelease::query()->where('plan_version_id', $plan->id)->sole();
        $this->actingAs($domain['approver'])->postJson("/device-regulatory/execution-releases/{$release->id}/approve")->assertOk();

        return $release->fresh();
    }

    private function assertRawWriteRejected(\Closure $write): void
    {
        try {
            \DB::transaction($write);
            $this->fail('The database integrity boundary must reject this raw write.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function specimenPayload(string $accession): array
    {
        return [
            'accession_number' => $accession, 'specimen_type' => 'plasma',
            'container_type' => 'EDTA tube', 'additive' => 'EDTA', 'initial_volume' => 10,
            'volume_unit' => 'mL', 'collected_at' => now()->subMinutes(30)->toIso8601String(),
            'location' => 'Site lab', 'custodian' => 'Site technician', 'temperature_c' => 4,
        ];
    }

    private function approvedResultSource(array $domain, RegulatedLabRun $run, string $payload, string $identifier, string $value): RegulatedIvdrResultSource
    {
        $this->actingAs($domain['operator'])->postJson("/regulated/lab-runs/{$run->id}/result-sources", [
            'source_mode' => 'manual', 'external_identifier' => $identifier,
            'source_payload' => $payload, 'source_payload_sha256' => hash('sha256', $payload),
            'proposed_value' => $value, 'proposed_unit' => 'index',
        ])->assertCreated()->assertJsonPath('status', 'pending');
        $source = RegulatedIvdrResultSource::query()->where('lab_run_id', $run->id)->latest('id')->firstOrFail();
        try {
            \DB::transaction(fn () => \DB::table('regulated_ivdr_result_sources')->where('id', $source->id)->update([
                'status' => 'approved', 'reviewed_by' => $domain['operator']->id,
                'reviewed_at' => now(), 'review_reason' => 'Invalid direct self approval.',
            ]));
            $this->fail('Database maker-checker control must reject direct self approval.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        $this->actingAs($domain['operator'])->postJson("/regulated/ivdr-result-sources/{$source->id}/review", [
            'decision' => 'approved', 'reason' => 'Attempted maker self-review.',
        ])->assertUnprocessable()->assertJsonValidationErrors('reviewer');
        $this->actingAs($domain['reviewer'])->postJson("/regulated/ivdr-result-sources/{$source->id}/review", [
            'decision' => 'approved', 'reason' => 'Source reconciled against the controlled laboratory record.',
        ])->assertOk()->assertJsonPath('status', 'approved');

        return $source->fresh();
    }

    private function domain(): array
    {
        config(['clinic.release.require_active_study_build' => true]);

        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Profiles CD Sponsor',
            'slug' => 'profiles-cd-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $creator = $this->user($tenant, 'creator@example.test', TenantRole::TenantAdmin);
        $approver = $this->user($tenant, 'approver@example.test', TenantRole::TenantAdmin);
        $operator = $this->user($tenant, 'operator@example.test', TenantRole::Member);
        $reviewer = $this->user($tenant, 'reviewer@example.test', TenantRole::Member);
        $investigator = $this->user($tenant, 'investigator@example.test', TenantRole::Member);
        $finalizer = $this->user($tenant, 'finalizer@example.test', TenantRole::Member);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'CD-P0',
            'protocol_number' => 'CD-P0-001', 'title' => 'Profiles C/D execution core',
            'sponsor_name' => $tenant->name, 'protocol_version' => 1,
            'status' => 'active', 'released_at' => now(), 'created_by' => $creator->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Site PL01', 'country_code' => 'PL', 'timezone' => 'Europe/Warsaw',
            'status' => 'active', 'activated_at' => now(),
        ]);
        foreach ([
            [$creator, StudyRole::SponsorAdmin, null], [$approver, StudyRole::SponsorAdmin, null],
            [$operator, StudyRole::SafetyOfficer, null], [$reviewer, StudyRole::SafetyOfficer, null],
            [$investigator, StudyRole::Investigator, $site->id], [$finalizer, StudyRole::SafetyOfficer, null],
        ] as [$user, $role, $siteId]) {
            StudyMembership::query()->create([
                'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $siteId, 'role' => $role,
                'is_active' => true, 'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
            ]);
        }
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-001', 'status' => 'active', 'screened_at' => now(), 'enrolled_at' => now(),
            'created_by' => $creator->id,
        ]);
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id, 'consent_type' => 'main_icf',
            'document_version' => '1.0', 'document_sha256' => str_repeat('c', 64), 'status' => 'given',
            'method' => 'paper', 'decision_at' => now()->subDay(), 'effective_at' => now()->subDay(), 'recorded_by' => $creator->id,
        ]);
        $profile = app(RegulatedProfileService::class)->configure($study, $creator, 'MIXED', [
            'ctr_pv' => false, 'e2b_r3' => false, 'rtms' => false,
            'imp_accountability' => false, 'mdr' => true, 'ivdr' => true,
        ]);
        $profile = app(RegulatedProfileService::class)->activate($profile, $approver);
        foreach ([RegulatedAccessService::MDR_VIGILANCE, RegulatedAccessService::IVDR_LABORATORY] as $scope) {
            $this->grant($study, $operator, $scope, $creator, $approver, null, 'LMS:'.$scope);
        }
        $this->grant(
            $study,
            $reviewer,
            RegulatedAccessService::IVDR_LABORATORY,
            $creator,
            $approver,
            null,
            'LMS:independent-qc-review',
        );
        foreach ([
            [$reviewer, RegulatedAccessService::MDR_VIGILANCE, null, 'mdr-sponsor-assessment'],
            [$investigator, RegulatedAccessService::MDR_VIGILANCE, $site->id, 'mdr-investigator-assessment'],
            [$finalizer, RegulatedAccessService::MDR_VIGILANCE, null, 'mdr-independent-finalizer'],
        ] as [$user, $scope, $siteId, $evidence]) {
            $this->grant($study, $user, $scope, $creator, $approver, $siteId, 'LMS:'.$evidence);
        }
        [$cip, $cipEndpoint] = $this->plan($study, $profile, $creator, $approver, 'cip', 'CIP-P0', 'PERFORMANCE-P0', 'performance', '%');
        [$psp, $pspEndpoint] = $this->plan($study, $profile, $creator, $approver, 'psp', 'PSP-P0', 'ANALYTICAL-P0', 'analytical_performance', 'index');
        $consentDocument = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'country_code' => 'PL', 'language_code' => 'pl', 'consent_type' => 'main_icf',
            'version' => '1.0', 'title' => 'Profiles C/D main ICF',
            'document_sha256' => hash('sha256', 'profiles-cd-main-icf-v1'),
            'status' => 'approved', 'requires_reconsent' => false, 'effective_from' => now()->subDay(),
            'created_by' => $creator->id, 'approved_by' => $approver->id, 'approved_at' => now()->subDay(),
        ]);
        $buildManifest = [
            'contract' => 'clinic-study-build.v1', 'profile_id' => $profile->id, 'forms' => [],
            'consent_documents' => [[
                'uuid' => $consentDocument->uuid,
                'document_sha256' => $consentDocument->document_sha256,
                'effective_to' => null,
            ]],
        ];
        $build = StudyBuildRelease::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'regulated_profile_id' => $profile->id,
            'version' => 1, 'protocol_version' => 1, 'status' => 'draft', 'manifest' => $buildManifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($buildManifest)),
            'generated_by' => $creator->id,
        ]);
        $build->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()]);
        $study->update(['active_study_build_release_id' => $build->id]);
        $study->refresh();
        $consentGate = app(ActiveConsentGate::class);
        $requirement = $consentGate->currentRequirement($subject, 'main_icf', 'pl', now(), $creator);
        $consentEvidence = $consentGate->decisionEvidence($subject, $requirement, 'given', 'paper', now(), null);
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'study_build_release_id' => $build->id,
            'study_build_consent_requirement_id' => $requirement->id,
            'consent_document_id' => $consentDocument->id,
            'study_site_id' => $site->id, 'country_code' => 'PL', 'language_code' => 'pl',
            'consent_type' => 'main_icf', 'document_version' => $consentDocument->version,
            'document_sha256' => $consentDocument->document_sha256, 'status' => 'given', 'method' => 'paper',
            'authentication_method' => 'identity_verified', 'authenticated_at' => now(),
            'decision_at' => now(), 'effective_at' => now(), 'recorded_by' => $creator->id,
            'decision_evidence' => $consentEvidence,
            'decision_evidence_sha256' => hash('sha256', CanonicalJson::encode($consentEvidence)),
        ]);

        return compact('tenant', 'creator', 'approver', 'operator', 'reviewer', 'investigator', 'finalizer', 'study', 'site', 'subject', 'profile', 'cip', 'cipEndpoint', 'psp', 'pspEndpoint', 'build');
    }

    private function grant(
        Study $study,
        User $user,
        string $scope,
        User $requester,
        User $approver,
        ?int $siteId,
        string $evidence,
    ): RegulatedAccessGrant {
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $user, $requester, [
            'study_site_id' => $siteId, 'scope' => $scope,
            'training_evidence_reference' => $evidence, 'expires_at' => now()->addYear(),
        ]);

        return app(RegulatedProfileService::class)->approveGrant($grant, $approver, 'Clinical!Password2026');
    }

    private function plan(
        Study $study,
        RegulatedStudyProfile $profile,
        User $creator,
        User $approver,
        string $type,
        string $reference,
        string $endpointCode,
        string $domain,
        string $unit,
    ): array {
        $definition = ['objective' => $reference, 'design' => ['type' => 'confirmatory']];
        $plan = RegulatedPlanVersion::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'regulated_study_profile_id' => $profile->id,
            'version' => 1, 'plan_type' => $type, 'reference_code' => $reference, 'title' => $reference,
            'definition' => $definition,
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
        $plan->update([
            'status' => 'approved',
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);

        return [$plan, $endpoint];
    }

    private function user(Tenant $tenant, string $email, TenantRole $role): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => Str::lower(Str::random(5)).$email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => $role, 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }
}
