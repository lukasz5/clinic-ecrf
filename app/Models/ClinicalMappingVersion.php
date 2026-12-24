<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ClinicalMappingVersion extends Model
{
    protected $fillable = [
        'uuid', 'clinical_integration_id', 'study_id', 'crf_form_id', 'version', 'name',
        'source_standard', 'source_profile', 'source_expression', 'target_field_path',
        'transform_definition', 'definition_sha256', 'status', 'created_by', 'approved_by',
        'approved_at', 'effective_from',
    ];

    protected function casts(): array
    {
        return [
            'transform_definition' => 'array',
            'version' => 'integer',
            'approved_at' => 'datetime',
            'effective_from' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ClinicalMappingVersion $mapping): void {
            if ($mapping->getOriginal('approved_at') === null) {
                return;
            }

            if ($mapping->isDirty()) {
                throw new LogicException('Approved clinical mappings are immutable. Create a new version.');
            }
        });

        static::deleting(function (ClinicalMappingVersion $mapping): void {
            if ($mapping->approved_at !== null) {
                throw new LogicException('Approved clinical mappings cannot be deleted.');
            }
        });
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(ClinicalIntegration::class, 'clinical_integration_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(CrfForm::class, 'crf_form_id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(ClinicalReconciliationItem::class);
    }
}
