<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class PrivacyRequest extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'privacy_policy_release_id',
        'external_request_id', 'adapter_identifier', 'scope_type', 'subject_id',
        'staff_user_id', 'request_type', 'purpose_code', 'privacy_record_class', 'identity_assertion_sha256',
        'request_sha256', 'status', 'requested_at', 'due_at', 'completed_at',
        'restriction_outcome', 'retention_outcome', 'resolution_code',
        'resolution_evidence', 'resolution_evidence_sha256', 'artifact_disk',
        'artifact_path', 'artifact_sha256', 'artifact_ready_disk',
        'artifact_ready_path', 'artifact_ready_sha256', 'artifact_ready_evidence_sha256',
        'artifact_recipient_code', 'artifact_ready_at', 'artifact_failed_at',
        'artifact_failure_evidence_sha256', 'delivered_at',
        'delivery_recipient_code', 'delivery_evidence_sha256',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'artifact_ready_at' => 'immutable_datetime',
            'artifact_failed_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'resolution_evidence' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            if (in_array($request->getOriginal('status'), ['completed', 'rejected'], true)) {
                throw new LogicException('Terminal privacy requests are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Privacy requests are append-preserved evidence.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(PrivacyPolicyRelease::class, 'privacy_policy_release_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PrivacyRequestEvent::class)->orderBy('sequence');
    }

    public function restriction(): HasOne
    {
        return $this->hasOne(SubjectProcessingRestriction::class, 'placed_by_request_id');
    }

    public function clinicalExport(): HasOne
    {
        return $this->hasOne(ClinicalExport::class);
    }

    public function actionReceipts(): HasMany
    {
        return $this->hasMany(PrivacyActionReceipt::class);
    }

    public function dispositionPlan(): HasOne
    {
        return $this->hasOne(PrivacyDispositionPlan::class);
    }
}
