<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedSafetyFollowup extends Model
{
    protected $fillable = [
        'uuid', 'safety_case_id', 'sequence', 'information_received_at', 'narrative', 'causality',
        'expectedness', 'outcome', 'source_references', 'due_at', 'deadline_policy_version', 'finalized_at', 'payload_sha256',
        'entered_by', 'finalized_by',
    ];

    protected function casts(): array
    {
        return [
            'information_received_at' => 'datetime', 'narrative' => 'encrypted',
            'source_references' => 'array', 'due_at' => 'datetime', 'finalized_at' => 'datetime',
        ];
    }

    public function safetyCase(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCase::class, 'safety_case_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Finalized safety follow-ups are append-only.'));
        static::deleting(fn () => throw new LogicException('Finalized safety follow-ups are append-only.'));
    }
}
