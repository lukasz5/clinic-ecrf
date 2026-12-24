<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class E2bOutbox extends Model
{
    protected $table = 'regulated_e2b_outbox';

    protected $hidden = ['claim_token_sha256', 'last_error'];

    protected $fillable = [
        'uuid', 'transmission_id', 'sequence', 'idempotency_key', 'status',
        'attempts', 'max_attempts', 'available_at', 'claimed_at',
        'lease_expires_at', 'claim_token_sha256', 'claimed_by_adapter',
        'last_error', 'delivered_at', 'dead_lettered_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'available_at' => 'datetime',
            'claimed_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'last_error' => 'encrypted',
            'delivered_at' => 'datetime',
            'dead_lettered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $outbox): void {
            if ($outbox->isDirty(['transmission_id', 'sequence', 'idempotency_key', 'max_attempts'])) {
                throw new LogicException('E2B outbox definition is immutable.');
            }
            if (in_array((string) $outbox->getOriginal('status'), ['delivered', 'dead_letter'], true)) {
                throw new LogicException('Terminal E2B outbox evidence is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('E2B outbox evidence is append-only.'));
    }

    public function transmission(): BelongsTo
    {
        return $this->belongsTo(E2bTransmission::class, 'transmission_id');
    }
}
