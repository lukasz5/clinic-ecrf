<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ParticipantEvidenceEnvelope extends Model
{
    protected $fillable = [
        'uuid', 'clinical_integration_id', 'study_id', 'study_site_id', 'subject_id',
        'consent_document_id', 'evidence_type', 'contract_version', 'external_message_id',
        'nonce', 'observed_at', 'received_at', 'offline_captured', 'timezone_offset_minutes',
        'payload', 'payload_sha256', 'canonical_sha256', 'validation_errors', 'status',
        'reviewed_by', 'reviewed_at', 'review_reason',
    ];

    protected $hidden = ['payload', 'review_reason', 'nonce'];

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
            'received_at' => 'datetime',
            'offline_captured' => 'boolean',
            'timezone_offset_minutes' => 'integer',
            'payload' => 'encrypted:array',
            'validation_errors' => 'array',
            'reviewed_at' => 'datetime',
            'review_reason' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $envelope): void {
            if ($envelope->isDirty([
                'uuid', 'clinical_integration_id', 'study_id', 'study_site_id', 'subject_id',
                'consent_document_id', 'evidence_type', 'contract_version', 'external_message_id',
                'nonce', 'observed_at', 'received_at', 'offline_captured', 'timezone_offset_minutes',
                'payload', 'payload_sha256', 'canonical_sha256', 'validation_errors',
            ])) {
                throw new LogicException('Participant evidence payloads are immutable. Resubmit a new envelope.');
            }
            $from = (string) $envelope->getOriginal('status');
            if (! in_array($from, ['staged', 'quarantined'], true)
                || ! in_array($envelope->status, ['accepted', 'rejected'], true)) {
                throw new LogicException("Invalid participant evidence transition {$from} -> {$envelope->status}.");
            }
        });
        static::deleting(fn () => throw new LogicException('Participant evidence is append-only.'));
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(ClinicalIntegration::class, 'clinical_integration_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function consentDocument(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class);
    }
}
