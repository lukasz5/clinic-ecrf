<?php

namespace Tests\Feature;

use App\Models\DeviceIncident;
use App\Models\RegulatedDevice;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSpecimen;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\DataManagement\ClinicalReconstructionPackageService;
use App\Services\DataManagement\RegulatedEvidenceIndexService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClinicalReconstructionV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_v2_is_deterministic_semantically_hashed_and_strictly_verified(): void
    {
        [$study] = $this->fixture();
        $service = app(ClinicalReconstructionPackageService::class);

        $first = $service->buildForStudy($study);
        $second = $service->buildForStudy($study->fresh());

        $this->assertSame('clinic-reconstruction.v2', $first['contract']);
        $this->assertSame($first, $second);
        $this->assertTrue($service->verify($first)['valid']);
        $this->assertSame($study->tenant->uuid, $first['scope']['tenant_uuid']);
        $this->assertSame($study->uuid, $first['scope']['study_uuid']);
        $this->assertSame(
            hash('sha256', CanonicalJson::encode($this->packageComponent($first))),
            $first['component_sha256'],
        );
        $this->assertFalse($first['restore_plan']['clinical_writes_performed']);
        $this->assertSame('staging_only', $first['restore_plan']['mode']);
        $this->assertFalse($first['restricted_dataset']['available']);

        $json = CanonicalJson::encode($first);
        $this->assertStringNotContainsString('vault://direct-identity', $json);
        $this->assertStringNotContainsString('participant@example.test', $json);
        foreach ($first['datasets']['common.subjects']['records'][0]['refs'] as $reference) {
            $this->assertTrue($reference === null || Str::isUuid($reference));
        }
    }

    public function test_v2_rejects_tampering_missing_resources_and_plaintext_unblinding(): void
    {
        [$study] = $this->fixture();
        $service = app(ClinicalReconstructionPackageService::class);
        $package = $service->buildForStudy($study);

        $tampered = $package;
        $tampered['datasets']['common.studies']['records'][0]['payload']['code'] = 'TAMPERED';
        $this->assertFalse($service->verify($tampered)['valid']);

        $missing = $package;
        unset($missing['datasets']['d.regulated_ivdr_analysis_population']);
        $this->assertFalse($service->verify($missing)['valid']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('dedicated KMS envelope exporter');
        $service->buildForStudy($study, true);
    }

    public function test_archived_v1_packages_remain_verifiable_without_emitting_new_v1_data(): void
    {
        [$study] = $this->fixture();
        $evidence = app(RegulatedEvidenceIndexService::class)->empty($study->uuid);
        $payload = [
            'study' => [
                'uuid' => $study->uuid,
                'tenant_uuid' => $study->tenant->uuid,
            ],
            'study_build' => null,
            'subjects' => [],
            'regulated_evidence_index' => $evidence,
        ];
        $payloadHash = hash('sha256', CanonicalJson::encode($payload));
        $manifest = [
            'payload_sha256' => $payloadHash,
            'study_uuid' => $study->uuid,
            'tenant_uuid' => $study->tenant->uuid,
            'study_build_uuid' => null,
            'regulated_evidence_index_sha256' => $evidence['index_sha256'],
            'counts' => [
                'subjects' => 0,
                'visits' => 0,
                'forms' => 0,
                'regulated_evidence_records' => 0,
            ],
        ];
        $package = [
            'contract' => 'clinic-reconstruction.v1',
            'payload' => $payload,
            'payload_sha256' => $payloadHash,
            'manifest' => $manifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
        ];

        $this->assertTrue(app(ClinicalReconstructionPackageService::class)->verify($package)['valid']);
    }

    public function test_subject_scope_contains_substantive_b_c_d_records_only_from_participant_graph(): void
    {
        [$study, $site, $subject, $otherSubject, $user] = $this->fixture();
        $this->profileRecords($study, $site, $subject, $user, 'ONE');
        $this->profileRecords($study, $site, $otherSubject, $user, 'TWO');

        $service = app(ClinicalReconstructionPackageService::class);
        $package = $service->buildForSubject($study, $subject);

        $this->assertTrue($service->verify($package)['valid']);
        $this->assertSame('subject', $package['scope']['type']);
        $this->assertSame($subject->uuid, $package['scope']['subject_uuid']);
        $this->assertSame(
            1,
            $package['datasets']['common.subjects']['record_count'],
            CanonicalJson::encode([
                'selection' => $package['selection'],
                'records' => $package['datasets']['common.subjects']['records'],
            ]),
        );
        $this->assertSame(1, $package['datasets']['b.regulated_safety_cases']['record_count']);
        $this->assertSame(1, $package['datasets']['c.regulated_device_incidents']['record_count']);
        $this->assertSame(1, $package['datasets']['d.regulated_specimens']['record_count']);
        $this->assertSame(
            'CASE-ONE',
            $package['datasets']['b.regulated_safety_cases']['records'][0]['payload']['case_number'],
        );
        $this->assertSame(
            'INC-ONE',
            $package['datasets']['c.regulated_device_incidents']['records'][0]['payload']['incident_number'],
        );
        $this->assertSame(
            'SPEC-ONE',
            $package['datasets']['d.regulated_specimens']['records'][0]['payload']['accession_number'],
        );
        $this->assertStringNotContainsString('CASE-TWO', CanonicalJson::encode($package));
        $this->assertStringNotContainsString('INC-TWO', CanonicalJson::encode($package));
        $this->assertStringNotContainsString('SPEC-TWO', CanonicalJson::encode($package));
    }

    /** @return array{Study, StudySite, Subject, Subject, User} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->create();
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'REC-V2-'.Str::upper(Str::random(5)),
            'protocol_number' => 'REC-PROT-'.Str::upper(Str::random(5)),
            'title' => 'Reconstruction v2 fixture',
            'sponsor_name' => 'Sponsor',
            'status' => 'draft',
            'protocol_version' => 1,
            'created_by' => $user->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'SITE-1',
            'name' => 'Site 1',
            'country_code' => 'PL',
            'timezone' => 'Europe/Warsaw',
            'status' => 'active',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => 'SUB-ONE',
            'status' => 'screened',
            'identity_vault_reference' => 'vault://direct-identity',
            'attributes' => ['email' => 'participant@example.test'],
            'created_by' => $user->id,
        ]);
        $otherSubject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => 'SUB-TWO',
            'status' => 'screened',
            'created_by' => $user->id,
        ]);

        return [$study->load('tenant'), $site, $subject, $otherSubject, $user];
    }

    private function profileRecords(
        Study $study,
        StudySite $site,
        Subject $subject,
        User $user,
        string $suffix,
    ): void {
        $event = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'event_number' => 'SAE-'.$suffix,
            'type' => 'sae',
            'term' => 'Controlled term '.$suffix,
            'narrative' => 'Free text must be excluded',
            'severity' => 'severe',
            'serious' => true,
            'seriousness_criteria' => ['hospitalization'],
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'outcome' => 'recovering',
            'onset_at' => now()->subDay(),
            'reported_at' => now()->subDay(),
            'status' => 'open',
            'reported_by' => $user->id,
        ]);
        RegulatedSafetyCase::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'safety_event_id' => $event->id,
            'subject_id' => $subject->id,
            'case_number' => 'CASE-'.$suffix,
            'classification' => 'sae',
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'outcome' => 'recovering',
            'seriousness_criteria' => ['hospitalization'],
            'sponsor_awareness_at' => now()->subDay(),
            'initial_due_at' => now()->addDay(),
            'deadline_policy_version' => 'fixture-v1',
            'status' => 'open',
            'version' => 1,
            'initial_snapshot' => ['case_number' => 'CASE-'.$suffix],
            'payload_sha256' => hash('sha256', 'CASE-'.$suffix),
            'created_by' => $user->id,
        ]);

        $device = RegulatedDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'device_identifier' => 'DEVICE-'.$suffix,
            'name' => 'Investigational device',
            'manufacturer' => 'Manufacturer',
            'status' => 'active',
            'registered_by' => $user->id,
        ]);
        DeviceIncident::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'device_id' => $device->id,
            'subject_id' => $subject->id,
            'study_site_id' => $site->id,
            'incident_number' => 'INC-'.$suffix,
            'type' => 'malfunction',
            'description' => 'Controlled incident '.$suffix,
            'severity' => 'minor',
            'serious' => false,
            'causality' => 'unlikely',
            'reportability' => 'not_reportable',
            'occurred_at' => now()->subDay(),
            'awareness_at' => now()->subDay(),
            'deadline_policy_version' => 'mdr-v1',
            'status' => 'closed',
            'reported_by' => $user->id,
        ]);
        RegulatedSpecimen::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'subject_id' => $subject->id,
            'study_site_id' => $site->id,
            'accession_number' => 'SPEC-'.$suffix,
            'specimen_type' => 'plasma',
            'collected_at' => now()->subHour(),
            'status' => 'received',
            'custody_hash' => hash('sha256', 'SPEC-'.$suffix),
            'created_by' => $user->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function packageComponent(array $package): array
    {
        return [
            'contract' => $package['dataset_contract'],
            'scope' => $package['scope'],
            'datasets' => $package['datasets'],
            'datasets_root_sha256' => $package['datasets_root_sha256'],
            'objects' => $package['objects'],
            'objects_root_sha256' => $package['objects_root_sha256'],
            'restore_plan' => $package['restore_plan'],
            'restore_plan_sha256' => $package['restore_plan_sha256'],
            'restricted_dataset' => $package['restricted_dataset'],
            'selection' => $package['selection'],
        ];
    }
}
