<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedSpecimenVolumeEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'specimen_id', 'study_id', 'study_site_id', 'execution_release_id', 'related_specimen_id',
        'sequence', 'action', 'delta_volume', 'balance_after', 'volume_unit',
        'reason', 'occurred_at', 'recorded_by', 'previous_hash', 'event_hash',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'delta_volume' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'reason' => 'encrypted',
            'occurred_at' => 'datetime',
        ];
    }

    public function specimen(): BelongsTo
    {
        return $this->belongsTo(RegulatedSpecimen::class, 'specimen_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
