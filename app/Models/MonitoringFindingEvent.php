<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonitoringFindingEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'monitoring_finding_id', 'sequence', 'action', 'status_before',
        'status_after', 'lifecycle_version', 'actor_id', 'reason', 'payload',
        'occurred_at', 'previous_hash', 'event_hash',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'lifecycle_version' => 'integer',
            'reason' => 'encrypted',
            'payload' => 'encrypted:array',
            'occurred_at' => 'datetime',
        ];
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(MonitoringFinding::class, 'monitoring_finding_id');
    }
}
