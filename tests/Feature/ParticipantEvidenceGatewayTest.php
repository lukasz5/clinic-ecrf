<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ClinicalIntegration;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\ParticipantEvidenceEnvelope;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class ParticipantEvidenceGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_econsent_evidence_is_authenticated_staged_and_human_reviewed_without_activating_consent(): void
    {
        $fixture = $this->fixture();
        $document = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $fixture['study']->id,
            'consent_type' => 'main_icf', 'version' => '2.0', 'title' => 'Main ICF v2',
            'document_sha256' => str_repeat('c', 64), 'status' => 'approved',
            'requires_reconsent' => true, 'effective_from' => now()->subDay(),
            'created_by' => $fixture['reviewer']->id, 'approved_by' => $fixture['checker']->id,
            'approved_at' => now()->subDay(),
        ]);
        $body = [
            'contract' => 'clinic-participant-evidence.v1', 'evidence_type' => 'econsent',
            'external_message_id' => 'ECONSENT-001', 'subject_key' => $fixture['subject']->subject_key,
            'observed_at' => now()->toIso8601String(), 'offline_captured' => false,
            'timezone_offset_minutes' => 120,
            'payload' => [
                'ceremony_id' => 'CEREMONY-001', 'consent_document_uuid' => $document->uuid,
                'document_sha256' => $document->document_sha256, 'signed_at' => now()->toIso8601String(),
                'signature_meaning' => 'I voluntarily consent to participation in this clinical study.',
                'identity_assertion_sha256' => str_repeat('a', 64),
                'participant_signature_sha256' => str_repeat('b', 64),
                'comprehension_assessment_sha256' => str_repeat('d', 64),
                'signer_role' => 'participant', 'withdrawal_rights_presented' => true,
            ],
        ];

        $this->signed($fixture, $body)->assertAccepted()
            ->assertJsonPath('status', 'staged')
            ->assertJsonPath('auto_recorded_as_consent', false)
            ->assertJsonPath('auto_written_to_crf', false);
        $envelope = ParticipantEvidenceEnvelope::query()->sole();
        $this->assertSame($document->id, $envelope->consent_document_id);
        $this->assertDatabaseCount('subject_consents', 0);
        $stored = (string) DB::table('participant_evidence_envelopes')->where('id', $envelope->id)->value('payload');
        $this->assertStringNotContainsString('CEREMONY-001', $stored);

        $this->actingAs($fixture['reviewer'])->postJson("/clinical-extensions/participant-evidence/{$envelope->id}/review", [
            'decision' => 'accepted',
            'reason' => 'Identity, document hash and signature evidence were reconciled with the qualified ceremony provider.',
        ])->assertOk()->assertJsonPath('status', 'accepted')->assertJsonMissingPath('payload');
        $this->assertDatabaseCount('subject_consents', 0);
        try {
            $envelope->fresh()->update(['payload_sha256' => str_repeat('f', 64)]);
            $this->fail('Expected immutable participant evidence exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->signed($fixture, $body, 'nonce_'.Str::random(24))->assertOk()
            ->assertJsonPath('idempotent_replay', true);
        $this->assertDatabaseCount('participant_evidence_envelopes', 1);
    }

    public function test_epro_is_schema_validated_and_identity_or_invalid_offline_provenance_is_quarantined(): void
    {
        $fixture = $this->fixture();
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $fixture['subject']->id,
            'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('e', 64), 'status' => 'given', 'method' => 'electronic',
            'decision_at' => now()->subDay(), 'effective_at' => now()->subDay(),
            'recorded_by' => $fixture['reviewer']->id,
        ]);
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [[
            'path' => 'score', 'label' => 'Daily score', 'type' => 'integer', 'required' => true,
            'min' => 0, 'max' => 10,
        ]]];
        CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $fixture['study']->id,
            'code' => 'DAILYPRO', 'name' => 'Daily ePRO', 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'created_by' => $fixture['checker']->id, 'published_by' => $fixture['checker']->id, 'published_at' => now(),
        ]);
        $base = [
            'contract' => 'clinic-participant-evidence.v1', 'evidence_type' => 'epro',
            'external_message_id' => 'EPRO-001', 'subject_key' => $fixture['subject']->subject_key,
            'observed_at' => now()->toIso8601String(), 'offline_captured' => false,
            'timezone_offset_minutes' => 120,
            'payload' => [
                'instrument_code' => 'DAILYPRO', 'instrument_version' => 1, 'occurrence_id' => 'DAY-001',
                'scheduled_for' => now()->subHour()->toIso8601String(), 'completed_at' => now()->toIso8601String(),
                'device_id_sha256' => str_repeat('d', 64), 'values' => ['score' => 7],
            ],
        ];
        $this->signed($fixture, $base)->assertAccepted()->assertJsonPath('status', 'staged');
        $valid = ParticipantEvidenceEnvelope::query()->sole();
        $this->actingAs($fixture['checker'])->postJson("/clinical-extensions/participant-evidence/{$valid->id}/review", [
            'decision' => 'accepted', 'reason' => 'Schema and participant provenance verified before reconciliation.',
        ])->assertOk()->assertJsonPath('status', 'accepted');

        $invalid = $base;
        $invalid['external_message_id'] = 'EPRO-002';
        $invalid['offline_captured'] = true;
        $invalid['payload']['values'] = ['score' => 99, 'email' => 'direct-identity@example.test'];
        $this->signed($fixture, $invalid)->assertAccepted()
            ->assertJsonPath('status', 'quarantined')
            ->assertJsonStructure(['validation_errors' => ['payload.identity', 'offline_reason', 'values.score']]);
        $quarantined = ParticipantEvidenceEnvelope::query()->where('status', 'quarantined')->sole();
        $this->actingAs($fixture['checker'])->postJson("/clinical-extensions/participant-evidence/{$quarantined->id}/review", [
            'decision' => 'accepted', 'reason' => 'Attempted acceptance must fail closed for invalid evidence.',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAs($fixture['checker'])->postJson("/clinical-extensions/participant-evidence/{$quarantined->id}/review", [
            'decision' => 'rejected', 'reason' => 'Rejected due to direct identity, invalid score and incomplete offline provenance.',
        ])->assertOk()->assertJsonPath('status', 'rejected');
    }

    private function signed(array $fixture, array $document, ?string $nonce = null)
    {
        $body = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $nonce ??= 'nonce_'.Str::random(24);
        $signature = base64_encode(hash_hmac(
            'sha256',
            $timestamp."\n".$nonce."\n".$body,
            $fixture['secret'],
            true,
        ));

        return $this->call('POST', '/api/integrations/participant-evidence', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLINIC_KEY' => $fixture['integration']->key_id,
            'HTTP_X_CLINIC_TIMESTAMP' => $timestamp,
            'HTTP_X_CLINIC_NONCE' => $nonce,
            'HTTP_X_CLINIC_SIGNATURE' => $signature,
        ], $body);
    }

    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Participant tenant',
            'slug' => 'participant-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $reviewer = $this->user($tenant, 'investigator-'.Str::random(4).'@example.test');
        $checker = $this->user($tenant, 'data-manager-'.Str::random(4).'@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'EPRO-'.Str::upper(Str::random(5)), 'protocol_number' => 'P-'.Str::upper(Str::random(8)),
            'title' => 'Participant evidence', 'sponsor_name' => 'Sponsor', 'status' => 'active',
            'protocol_version' => 1, 'released_at' => now(), 'released_by' => $checker->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Participant site', 'country_code' => 'PL', 'status' => 'active',
            'timezone' => 'Europe/Warsaw', 'activated_at' => now(), 'activated_by' => $checker->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'study_site_id' => $site->id, 'user_id' => $reviewer->id,
            'role' => StudyRole::Investigator, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'access_review_due_at' => now()->addMonths(3),
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $checker->id,
            'role' => StudyRole::DataManager, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'access_review_due_at' => now()->addMonths(3),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUBJ-EPRO-001', 'status' => 'enrolled', 'screened_at' => now()->subDays(2),
            'enrolled_at' => now()->subDay(), 'created_by' => $reviewer->id,
        ]);
        $secret = Str::random(64);
        $integration = ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'study_site_id' => $site->id, 'name' => 'Qualified participant gateway',
            'type' => 'participant_gateway', 'key_id' => 'clinic_'.Str::lower(Str::random(24)),
            'shared_secret' => $secret, 'status' => 'active',
            'allowed_resource_types' => [],
            'mapping_rules' => ['contract' => 'clinic-participant-evidence.v1', 'auto_write' => false],
        ]);

        return compact('tenant', 'study', 'site', 'subject', 'reviewer', 'checker', 'integration', 'secret');
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'name' => 'Clinical user', 'email' => $email, 'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
    }
}
