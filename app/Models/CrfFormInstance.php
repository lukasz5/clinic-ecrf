<?php

namespace App\Models;

use App\Enums\FormStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class CrfFormInstance extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'subject_visit_id', 'crf_form_id', 'status', 'source', 'revision',
        'signature_generation',
        'data', 'data_sha256', 'validation_errors', 'last_changed_by', 'started_at',
        'completed_at', 'signed_at', 'locked_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => FormStatus::class,
            'revision' => 'integer',
            'signature_generation' => 'integer',
            'data' => 'encrypted:array',
            'validation_errors' => 'array',
            'started_at' => 'datetime', 'completed_at' => 'datetime',
            'signed_at' => 'datetime', 'locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $instance) => self::assertBuildBinding($instance));
        static::updating(function (self $instance): void {
            if ($instance->isDirty('study_build_release_id')) {
                throw new LogicException('CRF instance study build binding is immutable.');
            }
            self::assertBuildBinding($instance);
        });
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(SubjectVisit::class, 'subject_visit_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(CrfForm::class, 'crf_form_id');
    }

    public function studyBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class);
    }

    public function repeatingGroupRows(): HasMany
    {
        return $this->hasMany(CrfRepeatingGroupRow::class);
    }

    public function ruleExecutions(): HasMany
    {
        return $this->hasMany(CrfRuleExecution::class);
    }

    public function expectation(): HasOne
    {
        return $this->hasOne(CrfFormExpectation::class);
    }

    public function queries(): HasMany
    {
        return $this->hasMany(DataQuery::class);
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(CrfSignature::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(DataReviewMark::class);
    }

    public function unlockRequests(): HasMany
    {
        return $this->hasMany(CrfUnlockRequest::class);
    }

    public function softFreezes(): HasMany
    {
        return $this->hasMany(SoftFreeze::class);
    }

    private static function assertBuildBinding(self $instance): void
    {
        $visit = SubjectVisit::query()->with('template')->find($instance->subject_visit_id);
        if (! $visit || $visit->study_id !== $instance->study_id
            || $visit->study_build_release_id !== $instance->study_build_release_id) {
            throw new LogicException('CRF instance and visit build bindings must match.');
        }
        if ($instance->study_build_release_id === null) {
            return;
        }
        $release = StudyBuildRelease::query()->find($instance->study_build_release_id);
        $form = CrfForm::query()->find($instance->crf_form_id);
        if (! $release || ! $form || $release->study_id !== $instance->study_id
            || $form->study_id !== $instance->study_id
            || ! in_array($release->status, ['approved', 'superseded'], true)) {
            throw new LogicException('CRF instance study build scope mismatch.');
        }
        $formIncluded = collect($release->manifest['forms'] ?? [])->contains(
            fn ($item): bool => is_array($item)
                && ($item['uuid'] ?? null) === $form->uuid
                && (int) ($item['version'] ?? 0) === $form->version
                && ($item['schema_sha256'] ?? null) === $form->schema_sha256,
        );
        if (! $formIncluded) {
            throw new LogicException('CRF form is not part of the bound study build.');
        }
        if ($visit->visit_template_id !== null) {
            $visitIncluded = $visit->template && collect($release->manifest['visits'] ?? [])->contains(
                fn ($item): bool => is_array($item)
                    && ($item['uuid'] ?? null) === $visit->template->uuid
                    && collect($item['forms'] ?? [])->contains(
                        fn ($assigned): bool => is_array($assigned)
                            && ($assigned['uuid'] ?? null) === $form->uuid
                            && (int) ($assigned['version'] ?? 0) === $form->version,
                    ),
            );
            if (! $visitIncluded) {
                throw new LogicException('CRF form is not assigned to the bound visit in the study build.');
            }
        }
    }
}
