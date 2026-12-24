<?php

namespace App\Services\Clinical;

use App\Models\ClinicalIntegration;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\ParticipantEvidenceEnvelope;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Crf\CrfSchemaValidator;
use App\Services\Privacy\PrivacyProcessingGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ParticipantEvidenceService
{
    private const CONTRACT = 'clinic-participant-evidence.v1';

    private const IDENTITY_KEYS = [
        'name', 'first_name', 'last_name', 'surname', 'pesel', 'national_id',
        'email', 'phone', 'address', 'postal_code',
    ];

    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly CrfSchemaValidator $crfValidator,
        private readonly PrivacyProcessingGuard $privacy,
    ) {}

    public function stage(
        ClinicalIntegration $integration,
        string $nonce,
        array $document,
        string $payloadHash,
        ?Request $request = null,
    ): ParticipantEvidenceEnvelope {
        if ($integration->type !== 'participant_gateway' || $integration->study_id === null) {
            abort(401, 'Integration credential is not enabled for participant evidence.');
        }
        $this->validateEnvelope($document);
        $subject = Subject::query()
            ->where('study_id', $integration->study_id)
            ->where('subject_key', $document['subject_key'])
            ->when($integration->study_site_id !== null, fn ($query) => $query->where('study_site_id', $integration->study_site_id))
            ->firstOrFail();
        if ($document['evidence_type'] === 'epro') {
            $this->privacy->assertCaptureAllowed($subject);
        }

        [$validationErrors, $consentDocument] = $document['evidence_type'] === 'econsent'
            ? $this->validateConsent($integration, $document['payload'])
            : $this->validateEpro($integration, $subject, $document['payload'], $document);
        if ($this->containsIdentityData($document['payload'])) {
            $validationErrors['payload.identity'][] = 'Direct identity fields are prohibited; use the subject_key and external identity assertion hash.';
        }

        $observedAt = CarbonImmutable::parse($document['observed_at'])->utc();
        if ($observedAt->isFuture() && $observedAt->diffInMinutes(now()) > 5) {
            $validationErrors['observed_at'][] = 'Observed time is more than five minutes in the future.';
        }
        $canonicalHash = hash('sha256', CanonicalJson::encode($document));
        $status = $validationErrors === [] ? 'staged' : 'quarantined';

        return DB::transaction(function () use (
            $integration, $subject, $consentDocument, $document, $nonce, $payloadHash,
            $canonicalHash, $validationErrors, $status, $request,
        ): ParticipantEvidenceEnvelope {
            $envelope = ParticipantEvidenceEnvelope::query()->create([
                'uuid' => (string) Str::uuid(),
                'clinical_integration_id' => $integration->id,
                'study_id' => $integration->study_id,
                'study_site_id' => $subject->study_site_id,
                'subject_id' => $subject->id,
                'consent_document_id' => $consentDocument?->id,
                'evidence_type' => $document['evidence_type'],
                'contract_version' => $document['contract'],
                'external_message_id' => $document['external_message_id'],
                'nonce' => $nonce,
                'observed_at' => $document['observed_at'],
                'received_at' => now(),
                'offline_captured' => $document['offline_captured'],
                'timezone_offset_minutes' => $document['timezone_offset_minutes'],
                'payload' => $document['payload'],
                'payload_sha256' => $payloadHash,
                'canonical_sha256' => $canonicalHash,
                'validation_errors' => $validationErrors,
                'status' => $status,
            ]);
            $integration->update(['last_received_at' => now()]);
            $integration->loadMissing('tenant', 'study');
            $this->audit->record($integration->tenant, $integration->study, null, 'participant_evidence.received', $envelope, [
                'integration_uuid' => $integration->uuid,
                'subject_uuid' => $subject->uuid,
                'evidence_type' => $envelope->evidence_type,
                'contract_version' => $envelope->contract_version,
                'payload_sha256' => $payloadHash,
                'canonical_sha256' => $canonicalHash,
                'validation_error_count' => collect($validationErrors)->flatten()->count(),
                'status' => $status,
                'auto_written_to_crf' => false,
                'auto_recorded_as_consent' => false,
            ], $status === 'staged'
                ? 'Authenticated participant evidence staged for human reconciliation'
                : 'Participant evidence quarantined after local validation', $request);

            return $envelope;
        }, 3);
    }

    public function review(
        ParticipantEvidenceEnvelope $envelope,
        User $actor,
        string $decision,
        string $reason,
        ?Request $request = null,
    ): ParticipantEvidenceEnvelope {
        return DB::transaction(function () use ($envelope, $actor, $decision, $reason, $request): ParticipantEvidenceEnvelope {
            $locked = ParticipantEvidenceEnvelope::query()->lockForUpdate()->findOrFail($envelope->id);
            if (! in_array($locked->status, ['staged', 'quarantined'], true)) {
                throw ValidationException::withMessages(['decision' => 'Dowód został już rozstrzygnięty.']);
            }
            if ($decision === 'accepted' && $locked->status !== 'staged') {
                throw ValidationException::withMessages([
                    'decision' => 'Dowodu w kwarantannie nie można zaakceptować. Należy odrzucić go i przesłać poprawną kopertę.',
                ]);
            }
            $locked->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_reason' => $reason,
            ]);
            $locked->loadMissing('study.tenant', 'subject');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'participant_evidence.reviewed', $locked, [
                'subject_uuid' => $locked->subject->uuid,
                'evidence_type' => $locked->evidence_type,
                'payload_sha256' => $locked->payload_sha256,
                'canonical_sha256' => $locked->canonical_sha256,
                'decision' => $decision,
                'auto_written_to_crf' => false,
                'auto_recorded_as_consent' => false,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    private function validateEnvelope(array $document): void
    {
        $allowed = [
            'contract', 'evidence_type', 'external_message_id', 'subject_key', 'observed_at',
            'offline_captured', 'timezone_offset_minutes', 'payload',
        ];
        $unknown = array_diff(array_keys($document), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['envelope' => 'Unknown envelope keys: '.implode(', ', $unknown).'.']);
        }
        Validator::make($document, [
            'contract' => ['required', 'in:'.self::CONTRACT],
            'evidence_type' => ['required', 'in:econsent,epro'],
            'external_message_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,255}$/'],
            'subject_key' => ['required', 'string', 'max:255'],
            'observed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'offline_captured' => ['required', 'boolean'],
            'timezone_offset_minutes' => ['required', 'integer', 'between:-840,840'],
            'payload' => ['required', 'array'],
        ])->validate();
    }

    private function validateConsent(ClinicalIntegration $integration, array $payload): array
    {
        $allowedKeys = [
            'ceremony_id', 'consent_document_uuid', 'document_sha256', 'signed_at',
            'signature_meaning', 'identity_assertion_sha256', 'participant_signature_sha256',
            'comprehension_assessment_sha256', 'signer_role', 'legal_authority_sha256',
            'witness_signature_sha256', 'withdrawal_rights_presented',
        ];
        $validator = Validator::make($payload, [
            'ceremony_id' => ['required', 'string', 'max:255'],
            'consent_document_uuid' => ['required', 'uuid'],
            'document_sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/'],
            'signed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'signature_meaning' => ['required', 'string', 'min:10', 'max:1000'],
            'identity_assertion_sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/'],
            'participant_signature_sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/'],
            'comprehension_assessment_sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/'],
            'signer_role' => ['required', 'in:participant,legal_representative'],
            'legal_authority_sha256' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'witness_signature_sha256' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'withdrawal_rights_presented' => ['required', 'accepted'],
        ]);
        $validator->after(function ($validator) use ($payload): void {
            if (($payload['signer_role'] ?? null) === 'legal_representative' && empty($payload['legal_authority_sha256'])) {
                $validator->errors()->add('legal_authority_sha256', 'A legal representative requires authority evidence.');
            }
        });
        $errors = $validator->errors()->toArray();
        foreach (array_diff(array_keys($payload), $allowedKeys) as $unknown) {
            $errors['payload.'.$unknown][] = 'Unknown eConsent payload element for this contract version.';
        }
        $document = isset($payload['consent_document_uuid'])
            ? ConsentDocument::query()
                ->where('study_id', $integration->study_id)
                ->where('uuid', $payload['consent_document_uuid'])
                ->where('status', 'approved')
                ->first()
            : null;
        if (! $document) {
            $errors['consent_document_uuid'][] = 'Consent document is not an approved version for this study.';
        } elseif (! hash_equals(strtolower($document->document_sha256), strtolower((string) ($payload['document_sha256'] ?? '')))) {
            $errors['document_sha256'][] = 'Consent document hash does not match the approved registry.';
        }

        return [$errors, $document];
    }

    private function validateEpro(ClinicalIntegration $integration, Subject $subject, array $payload, array $document): array
    {
        $allowedKeys = [
            'instrument_code', 'instrument_version', 'occurrence_id', 'scheduled_for',
            'completed_at', 'device_id_sha256', 'values', 'offline_reason', 'late_entry_reason',
        ];
        $validator = Validator::make($payload, [
            'instrument_code' => ['required', 'string', 'max:100'],
            'instrument_version' => ['required', 'integer', 'min:1'],
            'occurrence_id' => ['required', 'string', 'max:255'],
            'scheduled_for' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
            'completed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'device_id_sha256' => ['required', 'regex:/^[a-fA-F0-9]{64}$/'],
            'values' => ['required', 'array'],
            'offline_reason' => ['nullable', 'string', 'min:5', 'max:1000'],
            'late_entry_reason' => ['nullable', 'string', 'min:5', 'max:1000'],
        ]);
        $validator->after(function ($validator) use ($payload, $document): void {
            if (($document['offline_captured'] ?? false) && empty($payload['offline_reason'])) {
                $validator->errors()->add('offline_reason', 'Offline capture requires a reason and will remain visible in provenance.');
            }
            if (! empty($payload['scheduled_for']) && ! empty($payload['completed_at'])) {
                $scheduled = CarbonImmutable::parse($payload['scheduled_for']);
                $completed = CarbonImmutable::parse($payload['completed_at']);
                if ($completed->greaterThan($scheduled->addDay()) && empty($payload['late_entry_reason'])) {
                    $validator->errors()->add('late_entry_reason', 'Completion over 24 hours after schedule requires a late-entry reason.');
                }
            }
        });
        $errors = $validator->errors()->toArray();
        foreach (array_diff(array_keys($payload), $allowedKeys) as $unknown) {
            $errors['payload.'.$unknown][] = 'Unknown ePRO payload element for this contract version.';
        }
        if (! $subject->allowsClinicalDataCollection()) {
            $errors['subject'][] = 'ePRO requires an active participant, effective consent and no blocking re-consent.';
        }
        $form = CrfForm::query()
            ->where('study_id', $integration->study_id)
            ->where('code', $payload['instrument_code'] ?? '')
            ->where('version', $payload['instrument_version'] ?? 0)
            ->where('status', 'published')
            ->first();
        if (! $form) {
            $errors['instrument_code'][] = 'Instrument is not a published CRF version for this study.';
        } elseif (is_array($payload['values'] ?? null)) {
            foreach ($this->crfValidator->validateData($form->schema_definition, $payload['values']) as $path => $messages) {
                $errors['values.'.$path] = $messages;
            }
        }

        return [$errors, null];
    }

    private function containsIdentityData(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::IDENTITY_KEYS, true)) {
                return true;
            }
            if (is_array($value) && $this->containsIdentityData($value)) {
                return true;
            }
        }

        return false;
    }
}
