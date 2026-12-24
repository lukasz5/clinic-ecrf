<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedDeviceUnitEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'device_unit_id', 'study_id', 'study_site_id', 'execution_release_id',
        'subject_id', 'sequence',
        'action', 'reason', 'condition_notes', 'occurred_at', 'recorded_by', 'witnessed_by',
        'previous_hash', 'event_hash',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'reason' => 'encrypted',
            'condition_notes' => 'encrypted',
            'occurred_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(RegulatedDeviceUnit::class, 'device_unit_id');
    }
}
