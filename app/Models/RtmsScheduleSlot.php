<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RtmsScheduleSlot extends Model
{
    protected $table = 'regulated_rtms_schedule_slots';

    protected $hidden = ['treatment_arm'];

    protected $fillable = [
        'uuid', 'study_id', 'rtms_schedule_id', 'sequence', 'stratum_code',
        'allocation_code', 'treatment_arm', 'row_sha256', 'status',
        'consumed_subject_id', 'consumed_by', 'consumed_at',
    ];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'treatment_arm' => 'encrypted', 'consumed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $slot): void {
            if ($slot->isDirty([
                'study_id', 'rtms_schedule_id', 'sequence', 'stratum_code',
                'allocation_code', 'treatment_arm', 'row_sha256',
            ]) || $slot->getOriginal('status') !== 'available' || $slot->status !== 'consumed'
                || $slot->consumed_subject_id === null || $slot->consumed_by === null || $slot->consumed_at === null) {
                throw new LogicException('RTSM schedule slots may only be consumed once.');
            }
        });
        static::deleting(fn () => throw new LogicException('RTSM schedule slots are append-only.'));
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(RtmsSchedule::class, 'rtms_schedule_id');
    }
}
