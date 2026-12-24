<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RtmsSchedule extends Model
{
    protected $table = 'regulated_rtms_schedules';

    protected $hidden = ['detached_signature'];

    protected $fillable = [
        'uuid', 'study_id', 'rtms_design_id', 'source_name', 'statistician_identifier',
        'signing_key_id', 'signature_algorithm', 'detached_signature', 'schedule_sha256',
        'row_count', 'status', 'imported_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return ['row_count' => 'integer', 'detached_signature' => 'encrypted', 'approved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $schedule): void {
            if ($schedule->isDirty([
                'study_id', 'rtms_design_id', 'source_name', 'statistician_identifier',
                'signing_key_id', 'signature_algorithm', 'detached_signature', 'schedule_sha256',
                'row_count', 'imported_by',
            ]) || $schedule->getOriginal('status') !== 'imported' || $schedule->status !== 'approved'
                || $schedule->approved_by === null || $schedule->approved_at === null
                || $schedule->approved_by === $schedule->imported_by) {
                throw new LogicException('RTSM schedule requires immutable source evidence and independent approval.');
            }
        });
        static::deleting(fn () => throw new LogicException('RTSM schedules are append-only.'));
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(RtmsDesign::class, 'rtms_design_id');
    }

    public function slots(): HasMany
    {
        return $this->hasMany(RtmsScheduleSlot::class, 'rtms_schedule_id')->orderBy('sequence');
    }
}
