<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class AiReviewCase extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'ai_use_case_release_id', 'use_case', 'status',
        'source_type', 'source_id', 'input_sha256', 'input_classification', 'input_manifest',
        'dlp_summary', 'findings', 'risk_level', 'provider', 'model', 'prompt_sha256',
        'output_sha256', 'confidence', 'abstained', 'provider_request_sha256', 'input_tokens',
        'output_tokens', 'latency_ms', 'decision', 'decision_reason', 'decision_sha256',
        'lifecycle_version', 'requested_by', 'requested_at', 'generated_at', 'failed_at',
        'error_code', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'input_manifest' => 'encrypted:array',
            'dlp_summary' => 'encrypted:array',
            'findings' => 'encrypted:array',
            'confidence' => 'decimal:5',
            'abstained' => 'boolean',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'latency_ms' => 'integer',
            'lifecycle_version' => 'integer',
            'requested_at' => 'datetime',
            'generated_at' => 'datetime',
            'failed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AiReviewCase $case): void {
            if ($case->status !== 'queued' || (int) $case->lifecycle_version !== 1
                || $case->requested_by === null || $case->requested_at === null
                || $case->ai_use_case_release_id === null || $case->study_id === null
                || $case->input_classification === null || $case->input_manifest === null
                || $case->dlp_summary === null || $case->prompt_sha256 === null
                || $case->risk_level !== 'advisory'
                || $case->findings !== null || $case->output_sha256 !== null
                || $case->confidence !== null || (bool) $case->abstained
                || $case->provider_request_sha256 !== null || $case->input_tokens !== null
                || $case->output_tokens !== null || $case->latency_ms !== null
                || $case->generated_at !== null || $case->failed_at !== null
                || $case->error_code !== null || $case->decision !== null
                || $case->decision_reason !== null || $case->decision_sha256 !== null
                || $case->reviewed_by !== null || $case->reviewed_at !== null) {
                throw new LogicException('AI review case must start as complete queued evidence.');
            }
        });

        static::updating(function (AiReviewCase $case): void {
            if ($case->isDirty([
                'tenant_id', 'study_id', 'ai_use_case_release_id', 'use_case', 'source_type',
                'source_id', 'input_sha256', 'input_classification', 'input_manifest',
                'dlp_summary', 'risk_level', 'provider', 'model', 'prompt_sha256',
                'requested_by', 'requested_at',
            ])) {
                throw new LogicException('AI review case input evidence is immutable.');
            }
            if ((int) $case->lifecycle_version !== (int) $case->getOriginal('lifecycle_version') + 1) {
                throw new LogicException('AI review case lifecycle version must increase by one.');
            }
            if ($case->getOriginal('status') === 'pending_review' && $case->isDirty([
                'findings', 'output_sha256', 'confidence', 'abstained', 'provider_request_sha256',
                'input_tokens', 'output_tokens', 'latency_ms', 'generated_at',
            ])) {
                throw new LogicException('Generated AI draft evidence is immutable during review.');
            }
            $allowed = match ((string) $case->getOriginal('status')) {
                'queued' => ['processing', 'cancelled', 'failed'],
                'processing' => ['pending_review', 'failed'],
                'pending_review' => ['approved', 'rejected', 'cancelled'],
                default => [],
            };
            if (! in_array((string) $case->status, $allowed, true)) {
                throw new LogicException('Invalid AI review case lifecycle transition.');
            }
            if (in_array((string) $case->status, ['approved', 'rejected'], true)
                && (int) $case->reviewed_by === (int) $case->requested_by) {
                throw new LogicException('AI draft requires independent human review.');
            }
            if (in_array((string) $case->status, ['queued', 'processing', 'failed', 'cancelled'], true)
                && ($case->findings !== null || $case->output_sha256 !== null
                    || $case->confidence !== null || (bool) $case->abstained
                    || $case->provider_request_sha256 !== null || $case->input_tokens !== null
                    || $case->output_tokens !== null || $case->latency_ms !== null
                    || $case->generated_at !== null)) {
                throw new LogicException('AI output evidence is only allowed after draft generation.');
            }
            if (in_array((string) $case->status, ['pending_review', 'approved', 'rejected'], true)
                && ($case->findings === null || preg_match('/^[0-9a-f]{64}$/', (string) $case->output_sha256) !== 1
                    || $case->generated_at === null)) {
                throw new LogicException('Generated AI draft evidence is incomplete.');
            }
            if ((string) $case->status === 'failed'
                && ($case->failed_at === null || trim((string) $case->error_code) === '')) {
                throw new LogicException('Failed AI case requires timestamp and safe error code.');
            }
            if ((string) $case->status !== 'failed'
                && ($case->failed_at !== null || $case->error_code !== null)) {
                throw new LogicException('Failure evidence is only allowed for a failed AI case.');
            }
            if (in_array((string) $case->status, ['approved', 'rejected'], true)
                && ($case->decision !== $case->status || trim((string) $case->decision_reason) === ''
                    || preg_match('/^[0-9a-f]{64}$/', (string) $case->decision_sha256) !== 1
                    || $case->reviewed_by === null || $case->reviewed_at === null)) {
                throw new LogicException('AI review decision evidence is incomplete.');
            }
        });

        static::deleting(fn () => throw new LogicException('AI review cases cannot be deleted.'));
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(AiUseCaseRelease::class, 'ai_use_case_release_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AiReviewEvent::class);
    }
}
