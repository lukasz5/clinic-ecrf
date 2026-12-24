<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedPlanEndpoint extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'plan_version_id', 'study_id', 'endpoint_code', 'endpoint_role',
        'endpoint_domain', 'unit', 'definition', 'definition_sha256', 'created_by',
    ];

    protected function casts(): array
    {
        return ['definition' => 'encrypted:array'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanVersion::class, 'plan_version_id');
    }
}
