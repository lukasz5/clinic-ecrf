<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedLabRun extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'specimen_id', 'analyzer_id', 'assay_id',
        'execution_release_id', 'run_number', 'reagent_lot', 'calibrator_lot',
        'control_lot', 'started_at', 'completed_at', 'status', 'recorded_by',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if ($run->isDirty([
                'uuid', 'study_id', 'study_site_id', 'specimen_id', 'analyzer_id', 'assay_id',
                'execution_release_id', 'run_number', 'reagent_lot', 'calibrator_lot',
                'control_lot', 'started_at', 'recorded_by',
            ])) {
                throw new LogicException('Lab run identity and provenance are immutable.');
            }
            $from = (string) $run->getOriginal('status');
            $allowed = $from === 'open' ? ['accepted', 'rejected', 'pending_override']
                : ($from === 'pending_override' ? ['accepted'] : []);
            if (! in_array($run->status, $allowed, true)) {
                throw new LogicException("Invalid lab run transition {$from} -> {$run->status}.");
            }
        });
        static::deleting(fn () => throw new LogicException('Lab runs cannot be deleted.'));
    }

    public function assay(): BelongsTo
    {
        return $this->belongsTo(RegulatedAssay::class, 'assay_id');
    }

    public function analyzer(): BelongsTo
    {
        return $this->belongsTo(RegulatedAnalyzer::class, 'analyzer_id');
    }

    public function specimen(): BelongsTo
    {
        return $this->belongsTo(RegulatedSpecimen::class, 'specimen_id');
    }

    public function qcResults(): HasMany
    {
        return $this->hasMany(RegulatedLabQcResult::class, 'lab_run_id');
    }

    public function qcDecisions(): HasMany
    {
        return $this->hasMany(RegulatedLabQcDecision::class, 'lab_run_id');
    }
}
