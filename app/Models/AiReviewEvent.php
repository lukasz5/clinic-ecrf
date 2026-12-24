<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AiReviewEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'ai_review_case_id', 'event_type', 'actor_id', 'payload', 'occurred_at',
        'previous_hash', 'event_hash', 'created_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'occurred_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (AiReviewEvent $event): void {
            $case = AiReviewCase::query()->find($event->ai_review_case_id);
            $previous = self::query()->where('ai_review_case_id', $event->ai_review_case_id)
                ->latest('id')->first();
            $expectedType = match ($case?->status) {
                'queued' => 'requested',
                'processing' => 'processing_started',
                'pending_review' => 'draft_generated',
                'approved' => 'human_approved',
                'rejected' => 'human_rejected',
                'failed' => 'generation_failed',
                'cancelled' => 'cancelled',
                default => null,
            };
            if (! $case || $event->event_type !== $expectedType
                || $event->previous_hash !== $previous?->event_hash
                || $case->events()->count() !== $case->lifecycle_version - 1
                || preg_match('/^[0-9a-f]{64}$/', (string) $event->event_hash) !== 1) {
                throw new LogicException('Invalid AI review event chain insertion.');
            }
            if (($case->status === 'queued' && (int) $event->actor_id !== (int) $case->requested_by)
                || (in_array($case->status, ['approved', 'rejected'], true)
                    && (int) $event->actor_id !== (int) $case->reviewed_by)
                || (in_array($case->status, ['processing', 'pending_review', 'failed'], true)
                    && $event->actor_id !== null)) {
                throw new LogicException('AI review event actor does not match the lifecycle state.');
            }
        });

        static::updating(fn () => throw new LogicException('AI review events are append-only.'));
        static::deleting(fn () => throw new LogicException('AI review events are append-only.'));
    }

    public function reviewCase(): BelongsTo
    {
        return $this->belongsTo(AiReviewCase::class, 'ai_review_case_id');
    }
}
