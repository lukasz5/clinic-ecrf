<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class SpecimenCustodyEvent extends Model
{
    protected $table = 'regulated_specimen_chain';

    protected $fillable = [
        'uuid', 'specimen_id', 'study_id', 'study_site_id', 'execution_release_id',
        'event_type', 'from_location', 'to_location', 'custodian', 'temperature_c',
        'occurred_at', 'notes', 'previous_hash', 'event_hash', 'recorded_by',
    ];

    protected function casts(): array
    {
        return ['notes' => 'encrypted', 'temperature_c' => 'decimal:2', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Specimen chain-of-custody is append-only.'));
        static::deleting(fn () => throw new LogicException('Specimen chain-of-custody is append-only.'));
    }
}
