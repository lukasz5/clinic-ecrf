<?php

namespace App\Services\Clinical;

use App\Enums\SiteStatus;
use App\Enums\StudyStatus;
use App\Enums\SubjectProcessingPurpose;
use App\Enums\SubjectStatus;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Validation\ValidationException;

class OperationalGate
{
    public function __construct(
        private readonly SoftFreezeService $softFreezes,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly ActiveConsentGate $consents,
        private readonly PrivacyProcessingGuard $privacy,
    ) {}

    public function assertScreeningAllowed(Study $study, StudySite $site): void
    {
        $this->privacy->assertStudyCaptureAllowed($study);
        $this->assertReleasedStudyAndActiveSite($study, $site, 'Screening');
        $this->softFreezes->assertStudyWritable($study);
    }

    public function assertEnrollmentAllowed(Subject $subject): void
    {
        $this->privacy->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::ClinicalResearch);
        $subject->loadMissing(['study', 'site']);
        $this->assertReleasedStudyAndActiveSite($subject->study, $subject->site, 'Włączenie uczestnika');
        $this->softFreezes->assertSubjectWritable($subject);
        if ($this->studyBuilds->required() && $subject->study->active_study_build_release_id !== null) {
            $this->consents->assertActive($subject, 'main_icf', $this->language($subject));
        }
    }

    public function assertCaptureAllowed(Subject $subject): void
    {
        $this->privacy->assertCaptureAllowed($subject);
        $subject->loadMissing(['study', 'site']);
        $this->assertReleasedStudyAndActiveSite($subject->study, $subject->site, 'Zbieranie danych');
        $this->softFreezes->assertSubjectWritable($subject);
        if ($this->studyBuilds->required() && $subject->study->active_study_build_release_id !== null) {
            $this->consents->assertActive($subject, 'main_icf', $this->language($subject));
        }
        if ($subject->hasBlockingReconsent()) {
            $this->deny('Zbieranie danych jest wstrzymane do czasu udokumentowania wymaganej ponownej zgody.');
        }
    }

    /**
     * Closing the record of a participant: explaining visits and forms that
     * will not take place and approving data already collected. Withdrawal of
     * consent ends data collection, not the duty to finish what exists.
     */
    public function assertRecordClosureAllowed(Subject $subject): void
    {
        if ($subject->status === SubjectStatus::Withdrawn) {
            $this->assertReviewAllowed($subject);
            $this->softFreezes->assertSubjectWritable($subject);

            return;
        }
        $this->assertCaptureAllowed($subject);
    }

    /**
     * Review may continue during a temporary study/site suspension, but never
     * before release or after database lock/closure/archive.
     */
    public function assertReviewAllowed(Subject $subject): void
    {
        $this->privacy->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::DataReview);
        $subject->loadMissing(['study', 'site']);
        $study = $subject->study;
        $site = $subject->site;

        $studyAllowed = $study->released_at !== null
            && in_array($study->status, [StudyStatus::Recruiting, StudyStatus::Active, StudyStatus::Suspended], true);
        $siteAllowed = $site->activated_at !== null
            && in_array($site->status, [SiteStatus::Active, SiteStatus::Suspended], true);

        if (! $studyAllowed || ! $siteAllowed) {
            $this->deny('Przegląd danych jest zablokowany przez stan badania lub ośrodka.');
        }
        $this->studyBuilds->assertActive($study);
    }

    /**
     * Safety follow-up remains possible after suspension, database lock and
     * study closure. It is blocked only before controlled release/activation
     * and after archival, where the record is intentionally read-only.
     */
    public function assertSafetyAllowed(Subject $subject): void
    {
        $this->privacy->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::SafetyLegalObligation);
        $subject->loadMissing(['study', 'site']);
        $study = $subject->study;
        $this->privacy->assertStudyPurposeAllowed(
            $study,
            (string) config('clinic.privacy.safety_purpose_code', 'safety_legal_obligation'),
            (string) config('clinic.privacy.safety_record_class', 'safety_data'),
        );

        if ($study->released_at === null
            || $subject->site->activated_at === null
            || in_array($study->status, [StudyStatus::Draft, StudyStatus::Startup, StudyStatus::Archived], true)) {
            $this->deny('Rejestracja zdarzenia bezpieczeństwa wymaga uruchomionego badania i aktywowanego ośrodka.');
        }
    }

    /** Consent withdrawal and re-consent remain recordable after suspension or lock. */
    public function assertConsentAllowed(Subject $subject): void
    {
        $this->privacy->assertSubjectProcessingAllowed($subject, SubjectProcessingPurpose::ConsentManagement);
        $subject->loadMissing(['study', 'site']);
        if ($subject->study->released_at === null
            || $subject->site->activated_at === null
            || in_array($subject->study->status, [StudyStatus::Draft, StudyStatus::Startup, StudyStatus::Archived], true)) {
            $this->deny('Zapis decyzji zgody wymaga uruchomionego badania i aktywowanego ośrodka.');
        }
    }

    private function assertReleasedStudyAndActiveSite(Study $study, StudySite $site, string $operation): void
    {
        $studyAllowed = $study->released_at !== null
            && in_array($study->status, [StudyStatus::Recruiting, StudyStatus::Active], true);
        $siteAllowed = $site->activated_at !== null && $site->status === SiteStatus::Active;

        if (! $studyAllowed || ! $siteAllowed) {
            $this->deny($operation.' wymaga uruchomionego badania w rekrutacji lub w toku oraz aktywnego ośrodka.');
        }
        $this->studyBuilds->assertActive($study);
    }

    private function deny(string $message): never
    {
        throw ValidationException::withMessages(['operational_state' => $message]);
    }

    private function language(Subject $subject): string
    {
        return $subject->consentLanguage();
    }
}
