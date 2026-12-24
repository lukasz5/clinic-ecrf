<?php

namespace App\Services\Privacy;

use App\Models\PrivacyRequest;
use App\Models\Study;
use App\Models\Subject;
use App\Models\SubjectProcessingRestriction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\DataManagement\ClinicalExportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PrivacyRequestService
{
    private const INTAKE_KEYS = [
        'contract_version', 'external_request_id', 'tenant_uuid', 'study_uuid',
        'scope_type', 'subject_uuid', 'user_uuid', 'request_type', 'purpose_code',
        'identity_assertion_sha256', 'requested_at',
    ];

    private const DIRECT_IDENTITY_KEYS = [
        'name', 'first_name', 'last_name', 'email', 'phone', 'address', 'postal_code',
        'pesel', 'national_id', 'national_identifier', 'mrn', 'medical_record_number',
        'date_of_birth', 'birth_date', 'identity_vault_reference',
    ];

    public function __construct(
        private readonly PrivacyPolicyService $policies,
        private readonly PrivacyDiscoveryService $discovery,
        private readonly PrivacyRequestEventService $events,
        private readonly PrivacyHostOutboxService $outbox,
        private readonly PrivacyDispositionService $dispositions,
        private readonly ClinicalExportService $exports,
        private readonly AuditTrailService $audit,
    ) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function validateIntakePayload(array $payload): array
    {
        $this->assertClosedSchema($payload, self::INTAKE_KEYS);
        $validator = Validator::make($payload, [
            'contract_version' => ['required', Rule::in(['clinic-privacy-ops.v1'])],
            'external_request_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,160}$/'],
            'tenant_uuid' => ['required', 'uuid'],
            'study_uuid' => ['required', 'uuid'],
            'scope_type' => ['required', Rule::in(['subject', 'staff'])],
            'subject_uuid' => ['nullable', 'required_if:scope_type,subject', 'uuid', 'prohibited_if:scope_type,staff'],
            'user_uuid' => ['nullable', 'required_if:scope_type,staff', 'uuid', 'prohibited_if:scope_type,subject'],
            'request_type' => ['required', Rule::in(['access', 'portability', 'restriction', 'rectification', 'disposition', 'objection'])],
            'purpose_code' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_.:-]+$/'],
            'identity_assertion_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'requested_at' => ['required', 'date'],
        ])->validate();

        return $validator;
    }

    /** @param array<string, mixed> $payload */
    public function intake(array $payload, string $adapterIdentifier): PrivacyRequest
    {
        $validated = $this->validateIntakePayload($payload);
        $requestedAt = CarbonImmutable::parse($validated['requested_at'])->utc();
        if ($requestedAt->isFuture() && $requestedAt->diffInMinutes(CarbonImmutable::now('UTC')) > 5) {
            throw ValidationException::withMessages(['requested_at' => 'Privacy request time cannot be materially in the future.']);
        }
        $tenant = Tenant::query()->where('uuid', $validated['tenant_uuid'])->firstOrFail();
        $study = Study::query()->where('tenant_id', $tenant->id)->where('uuid', $validated['study_uuid'])->firstOrFail();
        $subject = null;
        $staff = null;
        if ($validated['scope_type'] === 'subject') {
            $subject = Subject::query()->where('study_id', $study->id)->where('uuid', $validated['subject_uuid'])->firstOrFail();
        } else {
            $staff = User::query()->where('tenant_id', $tenant->id)->where('uuid', $validated['user_uuid'])->firstOrFail();
            if (! $staff->studyMemberships()->where('study_id', $study->id)->exists()) {
                throw ValidationException::withMessages(['user_uuid' => 'The staff principal is not in the requested study scope.']);
            }
        }
        $policy = $this->policies->activeFor($study, $requestedAt);
        if (! $policy) {
            throw ValidationException::withMessages(['purpose_code' => 'An effective approved policy does not authorize this privacy purpose.']);
        }
        $this->policies->assertAllows(
            $policy,
            $validated['purpose_code'],
            (string) config('clinic.privacy.rights_record_class', 'data_subject_rights'),
        );
        $requestHash = hash('sha256', CanonicalJson::encode($validated));

        return DB::transaction(function () use ($validated, $adapterIdentifier, $requestedAt, $tenant, $study, $subject, $staff, $policy, $requestHash): PrivacyRequest {
            $existing = PrivacyRequest::query()
                ->where('tenant_id', $tenant->id)
                ->where('external_request_id', $validated['external_request_id'])
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if (! hash_equals($existing->request_sha256, $requestHash)) {
                    throw ValidationException::withMessages(['external_request_id' => 'Idempotency key is already bound to a different request.']);
                }

                return $existing;
            }
            $request = PrivacyRequest::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'study_id' => $study->id,
                'privacy_policy_release_id' => $policy->id,
                'external_request_id' => $validated['external_request_id'],
                'adapter_identifier' => $adapterIdentifier,
                'scope_type' => $validated['scope_type'],
                'subject_id' => $subject?->id,
                'staff_user_id' => $staff?->id,
                'request_type' => $validated['request_type'],
                'purpose_code' => $validated['purpose_code'],
                'privacy_record_class' => (string) config('clinic.privacy.rights_record_class', 'data_subject_rights'),
                'identity_assertion_sha256' => $validated['identity_assertion_sha256'],
                'request_sha256' => $requestHash,
                'status' => 'received',
                'requested_at' => $requestedAt,
                'due_at' => $requestedAt->addMonthNoOverflow(),
            ]);
            $event = $this->events->append($request, 'received', [
                'request_sha256' => $requestHash,
                'identity_assertion_sha256' => $validated['identity_assertion_sha256'],
                'policy_uuid' => $policy->uuid,
                'policy_sha256' => $policy->definition_sha256,
                'due_at' => $request->due_at->utc()->toIso8601String(),
            ], 'adapter');
            $this->outbox->enqueuePrivacyEvent($event);
            $this->audit->record($tenant, $study, null, 'privacy.request.received', $request, [
                'request_uuid' => $request->uuid,
                'scope_type' => $request->scope_type,
                'request_type' => $request->request_type,
                'policy_uuid' => $policy->uuid,
                'request_sha256' => $requestHash,
            ], 'Pseudonymous privacy request received through authenticated adapter');

            return $request->fresh();
        }, 3);
    }

    /** @param array<string, mixed> $payload */
    public function validateActionPayload(string $action, array $payload): void
    {
        $allowed = match ($action) {
            'discover' => [],
            'export' => ['recipient_code'],
            'restrict', 'release_restriction', 'disposition_decision' => ['reason_code', 'evidence_sha256'],
            'acknowledge_delivery' => ['recipient_code', 'delivered_at', 'evidence_sha256'],
            'rectification_decision' => ['decision', 'reason_code', 'evidence_sha256'],
            'complete', 'reject' => ['resolution_code', 'evidence_sha256'],
            'extend_due' => ['new_due_at', 'notice_at', 'reason_code', 'evidence_sha256'],
            default => throw ValidationException::withMessages(['action' => 'Unsupported privacy request lifecycle action.']),
        };
        $this->assertClosedSchema($payload, $allowed);
    }

    /** @param array<string, mixed> $payload */
    public function act(PrivacyRequest $request, string $action, array $payload, ?User $actor = null, string $source = 'adapter'): PrivacyRequest
    {
        $request->loadMissing(['study.tenant', 'subject', 'staffUser.tenant', 'policy']);
        $this->assertActionAllowed($request, $action);

        return match ($action) {
            'discover' => $this->discover($request, $payload, $actor, $source),
            'export' => $this->export($request, $payload, $actor, $source),
            'acknowledge_delivery' => $this->acknowledgeDelivery($request, $payload, $actor, $source),
            'restrict' => $this->restrict($request, $payload, $actor, $source),
            'release_restriction' => $this->releaseRestriction($request, $payload, $actor, $source),
            'rectification_decision' => $this->rectificationDecision($request, $payload, $actor, $source),
            'disposition_decision' => $this->dispositionDecision($request, $payload, $actor, $source),
            'complete' => $this->terminal($request, $payload, 'completed', $actor, $source),
            'reject' => $this->terminal($request, $payload, 'rejected', $actor, $source),
            'extend_due' => $this->extendDue($request, $payload, $actor, $source),
            default => throw ValidationException::withMessages(['action' => 'Unsupported privacy request lifecycle action.']),
        };
    }

    private function discover(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, []);
        $manifest = $request->scope_type === 'subject'
            ? $this->discovery->forSubject($request->subject)
            : $this->discovery->forStaff($request->staffUser, $request->study);

        return $this->transition($request, 'discovered', [
            'manifest_sha256' => $manifest['manifest_sha256'],
            'record_group_counts' => collect($manifest['record_groups'])->map(
                fn (array $group): int => (int) ($group['count'] ?? 0),
            )->all(),
        ], ['status' => 'in_progress'], $actor, $source);
    }

    private function export(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['recipient_code']);
        $recipient = trim((string) ($payload['recipient_code'] ?? 'data_subject_or_authorized_controller'));
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', $recipient)) {
            throw ValidationException::withMessages(['recipient_code' => 'Invalid controlled recipient code.']);
        }
        $this->policies->assertAllows(
            $request->policy,
            $request->purpose_code,
            (string) config('clinic.privacy.rights_record_class', 'data_subject_rights'),
            $recipient,
        );
        if ($request->artifact_ready_at || $request->clinicalExport()->exists()) {
            throw ValidationException::withMessages(['export' => 'This request already has a controlled export artifact or work item.']);
        }

        if ($request->scope_type === 'subject') {
            $export = $this->exports->requestPrivacyRightsCopy($request->subject, $request, $recipient);
            $updated = $this->transition($request, 'export_queued', [
                'export_uuid' => $export->uuid,
                'policy_sha256' => $request->policy->definition_sha256,
                'recipient_code' => $recipient,
            ], ['status' => 'in_progress'], $actor, $source);
            $this->exports->dispatch($export);

            return $updated;
        }

        $queued = $this->transition($request, 'export_queued', [
            'staff_scope' => true,
            'policy_sha256' => $request->policy->definition_sha256,
            'recipient_code' => $recipient,
        ], ['status' => 'in_progress'], $actor, $source);
        $manifest = $this->discovery->forStaff($queued->staffUser, $queued->study);
        $bytes = CanonicalJson::encode($manifest)."\n";
        $disk = (string) config('clinic.privacy.artifact_disk', 'local');
        $path = "privacy-exports/{$request->study->uuid}/{$request->uuid}.json";
        if (! Storage::disk($disk)->put($path, $bytes)) {
            throw ValidationException::withMessages(['export' => 'Controlled staff disclosure artifact could not be stored.']);
        }

        $artifactSha256 = hash('sha256', $bytes);
        $readyEvidence = [
            'artifact_sha256' => $artifactSha256,
            'manifest_sha256' => $manifest['manifest_sha256'],
            'recipient_code' => $recipient,
            'artifact_ready_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'delivery_acknowledged' => false,
        ];
        $readyEvidenceSha256 = hash('sha256', CanonicalJson::encode($readyEvidence));

        return $this->transition($queued, 'artifact_ready', $readyEvidence, [
            'status' => 'in_progress',
            'artifact_ready_disk' => $disk,
            'artifact_ready_path' => $path,
            'artifact_ready_sha256' => $artifactSha256,
            'artifact_ready_evidence_sha256' => $readyEvidenceSha256,
            'artifact_recipient_code' => $recipient,
            'artifact_ready_at' => CarbonImmutable::now('UTC'),
        ], $actor, $source);
    }

    private function acknowledgeDelivery(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['recipient_code', 'delivered_at', 'evidence_sha256']);
        $recipient = trim((string) ($payload['recipient_code'] ?? ''));
        $evidenceSha256 = (string) ($payload['evidence_sha256'] ?? '');
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', $recipient)
            || ! preg_match('/^[0-9a-f]{64}$/', $evidenceSha256)) {
            throw ValidationException::withMessages(['delivery' => 'Controlled recipient and immutable delivery evidence are required.']);
        }
        if ($request->status !== 'in_progress' || ! $request->artifact_ready_at
            || ! $request->artifact_ready_disk || ! $request->artifact_ready_path
            || ! $request->artifact_ready_sha256 || $request->artifact_recipient_code !== $recipient) {
            throw ValidationException::withMessages(['delivery' => 'Delivery can only acknowledge the exact ready artifact and recipient.']);
        }
        try {
            $deliveredAt = CarbonImmutable::parse((string) ($payload['delivered_at'] ?? ''))->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['delivered_at' => 'A valid controlled delivery timestamp is required.']);
        }
        if ($deliveredAt->lt($request->artifact_ready_at)
            || $deliveredAt->gt(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages(['delivered_at' => 'Delivery must follow artifact readiness and cannot be future-dated.']);
        }
        $this->policies->assertAllows(
            $request->policy,
            $request->purpose_code,
            (string) config('clinic.privacy.rights_record_class', 'data_subject_rights'),
            $recipient,
        );
        $resolutionEvidence = [
            'artifact_ready_sha256' => $request->artifact_ready_sha256,
            'artifact_ready_evidence_sha256' => $request->artifact_ready_evidence_sha256,
            'recipient_code' => $recipient,
            'delivered_at' => $deliveredAt->toIso8601String(),
            'delivery_evidence_sha256' => $evidenceSha256,
        ];

        return $this->transition($request, 'export_completed', $resolutionEvidence, [
            'status' => 'completed',
            'completed_at' => $deliveredAt,
            'delivered_at' => $deliveredAt,
            'delivery_recipient_code' => $recipient,
            'delivery_evidence_sha256' => $evidenceSha256,
            'artifact_disk' => $request->artifact_ready_disk,
            'artifact_path' => $request->artifact_ready_path,
            'artifact_sha256' => $request->artifact_ready_sha256,
            'resolution_code' => 'access_export_delivered',
            'resolution_evidence' => $resolutionEvidence,
            'resolution_evidence_sha256' => hash('sha256', CanonicalJson::encode($resolutionEvidence)),
        ], $actor, $source);
    }

    private function restrict(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['reason_code', 'evidence_sha256']);
        if ($request->scope_type !== 'subject') {
            throw ValidationException::withMessages(['scope_type' => 'Clinical capture restriction requires subject scope.']);
        }
        $reason = trim((string) ($payload['reason_code'] ?? ''));
        $evidenceHash = (string) ($payload['evidence_sha256'] ?? '');
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', $reason) || ! preg_match('/^[0-9a-f]{64}$/', $evidenceHash)) {
            throw ValidationException::withMessages(['restriction' => 'Controlled reason and evidence SHA-256 are required.']);
        }

        return DB::transaction(function () use ($request, $reason, $evidenceHash, $actor, $source): PrivacyRequest {
            $locked = PrivacyRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $event = $this->events->append($locked, 'restriction_placed', [
                'reason_code' => $reason,
                'evidence_sha256' => $evidenceHash,
            ], $source, $actor);
            $restriction = SubjectProcessingRestriction::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $locked->tenant_id,
                'study_id' => $locked->study_id,
                'subject_id' => $locked->subject_id,
                'placed_by_request_id' => $locked->id,
                'status' => 'active',
                'reason_code' => $reason,
                'evidence_sha256' => $evidenceHash,
                'placed_at' => CarbonImmutable::now('UTC'),
            ]);
            $locked->forceFill([
                'status' => 'restricted',
                'restriction_outcome' => 'active_capture_block',
            ])->save();
            $event->setRelation('privacyRequest', $locked->fresh());
            $this->outbox->enqueuePrivacyEvent($event);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'privacy.request.restriction_placed', $locked, [
                'request_uuid' => $locked->uuid,
                'restriction_uuid' => $restriction->uuid,
                'event_hash' => $event->event_hash,
                'status' => $locked->status,
            ], 'Controlled processing restriction placement');

            return $locked->fresh();
        }, 3);
    }

    private function releaseRestriction(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['reason_code', 'evidence_sha256']);
        if ($request->scope_type !== 'subject') {
            throw ValidationException::withMessages(['scope_type' => 'Restriction release requires subject scope.']);
        }
        $reason = trim((string) ($payload['reason_code'] ?? ''));
        $evidenceHash = (string) ($payload['evidence_sha256'] ?? '');
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', $reason) || ! preg_match('/^[0-9a-f]{64}$/', $evidenceHash)) {
            throw ValidationException::withMessages(['restriction' => 'Controlled release reason and evidence SHA-256 are required.']);
        }

        return DB::transaction(function () use ($request, $reason, $evidenceHash, $actor, $source): PrivacyRequest {
            $locked = PrivacyRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $restriction = SubjectProcessingRestriction::query()
                ->where('tenant_id', $locked->tenant_id)
                ->where('study_id', $locked->study_id)
                ->where('subject_id', $locked->subject_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();
            $event = $this->events->append($locked, 'restriction_released', [
                'restriction_uuid' => $restriction->uuid,
                'reason_code' => $reason,
                'evidence_sha256' => $evidenceHash,
            ], $source, $actor);
            $restriction->forceFill([
                'status' => 'released',
                'released_by_request_id' => $locked->id,
                'released_at' => CarbonImmutable::now('UTC'),
            ])->save();
            $locked->forceFill([
                'status' => 'in_progress',
                'restriction_outcome' => 'released',
            ])->save();
            $event->setRelation('privacyRequest', $locked->fresh());
            $this->outbox->enqueuePrivacyEvent($event);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'privacy.request.restriction_released', $locked, [
                'request_uuid' => $locked->uuid,
                'restriction_uuid' => $restriction->uuid,
                'event_hash' => $event->event_hash,
                'status' => $locked->status,
            ], 'Controlled processing-restriction release');

            return $locked->fresh();
        }, 3);
    }

    private function rectificationDecision(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['decision', 'reason_code', 'evidence_sha256']);
        $decision = (string) ($payload['decision'] ?? '');
        if (! in_array($decision, ['accepted', 'partially_accepted', 'rejected'], true)
            || ! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['reason_code'] ?? ''))
            || ! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['evidence_sha256'] ?? ''))) {
            throw ValidationException::withMessages(['decision' => 'A controlled rectification decision and immutable evidence hash are required.']);
        }

        return $this->transition($request, 'rectification_decided', $payload, [
            'status' => 'completed', 'completed_at' => CarbonImmutable::now('UTC'),
            'resolution_code' => 'rectification_'.$decision,
            'resolution_evidence' => $payload,
            'resolution_evidence_sha256' => $payload['evidence_sha256'],
        ], $actor, $source);
    }

    private function dispositionDecision(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['reason_code', 'evidence_sha256']);
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['reason_code'] ?? ''))
            || ! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['evidence_sha256'] ?? ''))) {
            throw ValidationException::withMessages(['disposition' => 'A controlled disposition reason and immutable evidence hash are required.']);
        }

        return DB::transaction(function () use ($request, $payload, $actor, $source): PrivacyRequest {
            $plan = $this->dispositions->createPlan($request, $payload['evidence_sha256']);
            $decisions = $plan->items->pluck('decision');
            $outcome = $decisions->contains('block')
                ? 'disposition_blocked'
                : ($decisions->intersect(['delete', 'anonymize'])->isNotEmpty()
                    ? 'approved_pending_separate_executor'
                    : 'retained_by_effective_policy');
            $evidence = [
                ...$payload,
                'outcome' => $outcome,
                'disposition_plan_uuid' => $plan->uuid,
                'snapshot_sha256' => $plan->snapshot_sha256,
                'verification_sha256' => $plan->verification_sha256,
                'item_count' => $plan->items->count(),
                'destructive_action_performed' => false,
                'executor_authorized' => false,
            ];

            return $this->transition($request, 'disposition_decided', $evidence, [
                'status' => 'completed', 'completed_at' => CarbonImmutable::now('UTC'),
                'retention_outcome' => $outcome, 'resolution_code' => 'disposition_plan_finalized',
                'resolution_evidence' => $evidence,
                'resolution_evidence_sha256' => hash('sha256', CanonicalJson::encode($evidence)),
            ], $actor, $source);
        }, 3);
    }

    private function terminal(PrivacyRequest $request, array $payload, string $status, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['resolution_code', 'evidence_sha256']);
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['resolution_code'] ?? ''))
            || ! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['evidence_sha256'] ?? ''))) {
            throw ValidationException::withMessages(['resolution' => 'Controlled resolution and evidence SHA-256 are required.']);
        }

        $now = CarbonImmutable::now('UTC');
        $evidence = [
            ...$payload,
            'overdue' => $now->gt($request->due_at),
            'overdue_seconds' => $now->gt($request->due_at) ? $request->due_at->diffInSeconds($now) : 0,
            'decided_at' => $now->toIso8601String(),
        ];

        return $this->transition($request, $status, $evidence, [
            'status' => $status, 'completed_at' => CarbonImmutable::now('UTC'),
            'resolution_code' => $payload['resolution_code'],
            'resolution_evidence' => $payload,
            'resolution_evidence_sha256' => $payload['evidence_sha256'],
        ], $actor, $source);
    }

    private function extendDue(PrivacyRequest $request, array $payload, ?User $actor, string $source): PrivacyRequest
    {
        $this->assertClosedSchema($payload, ['new_due_at', 'notice_at', 'reason_code', 'evidence_sha256']);
        if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['reason_code'] ?? ''))
            || ! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['evidence_sha256'] ?? ''))) {
            throw ValidationException::withMessages(['extension' => 'Controlled extension reason and immutable evidence SHA-256 are required.']);
        }
        $newDue = CarbonImmutable::parse((string) ($payload['new_due_at'] ?? ''))->utc();
        $noticeAt = CarbonImmutable::parse((string) ($payload['notice_at'] ?? ''))->utc();
        $maximum = $request->requested_at->addMonthsNoOverflow(3);
        $noticeDeadline = $request->requested_at->addMonthNoOverflow();
        if ($request->events()->where('event_type', 'due_extended')->exists()
            || ! $newDue->gt($request->due_at)
            || $newDue->gt($maximum)
            || $noticeAt->gt($noticeDeadline)
            || $noticeAt->gt(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages([
                'new_due_at' => 'A single extension must be notified by the original one-month deadline and cannot exceed three calendar months from receipt.',
            ]);
        }

        return $this->transition($request, 'due_extended', [
            ...$payload,
            'previous_due_at' => $request->due_at->utc()->toIso8601String(),
            'new_due_at' => $newDue->toIso8601String(),
            'notice_at' => $noticeAt->toIso8601String(),
        ], ['due_at' => $newDue], $actor, $source);
    }

    /** @param array<string, mixed> $evidence @param array<string, mixed> $changes */
    private function transition(PrivacyRequest $request, string $eventType, array $evidence, array $changes, ?User $actor, string $source): PrivacyRequest
    {
        return DB::transaction(function () use ($request, $eventType, $evidence, $changes, $actor, $source): PrivacyRequest {
            $event = $this->events->append($request, $eventType, $evidence, $source, $actor);
            $locked = PrivacyRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill($changes)->save();
            $event->setRelation('privacyRequest', $locked->fresh());
            $this->outbox->enqueuePrivacyEvent($event);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'privacy.request.'.$eventType, $locked, [
                'request_uuid' => $locked->uuid,
                'event_hash' => $event->event_hash,
                'status' => $locked->status,
            ], 'Controlled privacy request lifecycle transition');

            return $locked->fresh();
        }, 3);
    }

    private function assertActionAllowed(PrivacyRequest $request, string $action): void
    {
        $allowed = match ($request->request_type) {
            'access', 'portability' => ['discover', 'export', 'acknowledge_delivery', 'reject', 'extend_due'],
            'restriction', 'objection' => ['discover', 'restrict', 'release_restriction', 'complete', 'reject', 'extend_due'],
            'rectification' => ['discover', 'rectification_decision', 'reject', 'extend_due'],
            'disposition' => ['discover', 'disposition_decision', 'reject', 'extend_due'],
            default => [],
        };
        if (! in_array($action, $allowed, true)) {
            throw ValidationException::withMessages([
                'action' => "Action {$action} is not valid for privacy request type {$request->request_type}.",
            ]);
        }
        if ($action === 'complete' && $request->restriction_outcome === null) {
            throw ValidationException::withMessages([
                'action' => 'Restriction and objection requests require a recorded restriction outcome before completion.',
            ]);
        }
    }

    /** @param array<string, mixed> $payload @param array<int, string> $allowed */
    private function assertClosedSchema(array $payload, array $allowed): void
    {
        $unknown = array_values(array_diff(array_keys($payload), $allowed));
        $forbidden = [];
        array_walk_recursive($payload, function (mixed $value, string|int $key) use (&$forbidden): void {
            if (is_string($key) && in_array(strtolower($key), self::DIRECT_IDENTITY_KEYS, true)) {
                $forbidden[] = $key;
            }
        });
        if ($unknown !== [] || $forbidden !== []) {
            throw ValidationException::withMessages([
                'payload' => 'Closed privacy contract rejected unknown or direct-identifier fields: '.implode(', ', array_unique([...$unknown, ...$forbidden])),
            ]);
        }
    }
}
