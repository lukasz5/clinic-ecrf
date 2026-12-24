<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedLabQcDecision extends Model
{
    protected $fillable = [
        'uuid', 'lab_run_id', 'study_id', 'version', 'decision', 'reason',
        'decided_by', 'decided_at', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'reason' => 'encrypted',
            'decided_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $decision): void {
            if ($decision->isDirty([
                'uuid', 'lab_run_id', 'study_id', 'version', 'reason', 'decided_by', 'decided_at',
            ])) {
                throw new LogicException('QC decision evidence is immutable.');
            }
            if ($decision->getOriginal('decision') !== 'pending_override'
                || $decision->decision !== 'override_accepted'
                || $decision->approved_by === null
                || $decision->approved_at === null
                || $decision->approved_by === $decision->decided_by) {
                throw new LogicException('QC override requires independent approval.');
            }
        });
        static::deleting(fn () => throw new LogicException('QC decisions are append-only.'));
    }

    public function labRun(): BelongsTo
    {
        return $this->belongsTo(RegulatedLabRun::class, 'lab_run_id');
    }
}
