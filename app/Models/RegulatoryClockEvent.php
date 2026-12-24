<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatoryClockEvent extends Model
{
    protected $table = 'regulated_ctis_clock_events';

    protected $hidden = ['notes'];

    protected $fillable = [
        'uuid', 'notification_id', 'sequence', 'event_type', 'escalation_level',
        'notes', 'actor_id', 'occurred_at', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'notes' => 'encrypted', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Regulatory clock evidence is append-only.'));
        static::deleting(fn () => throw new LogicException('Regulatory clock evidence is append-only.'));
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(RegulatoryNotification::class, 'notification_id');
    }
}
