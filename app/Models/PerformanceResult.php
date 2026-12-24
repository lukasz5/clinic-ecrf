<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PerformanceResult extends Model
{
    protected $table = 'regulated_performance_results';

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'result_source_id',
        'lab_run_id', 'plan_endpoint_id', 'qc_decision_id',
        'specimen_id', 'analyzer_id', 'endpoint_code', 'replicate', 'assay_name',
        'result_value', 'unit', 'interpretation', 'validity', 'invalid_reason',
        'source_message_identifier', 'source_payload_sha256', 'measured_at', 'recorded_by',
        'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['result_value' => 'encrypted', 'replicate' => 'integer', 'measured_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Performance results are append-only; corrections require a new replicate.'));
        static::deleting(fn () => throw new LogicException('Performance results are append-only.'));
    }

    public function resultSource(): BelongsTo
    {
        return $this->belongsTo(RegulatedIvdrResultSource::class, 'result_source_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
