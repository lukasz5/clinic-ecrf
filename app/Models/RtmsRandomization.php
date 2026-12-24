<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RtmsRandomization extends Model
{
    protected $table = 'regulated_rtms_randomizations';

    protected $hidden = ['stratification', 'treatment_arm', 'randomization_number'];

    protected $appends = ['allocation_reference'];

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'subject_id', 'kit_id', 'rtms_design_id',
        'rtms_schedule_id', 'rtms_schedule_slot_id', 'eligibility_assessment_id',
        'stratum_code', 'eligibility_snapshot_sha256', 'randomization_number',
        'stratification', 'treatment_arm', 'allocation_method', 'status',
        'randomized_at', 'randomized_by',
    ];

    protected function casts(): array
    {
        return ['stratification' => 'encrypted:array', 'treatment_arm' => 'encrypted', 'randomized_at' => 'datetime'];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function kit(): BelongsTo
    {
        return $this->belongsTo(RtmsKit::class);
    }

    protected function allocationReference(): Attribute
    {
        return Attribute::get(fn (): string => $this->randomization_number);
    }

    protected static function booted(): void
    {
        static::updating(function (self $allocation): void {
            if ($allocation->isDirty([
                'study_id', 'subject_id', 'study_site_id', 'kit_id', 'randomization_number',
                'rtms_design_id', 'rtms_schedule_id', 'rtms_schedule_slot_id',
                'eligibility_assessment_id', 'stratum_code', 'eligibility_snapshot_sha256',
                'stratification', 'treatment_arm', 'allocation_method', 'randomized_at', 'randomized_by',
            ]) || $allocation->getOriginal('status') !== 'dispensed' || $allocation->status !== 'unblinded') {
                throw new LogicException('RTSM allocation is immutable except controlled unblinding.');
            }
        });
        static::deleting(fn () => throw new LogicException('RTSM allocation evidence is append-only.'));
    }

    public function scheduleSlot(): BelongsTo
    {
        return $this->belongsTo(RtmsScheduleSlot::class, 'rtms_schedule_slot_id');
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(RtmsDesign::class, 'rtms_design_id');
    }
}
