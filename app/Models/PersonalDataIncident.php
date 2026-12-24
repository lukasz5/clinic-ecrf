<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PersonalDataIncident extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'legal_hold_id', 'external_incident_id',
        'category', 'severity', 'status', 'risk_to_rights',
        'authority_notification_required', 'data_subject_notification_required',
        'triage_decision_code', 'triage_evidence_sha256', 'triaged_at',
        'notification_delay_reason_code', 'notification_delay_evidence_sha256',
        'affected_data_categories',
        'affected_subjects_count', 'affected_records_count', 'detected_at',
        'aware_at', 'processor_notify_due_at', 'processor_notified_at',
        'controller_72h_due_at', 'authority_notified_at',
        'data_subjects_notified_at', 'contained_at', 'resolved_at',
        'subject_notification_disposition', 'subject_notification_exception_code',
        'subject_notification_decision_sha256', 'subject_notification_decided_by',
        'subject_notification_decided_at', 'subject_notification_approval_sha256',
        'subject_notification_approved_by', 'subject_notification_approved_at',
        'public_communication_sha256', 'public_communication_at',
        'subject_notification_satisfied_at', 'resolution_code',
        'resolution_evidence_sha256',
        'evidence_manifest', 'evidence_sha256', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'affected_data_categories' => 'array',
            'authority_notification_required' => 'boolean',
            'data_subject_notification_required' => 'boolean',
            'evidence_manifest' => 'encrypted:array',
            'detected_at' => 'immutable_datetime',
            'triaged_at' => 'immutable_datetime',
            'aware_at' => 'immutable_datetime',
            'processor_notify_due_at' => 'immutable_datetime',
            'processor_notified_at' => 'immutable_datetime',
            'controller_72h_due_at' => 'immutable_datetime',
            'authority_notified_at' => 'immutable_datetime',
            'data_subjects_notified_at' => 'immutable_datetime',
            'subject_notification_decided_at' => 'immutable_datetime',
            'subject_notification_approved_at' => 'immutable_datetime',
            'public_communication_at' => 'immutable_datetime',
            'subject_notification_satisfied_at' => 'immutable_datetime',
            'contained_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'affected_subjects_count' => 'integer',
            'affected_records_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $incident): void {
            if (in_array($incident->getOriginal('status'), ['resolved', 'false_positive'], true)) {
                throw new LogicException('Terminal personal-data incidents are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Personal-data incidents are immutable evidence.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function legalHold(): BelongsTo
    {
        return $this->belongsTo(LegalHold::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PersonalDataIncidentEvent::class)->orderBy('sequence');
    }

    public function subjectNotificationDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_notification_decided_by');
    }

    public function subjectNotificationApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_notification_approved_by');
    }

    public function outbox(): HasMany
    {
        return $this->hasMany(PrivacyHostOutbox::class);
    }

    public function actionReceipts(): HasMany
    {
        return $this->hasMany(PrivacyIncidentActionReceipt::class);
    }
}
