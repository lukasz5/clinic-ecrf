<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CrfSignatureInvalidation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'crf_signature_id', 'crf_unlock_request_id', 'invalidated_by',
        'reason', 'invalidated_at',
    ];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'invalidated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Signature invalidations are append-only.'));
        static::deleting(fn () => throw new LogicException('Signature invalidations are append-only.'));
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(CrfSignature::class, 'crf_signature_id');
    }

    public function unlockRequest(): BelongsTo
    {
        return $this->belongsTo(CrfUnlockRequest::class, 'crf_unlock_request_id');
    }

    public function invalidator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invalidated_by');
    }
}
