<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedDeviceUnit extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'device_id', 'study_site_id', 'execution_release_id',
        'unit_identifier', 'udi_pi', 'serial_number', 'lot_number', 'batch_number',
        'role', 'status', 'current_subject_id', 'event_sequence', 'ledger_hash',
        'registered_by', 'registered_at',
    ];

    protected function casts(): array
    {
        return ['event_sequence' => 'integer', 'registered_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $unit): void {
            if ($unit->isDirty([
                'uuid', 'study_id', 'device_id', 'study_site_id', 'execution_release_id',
                'unit_identifier', 'udi_pi', 'serial_number', 'lot_number', 'batch_number',
                'role', 'registered_by', 'registered_at',
            ])) {
                throw new LogicException('Physical device unit identity is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Physical device units cannot be deleted.'));
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(RegulatedDevice::class, 'device_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RegulatedDeviceUnitEvent::class, 'device_unit_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
