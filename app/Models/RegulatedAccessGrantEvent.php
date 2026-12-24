<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedAccessGrantEvent extends Model
{
    protected $hidden = ['evidence_reference'];

    protected $fillable = [
        'uuid', 'regulated_access_grant_id', 'study_id', 'sequence', 'event_type',
        'related_grant_id', 'actor_id', 'reauthenticated_at', 'reason',
        'evidence_reference', 'evidence_sha256', 'occurred_at', 'payload',
        'previous_event_sha256', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'reauthenticated_at' => 'datetime',
            'occurred_at' => 'datetime',
            'evidence_reference' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if (! is_string($event->payload)
                || ! hash_equals((string) $event->payload_sha256, hash('sha256', $event->payload))) {
                throw new LogicException('Regulated grant event payload hash is invalid.');
            }
        });
        static::updating(fn () => throw new LogicException('Regulated grant events are immutable.'));
        static::deleting(fn () => throw new LogicException('Regulated grant events are append-only.'));
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(RegulatedAccessGrant::class, 'regulated_access_grant_id');
    }

    public function relatedGrant(): BelongsTo
    {
        return $this->belongsTo(RegulatedAccessGrant::class, 'related_grant_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
