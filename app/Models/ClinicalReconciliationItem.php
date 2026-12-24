<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ClinicalReconciliationItem extends Model
{
    protected $fillable = [
        'uuid', 'clinical_integration_id', 'inbound_clinical_message_id',
        'clinical_mapping_version_id', 'study_id', 'subject_id', 'crf_form_instance_id', 'crf_form_id',
        'source_record_key', 'target_field_path', 'source_value', 'normalized_value',
        'source_value_sha256', 'status', 'discrepancies', 'review_reason',
        'expected_crf_revision', 'reviewed_by', 'reviewed_at', 'applied_by', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'source_value' => 'encrypted:array',
            'normalized_value' => 'encrypted:array',
            'discrepancies' => 'encrypted:array',
            'review_reason' => 'encrypted',
            'expected_crf_revision' => 'integer',
            'reviewed_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ClinicalReconciliationItem $item): void {
            if ($item->getOriginal('reviewed_at') !== null && $item->isDirty()) {
                throw new LogicException('Decided reconciliation items are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Reconciliation items are append-only evidence.'));
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(ClinicalIntegration::class, 'clinical_integration_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(InboundClinicalMessage::class, 'inbound_clinical_message_id');
    }

    public function mapping(): BelongsTo
    {
        return $this->belongsTo(ClinicalMappingVersion::class, 'clinical_mapping_version_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function formInstance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }
}
