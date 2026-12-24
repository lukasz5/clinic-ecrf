<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedIvdrResultSource extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'plan_version_id',
        'plan_endpoint_id', 'lab_run_id', 'specimen_id', 'source_mode',
        'clinical_integration_id', 'inbound_clinical_message_id', 'clinical_mapping_version_id',
        'mapping_crf_form_id', 'external_identifier', 'source_payload_sha256', 'proposed_value',
        'proposed_unit', 'snapshot_payload', 'snapshot_sha256', 'status', 'staged_by',
        'staged_at', 'reviewed_by', 'reviewed_at', 'review_reason',
    ];

    protected $hidden = ['proposed_value', 'snapshot_payload'];

    protected function casts(): array
    {
        return [
            'proposed_value' => 'encrypted',
            'snapshot_payload' => 'encrypted:array',
            'review_reason' => 'encrypted',
            'staged_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $source): void {
            $allowed = $source->getOriginal('status') === 'pending'
                && in_array($source->status, ['approved', 'rejected'], true)
                && ! $source->isDirty([
                    'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'plan_version_id',
                    'plan_endpoint_id', 'lab_run_id', 'specimen_id', 'source_mode',
                    'clinical_integration_id', 'inbound_clinical_message_id', 'clinical_mapping_version_id',
                    'mapping_crf_form_id', 'external_identifier', 'source_payload_sha256', 'proposed_value',
                    'proposed_unit', 'snapshot_payload', 'snapshot_sha256', 'staged_by', 'staged_at',
                ]);
            if (! $allowed) {
                throw new LogicException('IVDR result source may only receive one independent review decision.');
            }
        });
        static::deleting(fn () => throw new LogicException('IVDR result sources are controlled evidence.'));
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(RegulatedLabRun::class, 'lab_run_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
