<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyUnlockRequest extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'lock_generation', 'status', 'requested_by',
        'request_reason', 'requested_at', 'decided_by', 'decision_reason', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'lock_generation' => 'integer',
            'request_reason' => 'encrypted',
            'decision_reason' => 'encrypted',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
