<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccessReviewCampaign extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'name', 'period_start', 'period_end', 'due_at',
        'next_review_due_at', 'status', 'created_by', 'opened_at',
        'completed_by', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'due_at' => 'datetime',
            'next_review_due_at' => 'datetime',
            'opened_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccessReviewItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
