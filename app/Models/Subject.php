<?php

namespace App\Models;

use App\Enums\SubjectStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subject extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'subject_key', 'screening_number',
        'randomization_number', 'status', 'identity_vault_reference',
        'year_month_of_birth', 'sex_at_birth', 'screened_at', 'enrolled_at',
        'withdrawn_at', 'attributes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubjectStatus::class,
            'identity_vault_reference' => 'encrypted',
            'year_month_of_birth' => 'date:Y-m',
            'screened_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'attributes' => 'encrypted:array',
        ];
    }

    /** Language of the consent document that applies to this participant. */
    public function consentLanguage(): string
    {
        $attributes = $this->getAttribute('attributes');

        return strtolower((string) ((is_array($attributes) ? $attributes : [])['consent_language'] ?? 'pl'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(SubjectConsent::class);
    }

    public function eligibilityAssessments(): HasMany
    {
        return $this->hasMany(EligibilityAssessment::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(SubjectVisit::class)->orderBy('sequence');
    }

    public function formExpectations(): HasMany
    {
        return $this->hasMany(CrfFormExpectation::class);
    }

    public function safetyEvents(): HasMany
    {
        return $this->hasMany(SafetyEvent::class);
    }

    public function reconsentTasks(): HasMany
    {
        return $this->hasMany(ReconsentTask::class);
    }

    public function protocolDeviations(): HasMany
    {
        return $this->hasMany(ProtocolDeviation::class);
    }

    public function softFreezes(): HasMany
    {
        return $this->hasMany(SoftFreeze::class);
    }

    public function legalHolds(): HasMany
    {
        return $this->hasMany(LegalHold::class);
    }

    public function participantEvidence(): HasMany
    {
        return $this->hasMany(ParticipantEvidenceEnvelope::class);
    }

    public function processingRestrictions(): HasMany
    {
        return $this->hasMany(SubjectProcessingRestriction::class);
    }

    public function hasActiveProcessingRestriction(): bool
    {
        return $this->processingRestrictions()->where('status', 'active')->exists();
    }

    public function hasActiveMainConsent(): bool
    {
        $latest = $this->consents()
            ->where('consent_type', 'main_icf')
            ->orderByDesc('decision_at')
            ->orderByDesc('id')
            ->first();

        return $latest?->status === 'given'
            && $latest->withdrawn_at === null
            && $latest->effective_at?->lte(now());
    }

    public function allowsClinicalDataCollection(): bool
    {
        return in_array($this->status, [SubjectStatus::Enrolled, SubjectStatus::Active, SubjectStatus::Randomized], true)
            && $this->hasActiveMainConsent()
            && ! $this->hasBlockingReconsent();
    }

    /**
     * New data end with participation, but a form unlocked by a second person
     * may still be corrected as long as the participant's consent stands.
     */
    public function allowsCorrectionOf(CrfFormInstance $instance): bool
    {
        return $this->status === SubjectStatus::Completed
            && $instance->revision > 0
            && $instance->unlockRequests()->where('status', 'approved')->exists()
            && $this->hasActiveMainConsent()
            && ! $this->hasBlockingReconsent();
    }

    public function hasBlockingReconsent(): bool
    {
        return $this->reconsentTasks()
            ->whereIn('status', ['pending', 'overdue', 'declined'])
            ->exists();
    }
}
