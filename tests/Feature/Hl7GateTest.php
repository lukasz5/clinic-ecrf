<?php

namespace Tests\Feature;

use App\Models\ClinicalIntegration;
use App\Models\InboundClinicalMessage;
use App\Models\Study;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Hl7GateTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_fhir_is_encrypted_staged_audited_and_replay_safe(): void
    {
        [$integration, $secret] = $this->integration();
        $body = json_encode([
            'resourceType' => 'Observation',
            'id' => 'lab-001',
            'status' => 'final',
            'code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '718-7']]],
            'subject' => ['reference' => 'Patient/subject-token-001'],
            'valueQuantity' => ['value' => 13.4, 'unit' => 'g/dL', 'system' => 'http://unitsofmeasure.org', 'code' => 'g/dL'],
        ], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));
        $server = [
            'CONTENT_TYPE' => 'application/fhir+json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id,
            'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce,
            'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ];

        $this->call('POST', '/api/integrations/fhir', [], [], [], $server, $body)
            ->assertStatus(202)
            ->assertJsonPath('status', 'received')
            ->assertJsonPath('auto_written_to_crf', false)
            ->assertJsonPath('payload_sha256', hash('sha256', $body));

        $storedPayload = (string) DB::table('inbound_clinical_messages')->value('payload');
        $this->assertStringNotContainsString('lab-001', $storedPayload);
        $this->assertDatabaseHas('audit_events', [
            'event_type' => 'integration.fhir_received',
            'study_id' => $integration->study_id,
        ]);

        $this->call('POST', '/api/integrations/fhir', [], [], [], $server, $body)
            ->assertStatus(409)->assertJsonPath('message', 'Replay detected.');
        $this->assertDatabaseCount('inbound_clinical_messages', 1);
    }

    public function test_patient_resource_is_quarantined_and_invalid_signature_is_rejected(): void
    {
        [$integration, $secret] = $this->integration(['Patient']);
        $body = json_encode(['resourceType' => 'Patient', 'id' => 'direct-identity'], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

        $this->call('POST', '/api/integrations/fhir', [], [], [], [
            'CONTENT_TYPE' => 'application/fhir+json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce, 'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body)->assertStatus(202)->assertJsonPath('status', 'quarantined');

        $this->call('POST', '/api/integrations/fhir', [], [], [], [
            'CONTENT_TYPE' => 'application/fhir+json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => 'nonce_'.Str::random(24), 'HTTP_X_CLINIC_SIGNATURE' => 'invalid',
        ], $body)->assertUnauthorized();
    }

    public function test_capability_manifest_does_not_claim_production_validation(): void
    {
        $this->getJson('/api/capabilities')
            ->assertOk()
            ->assertJsonPath('release_stage', 'functional-core-0.5.1-all-profile-technical-candidate-not-qualified-for-live-trials')
            ->assertJsonPath('contract_version', 'clinic-capabilities.v1')
            ->assertJsonPath('clinical_data_model', 'clinic-crf.v3')
            ->assertJsonPath('clinical_data_models.default', 'clinic-crf.v3')
            ->assertJsonPath('clinical_data_models.backward_compatible.0', 'clinic-crf.v2')
            ->assertJsonPath('clinical_data_models.backward_compatible.1', 'clinic-crf.v1')
            ->assertJsonPath('clinical_data_models.repeating_groups', true)
            ->assertJsonPath('integrations.fhir.local_structural_validation', true)
            ->assertJsonPath('integrations.fhir.fhir_r4_profile_validation', false)
            ->assertJsonPath('integrations.hl7_v2.mode', 'authenticated-er7-http-staging-with-ack')
            ->assertJsonPath('integrations.participant_evidence.direct_crf_write', false)
            ->assertJsonPath('integrations.participant_evidence.direct_consent_activation', false)
            ->assertJsonPath('integrations.odm.cdisc_odm_xml_1_3_2_export', true)
            ->assertJsonPath('integrations.odm.external_odm_1_3_2_xsd_validation', false)
            ->assertJsonPath('workflows.ctr_pv.external_xsd_and_business_rule_validation', false)
            ->assertJsonPath('workflows.ctr_pv.eudravigilance_gateway', false)
            ->assertJsonPath('workflows.ctr_pv.autonomous_randomization_algorithm', false)
            ->assertJsonPath('workflows.risk_based_monitoring.profile_a_b_c_d_signals', true)
            ->assertJsonPath('workflows.clinical_ai.autonomous_clinical_mutations', false)
            ->assertJsonPath('workflows.mdr.authority_submission', false)
            ->assertJsonPath('workflows.mdr.authority_submission_mode', 'manual-evidence-receipt-ledger-not-api')
            ->assertJsonPath('workflows.ivdr.authority_submission', false)
            ->assertJsonPath('workflows.ivdr.authority_submission_mode', 'manual-evidence-receipt-ledger-not-api')
            ->assertJsonPath('operations.external_services_supplied_by_repository', false)
            ->assertJsonPath('quality.independent_full_conformance_audit', false)
            ->assertJsonPath('guardrails.system_study_site_activation_gate', true)
            ->assertJsonPath('guardrails.fhir_direct_write_to_signed_crf', false)
            ->assertJsonPath('guardrails.ai_autonomous_clinical_mutations', false)
            ->assertJsonPath('guardrails.autonomous_regulatory_submission', false);
    }

    public function test_bundle_with_nested_patient_is_quarantined(): void
    {
        [$integration, $secret] = $this->integration(['Bundle']);
        $body = json_encode([
            'resourceType' => 'Bundle',
            'type' => 'transaction',
            'entry' => [['resource' => ['resourceType' => 'Patient', 'id' => 'direct-identity']]],
        ], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

        $this->call('POST', '/api/integrations/fhir', [], [], [], [
            'CONTENT_TYPE' => 'application/fhir+json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce, 'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body)->assertAccepted()->assertJsonPath('status', 'quarantined');
    }

    public function test_malformed_bundle_entry_is_quarantined_instead_of_crashing_normalization(): void
    {
        [$integration, $secret] = $this->integration(['Bundle']);
        $body = json_encode([
            'resourceType' => 'Bundle',
            'type' => 'collection',
            'entry' => ['not-a-fhir-entry'],
        ], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

        $this->call('POST', '/api/integrations/fhir', [], [], [], [
            'CONTENT_TYPE' => 'application/fhir+json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce, 'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body)
            ->assertAccepted()
            ->assertJsonPath('status', 'quarantined')
            ->assertJsonPath('validation_status', 'invalid');

        $this->assertDatabaseHas('inbound_clinical_messages', [
            'clinical_integration_id' => $integration->id,
            'status' => 'quarantined',
            'validation_status' => 'invalid',
        ]);
    }

    public function test_external_message_id_is_idempotent_for_identical_content(): void
    {
        [$integration, $secret] = $this->integration();
        $body = json_encode(['resourceType' => 'Observation', 'id' => 'repeatable'], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $send = function (string $nonce) use ($integration, $secret, $body, $timestamp) {
            $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

            return $this->call('POST', '/api/integrations/fhir', [], [], [], [
                'CONTENT_TYPE' => 'application/fhir+json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CLINIC_KEY' => $integration->key_id, 'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
                'HTTP_X_CLINIC_NONCE' => $nonce, 'HTTP_X_CLINIC_SIGNATURE' => $signature,
                'HTTP_X_EXTERNAL_MESSAGE_ID' => 'hospital-message-001',
            ], $body);
        };

        $send('nonce_'.Str::random(24))->assertAccepted();
        $send('nonce_'.Str::random(24))->assertOk()->assertJsonPath('idempotent_replay', true);
        $this->assertDatabaseCount('inbound_clinical_messages', 1);
    }

    public function test_fhir_staging_quarantines_identity_narrative_foreign_references_profiles_and_subject_cardinality(): void
    {
        [$integration, $secret] = $this->integration(['Bundle', 'Observation']);
        $base = [
            'resourceType' => 'Observation',
            'id' => 'strict-staging',
            'status' => 'final',
            'code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '718-7']]],
            'subject' => ['reference' => 'Patient/subject-token-001'],
            'valueQuantity' => ['value' => 13.4, 'system' => 'http://unitsofmeasure.org', 'code' => 'g/dL'],
        ];
        $cases = [];
        $cases['identifier'] = [$base + ['identifier' => [['value' => 'MRN-123']]], 'identity-quarantine'];
        $cases['performer-display'] = [$base + ['performer' => [['display' => 'Dr Jan Kowalski']]], 'identity-quarantine'];
        $cases['note'] = [$base + ['note' => [['text' => 'Free patient narrative']]], 'identity-quarantine'];
        $cases['narrative-text'] = [$base + ['text' => ['status' => 'generated', 'div' => '<div>Patient name</div>']], 'identity-quarantine'];
        $cases['uncontrolled-string-value'] = [$base + ['valueString' => 'Patient Jan Kowalski'], 'identity-quarantine'];
        $cases['contained'] = [$base + ['contained' => [['resourceType' => 'Patient', 'id' => 'identity']]], 'identity-quarantine'];
        $withAddress = $base;
        $withAddress['subject']['address'] = [['line' => ['Ulica 1']]];
        $cases['nested-pii'] = [$withAddress, 'identity-quarantine'];
        $cases['foreign-reference'] = [$base + ['specimen' => ['reference' => 'Specimen/source-001']], 'foreign-reference'];
        $cases['profile-not-allowlisted'] = [$base + ['meta' => ['profile' => ['https://hospital.example/fhir/StructureDefinition/custom-observation']]], 'profile-not-allowed'];
        $cases['unknown-element'] = [$base + ['extension' => [['url' => 'https://hospital.example/ext']]], 'element-not-allowed'];
        $tokenless = $base;
        unset($tokenless['subject']);
        $cases['tokenless'] = [$tokenless, 'subject-token-required'];
        $second = $base;
        $second['subject']['reference'] = 'Patient/subject-token-002';
        $cases['mixed-subjects'] = [[
            'resourceType' => 'Bundle',
            'type' => 'collection',
            'entry' => [['resource' => $base], ['resource' => $second]],
        ], 'mixed-subjects'];

        foreach ($cases as $name => [$payload, $expectedCode]) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->signedFhir($integration, $secret, $body)
                ->assertAccepted()
                ->assertJsonPath('status', 'quarantined')
                ->assertJsonPath('validation_status', 'invalid');

            $message = InboundClinicalMessage::query()->latest('id')->firstOrFail();
            $this->assertContains(
                $expectedCode,
                collect($message->validation_errors)->pluck('code')->all(),
                'Expected policy error for '.$name,
            );
        }
    }

    public function test_fhir_declared_profile_is_received_only_when_explicitly_allowlisted(): void
    {
        [$integration, $secret] = $this->integration();
        $profile = 'https://hospital.example/fhir/StructureDefinition/controlled-observation';
        $integration->update(['mapping_rules' => ['fhir' => [
            'allow_tokenized_subject_reference' => true,
            'allowed_profiles' => ['Observation' => [$profile]],
        ]]]);
        $body = json_encode([
            'resourceType' => 'Observation',
            'id' => 'profile-allowed',
            'meta' => ['profile' => [$profile]],
            'status' => 'final',
            'code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '718-7']]],
            'subject' => ['reference' => 'Patient/subject-token-001'],
            'valueQuantity' => ['value' => 13.4, 'system' => 'http://unitsofmeasure.org', 'code' => 'g/dL'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->signedFhir($integration->fresh(), $secret, $body)
            ->assertAccepted()
            ->assertJsonPath('status', 'received')
            ->assertJsonPath('validation_status', 'locally_validated');
    }

    public function test_expired_staging_payload_is_purged_but_evidence_is_retained(): void
    {
        [$integration] = $this->integration();
        $message = $integration->messages()->create([
            'uuid' => (string) Str::uuid(),
            'nonce' => 'nonce_'.Str::random(24),
            'fhir_resource_type' => 'Observation',
            'status' => 'received',
            'payload_sha256' => hash('sha256', 'payload'),
            'payload' => ['resourceType' => 'Observation', 'id' => 'expired'],
            'received_at' => now()->subDays(2),
            'purge_after' => now()->subMinute(),
        ]);

        $this->artisan('clinic:purge-inbound-payloads')->assertSuccessful();

        $this->assertNull($message->fresh()->payload);
        $this->assertSame('payload_purged', $message->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'integration.payload_purged']);
    }

    private function integration(array $allowed = ['Observation']): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'FHIR Tenant', 'slug' => 'fhir-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'FHIR-'.Str::upper(Str::random(4)),
            'protocol_number' => 'FHIR-PROT-'.Str::upper(Str::random(4)), 'title' => 'FHIR Test', 'sponsor_name' => 'FHIR Sponsor', 'status' => 'active',
        ]);
        $secret = Str::random(64);
        $integration = ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'name' => 'Integrator Gate', 'type' => 'fhir_r4', 'key_id' => 'clinic_'.Str::lower(Str::random(24)),
            'shared_secret' => $secret, 'status' => 'active', 'allowed_resource_types' => $allowed,
            'mapping_rules' => ['fhir' => ['allow_tokenized_subject_reference' => true]],
        ]);

        return [$integration, $secret];
    }

    private function signedFhir(ClinicalIntegration $integration, string $secret, string $body)
    {
        $timestamp = (string) time();
        $nonce = 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));

        return $this->call('POST', '/api/integrations/fhir', [], [], [], [
            'CONTENT_TYPE' => 'application/fhir+json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $integration->key_id,
            'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce,
            'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body);
    }
}
