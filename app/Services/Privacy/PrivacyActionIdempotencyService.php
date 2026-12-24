<?php

namespace App\Services\Privacy;

use App\Models\PersonalDataIncident;
use App\Models\PrivacyActionReceipt;
use App\Models\PrivacyIncidentActionReceipt;
use App\Models\PrivacyRequest;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PrivacyActionIdempotencyService
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  Closure(PrivacyRequest): PrivacyRequest  $operation
     * @return array{payload:array<string,mixed>,replayed:bool}
     */
    public function executeRequest(
        PrivacyRequest $request,
        string $externalActionId,
        string $action,
        array $payload,
        Closure $operation,
    ): array {
        $this->assertIdentifiers($externalActionId, $action);
        $actionHash = $this->actionHash($externalActionId, $action, $payload);

        try {
            return $this->executeRequestTransaction(
                $request->id,
                $externalActionId,
                $action,
                $actionHash,
                $operation,
            );
        } catch (QueryException $exception) {
            if (! $this->isRequestReceiptRace($exception)) {
                throw $exception;
            }

            return DB::transaction(function () use ($request, $externalActionId, $action, $actionHash): array {
                $receipt = PrivacyActionReceipt::query()
                    ->where('privacy_request_id', $request->id)
                    ->where('external_action_id', $externalActionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                return $this->requestReplay($receipt, $action, $actionHash);
            }, 3);
        }
    }

    /**
     * @param  Closure(PrivacyRequest): PrivacyRequest  $operation
     * @return array{payload:array<string,mixed>,replayed:bool}
     */
    private function executeRequestTransaction(
        int $requestId,
        string $externalActionId,
        string $action,
        string $actionHash,
        Closure $operation,
    ): array {
        return DB::transaction(function () use ($requestId, $externalActionId, $action, $actionHash, $operation): array {
            $existing = PrivacyActionReceipt::query()
                ->where('privacy_request_id', $requestId)
                ->where('external_action_id', $externalActionId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $this->requestReplay($existing, $action, $actionHash);
            }

            $receipt = PrivacyActionReceipt::query()->create([
                'uuid' => (string) Str::uuid(),
                'privacy_request_id' => $requestId,
                'external_action_id' => $externalActionId,
                'action' => $action,
                'action_sha256' => $actionHash,
                'state' => 'processing',
            ]);
            $locked = PrivacyRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            $beforeSequence = (int) $locked->events()->max('sequence');
            $updated = $operation($locked)->fresh();
            $event = $updated->events()->reorder('sequence', 'desc')->firstOrFail();
            if ($event->sequence <= $beforeSequence) {
                throw new RuntimeException('A privacy-host action must append exactly attributable lifecycle evidence.');
            }
            $result = $this->requestSnapshot($updated, $receipt, $event->uuid);
            $resultHash = hash('sha256', CanonicalJson::encode($result));
            $receipt->forceFill([
                'state' => 'completed',
                'result_privacy_request_event_id' => $event->id,
                'result_request_status' => $updated->status,
                'result_payload' => $result,
                'result_sha256' => $resultHash,
                'completed_at' => CarbonImmutable::now('UTC'),
            ])->save();

            return ['payload' => $result, 'replayed' => false];
        }, 3);
    }

    /** @return array{payload:array<string,mixed>,replayed:bool} */
    private function requestReplay(PrivacyActionReceipt $receipt, string $action, string $actionHash): array
    {
        if ($receipt->action !== $action || ! hash_equals($receipt->action_sha256, $actionHash)) {
            throw ValidationException::withMessages([
                'external_action_id' => 'The external action id is already bound to a different canonical action.',
            ]);
        }
        if ($receipt->state !== 'completed' || ! is_array($receipt->result_payload)
            || ! $receipt->result_sha256
            || ! hash_equals($receipt->result_sha256, hash('sha256', CanonicalJson::encode($receipt->result_payload)))) {
            throw ValidationException::withMessages([
                'external_action_id' => 'The canonical action is still processing; retry with the same id.',
            ]);
        }

        return ['payload' => $receipt->result_payload, 'replayed' => true];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  Closure(PersonalDataIncident): PersonalDataIncident  $operation
     * @return array{payload:array<string,mixed>,replayed:bool}
     */
    public function executeIncident(
        PersonalDataIncident $incident,
        string $externalActionId,
        string $action,
        array $payload,
        Closure $operation,
    ): array {
        $this->assertIdentifiers($externalActionId, $action);
        $actionHash = $this->actionHash($externalActionId, $action, $payload);

        try {
            return $this->executeIncidentTransaction(
                $incident->id,
                $externalActionId,
                $action,
                $actionHash,
                $operation,
            );
        } catch (QueryException $exception) {
            if (! $this->isIncidentReceiptRace($exception)) {
                throw $exception;
            }

            return DB::transaction(function () use ($incident, $externalActionId, $action, $actionHash): array {
                $receipt = PrivacyIncidentActionReceipt::query()
                    ->where('personal_data_incident_id', $incident->id)
                    ->where('external_action_id', $externalActionId)
                    ->lockForUpdate()
                    ->firstOrFail();

                return $this->incidentReplay($receipt, $action, $actionHash);
            }, 3);
        }
    }

    /**
     * @param  Closure(PersonalDataIncident): PersonalDataIncident  $operation
     * @return array{payload:array<string,mixed>,replayed:bool}
     */
    private function executeIncidentTransaction(
        int $incidentId,
        string $externalActionId,
        string $action,
        string $actionHash,
        Closure $operation,
    ): array {
        return DB::transaction(function () use ($incidentId, $externalActionId, $action, $actionHash, $operation): array {
            $existing = PrivacyIncidentActionReceipt::query()
                ->where('personal_data_incident_id', $incidentId)
                ->where('external_action_id', $externalActionId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $this->incidentReplay($existing, $action, $actionHash);
            }

            $receipt = PrivacyIncidentActionReceipt::query()->create([
                'uuid' => (string) Str::uuid(),
                'personal_data_incident_id' => $incidentId,
                'external_action_id' => $externalActionId,
                'action' => $action,
                'action_sha256' => $actionHash,
                'state' => 'processing',
            ]);
            $locked = PersonalDataIncident::query()->whereKey($incidentId)->lockForUpdate()->firstOrFail();
            $beforeSequence = (int) $locked->events()->max('sequence');
            $updated = $operation($locked)->fresh();
            $event = $updated->events()->reorder('sequence', 'desc')->firstOrFail();
            if ($event->sequence <= $beforeSequence) {
                throw new RuntimeException('An incident action must append exactly attributable lifecycle evidence.');
            }
            $result = $this->incidentSnapshot($updated, $receipt, $event->uuid);
            $resultHash = hash('sha256', CanonicalJson::encode($result));
            $receipt->forceFill([
                'state' => 'completed',
                'result_personal_data_incident_event_id' => $event->id,
                'result_incident_status' => $updated->status,
                'result_payload' => $result,
                'result_sha256' => $resultHash,
                'completed_at' => CarbonImmutable::now('UTC'),
            ])->save();

            return ['payload' => $result, 'replayed' => false];
        }, 3);
    }

    /** @return array{payload:array<string,mixed>,replayed:bool} */
    private function incidentReplay(PrivacyIncidentActionReceipt $receipt, string $action, string $actionHash): array
    {
        if ($receipt->action !== $action || ! hash_equals($receipt->action_sha256, $actionHash)) {
            throw ValidationException::withMessages([
                'external_action_id' => 'The external incident action id is already bound to a different canonical action.',
            ]);
        }
        if ($receipt->state !== 'completed' || ! is_array($receipt->result_payload)
            || ! $receipt->result_sha256
            || ! hash_equals($receipt->result_sha256, hash('sha256', CanonicalJson::encode($receipt->result_payload)))) {
            throw ValidationException::withMessages([
                'external_action_id' => 'The canonical incident action is still processing; retry with the same id.',
            ]);
        }

        return ['payload' => $receipt->result_payload, 'replayed' => true];
    }

    /** @param array<string, mixed> $payload */
    private function actionHash(string $externalActionId, string $action, array $payload): string
    {
        return hash('sha256', CanonicalJson::encode([
            'contract_version' => 'clinic-privacy-ops.v1',
            'external_action_id' => $externalActionId,
            'action' => $action,
            'payload' => $payload,
        ]));
    }

    private function assertIdentifiers(string $externalActionId, string $action): void
    {
        if (! preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $externalActionId)) {
            throw ValidationException::withMessages(['external_action_id' => 'Invalid opaque external action id.']);
        }
        if (! preg_match('/^[a-z0-9_]{2,80}$/', $action)) {
            throw ValidationException::withMessages(['action' => 'Invalid controlled action code.']);
        }
    }

    private function isRequestReceiptRace(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'privacy_action_receipt_request_external_unique')
            || str_contains($message, 'privacy_action_receipts.privacy_request_id, privacy_action_receipts.external_action_id');
    }

    private function isIncidentReceiptRace(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'privacy_incident_action_external_unique')
            || str_contains($message, 'privacy_incident_action_receipts.personal_data_incident_id, privacy_incident_action_receipts.external_action_id');
    }

    /** @return array<string, mixed> */
    private function requestSnapshot(PrivacyRequest $request, PrivacyActionReceipt $receipt, string $eventUuid): array
    {
        $request->loadMissing('dispositionPlan');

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
            'delivery_recipient_code' => $request->delivery_recipient_code,
            'restriction_outcome' => $request->restriction_outcome,
            'retention_outcome' => $request->retention_outcome,
            'artifact_sha256' => $request->artifact_sha256,
            'disposition_plan_sha256' => $request->dispositionPlan?->snapshot_sha256,
            'disposition_verification_sha256' => $request->dispositionPlan?->verification_sha256,
            'action_receipt' => [
                'uuid' => $receipt->uuid,
                'external_action_id' => $receipt->external_action_id,
                'action' => $receipt->action,
                'action_sha256' => $receipt->action_sha256,
                'state' => 'completed',
                'result_event_uuid' => $eventUuid,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function incidentSnapshot(PersonalDataIncident $incident, PrivacyIncidentActionReceipt $receipt, string $eventUuid): array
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
            'resolved_at' => $incident->resolved_at?->utc()->toIso8601String(),
            'action_receipt' => [
                'uuid' => $receipt->uuid,
                'external_action_id' => $receipt->external_action_id,
                'action' => $receipt->action,
                'action_sha256' => $receipt->action_sha256,
                'state' => 'completed',
                'result_event_uuid' => $eventUuid,
            ],
        ];
    }
}
