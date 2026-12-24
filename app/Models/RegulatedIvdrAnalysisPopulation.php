<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedIvdrAnalysisPopulation extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_ivdr_analysis_population';

    protected $fillable = [
        'uuid', 'analysis_snapshot_id', 'study_id', 'execution_release_id',
        'plan_endpoint_id', 'performance_result_id', 'specimen_id', 'disposition',
        'validity', 'exclusion_reason', 'source_snapshot_sha256',
    ];

    protected $hidden = ['exclusion_reason'];

    protected function casts(): array
    {
        return ['exclusion_reason' => 'encrypted'];
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(RegulatedIvdrAnalysisSnapshot::class, 'analysis_snapshot_id');
    }
}
