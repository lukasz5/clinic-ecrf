<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PersonalDataIncident;
use App\Services\Privacy\PersonalDataIncidentService;
use App\Services\Privacy\PrivacyActionIdempotencyService;
use App\Services\Privacy\PrivacyAdapterAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;

class PersonalDataIncidentController extends Controller
{
    public function store(Request $request, PrivacyAdapterAuthenticator $authenticator, PersonalDataIncidentService $service): JsonResponse
    {
        $verified = $authenticator->verify($request);
        $payload = $this->json($verified['body']);
        $service->validateIntakePayload($payload);
        $authenticator->consume($verified);
        $incident = $service->intake($payload);

        return response()->json($this->response($incident), 202);
    }

    public function act(
        Request $request,
        PersonalDataIncident $personalDataIncident,
        PrivacyAdapterAuthenticator $authenticator,
        PersonalDataIncidentService $service,
        PrivacyActionIdempotencyService $idempotency,
    ): JsonResponse {
        $verified = $authenticator->verify($request);
        $body = $this->json($verified['body']);
        if (array_diff(array_keys($body), ['contract_version', 'external_action_id', 'action', 'payload']) !== []
            || count($body) !== 4
            || ($body['contract_version'] ?? null) !== 'clinic-privacy-ops.v1'
            || ! is_string($body['external_action_id'] ?? null)
            || ! is_string($body['action'] ?? null) || ! is_array($body['payload'] ?? null)) {
            throw ValidationException::withMessages(['payload' => 'Invalid closed incident action envelope.']);
        }
        $service->validateActionPayload((string) $body['action'], $body['payload']);
        $authenticator->consume($verified);
        $result = $idempotency->executeIncident(
            $personalDataIncident,
            $body['external_action_id'],
            $body['action'],
            $body['payload'],
            fn (PersonalDataIncident $locked): PersonalDataIncident => $service->act($locked, $body['action'], $body['payload']),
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
    private function response(PersonalDataIncident $incident): array
    {
        return [
            'contract_version' => 'clinic-privacy-ops.v1',
            'incident_uuid' => $incident->uuid,
            'external_incident_id' => $incident->external_incident_id,
            'status' => $incident->status,
            'severity' => $incident->severity,
            'processor_notify_due_at' => $incident->processor_notify_due_at?->utc()->toIso8601String(),
            'controller_72h_due_at' => $incident->controller_72h_due_at?->utc()->toIso8601String(),
            'contained_at' => $incident->contained_at?->utc()->toIso8601String(),
            'subject_notification_disposition' => $incident->subject_notification_disposition,
            'subject_notification_exception_code' => $incident->subject_notification_exception_code,
            'subject_notification_approved_at' => $incident->subject_notification_approved_at?->utc()->toIso8601String(),
            'public_communication_at' => $incident->public_communication_at?->utc()->toIso8601String(),
            'subject_notification_satisfied_at' => $incident->subject_notification_satisfied_at?->utc()->toIso8601String(),
            'resolution_code' => $incident->resolution_code,
            'resolved_at' => $incident->resolved_at?->utc()->toIso8601String(),
        ];
    }
}
