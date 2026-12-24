<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonitoringRiskSnapshot extends Model
{
    use AppendOnlyRegulatedEvidence;

    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'monitoring_plan_release_id',
        'study_build_release_id', 'scope_key', 'cutoff_at', 'source_counts',
        'source_high_water', 'metrics', 'breaches', 'risk_score', 'risk_level', 'snapshot_sha256',
        'generated_by', 'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'cutoff_at' => 'datetime',
            'source_counts' => 'encrypted:array',
            'source_high_water' => 'encrypted:array',
            'metrics' => 'encrypted:array',
            'breaches' => 'encrypted:array',
            'risk_score' => 'decimal:3',
            'generated_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MonitoringPlanRelease::class, 'monitoring_plan_release_id');
    }
}
