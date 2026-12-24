<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class MonitoringFinding extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'monitoring_plan_release_id',
        'risk_snapshot_id', 'finding_number', 'category', 'severity', 'status',
        'title', 'description', 'owner_id', 'due_at', 'lifecycle_version',
        'opened_by', 'opened_at', 'responded_by', 'responded_at',
        'verified_by', 'verified_at', 'closed_by', 'closed_at', 'last_event_hash',
    ];

    protected function casts(): array
    {
        return [
            'description' => 'encrypted',
            'due_at' => 'datetime',
            'opened_at' => 'datetime',
            'responded_at' => 'datetime',
            'verified_at' => 'datetime',
            'closed_at' => 'datetime',
            'lifecycle_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $finding): void {
            if ($finding->status !== 'open' || $finding->lifecycle_version !== 1
                || $finding->responded_by !== null || $finding->responded_at !== null
                || $finding->verified_by !== null || $finding->verified_at !== null
                || $finding->closed_by !== null || $finding->closed_at !== null) {
                throw new LogicException('Monitoring findings must be created in the initial open lifecycle state.');
            }
        });
        static::updating(function (self $finding): void {
            $transition = $finding->getOriginal('status').'->'.$finding->status;
            if (! in_array($transition, [
                'open->response_submitted', 'response_submitted->verified',
                'response_submitted->open', 'verified->closed',
            ], true)
                || $finding->lifecycle_version !== ((int) $finding->getOriginal('lifecycle_version')) + 1
                || $finding->isDirty([
                    'study_id', 'study_site_id', 'monitoring_plan_release_id', 'risk_snapshot_id',
                    'finding_number', 'category', 'severity', 'title', 'description',
                    'owner_id', 'due_at', 'opened_by', 'opened_at', 'created_at',
                ])) {
                throw new LogicException('Monitoring finding source or lifecycle is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Monitoring findings cannot be deleted.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MonitoringPlanRelease::class, 'monitoring_plan_release_id');
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(MonitoringRiskSnapshot::class, 'risk_snapshot_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MonitoringFindingEvent::class)->orderBy('sequence');
    }

    public function capaActions(): HasMany
    {
        return $this->hasMany(MonitoringCapaAction::class);
    }
}
