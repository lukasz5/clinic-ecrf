<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ImpAccountabilityEntry extends Model
{
    protected $table = 'regulated_imp_accountability';

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'kit_id', 'subject_id', 'sequence',
        'action', 'quantity', 'balance_after', 'reason', 'recorded_by', 'witnessed_by',
        'witness_evidence_sha256', 'previous_event_sha256', 'event_sha256', 'recorded_at',
    ];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'quantity' => 'decimal:3', 'balance_after' => 'decimal:3', 'reason' => 'encrypted', 'recorded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('IMP accountability ledger is append-only.'));
        static::deleting(fn () => throw new LogicException('IMP accountability ledger is append-only.'));
    }
}
