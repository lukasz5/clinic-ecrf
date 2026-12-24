<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PrivacyRequest as PrivacyRequestModel;
use App\Services\Privacy\PrivacyActionIdempotencyService;
use App\Services\Privacy\PrivacyAdapterAuthenticator;
use App\Services\Privacy\PrivacyRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;

class PrivacyRequestController extends Controller
{
    public function store(
        Request $request,
        PrivacyAdapterAuthenticator $authenticator,
        PrivacyRequestService $service,
    ): JsonResponse {
        $verified = $authenticator->verify($request);
        $payload = $this->json($verified['body']);
        $service->validateIntakePayload($payload);
        $authenticator->consume($verified);
        $privacyRequest = $service->intake($payload, $verified['adapter_identifier']);

        return response()->json($this->response($privacyRequest), 202);
    }

    public function act(
        Request $request,
        PrivacyRequestModel $privacyRequest,
        PrivacyAdapterAuthenticator $authenticator,
        PrivacyRequestService $service,
        PrivacyActionIdempotencyService $idempotency,
    ): JsonResponse {
        $verified = $authenticator->verify($request);
        $body = $this->json($verified['body']);
        if (array_diff(array_keys($body), ['contract_version', 'external_action_id', 'action', 'payload']) !== []
            || count($body) !== 4
            || ($body['contract_version'] ?? null) !== 'clinic-privacy-ops.v1'
            || ! is_string($body['external_action_id'] ?? null)
            || ! is_string($body['action'] ?? null)
            || ! is_array($body['payload'] ?? null)) {
            throw ValidationException::withMessages(['payload' => 'Invalid closed privacy action envelope.']);
        }
        // Validate the action-specific closed payload before consuming a nonce.
        $service->validateActionPayload((string) $body['action'], $body['payload']);
        $authenticator->consume($verified);
        $result = $idempotency->executeRequest(
            $privacyRequest,
            $body['external_action_id'],
            $body['action'],
            $body['payload'],
            fn (PrivacyRequestModel $locked): PrivacyRequestModel => $service->act($locked, $body['action'], $body['payload']),
        );

        return response()->json($result['payload'])
            ->header('Idempotent-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    /** @return array<string, mixed> */
    private function json(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['payload' => 'Body must be a valid JSON object.']);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw ValidationException::withMessages(['payload' => 'Body must be a JSON object.']);
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function response(PrivacyRequestModel $request): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1',
            'request_uuid' => $request->uuid,
            'external_request_id' => $request->external_request_id,
            'scope_type' => $request->scope_type,
            'request_type' => $request->request_type,
            'status' => $request->status,
            'due_at' => $request->due_at?->utc()->toIso8601String(),
            'completed_at' => $request->completed_at?->utc()->toIso8601String(),
            'artifact_ready_at' => $request->artifact_ready_at?->utc()->toIso8601String(),
            'artifact_ready_sha256' => $request->artifact_ready_sha256,
            'delivered_at' => $request->delivered_at?->utc()->toIso8601String(),
            'restriction_outcome' => $request->restriction_outcome,
            'retention_outcome' => $request->retention_outcome,
            'artifact_sha256' => $request->artifact_sha256,
        ];
    }
}
