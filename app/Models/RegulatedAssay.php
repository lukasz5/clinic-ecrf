<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedAssay extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'study_id', 'execution_release_id', 'plan_version_id', 'plan_endpoint_id',
        'assay_code', 'name', 'version', 'unit', 'reference_method', 'definition_sha256',
        'status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['version' => 'integer', 'reference_method' => 'encrypted'];
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanEndpoint::class, 'plan_endpoint_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
