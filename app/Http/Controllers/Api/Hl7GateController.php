<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Services\Audit\AuditTrailService;
use App\Services\Integrations\FhirR4StagingValidator;
use App\Services\Integrations\Hl7GateAuthenticator;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

class Hl7GateController extends Controller
{
    public function store(
        Request $request,
        Hl7GateAuthenticator $authenticator,
        FhirR4StagingValidator $validator,
        AuditTrailService $audit,
        PrivacyProcessingGuard $privacy,
    ): JsonResponse {
        $bodyLength = strlen($request->getContent());
        if ($bodyLength === 0 || $bodyLength > (int) config('clinic.hl7_gate.max_payload_bytes')) {
            return response()->json(['message' => 'Payload is empty or exceeds the configured limit.'], 413);
        }
        $contentType = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if (! in_array($contentType, ['application/fhir+json', 'application/json'], true)) {
            return response()->json(['message' => 'Content-Type must be application/fhir+json or application/json.'], 415);
        }

        [$integration, $nonce, $body] = $authenticator->authenticate($request);
        abort_unless(in_array($integration->type, ['fhir', 'fhir_r4'], true), 401, 'Integration credential is not enabled for FHIR.');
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
            return response()->json(['message' => 'Replay detected.'], 409);
        }

        try {
            $payload = json_decode($body, true, 256, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Payload must be valid JSON.'], 422);
        }
        if (! is_array($payload) || ! is_string($payload['resourceType'] ?? null)) {
            return response()->json(['message' => 'A declared resourceType is required.'], 422);
        }

        $resourceType = $payload['resourceType'];
        $validation = $validator->validate($payload, $integration);
        $externalMessageId = $request->header('X-External-Message-Id');
        if ($externalMessageId !== null && preg_match('/^[A-Za-z0-9._:-]{1,255}$/', $externalMessageId) !== 1) {
            return response()->json(['message' => 'X-External-Message-Id has an invalid format.'], 422);
        }
        $payloadHash = hash('sha256', $body);
        if ($externalMessageId !== null) {
            $existing = InboundClinicalMessage::query()
                ->where('clinical_integration_id', $integration->id)
                ->where('external_message_id', $externalMessageId)
                ->first();
            if ($existing) {
                if (hash_equals($existing->payload_sha256, $payloadHash)) {
                    return response()->json([
                        'message_id' => $existing->uuid,
                        'status' => $existing->status,
                        'validation_status' => $existing->validation_status,
                        'payload_sha256' => $existing->payload_sha256,
                        'idempotent_replay' => true,
                        'auto_written_to_crf' => false,
                    ]);
                }

                return response()->json(['message' => 'External message id was already used for different content.'], 409);
            }
        }
        $allowed = $integration->allowed_resource_types ?: config('clinic.hl7_gate.default_resource_types');
        $quarantine = in_array($resourceType, config('clinic.hl7_gate.quarantine_resource_types'), true)
            || ! in_array($resourceType, $allowed, true)
            || $validation['status'] === 'invalid'
            || $this->containsQuarantinedResource($payload);

        try {
            $message = DB::transaction(function () use ($request, $audit, $integration, $nonce, $externalMessageId, $payloadHash, $payload, $resourceType, $validation, $quarantine): InboundClinicalMessage {
                $message = $integration->messages()->create([
                    'uuid' => (string) Str::uuid(),
                    'nonce' => $nonce,
                    'external_message_id' => $externalMessageId,
                    'transport' => 'fhir_r4',
                    'fhir_resource_type' => $resourceType,
                    'message_type' => $resourceType,
                    'declared_profile' => $validation['declared_profile'],
                    'status' => $quarantine ? 'quarantined' : 'received',
                    'validation_status' => $validation['status'],
                    'validation_errors' => $validation['errors'],
                    'payload_sha256' => $payloadHash,
                    'canonical_sha256' => $validation['canonical_sha256'],
                    'payload' => $payload,
                    'normalized_payload' => $validation['normalized_payload'],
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
                $audit->record($integration->tenant, $integration->study, null, 'integration.fhir_received', $message, [
                    'integration_uuid' => $integration->uuid,
                    'resource_type' => $resourceType,
                    'declared_profile' => $validation['declared_profile'],
                    'validation_status' => $validation['status'],
                    'validation_error_count' => count($validation['errors']),
                    'payload_sha256' => $message->payload_sha256,
                    'status' => $message->status,
                    'auto_written_to_crf' => false,
                ], $quarantine ? 'Resource quarantined for human review' : 'Authenticated JSON resource staged for mapping review', $request);

                return $message;
            }, 3);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                return response()->json(['message' => 'Replay detected.'], 409);
            }

            throw $exception;
        }

        return response()->json([
            'message_id' => $message->uuid,
            'status' => $message->status,
            'validation_status' => $message->validation_status,
            'payload_sha256' => $message->payload_sha256,
            'auto_written_to_crf' => false,
        ], 202);
    }

    private function containsQuarantinedResource(array $payload): bool
    {
        $quarantined = config('clinic.hl7_gate.quarantine_resource_types');
        if (isset($payload['resourceType'])
            && is_string($payload['resourceType'])
            && in_array($payload['resourceType'], $quarantined, true)) {
            return true;
        }

        foreach ($payload as $value) {
            if (is_array($value) && $this->containsQuarantinedResource($value)) {
                return true;
            }
        }

        return false;
    }
}
