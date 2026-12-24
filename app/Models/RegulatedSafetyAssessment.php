<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedSafetyAssessment extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $hidden = ['rationale'];

    protected $fillable = [
        'uuid', 'safety_case_version_id', 'mdr_safety_version_id', 'assessment_type', 'serious',
        'seriousness_criteria', 'causality', 'expectedness', 'rationale',
        'assessed_by', 'assessed_at', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return [
            'serious' => 'boolean',
            'seriousness_criteria' => 'array',
            'rationale' => 'encrypted',
            'assessed_at' => 'datetime',
        ];
    }

    public function caseVersion(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCaseVersion::class, 'safety_case_version_id');
    }

    public function mdrSafetyVersion(): BelongsTo
    {
        return $this->belongsTo(RegulatedMdrSafetyVersion::class, 'mdr_safety_version_id');
    }
}
