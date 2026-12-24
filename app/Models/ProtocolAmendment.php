<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ProtocolAmendment extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'base_study_build_release_id', 'target_study_build_release_id',
        'sequence', 'from_version', 'to_version', 'title', 'summary',
        'base_snapshot', 'proposed_snapshot', 'diff', 'impact_analysis', 'risk_level',
        'requires_reconsent', 'reconsent_due_days', 'consent_document_id', 'status',
        'created_by', 'test_approved_by', 'tested_at', 'uat_approved_by',
        'uat_approved_at', 'production_approved_by', 'production_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'from_version' => 'integer',
            'to_version' => 'integer',
            'base_snapshot' => 'encrypted:array',
            'proposed_snapshot' => 'encrypted:array',
            'diff' => 'encrypted:array',
            'impact_analysis' => 'encrypted:array',
            'requires_reconsent' => 'boolean',
            'reconsent_due_days' => 'integer',
            'tested_at' => 'datetime',
            'uat_approved_at' => 'datetime',
            'production_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $amendment) => self::assertBuildBindings($amendment));
        static::updating(function (self $amendment): void {
            if ($amendment->getOriginal('status') === 'production') {
                throw new LogicException('Production protocol amendments are immutable.');
            }
            if (($amendment->getOriginal('base_study_build_release_id') !== null
                    && $amendment->isDirty('base_study_build_release_id'))
                || ($amendment->getOriginal('target_study_build_release_id') !== null
                    && $amendment->isDirty('target_study_build_release_id'))) {
                throw new LogicException('Protocol amendment build bindings are immutable once assigned.');
            }
            self::assertBuildBindings($amendment);
        });
        static::deleting(fn (self $amendment) => $amendment->status === 'production'
            ? throw new LogicException('Production protocol amendments cannot be deleted.')
            : null);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function consentDocument(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class);
    }

    public function baseStudyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'base_study_build_release_id');
    }

    public function targetStudyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'target_study_build_release_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function testApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'test_approved_by');
    }

    public function uatApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uat_approved_by');
    }

    public function productionApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'production_approved_by');
    }

    public function reconsentTasks(): HasMany
    {
        return $this->hasMany(ReconsentTask::class);
    }

    private static function assertBuildBindings(self $amendment): void
    {
        if ($amendment->base_study_build_release_id !== null) {
            $base = StudyBuildRelease::query()->find($amendment->base_study_build_release_id);
            if (! $base || $base->study_id !== $amendment->study_id
                || $base->protocol_version !== $amendment->from_version
                || ! in_array($base->status, ['approved', 'superseded'], true)) {
                throw new LogicException('Protocol amendment base build mismatch.');
            }
        }
        if ($amendment->target_study_build_release_id !== null) {
            $target = StudyBuildRelease::query()->find($amendment->target_study_build_release_id);
            if (! $target || $target->study_id !== $amendment->study_id
                || $target->protocol_version !== $amendment->to_version
                || $target->protocol_amendment_id !== $amendment->id
                || ! in_array($target->status, ['draft', 'approved'], true)) {
                throw new LogicException('Protocol amendment target build mismatch.');
            }
        }
    }
}
