<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RecordRetentionPolicy extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'record_class', 'retention_years',
        'disposition_action', 'worm_required', 'status', 'effective_from',
        'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'retention_years' => 'integer',
            'worm_required' => 'boolean',
            'effective_from' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (RecordRetentionPolicy $policy): void {
            if ($policy->getOriginal('approved_at') !== null && $policy->isDirty()) {
                throw new LogicException('Approved retention policies are immutable. Create a replacement policy.');
            }
        });
        static::deleting(function (RecordRetentionPolicy $policy): void {
            if ($policy->approved_at !== null) {
                throw new LogicException('Approved retention policies cannot be deleted.');
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
