<?php

namespace App\Services\Privacy;

use App\Models\LegalHold;
use App\Models\PersonalDataIncident;
use App\Models\PersonalDataIncidentEvent;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Support\RegulatedTrustPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PersonalDataIncidentService
{
    private const INTAKE_KEYS = [
        'contract_version', 'external_incident_id', 'tenant_uuid', 'study_uuid',
        'category', 'severity', 'affected_data_categories', 'affected_subjects_count',
        'affected_records_count', 'detected_at', 'aware_at', 'evidence_sha256',
    ];

    private const DIRECT_IDENTITY_KEYS = [
        'name', 'first_name', 'last_name', 'email', 'phone', 'address', 'pesel',
        'national_id', 'national_identifier', 'mrn', 'date_of_birth', 'birth_date',
        'subject_uuid', 'user_uuid', 'identity_vault_reference', 'narrative', 'description',
    ];

    public function __construct(
        private readonly PrivacyHostOutboxService $outbox,
        private readonly AuditTrailService $audit,
    ) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function validateIntakePayload(array $payload): array
    {
        $this->assertClosedSchema($payload, self::INTAKE_KEYS);

        return Validator::make($payload, [
            'contract_version' => ['required', Rule::in(['clinic-privacy-ops.v1'])],
            'external_incident_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,160}$/'],
            'tenant_uuid' => ['required', 'uuid'],
            'study_uuid' => ['nullable', 'uuid'],
            'category' => ['required', Rule::in(['confidentiality', 'integrity', 'availability', 'combined'])],
            'severity' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'affected_data_categories' => ['required', 'array', 'min:1', 'max:30'],
            'affected_data_categories.*' => ['required', 'string', 'regex:/^[a-z0-9_.:-]{2,120}$/'],
            'affected_subjects_count' => ['nullable', 'integer', 'min:0'],
            'affected_records_count' => ['nullable', 'integer', 'min:0'],
            'detected_at' => ['required', 'date'],
            'aware_at' => ['required', 'date'],
            'evidence_sha256' => ['required', 'regex:/^[0-9a-f]{64}$/'],
        ])->validate();
    }

    /** @param array<string, mixed> $payload */
    public function intake(array $payload, ?User $actor = null): PersonalDataIncident
    {
        $validated = $this->validateIntakePayload($payload);
        $tenant = Tenant::query()->where('uuid', $validated['tenant_uuid'])->firstOrFail();
        $study = isset($validated['study_uuid'])
            ? Study::query()->where('tenant_id', $tenant->id)->where('uuid', $validated['study_uuid'])->firstOrFail()
            : null;
        $detectedAt = CarbonImmutable::parse($validated['detected_at'])->utc();
        $awareAt = CarbonImmutable::parse($validated['aware_at'])->utc();
        if ($detectedAt->gt($awareAt)) {
            throw ValidationException::withMessages(['detected_at' => 'Detection cannot occur after controller awareness.']);
        }
        if ($awareAt->gt(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages(['aware_at' => 'Controller awareness cannot be materially future-dated.']);
        }
        $requestHash = hash('sha256', CanonicalJson::encode($validated));

        return DB::transaction(function () use ($validated, $tenant, $study, $detectedAt, $awareAt, $actor, $requestHash): PersonalDataIncident {
            $existing = PersonalDataIncident::query()
                ->where('tenant_id', $tenant->id)
                ->where('external_incident_id', $validated['external_incident_id'])
                ->lockForUpdate()->first();
            if ($existing) {
                $existingIntakeHash = (string) data_get($existing->evidence_manifest, 'intake_sha256', '');
                if ($existingIntakeHash === '' || ! hash_equals($existingIntakeHash, $requestHash)) {
                    throw ValidationException::withMessages(['external_incident_id' => 'Incident idempotency key is bound to a different canonical intake.']);
                }

                return $existing;
            }
            $uuid = (string) Str::uuid();
            $hold = LegalHold::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'study_id' => $study?->id,
                'subject_id' => null,
                'scope_type' => 'personal_data_incident',
                'scope_id' => $uuid,
                'reason' => 'privacy_incident_preservation:'.$validated['evidence_sha256'],
                'status' => 'active',
                'placed_by' => $actor?->id,
                'placed_at' => CarbonImmutable::now('UTC'),
            ]);
            $incident = PersonalDataIncident::query()->create([
                'uuid' => $uuid,
                'tenant_id' => $tenant->id,
                'study_id' => $study?->id,
                'legal_hold_id' => $hold->id,
                'external_incident_id' => $validated['external_incident_id'],
                'category' => $validated['category'],
                'severity' => $validated['severity'],
                'status' => 'open',
                'affected_data_categories' => array_values(array_unique($validated['affected_data_categories'])),
                'affected_subjects_count' => $validated['affected_subjects_count'] ?? null,
                'affected_records_count' => $validated['affected_records_count'] ?? null,
                'detected_at' => $detectedAt,
                'aware_at' => $awareAt,
                'processor_notify_due_at' => $awareAt->addMinutes(max(1, min(240, (int) config('clinic.privacy.host.processor_notify_minutes', 60)))),
                'controller_72h_due_at' => $awareAt->addHours(72),
                'evidence_manifest' => [
                    'intake_sha256' => $requestHash,
                    'evidence_sha256' => $validated['evidence_sha256'],
                    'raw_narrative_stored' => false,
                    'legal_hold_uuid' => $hold->uuid,
                ],
                'evidence_sha256' => $validated['evidence_sha256'],
                'created_by' => $actor?->id,
            ]);
            $event = $this->appendEvent($incident, 'detected_and_logged', [
                'intake_sha256' => $requestHash,
                'evidence_sha256' => $validated['evidence_sha256'],
                'legal_hold_uuid' => $hold->uuid,
                'processor_notify_due_at' => $incident->processor_notify_due_at->utc()->toIso8601String(),
                'controller_72h_due_at' => $incident->controller_72h_due_at->utc()->toIso8601String(),
            ], $actor, 'adapter');
            $this->outbox->enqueueIncidentEvent($event);
            $this->audit->record($tenant, $study, $actor, 'privacy.incident.logged', $incident, [
                'incident_uuid' => $incident->uuid,
                'category' => $incident->category,
                'severity' => $incident->severity,
                'evidence_sha256' => $incident->evidence_sha256,
                'legal_hold_uuid' => $hold->uuid,
            ], 'Personal-data incident logged with preservation hold');

            return $incident->fresh();
        }, 3);
    }

    /** @param array<string, mixed> $payload */
    public function validateActionPayload(string $action, array $payload): void
    {
        $allowed = match ($action) {
            'triage' => ['risk_to_rights', 'authority_notification_required', 'data_subject_notification_required', 'decision_code', 'evidence_sha256'],
            'evidence' => ['evidence_sha256'],
            'contained', 'processor_notified', 'authority_notified', 'data_subjects_notified' => ['occurred_at', 'evidence_sha256'],
            'authority_notified_late' => ['occurred_at', 'delay_reason_code', 'delay_evidence_sha256', 'evidence_sha256'],
            'resolved', 'false_positive' => ['occurred_at', 'resolution_code', 'evidence_sha256'],
            default => throw ValidationException::withMessages(['action' => 'Unsupported incident lifecycle action.']),
        };
        $this->assertClosedSchema($payload, $allowed);
    }

    /** @param array<string, mixed> $payload */
    public function act(PersonalDataIncident $incident, string $action, array $payload, ?User $actor = null, string $source = 'adapter'): PersonalDataIncident
    {
        $allowed = match ($action) {
            'triage' => ['risk_to_rights', 'authority_notification_required', 'data_subject_notification_required', 'decision_code', 'evidence_sha256'],
            'evidence' => ['evidence_sha256'],
            'contained', 'processor_notified', 'authority_notified', 'data_subjects_notified' => ['occurred_at', 'evidence_sha256'],
            'authority_notified_late' => ['occurred_at', 'delay_reason_code', 'delay_evidence_sha256', 'evidence_sha256'],
            'resolved', 'false_positive' => ['occurred_at', 'resolution_code', 'evidence_sha256'],
            default => throw ValidationException::withMessages(['action' => 'Unsupported incident lifecycle action.']),
        };
        $this->assertClosedSchema($payload, $allowed);
        if (! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['evidence_sha256'] ?? ''))) {
            throw ValidationException::withMessages(['evidence_sha256' => 'Immutable incident evidence SHA-256 is required.']);
        }
        $occurredAt = isset($payload['occurred_at']) ? CarbonImmutable::parse($payload['occurred_at'])->utc() : CarbonImmutable::now('UTC');
        if ($occurredAt->lt($incident->aware_at) || $occurredAt->gt(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages(['occurred_at' => 'Incident events cannot predate awareness or be materially future-dated.']);
        }
        if ($action === 'triage') {
            $risk = (string) ($payload['risk_to_rights'] ?? '');
            $authority = $payload['authority_notification_required'] ?? null;
            $subjects = $payload['data_subject_notification_required'] ?? null;
            if (! in_array($risk, ['unlikely', 'likely', 'high'], true) || ! is_bool($authority) || ! is_bool($subjects)
                || ! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['decision_code'] ?? ''))
                || ($risk === 'unlikely' && ($authority || $subjects))
                || ($risk === 'likely' && (! $authority || $subjects))
                || ($risk === 'high' && (! $authority || ! $subjects))) {
                throw ValidationException::withMessages(['risk_to_rights' => 'Triage must consistently bind rights risk to authority and data-subject notification duties.']);
            }
        }
        if ($action === 'authority_notified' && $occurredAt->gt($incident->controller_72h_due_at)) {
            throw ValidationException::withMessages(['action' => 'Late authority notification requires authority_notified_late with controlled delay evidence.']);
        }
        if (in_array($action, ['authority_notified', 'authority_notified_late', 'data_subjects_notified'], true)
            && ! $incident->triaged_at) {
            throw ValidationException::withMessages(['action' => 'Risk-dependent notifications require a completed triage decision.']);
        }
        if (in_array($action, ['authority_notified', 'authority_notified_late'], true)
            && $incident->authority_notification_required !== true) {
            throw ValidationException::withMessages(['action' => 'Authority notification is not authorized by the immutable triage decision.']);
        }
        if ($action === 'data_subjects_notified' && $incident->data_subject_notification_required !== true) {
            throw ValidationException::withMessages(['action' => 'Data-subject notification is not authorized by the immutable triage decision.']);
        }
        if ($action === 'authority_notified_late'
            && (! $occurredAt->gt($incident->controller_72h_due_at)
                || ! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['delay_reason_code'] ?? ''))
                || ! preg_match('/^[0-9a-f]{64}$/', (string) ($payload['delay_evidence_sha256'] ?? '')))) {
            throw ValidationException::withMessages(['delay_reason_code' => 'Late authority notification must occur after the 72-hour deadline and requires a controlled reason and evidence hash.']);
        }
        if (in_array($action, ['resolved', 'false_positive'], true)) {
            if (! preg_match('/^[a-z0-9_.:-]{3,120}$/', (string) ($payload['resolution_code'] ?? ''))) {
                throw ValidationException::withMessages(['resolution_code' => 'A controlled incident resolution code is required.']);
            }
            if (! $incident->triaged_at || ! $incident->contained_at || ! $incident->processor_notified_at
                || ($incident->authority_notification_required && ! $incident->authority_notified_at)
                || ($incident->data_subject_notification_required && ! $this->subjectNotificationDutySatisfied($incident))) {
                throw ValidationException::withMessages(['status' => 'Incident cannot close before triage, containment, processor notice and all risk-required notifications.']);
            }
        }
        $changes = match ($action) {
            'triage' => [
                'status' => 'triage',
                'risk_to_rights' => $payload['risk_to_rights'],
                'authority_notification_required' => $payload['authority_notification_required'],
                'data_subject_notification_required' => $payload['data_subject_notification_required'],
                'triage_decision_code' => $payload['decision_code'],
                'triage_evidence_sha256' => $payload['evidence_sha256'],
                'triaged_at' => $occurredAt,
            ],
            'evidence' => [],
            'contained' => ['status' => 'contained', 'contained_at' => $occurredAt],
            'processor_notified' => ['processor_notified_at' => $occurredAt],
            'authority_notified' => ['authority_notified_at' => $occurredAt],
            'authority_notified_late' => [
                'authority_notified_at' => $occurredAt,
                'notification_delay_reason_code' => $payload['delay_reason_code'],
                'notification_delay_evidence_sha256' => $payload['delay_evidence_sha256'],
            ],
            'data_subjects_notified' => [
                'data_subject_notification_required' => true,
                'data_subjects_notified_at' => $occurredAt,
                'subject_notification_disposition' => 'direct',
                'subject_notification_exception_code' => null,
                'subject_notification_satisfied_at' => $occurredAt,
            ],
            'resolved' => [
                'status' => 'resolved', 'resolved_at' => $occurredAt,
                'resolution_code' => $payload['resolution_code'],
                'resolution_evidence_sha256' => $payload['evidence_sha256'],
            ],
            'false_positive' => [
                'status' => 'false_positive', 'resolved_at' => $occurredAt,
                'resolution_code' => $payload['resolution_code'],
                'resolution_evidence_sha256' => $payload['evidence_sha256'],
            ],
        };

        return DB::transaction(function () use ($incident, $action, $payload, $occurredAt, $changes, $actor, $source): PersonalDataIncident {
            $event = $this->appendEvent($incident, $action, [
                ...$payload, 'occurred_at' => $occurredAt->toIso8601String(),
            ], $actor, $source, $occurredAt);
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if ($changes !== []) {
                $locked->forceFill($changes)->save();
            }
            $event->setRelation('incident', $locked->fresh());
            $this->outbox->enqueueIncidentEvent($event);
            $this->audit->record($locked->tenant, $locked->study, $actor, 'privacy.incident.'.$action, $locked, [
                'incident_uuid' => $locked->uuid,
                'event_hash' => $event->event_hash,
                'status' => $locked->status,
                'evidence_sha256' => $payload['evidence_sha256'],
            ], 'Controlled personal-data incident lifecycle transition');

            return $locked->fresh();
        }, 3);
    }

    /**
     * Record a proposed Article 34(3) disposition. The proposal cannot satisfy
     * the notification duty until a different authorized principal approves it.
     *
     * @param  array{disposition:string,exception_code:string,evidence_sha256:string}  $payload
     */
    public function proposeSubjectNotificationDisposition(
        PersonalDataIncident $incident,
        array $payload,
        User $actor,
        string $password,
    ): PersonalDataIncident {
        $this->assertIncidentDecisionActor($incident, $actor, $password);
        $mapping = [
            'exempt_protected' => '34_3_a',
            'exempt_risk_removed' => '34_3_b',
            'public_communication' => '34_3_c',
        ];
        $disposition = (string) ($payload['disposition'] ?? '');
        $exceptionCode = (string) ($payload['exception_code'] ?? '');
        $evidenceHash = (string) ($payload['evidence_sha256'] ?? '');
        if (($mapping[$disposition] ?? null) !== $exceptionCode
            || ! preg_match('/^[0-9a-f]{64}$/', $evidenceHash)) {
            throw ValidationException::withMessages([
                'disposition' => 'Article 34(3) disposition, exact exception code and immutable evidence SHA-256 are required.',
            ]);
        }

        return DB::transaction(function () use ($incident, $actor, $disposition, $exceptionCode, $evidenceHash): PersonalDataIncident {
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if ($locked->risk_to_rights !== 'high' || $locked->data_subject_notification_required !== true
                || $locked->triaged_at === null || $locked->subject_notification_disposition !== null) {
                throw ValidationException::withMessages([
                    'disposition' => 'An unmodified high-risk triage decision is required before proposing an Article 34(3) disposition.',
                ]);
            }
            $event = $this->appendEvent($locked, 'subject_notification_disposition_proposed', [
                'disposition' => $disposition,
                'exception_code' => $exceptionCode,
                'evidence_sha256' => $evidenceHash,
                'decision_principal_uuid' => $actor->uuid,
            ], $actor, 'application');
            $locked->forceFill([
                'subject_notification_disposition' => $disposition,
                'subject_notification_exception_code' => $exceptionCode,
                'subject_notification_decision_sha256' => $evidenceHash,
                'subject_notification_decided_by' => $actor->id,
                'subject_notification_decided_at' => CarbonImmutable::now('UTC'),
            ])->save();
            $this->publishIncidentEvent($event, $locked, $actor, 'subject_notification_disposition_proposed');

            return $locked->fresh();
        }, 3);
    }

    /** @param array{evidence_sha256:string} $payload */
    public function approveSubjectNotificationDisposition(
        PersonalDataIncident $incident,
        array $payload,
        User $actor,
        string $password,
    ): PersonalDataIncident {
        $this->assertIncidentDecisionActor($incident, $actor, $password);
        $approvalHash = (string) ($payload['evidence_sha256'] ?? '');
        if (! preg_match('/^[0-9a-f]{64}$/', $approvalHash)) {
            throw ValidationException::withMessages(['evidence_sha256' => 'Independent approval evidence SHA-256 is required.']);
        }

        return DB::transaction(function () use ($incident, $actor, $approvalHash): PersonalDataIncident {
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->subject_notification_disposition, ['exempt_protected', 'exempt_risk_removed', 'public_communication'], true)
                || $locked->subject_notification_decided_by === null || $locked->subject_notification_decided_by === $actor->id
                || $locked->subject_notification_approved_at !== null) {
                throw ValidationException::withMessages([
                    'approval' => 'A different authorized principal must approve the pending Article 34(3) disposition exactly once.',
                ]);
            }
            $approvedAt = CarbonImmutable::now('UTC');
            $event = $this->appendEvent($locked, 'subject_notification_disposition_approved', [
                'disposition' => $locked->subject_notification_disposition,
                'exception_code' => $locked->subject_notification_exception_code,
                'proposal_evidence_sha256' => $locked->subject_notification_decision_sha256,
                'approval_evidence_sha256' => $approvalHash,
                'approval_principal_uuid' => $actor->uuid,
            ], $actor, 'application', $approvedAt);
            $locked->forceFill([
                'subject_notification_approval_sha256' => $approvalHash,
                'subject_notification_approved_by' => $actor->id,
                'subject_notification_approved_at' => $approvedAt,
            ])->save();
            $this->publishIncidentEvent($event, $locked, $actor, 'subject_notification_disposition_approved');

            if (in_array($locked->subject_notification_disposition, ['exempt_protected', 'exempt_risk_removed'], true)) {
                $dutyEvent = $this->appendEvent($locked, 'subject_notification_duty_satisfied', [
                    'disposition' => $locked->subject_notification_disposition,
                    'exception_code' => $locked->subject_notification_exception_code,
                    'approval_evidence_sha256' => $approvalHash,
                    'direct_notification_performed' => false,
                ], $actor, 'application', $approvedAt);
                $locked->forceFill([
                    'subject_notification_satisfied_at' => $approvedAt,
                    // Compatibility field used by the v1 incident lifecycle guard.
                    'data_subjects_notified_at' => $approvedAt,
                ])->save();
                $this->publishIncidentEvent($dutyEvent, $locked, $actor, 'subject_notification_duty_satisfied');
            }

            return $locked->fresh();
        }, 3);
    }

    /** @param array{occurred_at:string,evidence_sha256:string} $payload */
    public function recordPublicCommunication(
        PersonalDataIncident $incident,
        array $payload,
        User $actor,
        string $password,
    ): PersonalDataIncident {
        $this->assertIncidentDecisionActor($incident, $actor, $password);
        $evidenceHash = (string) ($payload['evidence_sha256'] ?? '');
        $occurredAt = CarbonImmutable::parse((string) ($payload['occurred_at'] ?? ''))->utc();
        if (! preg_match('/^[0-9a-f]{64}$/', $evidenceHash)
            || $occurredAt->gt(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages(['public_communication' => 'A valid occurrence time and immutable publication evidence are required.']);
        }

        return DB::transaction(function () use ($incident, $actor, $evidenceHash, $occurredAt): PersonalDataIncident {
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if ($locked->subject_notification_disposition !== 'public_communication'
                || $locked->subject_notification_approved_at === null || $locked->public_communication_at !== null
                || $occurredAt->lt($locked->aware_at)) {
                throw ValidationException::withMessages([
                    'public_communication' => 'An independently approved Article 34(3)(c) disposition is required before recording public communication.',
                ]);
            }
            $event = $this->appendEvent($locked, 'public_communication_recorded', [
                'exception_code' => '34_3_c',
                'evidence_sha256' => $evidenceHash,
                'occurred_at' => $occurredAt->toIso8601String(),
            ], $actor, 'application', $occurredAt);
            $locked->forceFill([
                'public_communication_sha256' => $evidenceHash,
                'public_communication_at' => $occurredAt,
            ])->save();
            $this->publishIncidentEvent($event, $locked, $actor, 'public_communication_recorded');

            $dutyEvent = $this->appendEvent($locked, 'subject_notification_duty_satisfied', [
                'disposition' => 'public_communication',
                'exception_code' => '34_3_c',
                'public_communication_sha256' => $evidenceHash,
                'direct_notification_performed' => false,
            ], $actor, 'application', $occurredAt);
            $locked->forceFill([
                'subject_notification_satisfied_at' => $occurredAt,
                // Compatibility field used by the v1 incident lifecycle guard.
                'data_subjects_notified_at' => $occurredAt,
            ])->save();
            $this->publishIncidentEvent($dutyEvent, $locked, $actor, 'subject_notification_duty_satisfied');

            return $locked->fresh();
        }, 3);
    }

    private function subjectNotificationDutySatisfied(PersonalDataIncident $incident): bool
    {
        if (! $incident->data_subject_notification_required) {
            return true;
        }
        if ($incident->subject_notification_disposition === 'direct') {
            return $incident->data_subjects_notified_at !== null
                && $incident->subject_notification_satisfied_at !== null;
        }
        if (in_array($incident->subject_notification_disposition, ['exempt_protected', 'exempt_risk_removed'], true)) {
            return $incident->subject_notification_approved_at !== null
                && $incident->subject_notification_satisfied_at !== null;
        }

        return $incident->subject_notification_disposition === 'public_communication'
            && $incident->subject_notification_approved_at !== null
            && $incident->public_communication_at !== null
            && $incident->subject_notification_satisfied_at !== null;
    }

    private function assertIncidentDecisionActor(PersonalDataIncident $incident, User $actor, string $password): void
    {
        $incident->loadMissing('study');
        if ($actor->status !== 'active' || $actor->tenant_id !== $incident->tenant_id
            || ! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Current credentials and an active tenant principal are required.']);
        }
        $authorized = $incident->study_id !== null
            ? RegulatedTrustPolicy::actorCanManageStudy($actor->id, $incident->study_id)
            : $actor->canAdministerTenant();
        if (! $authorized) {
            throw ValidationException::withMessages([
                'authorization' => 'Incident notification decisions require a current global manager or tenant administrator.',
            ]);
        }
    }

    private function publishIncidentEvent(
        PersonalDataIncidentEvent $event,
        PersonalDataIncident $incident,
        ?User $actor,
        string $action,
    ): void {
        $event->setRelation('incident', $incident->fresh());
        $this->outbox->enqueueIncidentEvent($event);
        $this->audit->record($incident->tenant, $incident->study, $actor, 'privacy.incident.'.$action, $incident, [
            'incident_uuid' => $incident->uuid,
            'event_hash' => $event->event_hash,
            'status' => $incident->status,
        ], 'Controlled personal-data incident notification disposition');
    }

    /** @param array<string, mixed> $evidence */
    private function appendEvent(
        PersonalDataIncident $incident,
        string $eventType,
        array $evidence,
        ?User $actor,
        string $source,
        ?CarbonImmutable $occurredAt = null,
    ): PersonalDataIncidentEvent {
        $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
        $previous = PersonalDataIncidentEvent::query()->where('personal_data_incident_id', $locked->id)
            ->orderByDesc('sequence')->first();
        $occurredAt ??= CarbonImmutable::now('UTC');
        $uuid = (string) Str::uuid();
        $evidenceHash = hash('sha256', CanonicalJson::encode($evidence));
        $document = [
            'uuid' => $uuid,
            'incident_uuid' => $locked->uuid,
            'sequence' => ($previous?->sequence ?? 0) + 1,
            'event_type' => $eventType,
            'source' => $source,
            'actor_uuid' => $actor?->uuid,
            'evidence_sha256' => $evidenceHash,
            'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            'previous_hash' => $previous?->event_hash,
        ];

        return PersonalDataIncidentEvent::query()->create([
            'uuid' => $uuid,
            'personal_data_incident_id' => $locked->id,
            'tenant_id' => $locked->tenant_id,
            'study_id' => $locked->study_id,
            'sequence' => $document['sequence'],
            'event_type' => $eventType,
            'source' => $source,
            'actor_user_id' => $actor?->id,
            'evidence' => $evidence,
            'evidence_sha256' => $evidenceHash,
            'occurred_at' => $occurredAt,
            'previous_hash' => $previous?->event_hash,
            'event_hash' => hash('sha256', CanonicalJson::encode($document)),
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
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
                'payload' => 'Closed incident contract rejected unknown/direct-identifier fields: '.implode(', ', array_unique([...$unknown, ...$forbidden])),
            ]);
        }
    }
}
