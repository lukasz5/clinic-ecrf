<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class AiUseCaseRelease extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'scope_key', 'use_case', 'version', 'status',
        'intended_purpose', 'provider', 'model', 'model_version', 'prompt_template_sha256',
        'validation_dataset_sha256', 'allowed_input_classifications', 'allowed_source_types',
        'policy_snapshot', 'created_by', 'approved_by', 'approved_at', 'suspended_by',
        'suspended_at', 'suspension_reason',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'allowed_input_classifications' => 'array',
            'allowed_source_types' => 'array',
            'policy_snapshot' => 'array',
            'approved_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AiUseCaseRelease $release): void {
            if ($release->status !== 'draft' || $release->created_by === null
                || $release->approved_by !== null || $release->approved_at !== null
                || $release->suspended_by !== null || $release->suspended_at !== null
                || $release->suspension_reason !== null) {
                throw new LogicException('AI use-case release must start as an unapproved draft.');
            }
        });

        static::updating(function (AiUseCaseRelease $release): void {
            $original = (string) $release->getOriginal('status');
            $next = (string) $release->status;
            $allowed = match ($original) {
                'draft' => ['draft', 'approved'],
                'approved' => ['suspended', 'superseded'],
                default => [],
            };
            if (! in_array($next, $allowed, true)) {
                throw new LogicException('Invalid AI use-case release lifecycle transition.');
            }
            if ($original === 'draft' && $next === 'approved'
                && ($release->approved_by === null || $release->approved_at === null
                    || (int) $release->approved_by === (int) $release->created_by)) {
                throw new LogicException('AI use-case release requires independent approval.');
            }
            if ($original !== 'draft' && $release->isDirty([
                'tenant_id', 'study_id', 'scope_key', 'use_case', 'version', 'intended_purpose',
                'provider', 'model', 'model_version', 'prompt_template_sha256',
                'validation_dataset_sha256', 'allowed_input_classifications',
                'allowed_source_types', 'policy_snapshot', 'created_by', 'approved_by', 'approved_at',
            ])) {
                throw new LogicException('Approved AI use-case release definition is immutable.');
            }
        });

        static::deleting(fn () => throw new LogicException('AI use-case release evidence cannot be deleted.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function cases(): HasMany
    {
        return $this->hasMany(AiReviewCase::class);
    }
}
