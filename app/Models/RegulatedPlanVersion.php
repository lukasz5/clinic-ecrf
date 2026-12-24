<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedPlanVersion extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'regulated_study_profile_id', 'version', 'plan_type',
        'reference_code', 'title', 'definition', 'definition_sha256', 'status',
        'created_by', 'approved_by', 'approved_at', 'superseded_by_id', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'definition' => 'encrypted:array',
            'approved_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $plan): void {
            if ($plan->isDirty([
                'study_id', 'regulated_study_profile_id', 'version', 'plan_type',
                'reference_code', 'title', 'definition', 'definition_sha256', 'created_by',
            ])) {
                throw new LogicException('Regulated plan definitions are immutable. Create a new version.');
            }

            $before = (string) $plan->getOriginal('status');
            if ($before === 'draft' && ($plan->status !== 'approved'
                || $plan->approved_by === null
                || $plan->approved_at === null
                || $plan->approved_by === $plan->created_by
                || $plan->superseded_by_id !== null
                || $plan->superseded_at !== null)) {
                throw new LogicException('Draft regulated plans require independent approval.');
            }
            if ($before === 'approved' && ($plan->status !== 'superseded'
                || $plan->superseded_by_id === null
                || $plan->superseded_at === null)) {
                throw new LogicException('Approved regulated plans may only transition to superseded.');
            }
            if ($before === 'superseded') {
                throw new LogicException('Superseded regulated plans are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Regulated plan versions are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(RegulatedStudyProfile::class, 'regulated_study_profile_id');
    }

    public function endpoints(): HasMany
    {
        return $this->hasMany(RegulatedPlanEndpoint::class, 'plan_version_id');
    }

    public function jurisdictions(): HasMany
    {
        return $this->hasMany(RegulatedPlanJurisdiction::class, 'plan_version_id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(RegulatedArtifact::class, 'plan_version_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(RegulatedSubmission::class, 'plan_version_id');
    }
}
