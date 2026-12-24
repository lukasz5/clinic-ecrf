<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SafetyEvent extends Model
{
    protected $fillable = [
        'uuid', 'subject_id', 'event_number', 'type', 'term', 'narrative', 'severity',
        'serious', 'seriousness_criteria', 'causality', 'expectedness', 'outcome',
        'onset_at', 'resolved_at', 'reported_at', 'status', 'reported_by',
    ];

    protected function casts(): array
    {
        return [
            'narrative' => 'encrypted', 'serious' => 'boolean', 'seriousness_criteria' => 'array',
            'onset_at' => 'datetime', 'resolved_at' => 'datetime', 'reported_at' => 'datetime',
        ];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
