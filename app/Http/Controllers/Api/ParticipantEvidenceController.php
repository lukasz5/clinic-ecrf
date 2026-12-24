<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ParticipantEvidenceEnvelope;
use App\Services\Clinical\ParticipantEvidenceService;
use App\Services\Integrations\Hl7GateAuthenticator;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;

class ParticipantEvidenceController extends Controller
{
    public function store(
        Request $request,
        Hl7GateAuthenticator $authenticator,
        ParticipantEvidenceService $service,
        PrivacyProcessingGuard $privacy,
    ): JsonResponse {
        $body = $request->getContent();
        if (strlen($body) === 0 || strlen($body) > (int) config('clinic.participant_gateway.max_payload_bytes', 1048576)) {
            return response()->json(['message' => 'Payload is empty or exceeds the configured limit.'], 413);
        }
        $contentType = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if ($contentType !== 'application/json') {
            return response()->json(['message' => 'Content-Type must be application/json.'], 415);
        }
        [$integration, $nonce] = $authenticator->authenticate($request);
        $integration->loadMissing('study');
        if ((bool) config('clinic.privacy.enforce_policy', false)) {
            abort_unless($integration->study, 422, 'A study-scoped privacy policy is required for participant evidence staging.');
            $privacy->assertStudyPurposeAllowed(
                $integration->study,
                (string) config('clinic.privacy.integration_purpose_code', 'clinical_integration_staging'),
                (string) config('clinic.privacy.participant_record_class', 'participant_evidence'),
                (string) config('clinic.privacy.integration_recipient_code', 'clinic_ecrf'),
            );
        }
        if (ParticipantEvidenceEnvelope::query()->where('nonce', $nonce)->exists()) {
            return response()->json(['message' => 'Replay detected.'], 409);
        }
        try {
            $document = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Payload must be valid JSON.'], 422);
        }
        if (! is_array($document)) {
            return response()->json(['message' => 'Payload must be a JSON object.'], 422);
        }
        $payloadHash = hash('sha256', $body);
        if (isset($document['external_message_id']) && is_string($document['external_message_id'])) {
            $existing = ParticipantEvidenceEnvelope::query()
                ->where('clinical_integration_id', $integration->id)
                ->where('external_message_id', $document['external_message_id'])
                ->first();
            if ($existing) {
                if (hash_equals($existing->payload_sha256, $payloadHash)) {
                    return response()->json($this->response($existing, true));
                }

                return response()->json(['message' => 'External message id was already used for different content.'], 409);
            }
        }

        try {
            $envelope = $service->stage($integration, $nonce, $document, $payloadHash, $request);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                return response()->json(['message' => 'Replay detected.'], 409);
            }
            throw $exception;
        }

        return response()->json($this->response($envelope), 202);
    }

    private function response(ParticipantEvidenceEnvelope $envelope, bool $idempotent = false): array
    {
        return [
            'evidence_id' => $envelope->uuid,
            'evidence_type' => $envelope->evidence_type,
            'status' => $envelope->status,
            'validation_errors' => $envelope->validation_errors ?: [],
            'payload_sha256' => $envelope->payload_sha256,
            'canonical_sha256' => $envelope->canonical_sha256,
            'idempotent_replay' => $idempotent,
            'auto_written_to_crf' => false,
            'auto_recorded_as_consent' => false,
        ];
    }
}
