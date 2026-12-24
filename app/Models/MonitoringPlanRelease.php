<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class MonitoringPlanRelease extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'version', 'status',
        'strategy', 'metric_definitions', 'plan_sha256', 'created_by',
        'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'strategy' => 'encrypted:array',
            'metric_definitions' => 'encrypted:array',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $plan): void {
            if ($plan->status !== 'draft' || $plan->approved_by !== null || $plan->approved_at !== null) {
                throw new LogicException('Monitoring plans must be created as unapproved drafts.');
            }
        });
        static::updating(function (self $plan): void {
            $allowed = ($plan->getOriginal('status') === 'draft' && $plan->status === 'approved')
                || ($plan->getOriginal('status') === 'approved' && $plan->status === 'superseded');
            if (! $allowed || $plan->isDirty([
                'study_id', 'study_build_release_id', 'version', 'strategy',
                'metric_definitions', 'plan_sha256', 'created_by', 'created_at',
            ])) {
                throw new LogicException('Monitoring plan definition or lifecycle is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Monitoring plans cannot be deleted.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(MonitoringRiskSnapshot::class);
    }
}
