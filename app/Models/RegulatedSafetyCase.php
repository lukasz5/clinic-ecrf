<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class RegulatedSafetyCase extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'safety_event_id', 'subject_id', 'case_number', 'classification', 'causality',
        'expectedness', 'outcome', 'seriousness_criteria', 'sponsor_awareness_at', 'initial_due_at', 'deadline_policy_version',
        'initial_finalized_at', 'next_follow_up_due_at', 'last_follow_up_at', 'status', 'version',
        'initial_snapshot', 'payload_sha256', 'created_by', 'finalized_by',
    ];

    protected function casts(): array
    {
        return [
            'seriousness_criteria' => 'array', 'sponsor_awareness_at' => 'datetime',
            'initial_due_at' => 'datetime', 'initial_finalized_at' => 'datetime',
            'next_follow_up_due_at' => 'datetime', 'last_follow_up_at' => 'datetime', 'version' => 'integer',
            'initial_snapshot' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $case): void {
            if ($case->isDirty([
                'study_id', 'safety_event_id', 'subject_id', 'case_number', 'sponsor_awareness_at',
                'initial_due_at', 'deadline_policy_version', 'initial_snapshot', 'payload_sha256', 'created_by',
            ])) {
                throw new LogicException('Initial safety case evidence is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Safety case evidence is append-only.'));
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(SafetyEvent::class, 'safety_event_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function followups(): HasMany
    {
        return $this->hasMany(RegulatedSafetyFollowup::class, 'safety_case_id');
    }

    public function transmissions(): HasMany
    {
        return $this->hasMany(E2bTransmission::class, 'safety_case_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(RegulatedSafetyCaseVersion::class, 'safety_case_id');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(RegulatedSafetyCaseVersion::class, 'safety_case_id')->latestOfMany('version');
    }
}
