<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class DeviceAccountabilityEntry extends Model
{
    protected $table = 'regulated_device_accountability';

    protected $fillable = ['uuid', 'study_id', 'device_id', 'study_site_id', 'subject_id', 'unit_identifier', 'sequence', 'action', 'condition_notes', 'occurred_at', 'recorded_by'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'condition_notes' => 'encrypted', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Device accountability ledger is append-only.'));
        static::deleting(fn () => throw new LogicException('Device accountability ledger is append-only.'));
    }
}
