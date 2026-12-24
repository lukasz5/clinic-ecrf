<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmergencyUnblindReview extends Model
{
    protected $table = 'regulated_emergency_unblind_reviews';

    protected $hidden = ['notes'];

    protected $fillable = [
        'uuid', 'disclosure_id', 'decision', 'notes', 'reviewed_by', 'reviewed_at', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return ['notes' => 'encrypted', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Emergency unblinding reviews are append-only.'));
        static::deleting(fn () => throw new LogicException('Emergency unblinding reviews are append-only.'));
    }

    public function disclosure(): BelongsTo
    {
        return $this->belongsTo(EmergencyUnblindDisclosure::class, 'disclosure_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
