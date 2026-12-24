<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Services\Audit\AuditTrailService;
use App\Services\Integrations\Hl7GateAuthenticator;
use App\Services\Integrations\Hl7V2Er7Parser;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Hl7V2Controller extends Controller
{
    public function store(
        Request $request,
        Hl7GateAuthenticator $authenticator,
        Hl7V2Er7Parser $parser,
        AuditTrailService $audit,
        PrivacyProcessingGuard $privacy,
    ): Response {
        $bodyLength = strlen($request->getContent());
        if ($bodyLength === 0 || $bodyLength > (int) config('clinic.hl7_gate.max_payload_bytes')) {
            return response('Payload is empty or exceeds the configured limit.', 413, ['Content-Type' => 'text/plain']);
        }
        $contentType = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if (! in_array($contentType, ['application/hl7-v2', 'text/plain'], true)) {
            return response('Content-Type must be application/hl7-v2 or text/plain.', 415, ['Content-Type' => 'text/plain']);
        }

        [$integration, $nonce, $body] = $authenticator->authenticate($request);
        abort_unless(in_array($integration->type, ['hl7_v2', 'hl7_v2_er7'], true), 401, 'Integration credential is not enabled for HL7 v2.');
        $integration->loadMissing('study');
        if ((bool) config('clinic.privacy.enforce_policy', false)) {
            abort_unless($integration->study, 422, 'A study-scoped privacy policy is required for clinical integration staging.');
            $privacy->assertStudyPurposeAllowed(
                $integration->study,
                (string) config('clinic.privacy.integration_purpose_code', 'clinical_integration_staging'),
                (string) config('clinic.privacy.integration_record_class', 'clinical_integration_staging'),
                (string) config('clinic.privacy.integration_recipient_code', 'clinic_ecrf'),
            );
        }
        if (InboundClinicalMessage::query()->where('clinical_integration_id', $integration->id)->where('nonce', $nonce)->exists()) {
            return response('Replay detected.', 409, ['Content-Type' => 'text/plain']);
        }

        try {
            $parsed = $parser->parse($body);
        } catch (ValidationException $exception) {
            $ack = $parser->acknowledgement([], 'AE', $exception->validator->errors()->first());

            return response($ack, 422, ['Content-Type' => 'application/hl7-v2']);
        }

        $payloadHash = hash('sha256', $body);
        $externalMessageId = $request->header('X-External-Message-Id') ?: $parsed['control_id'];
        $existing = InboundClinicalMessage::query()
            ->where('clinical_integration_id', $integration->id)
            ->where('external_message_id', $externalMessageId)
            ->first();
        if ($existing) {
            if (! hash_equals($existing->payload_sha256, $payloadHash)) {
                return response($parser->acknowledgement($parsed, 'AR', 'Control ID was already used for different content.'), 409, [
                    'Content-Type' => 'application/hl7-v2',
                ]);
            }

            return response($parser->acknowledgement($parsed, 'AA', 'Idempotent replay accepted.'), 200, [
                'Content-Type' => 'application/hl7-v2',
                'X-Clinic-Message-Id' => $existing->uuid,
                'X-Clinic-Idempotent-Replay' => 'true',
            ]);
        }

        $allowedTypes = (array) data_get($integration->mapping_rules ?? [], 'hl7_v2.allowed_message_types', config('clinic.hl7_gate.hl7_v2_allowed_message_types'));
        $allowedSegments = (array) config('clinic.hl7_gate.hl7_v2_allowed_segments', []);
        $unexpectedSegments = collect($parsed['segments'])
            ->pluck('name')
            ->reject(fn (mixed $segment): bool => is_string($segment) && in_array($segment, $allowedSegments, true))
            ->unique()
            ->values()
            ->all();
        foreach ($unexpectedSegments as $segment) {
            $parsed['policy_errors'][] = ['code' => 'segment-not-allowed', 'segment' => $segment];
        }
        $allowedValueTypes = (array) config('clinic.hl7_gate.hl7_v2_allowed_value_types', []);
        $unexpectedValueTypes = collect($parsed['observations'])
            ->pluck('value_type')
            ->reject(fn (mixed $valueType): bool => is_string($valueType) && in_array($valueType, $allowedValueTypes, true))
            ->unique()
            ->values()
            ->all();
        foreach ($unexpectedValueTypes as $valueType) {
            $parsed['policy_errors'][] = ['code' => 'obx-value-type-not-allowed', 'value_type' => $valueType];
        }
        if ($parsed['observations'] === []) {
            $parsed['policy_errors'][] = ['code' => 'observation-required', 'segment' => 'OBX'];
        }
        $quarantine = ! in_array($parsed['message_type'], $allowedTypes, true)
            || $parsed['has_direct_identifiers']
            || $parsed['has_unapproved_fields']
            || $unexpectedSegments !== []
            || $unexpectedValueTypes !== []
            || $parsed['observations'] === []
            || count($parsed['subject_tokens']) !== 1
            || $parsed['pid_segment_count'] !== 1
            || ! (bool) data_get($integration->mapping_rules ?? [], 'hl7_v2.allow_tokenized_pid', false);
        $normalizedPayload = collect($parsed)->except('segments')->all();
        if ($quarantine) {
            $normalizedPayload['observations'] = array_map(static fn (array $observation): array => [
                'set_id' => $observation['set_id'],
                'value_type' => $observation['value_type'],
                'code' => $observation['code'],
                'code_system' => $observation['code_system'],
                'result_status' => $observation['result_status'],
                'value_redacted' => true,
            ], $parsed['observations']);
        }

        try {
            $message = DB::transaction(function () use ($request, $integration, $nonce, $externalMessageId, $payloadHash, $parsed, $normalizedPayload, $quarantine, $audit): InboundClinicalMessage {
                $message = $integration->messages()->create([
                    'uuid' => (string) Str::uuid(),
                    'nonce' => $nonce,
                    'external_message_id' => $externalMessageId,
                    'transport' => 'hl7_v2',
                    'message_type' => $parsed['message_type'],
                    'status' => $quarantine ? 'quarantined' : 'received',
                    'validation_status' => 'locally_validated',
                    'validation_errors' => $parsed['policy_errors'],
                    'payload_sha256' => $payloadHash,
                    'canonical_sha256' => hash('sha256', json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                    'payload' => ['segments' => $parsed['segments']],
                    'normalized_payload' => $normalizedPayload,
                    'legal_hold' => $integration->study_id !== null && LegalHold::query()
                        ->where('study_id', $integration->study_id)
                        ->where('scope_type', 'study')
                        ->where('status', 'active')
                        ->exists(),
                    'received_at' => now(),
                    'purge_after' => now()->addHours((int) config('clinic.hl7_gate.payload_retention_hours')),
                ]);
                $integration->update(['last_received_at' => now()]);
                $integration->loadMissing(['tenant', 'study']);
                $audit->record($integration->tenant, $integration->study, null, 'integration.hl7_v2_received', $message, [
                    'integration_uuid' => $integration->uuid,
                    'message_type' => $parsed['message_type'],
                    'control_id_sha256' => hash('sha256', $parsed['control_id']),
                    'payload_sha256' => $payloadHash,
                    'observation_count' => count($parsed['observations']),
                    'status' => $message->status,
                    'auto_written_to_crf' => false,
                ], $quarantine ? 'HL7 v2 message quarantined for human review' : 'Authenticated HL7 v2 message staged for mapping review', $request);

                return $message;
            }, 3);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                return response($parser->acknowledgement($parsed, 'AR', 'Replay detected.'), 409, ['Content-Type' => 'application/hl7-v2']);
            }
            throw $exception;
        }

        return response($parser->acknowledgement($parsed, 'AA', $quarantine ? 'Accepted into quarantine.' : 'Accepted into reconciliation staging.'), 202, [
            'Content-Type' => 'application/hl7-v2',
            'X-Clinic-Message-Id' => $message->uuid,
            'X-Clinic-Status' => $message->status,
            'X-Clinic-Payload-SHA256' => $message->payload_sha256,
            'X-Clinic-Auto-Written-To-CRF' => 'false',
        ]);
    }
}
