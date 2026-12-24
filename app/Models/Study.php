<?php

namespace App\Models;

use App\Enums\StudyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use LogicException;

class Study extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'code', 'protocol_number', 'title', 'short_title',
        'phase', 'therapeutic_area', 'sponsor_name', 'status', 'ctis_number',
        'eudract_number', 'protocol_version', 'active_study_build_release_id', 'planned_start_date',
        'planned_end_date', 'settings', 'release_checklist', 'released_at',
        'released_by', 'status_before_suspension', 'lock_generation', 'suspended_at',
        'suspended_by', 'database_locked_at', 'database_locked_by', 'closed_at',
        'closed_by', 'archived_at', 'archived_by', 'study_archive_request_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => StudyStatus::class,
            'protocol_version' => 'integer',
            'planned_start_date' => 'date',
            'planned_end_date' => 'date',
            'settings' => 'array',
            'release_checklist' => 'array',
            'released_at' => 'datetime',
            'lock_generation' => 'integer',
            'suspended_at' => 'datetime',
            'database_locked_at' => 'datetime',
            'closed_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $study): void {
            if (! $study->isDirty('active_study_build_release_id')) {
                return;
            }
            if ($study->active_study_build_release_id === null) {
                throw new LogicException('An active study build cannot be cleared.');
            }
            $release = StudyBuildRelease::query()->find($study->active_study_build_release_id);
            if (! $release || $release->study_id !== $study->id || $release->status !== 'approved'
                || $release->protocol_version !== $study->protocol_version) {
                throw new LogicException('The active study build must be approved and match the study protocol version.');
            }
        });

        static::updating(function (self $study): void {
            $archiveFields = ['status', 'archived_at', 'archived_by', 'study_archive_request_id'];
            $originalStatus = (string) $study->getRawOriginal('status');
            if ($originalStatus === StudyStatus::Archived->value
                && collect($archiveFields)->contains(fn (string $field): bool => $study->isDirty($field))) {
                throw new LogicException('Archived study lifecycle evidence is immutable.');
            }

            if ($study->status !== StudyStatus::Archived) {
                if ($study->archived_at !== null || $study->archived_by !== null || $study->study_archive_request_id !== null) {
                    throw new LogicException('Archive lifecycle fields require archived status.');
                }

                return;
            }
            if (! $study->isDirty('status')) {
                return;
            }

            $archive = StudyArchiveRequest::query()->find($study->study_archive_request_id);
            if ($originalStatus !== StudyStatus::Closed->value
                || ! $archive
                || $archive->status !== 'approved'
                || $archive->study_id !== $study->id
                || $archive->tenant_id !== $study->tenant_id
                || $archive->lock_generation !== $study->lock_generation
                || $archive->approved_by !== $study->archived_by
                || $study->archived_at === null
                || $archive->approved_at === null
                || ! $archive->approved_at->equalTo($study->archived_at)) {
                throw new LogicException('Closed study requires an approved current archive request.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function sites(): HasMany
    {
        return $this->hasMany(StudySite::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(StudyMembership::class);
    }

    public function subjects(): HasMany
    {
        return $this->hasMany(Subject::class);
    }

    public function forms(): HasMany
    {
        return $this->hasMany(CrfForm::class);
    }

    public function consentDocuments(): HasMany
    {
        return $this->hasMany(ConsentDocument::class);
    }

    /**
     * Languages in which a participant of the site can give the main consent.
     *
     * @return Collection<int, string>
     */
    public function consentLanguages(StudySite $site): Collection
    {
        return $this->consentDocuments
            ->filter(fn (ConsentDocument $document): bool => $document->status === 'approved'
                && $document->consent_type === 'main_icf' && $document->coversSite($site))
            ->map(fn (ConsentDocument $document): string => $document->languageCode())
            ->unique()
            ->sortBy(fn (string $language): string => $language === 'pl' ? '' : $language)
            ->values();
    }

    public function visitTemplates(): HasMany
    {
        return $this->hasMany(VisitTemplate::class);
    }

    public function unlockRequests(): HasMany
    {
        return $this->hasMany(StudyUnlockRequest::class);
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(AuditEvent::class);
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(ClinicalIntegration::class);
    }

    public function clinicalMappings(): HasMany
    {
        return $this->hasMany(ClinicalMappingVersion::class);
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(ClinicalReconciliationItem::class);
    }

    public function retentionPolicies(): HasMany
    {
        return $this->hasMany(RecordRetentionPolicy::class);
    }

    public function legalHolds(): HasMany
    {
        return $this->hasMany(LegalHold::class);
    }

    public function archiveCheckpoints(): HasMany
    {
        return $this->hasMany(ArchiveCheckpoint::class);
    }

    public function protocolAmendments(): HasMany
    {
        return $this->hasMany(ProtocolAmendment::class);
    }

    public function protocolDeviations(): HasMany
    {
        return $this->hasMany(ProtocolDeviation::class);
    }

    public function softFreezes(): HasMany
    {
        return $this->hasMany(SoftFreeze::class);
    }

    public function accessReviewCampaigns(): HasMany
    {
        return $this->hasMany(AccessReviewCampaign::class);
    }

    public function buildReleases(): HasMany
    {
        return $this->hasMany(StudyBuildRelease::class);
    }

    public function activeBuildRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'active_study_build_release_id');
    }

    public function buildActivations(): HasMany
    {
        return $this->hasMany(StudyBuildActivation::class);
    }

    public function formExpectations(): HasMany
    {
        return $this->hasMany(CrfFormExpectation::class);
    }

    public function closeoutSnapshots(): HasMany
    {
        return $this->hasMany(StudyCloseoutSnapshot::class);
    }

    public function archiveRequests(): HasMany
    {
        return $this->hasMany(StudyArchiveRequest::class);
    }

    public function archiveRequest(): BelongsTo
    {
        return $this->belongsTo(StudyArchiveRequest::class, 'study_archive_request_id');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function terminologyReleases(): HasMany
    {
        return $this->hasMany(TerminologyRelease::class);
    }

    public function medicalCodingAssignments(): HasMany
    {
        return $this->hasMany(MedicalCodingAssignment::class);
    }
}
