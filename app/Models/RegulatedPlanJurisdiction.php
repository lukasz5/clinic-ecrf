<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegulatedPlanJurisdiction extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'plan_version_id', 'study_id', 'country_code', 'authority_name',
        'authority_identifier', 'regulatory_pathway', 'ethics_required',
        'requirements', 'requirements_sha256', 'created_by',
    ];

    protected function casts(): array
    {
        return ['ethics_required' => 'boolean', 'requirements' => 'encrypted:array'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanVersion::class, 'plan_version_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(RegulatedSubmission::class, 'jurisdiction_id');
    }
}
