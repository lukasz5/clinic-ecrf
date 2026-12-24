<?php

namespace App\Services\Privacy;

use App\Enums\SubjectProcessingPurpose;
use App\Models\Study;
use App\Models\Subject;
use App\Models\SubjectProcessingRestriction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class PrivacyProcessingGuard
{
    public function __construct(private readonly PrivacyPolicyService $policies) {}

    public function assertCaptureAllowed(Subject $subject): void
    {
        $this->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::ClinicalResearch);

        $subject->loadMissing('study');
        $this->assertStudyPurposeAllowed(
            $subject->study,
            (string) config('clinic.privacy.capture_purpose_code', 'clinical_research'),
            (string) config('clinic.privacy.capture_record_class', 'clinical_source_data'),
        );
    }

    public function assertStudyCaptureAllowed(Study $study): void
    {
        $this->assertStudyPurposeAllowed(
            $study,
            (string) config('clinic.privacy.capture_purpose_code', 'clinical_research'),
            (string) config('clinic.privacy.capture_record_class', 'clinical_source_data'),
        );
    }

    public function assertStudyPurposeAllowed(
        Study $study,
        string $purpose,
        string $recordClass,
        ?string $recipient = null,
        ?string $transfer = null,
    ): void {
        if (! (bool) config('clinic.privacy.enforce_policy', false)) {
            return;
        }
        $policy = $this->policies->activeFor($study);
        if (! $policy) {
            throw ValidationException::withMessages([
                'privacy_policy' => 'Processing is fail-closed until an effective approved privacy policy exists.',
            ]);
        }
        $this->policies->assertAllows($policy, $purpose, $recordClass, $recipient, $transfer);
    }

    public function assertSubjectProcessingAllowed(
        Subject $subject,
        SubjectProcessingPurpose $purpose,
    ): void {
        if ($purpose->requiresControlledDerogation()) {
            $this->denyRestrictedPurpose($purpose);
        }

        if (! $subject->hasActiveProcessingRestriction() || $purpose->isAllowedDuringRestriction()) {
            return;
        }

        $this->denyRestrictedPurpose($purpose);
    }

    /**
     * Fail closed for operations that cannot prove a narrower subject scope.
     */
    public function assertStudySubjectProcessingAllowed(
        Study $study,
        SubjectProcessingPurpose $purpose,
    ): void {
        if ($purpose->isAllowedDuringRestriction()) {
            return;
        }

        if ($purpose->requiresControlledDerogation()) {
            $this->denyRestrictedPurpose($purpose);
        }

        if (SubjectProcessingRestriction::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->exists()) {
            $this->denyRestrictedPurpose($purpose, true);
        }
    }

    /**
     * Exclude restricted participants from a subject query used for a permitted
     * study operation. Derogations cannot use filtering as an implicit bypass.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeSubjectsForPurpose(
        Builder $query,
        SubjectProcessingPurpose $purpose,
    ): Builder {
        if ($purpose->requiresControlledDerogation()) {
            $this->denyRestrictedPurpose($purpose);
        }

        if ($purpose->isAllowedDuringRestriction()) {
            return $query;
        }

        return $query->whereDoesntHave(
            'processingRestrictions',
            fn (Builder $restriction): Builder => $restriction->where('status', 'active'),
        );
    }

    private function denyRestrictedPurpose(SubjectProcessingPurpose $purpose, bool $studyWide = false): never
    {
        if ($purpose->requiresControlledDerogation()) {
            throw ValidationException::withMessages([
                'privacy_restriction' => sprintf(
                    'Purpose "%s" requires an exact justification, supporting evidence, independent authorization and immutable audit trail. No controlled derogation workflow is active, so processing is blocked.',
                    $purpose->value,
                ),
            ]);
        }

        throw ValidationException::withMessages([
            'privacy_restriction' => sprintf(
                'Purpose "%s" is blocked by an active processing restriction%s. Storage, privacy-rights handling, consent management and mandatory safety duties remain available.',
                $purpose->value,
                $studyWide ? ' within the requested study scope' : '',
            ),
        ]);
    }
}
