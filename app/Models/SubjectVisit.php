<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SubjectVisit extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'subject_id', 'visit_template_id', 'code', 'name', 'sequence',
        'visit_type', 'occurrence_number', 'schedule_source', 'materialization_key',
        'schedule_definition_sha256', 'status', 'status_reason', 'window_opens_at', 'target_date',
        'actual_date', 'window_closes_at', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'window_opens_at' => 'date', 'target_date' => 'date', 'actual_date' => 'date', 'window_closes_at' => 'date',
            'occurrence_number' => 'integer',
            'started_at' => 'datetime', 'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $visit) => self::assertBuildBinding($visit));
        static::updating(function (self $visit): void {
            if ($visit->isDirty('study_build_release_id')) {
                throw new LogicException('Visit study build binding is immutable.');
            }
            self::assertBuildBinding($visit);
        });
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(VisitTemplate::class, 'visit_template_id');
    }

    public function studyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class);
    }

    public function formInstances(): HasMany
    {
        return $this->hasMany(CrfFormInstance::class);
    }

    public function formExpectations(): HasMany
    {
        return $this->hasMany(CrfFormExpectation::class);
    }

    private static function assertBuildBinding(self $visit): void
    {
        $study = Study::query()->find($visit->study_id);
        if ($study?->active_study_build_release_id !== null
            && $visit->study_build_release_id !== $study->active_study_build_release_id
            && ! $visit->exists) {
            throw new LogicException('A new visit must use the active study build.');
        }
        if ($study?->active_study_build_release_id !== null && $visit->study_build_release_id === null) {
            throw new LogicException('A visit requires a study build binding.');
        }
        if ($visit->study_build_release_id !== null) {
            $release = StudyBuildRelease::query()->find($visit->study_build_release_id);
            if (! $release || $release->study_id !== $visit->study_id
                || ! in_array($release->status, ['approved', 'superseded'], true)) {
                throw new LogicException('Visit study build scope mismatch.');
            }
        }
    }
}
