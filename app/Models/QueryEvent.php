<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class QueryEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'data_query_id', 'event_type', 'status_before', 'status_after',
        'lifecycle_version', 'actor_id', 'reason', 'details', 'occurred_at',
        'previous_event_hash', 'event_hash',
    ];

    protected function casts(): array
    {
        return [
            'lifecycle_version' => 'integer',
            'reason' => 'encrypted',
            'details' => 'encrypted:array',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Query events are append-only.'));
        static::deleting(fn () => throw new LogicException('Query events are append-only.'));
    }

    public function dataQuery(): BelongsTo
    {
        return $this->belongsTo(DataQuery::class, 'data_query_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
