<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SubjectConsent extends Model
{
    protected $fillable = [
        'uuid', 'subject_id', 'study_build_release_id', 'study_build_consent_requirement_id',
        'consent_document_id', 'study_site_id', 'country_code', 'language_code', 'consent_type',
        'document_version', 'document_sha256', 'status', 'method', 'authentication_method',
        'authenticated_at', 'decision_at', 'effective_at', 'withdrawn_at',
        'supersedes_subject_consent_id', 'recorded_by', 'notes', 'decision_evidence',
        'decision_evidence_sha256',
    ];

    protected function casts(): array
    {
        return [
            'decision_at' => 'datetime',
            'effective_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'authenticated_at' => 'datetime',
            'notes' => 'encrypted',
            'decision_evidence' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $consent): void {
            if ($consent->study_build_consent_requirement_id === null) {
                return;
            }
            $subject = Subject::query()->find($consent->subject_id);
            $requirement = StudyBuildConsentRequirement::query()->find($consent->study_build_consent_requirement_id);
            $evidence = $consent->decision_evidence;
            if (! $subject || ! $requirement || $requirement->study_id !== $subject->study_id
                || $requirement->study_build_release_id !== $consent->study_build_release_id
                || $requirement->consent_document_id !== $consent->consent_document_id
                || $requirement->study_site_id !== null && $requirement->study_site_id !== $consent->study_site_id
                || $requirement->consent_type !== $consent->consent_type
                || $requirement->document_version !== $consent->document_version
                || $requirement->document_sha256 !== $consent->document_sha256
                || ! is_array($evidence)
                || ! hash_equals(
                    (string) $consent->decision_evidence_sha256,
                    hash('sha256', CanonicalJson::encode($evidence)),
                )) {
                throw new LogicException('Subject consent v2 scope or evidence is invalid.');
            }
        });
        static::updating(fn () => throw new LogicException('Consent decisions are append-only.'));
        static::deleting(fn () => throw new LogicException('Consent decisions are append-only.'));
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class, 'consent_document_id');
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(StudyBuildConsentRequirement::class, 'study_build_consent_requirement_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_subject_consent_id');
    }
}
