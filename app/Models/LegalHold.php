<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class LegalHold extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'subject_id', 'scope_type', 'scope_id',
        'reason', 'status', 'placed_by', 'placed_at', 'released_by', 'released_at',
        'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'release_reason' => 'encrypted',
            'placed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (LegalHold $hold): void {
            if ($hold->getOriginal('released_at') !== null && $hold->isDirty()) {
                throw new LogicException('Released legal holds are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Legal holds are append-only evidence.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
