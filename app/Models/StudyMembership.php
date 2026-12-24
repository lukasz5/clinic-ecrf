<?php

namespace App\Models;

use App\Enums\StudyRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyMembership extends Model
{
    protected $fillable = [
        'study_id', 'user_id', 'study_site_id', 'role', 'is_active',
        'training_confirmed_at', 'training_confirmed_by', 'training_expires_at',
        'last_access_reviewed_at', 'access_review_due_at',
    ];

    protected function casts(): array
    {
        return [
            'role' => StudyRole::class,
            'is_active' => 'boolean',
            'training_confirmed_at' => 'datetime',
            'training_expires_at' => 'datetime',
            'last_access_reviewed_at' => 'datetime',
            'access_review_due_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function trainingConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'training_confirmed_by');
    }

    public function hasCurrentTraining(): bool
    {
        return $this->training_confirmed_at !== null
            && ($this->training_expires_at === null || $this->training_expires_at->isFuture());
    }

    public function hasCurrentAccessReview(): bool
    {
        $overduePendingDecision = AccessReviewItem::query()
            ->where('study_membership_id', $this->id)
            ->where('decision', 'pending')
            ->whereHas('campaign', fn ($query) => $query
                ->where('status', 'open')
                ->where('due_at', '<', now()))
            ->exists();

        return ! $overduePendingDecision
            && ($this->access_review_due_at === null || $this->access_review_due_at->isFuture());
    }
}
