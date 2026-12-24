<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubjectProcessingRestriction extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'subject_id', 'placed_by_request_id',
        'released_by_request_id', 'status', 'reason_code', 'evidence_sha256',
        'placed_at', 'released_at',
    ];

    protected function casts(): array
    {
        return [
            'placed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $restriction): void {
            if ($restriction->getOriginal('status') === 'released') {
                throw new LogicException('Released processing restrictions are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Processing restrictions are immutable evidence.'));
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function placedByRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class, 'placed_by_request_id');
    }

    public function releasedByRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class, 'released_by_request_id');
    }
}
