<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AccessReviewItem extends Model
{
    protected $fillable = [
        'study_id', 'access_review_campaign_id', 'study_membership_id', 'snapshot_role',
        'snapshot_study_site_id', 'snapshot_active', 'snapshot_training_expires_at',
        'decision', 'approved_role', 'approved_study_site_id', 'notes',
        'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot_active' => 'boolean',
            'snapshot_training_expires_at' => 'datetime',
            'notes' => 'encrypted',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->getOriginal('decision') !== 'pending') {
                throw new LogicException('Access review decisions are immutable.');
            }
        });
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AccessReviewCampaign::class, 'access_review_campaign_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(StudyMembership::class, 'study_membership_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
