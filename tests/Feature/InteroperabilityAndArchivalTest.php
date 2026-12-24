<?php

namespace Tests\Feature;

use App\Enums\FormStatus;
use App\Enums\StudyRole;
use App\Models\ClinicalExport;
use App\Models\ClinicalIntegration;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\InboundClinicalMessage;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\DataManagement\CdiscOdmExportService;
use App\Services\DataManagement\RecordRetentionService;
use App\Services\Integrations\ClinicalMappingService;
use App\Services\Integrations\ClinicalReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InteroperabilityAndArchivalTest extends TestCase
{
    use RefreshDatabase;

    public function test_hl7_v2_oru_is_acknowledged_encrypted_staged_and_never_auto_written(): void
    {
        $fixture = $this->fixture('hl7_v2');
        $body = "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|CTRL001|P|2.5.1\r"
            ."PID|1||{$fixture['subject']->uuid}^^^CLINIC_SUBJECT\r"
            ."OBR|1||ORDER-1|718-7^Hemoglobin^LN\r"
            ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|12-16|N|||F|||20260713115500\r";
        $response = $this->signedHl7($fixture['integration'], $fixture['secret'], $body);

        $response->assertStatus(202)
            ->assertHeader('Content-Type', 'application/hl7-v2')
            ->assertHeader('X-Clinic-Status', 'received')
            ->assertHeader('X-Clinic-Auto-Written-To-CRF', 'false');
        $this->assertStringContainsString('MSA|AA|CTRL001', $response->getContent());
        $message = InboundClinicalMessage::query()->firstOrFail();
        $this->assertSame('hl7_v2', $message->transport);
        $this->assertSame('ORU^R01', $message->message_type);
        $this->assertSame('locally_validated', $message->validation_status);
        $this->assertSame('13.4', data_get($message->normalized_payload, 'observations.0.value'));
        $this->assertStringNotContainsString('13.4', (string) DB::table('inbound_clinical_messages')->value('payload'));
        $this->assertDatabaseHas('audit_events', ['event_type' => 'integration.hl7_v2_received']);
    }

    public function test_integration_creation_command_uses_supported_transport_contracts(): void
    {
        $fixture = $this->fixture('fhir_r4');

        $this->artisan('clinic:integration-create', [
            'studyUuid' => $fixture['study']->uuid,
            'name' => 'FHIR R4 command credential',
        ])->assertSuccessful();
        $this->artisan('clinic:integration-create', [
            'studyUuid' => $fixture['study']->uuid,
            'name' => 'HL7 v2 command credential',
            '--type' => 'hl7_v2',
        ])->assertSuccessful();
        $this->artisan('clinic:integration-create', [
            'studyUuid' => $fixture['study']->uuid,
            'name' => 'Unsupported credential',
            '--type' => 'fhir_json_staging',
        ])->assertFailed();

        $this->assertDatabaseHas('clinical_integrations', ['name' => 'FHIR R4 command credential', 'type' => 'fhir_r4']);
        $this->assertDatabaseHas('clinical_integrations', ['name' => 'HL7 v2 command credential', 'type' => 'hl7_v2']);
        $this->assertDatabaseMissing('clinical_integrations', ['name' => 'Unsupported credential']);
    }

    public function test_hl7_v2_direct_identity_is_quarantined(): void
    {
        $fixture = $this->fixture('hl7_v2');
        $body = "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|CTRL002|P|2.5.1\r"
            ."PID|1||12345^^^HOSP^MR||Kowalski^Jan||19800101|M|||Ulica 1\r"
            ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r";

        $this->signedHl7($fixture['integration'], $fixture['secret'], $body)
            ->assertStatus(202)->assertHeader('X-Clinic-Status', 'quarantined');
        $this->assertDatabaseHas('inbound_clinical_messages', ['status' => 'quarantined']);
    }

    public function test_hl7_v2_next_of_kin_or_provider_identity_is_quarantined(): void
    {
        $fixture = $this->fixture('hl7_v2');
        $body = "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|CTRL003|P|2.5.1\r"
            ."NK1|1|Kowalska^Anna|SPO\r"
            ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r";

        $this->signedHl7($fixture['integration'], $fixture['secret'], $body)
            ->assertStatus(202)->assertHeader('X-Clinic-Status', 'quarantined');
    }

    public function test_hl7_v2_tokenless_mixed_provider_narrative_and_unknown_segments_fail_closed(): void
    {
        $fixture = $this->fixture('hl7_v2');
        $token = $fixture['subject']->uuid;
        $messages = [
            'tokenless' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT01|P|2.5.1\r"
                ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r",
            'mixed' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT02|P|2.5.1\r"
                ."PID|1||{$token}^^^CLINIC_SUBJECT\rPID|2||OTHER-TOKEN^^^CLINIC_SUBJECT\r"
                ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r",
            'provider' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT03|P|2.5.1\r"
                ."PID|1||{$token}^^^CLINIC_SUBJECT\rPV1|1|I|WARD||||12345^Kowalski^Jan\r"
                ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r",
            'narrative' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT04|P|2.5.1\r"
                ."PID|1||{$token}^^^CLINIC_SUBJECT\rNTE|1||Patient Jan Kowalski\r"
                ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r",
            'unknown' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT05|P|2.5.1\r"
                ."PID|1||{$token}^^^CLINIC_SUBJECT\rZPI|Patient private field\r"
                ."OBX|1|NM|718-7^Hemoglobin^LN||13.4|g/dL|||||F\r",
            'free-text-value' => "MSH|^~\\&|LIS|HOSP|CLINIC|ECRF|20260713120000||ORU^R01|STRICT06|P|2.5.1\r"
                ."PID|1||{$token}^^^CLINIC_SUBJECT\r"
                ."OBX|1|TX|718-7^Hemoglobin^LN||Patient Jan Kowalski||||||F\r",
        ];

        foreach ($messages as $name => $body) {
            $this->signedHl7($fixture['integration'], $fixture['secret'], $body)
                ->assertAccepted()
                ->assertHeader('X-Clinic-Status', 'quarantined');
            $message = InboundClinicalMessage::query()->latest('id')->firstOrFail();
            $this->assertNotEmpty($message->validation_errors, 'Expected fail-closed evidence for '.$name);
            if ($name === 'free-text-value') {
                $this->assertStringNotContainsString('Jan Kowalski', json_encode($message->normalized_payload, JSON_THROW_ON_ERROR));
            }
        }
    }

    public function test_approved_mapping_requires_independent_user_and_human_reconciliation_updates_crf(): void
    {
        $fixture = $this->fixture('fhir_r4');
        $message = $fixture['integration']->messages()->create([
            'uuid' => (string) Str::uuid(), 'nonce' => 'nonce_'.Str::random(24),
            'external_message_id' => 'LAB-1', 'transport' => 'fhir_r4',
            'fhir_resource_type' => 'Observation', 'message_type' => 'Observation',
            'status' => 'received', 'validation_status' => 'locally_validated',
            'validation_errors' => [], 'payload_sha256' => hash('sha256', 'source'),
            'canonical_sha256' => hash('sha256', 'canonical'),
            'payload' => ['resourceType' => 'Observation', 'valueQuantity' => ['value' => 13.4]],
            'normalized_payload' => [
                'subject_token' => $fixture['subject']->uuid,
                'subject_tokens' => [$fixture['subject']->uuid],
                'observations' => [['value' => 13.4]],
            ],
            'received_at' => now(), 'purge_after' => now()->addDay(),
        ]);
        $request = Request::create('/test', 'POST');
        $request->setUserResolver(fn () => $fixture['dataManagerOne']);
        $mapping = app(ClinicalMappingService::class)->create($fixture['integration'], $fixture['form'], [
            'name' => 'Hemoglobin', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value',
            'target_field_path' => 'labs.hgb', 'transform_definition' => ['type' => 'number'],
        ], $fixture['dataManagerOne'], $request);

        try {
            app(ClinicalMappingService::class)->approve($mapping, $fixture['dataManagerOne'], 'Clinical!Password2026', $request);
            $this->fail('Self approval should fail.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $request->setUserResolver(fn () => $fixture['dataManagerTwo']);
        app(ClinicalMappingService::class)->approve($mapping, $fixture['dataManagerTwo'], 'Clinical!Password2026', $request);

        foreach ([
            ['subject_token' => null, 'subject_tokens' => []],
            ['subject_token' => $fixture['subject']->uuid, 'subject_tokens' => [$fixture['subject']->uuid, 'OTHER-TOKEN']],
            ['subject_token' => 'OTHER-TOKEN', 'subject_tokens' => ['OTHER-TOKEN']],
        ] as $index => $identity) {
            $invalidMessage = $fixture['integration']->messages()->create([
                'uuid' => (string) Str::uuid(), 'nonce' => 'invalid_nonce_'.Str::random(24),
                'external_message_id' => 'INVALID-SUBJECT-'.$index, 'transport' => 'fhir_r4',
                'fhir_resource_type' => 'Observation', 'message_type' => 'Observation',
                'status' => 'received', 'validation_status' => 'locally_validated',
                'validation_errors' => [], 'payload_sha256' => hash('sha256', 'invalid-'.$index),
                'canonical_sha256' => hash('sha256', 'invalid-canonical-'.$index),
                'payload' => ['resourceType' => 'Observation', 'valueQuantity' => ['value' => 13.4]],
                'normalized_payload' => $identity + ['observations' => [['value' => 13.4]]],
                'received_at' => now(), 'purge_after' => now()->addDay(),
            ]);
            try {
                app(ClinicalReconciliationService::class)->stage(
                    $invalidMessage, $mapping->fresh(), $fixture['instance'], $fixture['dataManagerTwo'], $request,
                );
                $this->fail('Tokenless or mixed source evidence must not be manually assigned.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('subject', $exception->errors());
            }
        }

        $item = app(ClinicalReconciliationService::class)->stage(
            $message, $mapping->fresh(), $fixture['instance'], $fixture['dataManagerTwo'], $request,
        );
        $this->assertSame('pending', $item->status);
        $this->assertSame([], $fixture['instance']->fresh()->data ?? []);
        app(ClinicalReconciliationService::class)->apply(
            $item, $fixture['dataManagerTwo'], 'Zweryfikowano wynik z LIS względem dokumentu interfejsu.', $request,
        );

        $this->assertSame(13.4, data_get($fixture['instance']->fresh()->data, 'labs.hgb'));
        $this->assertSame('applied', $item->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'integration.reconciliation_applied']);
    }

    public function test_odm_export_is_self_describing_and_parseable(): void
    {
        $clinicalData = [
            'export' => ['uuid' => (string) Str::uuid(), 'type' => 'study_export'],
            'study' => ['uuid' => (string) Str::uuid(), 'code' => 'OBS-001', 'protocol_number' => 'P-001', 'protocol_version' => 2, 'title' => 'Study'],
            'subjects' => [[
                'subject_key' => 'PL01-0001',
                'visits' => [[
                    'code' => 'BASE', 'sequence' => 1,
                    'forms' => [[
                        'form' => [
                            'uuid' => (string) Str::uuid(), 'code' => 'LAB', 'name' => 'Laboratory', 'version' => 1,
                            'schema_definition' => ['fields' => [
                                ['path' => 'labs.hgb', 'label' => 'Hemoglobin', 'type' => 'number', 'required' => true, 'unit' => 'g/dL'],
                                ['path' => 'comment', 'label' => 'Comment', 'type' => 'string'],
                                ['path' => 'explicit_null', 'label' => 'Explicit null', 'type' => 'string'],
                                ['path' => 'missing', 'label' => 'Missing', 'type' => 'string'],
                                ['path' => 'confirmed', 'label' => 'Confirmed', 'type' => 'boolean'],
                            ]],
                        ],
                        'data' => [
                            'labs' => ['hgb' => 13.4], 'comment' => '',
                            'explicit_null' => null, 'confirmed' => false,
                            'not_in_metadata' => 'must not be exported',
                        ],
                    ]],
                ]],
            ]],
        ];

        $xml = app(CdiscOdmExportService::class)->toXml($clinicalData);
        $document = simplexml_load_string($xml);
        $this->assertNotFalse($document);
        $this->assertStringContainsString('ODMVersion="1.3.2"', $xml);
        $this->assertStringContainsString('ItemData', $xml);
        $this->assertStringContainsString('13.4', $xml);
        $this->assertStringNotContainsString('identity_vault', $xml);
        $document->registerXPathNamespace('odm', 'http://www.cdisc.org/ns/odm/v1.3');
        $this->assertCount(1, $document->xpath('//odm:StudyEventDef[@OID="SE.BASE"]'));
        $this->assertCount(1, $document->xpath('//odm:StudyEventDef[@OID="SE.BASE"]/odm:FormRef[@FormOID="FORM.LAB.V1"]'));
        $this->assertCount(1, $document->xpath('//odm:ClinicalData/odm:SubjectData/odm:StudyEventData[@StudyEventOID="SE.BASE"]'));
        $this->assertCount(1, $document->xpath('//odm:FormDef[@OID="FORM.LAB.V1"]'));
        $this->assertCount(1, $document->xpath('//odm:FormData[@FormOID="FORM.LAB.V1"]'));
        $this->assertCount(1, $document->xpath('//odm:ItemDef[@OID="IT.LAB.V1.labs.hgb"]'));
        $this->assertCount(1, $document->xpath('//odm:ItemData[@ItemOID="IT.LAB.V1.labs.hgb" and @Value="13.4"]'));
        $this->assertCount(1, $document->xpath('//odm:ItemData[@ItemOID="IT.LAB.V1.comment" and @Value=""]'));
        $this->assertCount(1, $document->xpath('//odm:ItemData[@ItemOID="IT.LAB.V1.confirmed" and @Value="false"]'));
        $this->assertCount(0, $document->xpath('//odm:ItemData[@ItemOID="IT.LAB.V1.explicit_null"]'));
        $this->assertCount(0, $document->xpath('//odm:ItemData[@ItemOID="IT.LAB.V1.missing"]'));
        $this->assertStringNotContainsString('not_in_metadata', $xml);
    }

    public function test_retention_policy_legal_hold_and_archive_checkpoint_require_independent_evidence(): void
    {
        Storage::fake('local');
        config()->set('clinic.archive.disk', 'local');
        $receiptKeypair = sodium_crypto_sign_keypair();
        $receiptSecretKey = sodium_crypto_sign_secretkey($receiptKeypair);
        config()->set('clinic.archive.provider_id', 'qualified-object-store');
        config()->set('clinic.archive.receipt_public_key', base64_encode(sodium_crypto_sign_publickey($receiptKeypair)));
        $fixture = $this->fixture('fhir_r4');
        $request = Request::create('/test', 'POST');
        $request->setUserResolver(fn () => $fixture['dataManagerOne']);
        $retention = app(RecordRetentionService::class);
        $policy = $retention->createPolicy($fixture['study'], [
            'record_class' => 'clinical_data_archive', 'retention_years' => 5,
            'disposition_action' => 'review_then_destroy', 'worm_required' => true,
        ], $fixture['dataManagerOne'], $request);
        $request->setUserResolver(fn () => $fixture['dataManagerTwo']);
        $retention->approvePolicy($policy, $fixture['dataManagerTwo'], 'Clinical!Password2026', $request);

        $request->setUserResolver(fn () => $fixture['dataManagerOne']);
        $hold = $retention->placeHold($fixture['study'], ['scope_type' => 'study', 'reason' => 'Postępowanie inspekcyjne wymaga zachowania wszystkich dowodów.'], $fixture['dataManagerOne'], $request);
        $heldMessage = $fixture['integration']->messages()->create([
            'uuid' => (string) Str::uuid(), 'nonce' => 'nonce_'.Str::random(24),
            'external_message_id' => 'HELD-1', 'transport' => 'fhir_r4',
            'fhir_resource_type' => 'Observation', 'message_type' => 'Observation',
            'status' => 'received', 'validation_status' => 'locally_validated',
            'validation_errors' => [], 'payload_sha256' => hash('sha256', 'held-source'),
            'payload' => ['resourceType' => 'Observation', 'id' => 'held'],
            'normalized_payload' => [], 'received_at' => now()->subDay(), 'purge_after' => now()->subMinute(),
        ]);
        $this->artisan('clinic:purge-inbound-payloads')->assertSuccessful();
        $this->assertNotNull($heldMessage->fresh()->payload);
        $bytes = 'controlled-archive';
        $path = 'clinical-exports/'.$fixture['study']->uuid.'/export.zip';
        Storage::disk('local')->put($path, $bytes);
        $export = ClinicalExport::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $fixture['tenant']->id, 'study_id' => $fixture['study']->id,
            'export_type' => 'study_export', 'status' => 'completed', 'requested_by' => $fixture['dataManagerOne']->id,
            'requested_at' => now(), 'completed_at' => now(), 'artifact_disk' => 'local', 'artifact_path' => $path,
            'artifact_sha256' => hash('sha256', $bytes), 'artifact_bytes' => strlen($bytes),
            'manifest' => ['tenant_chain_cutoff_hash' => str_repeat('a', 64)], 'record_counts' => [],
        ]);
        $checkpoint = $retention->stageArchive($export, $fixture['dataManagerOne'], $request);
        $this->assertTrue($checkpoint->legal_hold);
        $this->assertSame('pending_worm_evidence', $checkpoint->status);

        $request->setUserResolver(fn () => $fixture['dataManagerTwo']);
        $providerRetentionUntil = now()->addYears(6)->startOfSecond();
        $providerReceipt = [
            'archive_checkpoint_uuid' => $checkpoint->uuid,
            'artifact_sha256' => $checkpoint->artifact_sha256,
            'manifest_sha256' => $checkpoint->manifest_sha256,
            'object_key_sha256' => hash('sha256', $checkpoint->object_key),
            'provider_id' => 'qualified-object-store',
            'provider_receipt_id' => 'receipt-001',
            'object_version_id' => 'version-001',
            'object_lock_mode' => 'COMPLIANCE',
            'retention_until' => $providerRetentionUntil->copy()->utc()->toIso8601String(),
        ];
        $retention->recordWormEvidence($checkpoint, [
            'worm_provider' => 'qualified-object-store',
            'provider_receipt_id' => 'receipt-001', 'object_version_id' => 'version-001',
            'provider_signature' => base64_encode(sodium_crypto_sign_detached(
                CanonicalJson::encode($providerReceipt),
                $receiptSecretKey,
            )),
            'object_lock_mode' => 'COMPLIANCE', 'retention_until' => $providerRetentionUntil,
            'password' => 'Clinical!Password2026',
        ], $fixture['dataManagerTwo'], $request);
        $retention->releaseHold($hold, $fixture['dataManagerTwo'], 'Clinical!Password2026', 'Inspekcja została formalnie zakończona i udokumentowana.', $request);
        $this->artisan('clinic:purge-inbound-payloads')->assertSuccessful();

        $this->assertSame('worm_evidence_recorded', $checkpoint->fresh()->status);
        $this->assertSame('released', $hold->fresh()->status);
        $this->assertNull($heldMessage->fresh()->payload);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'retention.worm_evidence_recorded']);
    }

    public function test_read_only_auditor_cannot_manage_interoperability_or_legal_holds(): void
    {
        $fixture = $this->fixture('fhir_r4');
        $auditor = $this->user($fixture['tenant'], 'auditor-'.Str::random(4).'@example.test');
        StudyMembership::query()->create([
            'study_id' => $fixture['study']->id,
            'user_id' => $auditor->id,
            'role' => StudyRole::Auditor,
            'is_active' => true,
            'training_confirmed_at' => now(),
        ]);

        $this->actingAs($auditor)
            ->get(route('studies.interoperability', $fixture['study']))
            ->assertForbidden();
        $this->actingAs($auditor)
            ->post(route('studies.legal-holds.store', $fixture['study']), [
                'scope_type' => 'study',
                'reason' => 'Auditor must not mutate retention evidence.',
            ])
            ->assertForbidden();
    }

    private function signedHl7(ClinicalIntegration $integration, string $secret, string $body)
    {
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

        return $this->call('POST', '/api/integrations/hl7-v2', [], [], [], [
            'CONTENT_TYPE' => 'application/hl7-v2', 'HTTP_ACCEPT' => 'application/hl7-v2',
            'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce, 'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body);
    }

    private function fixture(string $integrationType): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Interoperability Tenant', 'slug' => 'interop-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $dataManagerOne = $this->user($tenant, 'dm-one-'.Str::random(4).'@example.test');
        $dataManagerTwo = $this->user($tenant, 'dm-two-'.Str::random(4).'@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'INT-'.Str::upper(Str::random(4)),
            'protocol_number' => 'INT-P-'.Str::upper(Str::random(4)), 'title' => 'Interoperability', 'sponsor_name' => 'Sponsor',
            'status' => 'active', 'released_at' => now(), 'released_by' => $dataManagerOne->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01', 'name' => 'Site',
            'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
            'activated_at' => now(), 'activated_by' => $dataManagerOne->id,
        ]);
        foreach ([$dataManagerOne, $dataManagerTwo] as $user) {
            StudyMembership::query()->create([
                'study_id' => $study->id, 'user_id' => $user->id, 'role' => StudyRole::DataManager,
                'is_active' => true, 'training_confirmed_at' => now(),
            ]);
        }
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001', 'status' => 'active', 'screened_at' => now(), 'enrolled_at' => now(),
        ]);
        $subject->consents()->create([
            'uuid' => (string) Str::uuid(), 'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('a', 64), 'status' => 'given', 'method' => 'paper',
            'decision_at' => now(), 'effective_at' => now(), 'recorded_by' => $dataManagerOne->id,
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1, 'status' => 'started',
        ]);
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'labs.hgb', 'label' => 'Hemoglobin', 'type' => 'number', 'required' => false]]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'LAB', 'name' => 'Laboratory',
            'version' => 1, 'status' => 'published', 'schema_definition' => $schema,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)), 'published_at' => now(), 'published_by' => $dataManagerTwo->id,
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id, 'status' => FormStatus::NotStarted, 'source' => 'manual',
            'revision' => 0, 'signature_generation' => 1, 'data' => [], 'validation_errors' => [],
        ]);
        $secret = Str::random(64);
        $integration = ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'name' => 'Hospital Interface', 'type' => $integrationType,
            'key_id' => 'clinic_'.Str::lower(Str::random(24)), 'shared_secret' => $secret,
            'status' => 'active', 'allowed_resource_types' => ['Observation'],
            'mapping_rules' => [
                'fhir' => ['allow_tokenized_subject_reference' => true],
                'hl7_v2' => ['allowed_message_types' => ['ORU^R01'], 'allow_tokenized_pid' => true],
            ],
        ]);

        return compact('tenant', 'dataManagerOne', 'dataManagerTwo', 'study', 'site', 'subject', 'visit', 'form', 'instance', 'integration', 'secret');
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => 'member', 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }
}
