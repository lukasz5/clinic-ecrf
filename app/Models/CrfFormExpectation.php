<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class CrfFormExpectation extends Model
{
    public const STATUSES = ['expected', 'not_due', 'due', 'overdue', 'missed', 'not_applicable'];

    /** Final states that explain, with a reason, why a form will not be filled in. */
    public const ABSENCE_STATUSES = ['missed', 'not_applicable'];

    protected $fillable = [
        'uuid', 'study_id', 'subject_id', 'subject_visit_id', 'study_build_release_id',
        'crf_form_id', 'crf_form_instance_id', 'expectation_key', 'required', 'status',
        'window_opens_at', 'target_date', 'window_closes_at', 'reason_code', 'reason_text',
        'status_changed_by', 'status_changed_at', 'fulfilled_at', 'definition_sha256',
    ];

    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'window_opens_at' => 'date',
            'target_date' => 'date',
            'window_closes_at' => 'date',
            'status_changed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $expectation): void {
            self::assertState($expectation);
            self::assertScope($expectation);
        });
        static::updating(function (self $expectation): void {
            if ($expectation->isDirty([
                'uuid', 'study_id', 'subject_id', 'subject_visit_id', 'study_build_release_id',
                'crf_form_id', 'expectation_key', 'required', 'definition_sha256', 'created_at',
            ])) {
                throw new LogicException('CRF expectation identity and definition are immutable.');
            }
            if (in_array($expectation->getOriginal('status'), ['missed', 'not_applicable'], true)
                && $expectation->isDirty('status')) {
                throw new LogicException('Terminal CRF expectation status is immutable.');
            }
            if ($expectation->getOriginal('fulfilled_at') !== null
                && $expectation->isDirty(['status', 'fulfilled_at'])) {
                throw new LogicException('Fulfilled CRF expectations are immutable.');
            }
            if ($expectation->getOriginal('crf_form_instance_id') !== null
                && $expectation->isDirty('crf_form_instance_id')) {
                throw new LogicException('CRF expectation instance binding is immutable.');
            }
            self::assertState($expectation);
            self::assertScope($expectation);
        });
        static::deleting(fn () => throw new LogicException('CRF form expectations cannot be deleted.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(SubjectVisit::class, 'subject_visit_id');
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(CrfForm::class, 'crf_form_id');
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CrfFormExpectationEvent::class);
    }

    public function isSatisfied(): bool
    {
        return $this->fulfilled_at !== null || $this->status === 'not_applicable';
    }

    public function documentsAbsence(): bool
    {
        return $this->fulfilled_at === null
            && in_array($this->status, self::ABSENCE_STATUSES, true)
            && trim((string) $this->reason_text) !== '';
    }

    private static function assertState(self $expectation): void
    {
        if (! in_array($expectation->status, self::STATUSES, true)
            || ! preg_match('/^[0-9a-f]{64}$/', (string) $expectation->definition_sha256)) {
            throw new LogicException('Invalid CRF expectation state or definition hash.');
        }
        if (in_array($expectation->status, ['missed', 'not_applicable'], true)
            && (trim((string) $expectation->reason_code) === '' || trim((string) $expectation->reason_text) === '')) {
            throw new LogicException('Missed and not-applicable expectations require a controlled reason.');
        }
    }

    private static function assertScope(self $expectation): void
    {
        $visit = SubjectVisit::query()->find($expectation->subject_visit_id);
        if (! $visit || $visit->study_id !== $expectation->study_id
            || $visit->subject_id !== $expectation->subject_id
            || $visit->study_build_release_id !== $expectation->study_build_release_id) {
            throw new LogicException('CRF expectation visit/build scope mismatch.');
        }
        if ($expectation->crf_form_instance_id !== null) {
            $instance = CrfFormInstance::query()->find($expectation->crf_form_instance_id);
            if (! $instance || $instance->study_id !== $expectation->study_id
                || $instance->subject_visit_id !== $expectation->subject_visit_id
                || $instance->study_build_release_id !== $expectation->study_build_release_id
                || $instance->crf_form_id !== $expectation->crf_form_id) {
                throw new LogicException('CRF expectation instance scope mismatch.');
            }
        }
    }
}
