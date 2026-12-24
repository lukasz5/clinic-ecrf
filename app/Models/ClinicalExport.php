<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ClinicalExport extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'subject_id', 'privacy_policy_release_id',
        'privacy_request_id', 'export_type', 'purpose_code', 'recipient_code',
        'privacy_record_class', 'privacy_transfer_code',
        'privacy_policy_snapshot_sha256', 'status',
        'requested_by', 'requested_at', 'started_at', 'completed_at', 'expires_at',
        'cutoff_audit_event_id', 'artifact_disk', 'artifact_path', 'artifact_sha256',
        'artifact_bytes', 'manifest', 'record_counts', 'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
            'cutoff_audit_event_id' => 'integer',
            'artifact_bytes' => 'integer',
            'manifest' => 'encrypted:array',
            'record_counts' => 'array',
            'failure_message' => 'encrypted',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function privacyPolicy(): BelongsTo
    {
        return $this->belongsTo(PrivacyPolicyRelease::class, 'privacy_policy_release_id');
    }

    public function privacyRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class);
    }

    public function archiveCheckpoint(): HasOne
    {
        return $this->hasOne(ArchiveCheckpoint::class);
    }
}
