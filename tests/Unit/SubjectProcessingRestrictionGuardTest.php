<?php

namespace Tests\Unit;

use App\Enums\SubjectProcessingPurpose;
use App\Models\Subject;
use App\Services\Clinical\OperationalGate;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SubjectProcessingRestrictionGuardTest extends TestCase
{
    #[Test]
    public function purpose_catalog_is_closed_and_classifies_only_the_four_unconditional_article_18_paths(): void
    {
        $this->assertSame([
            'storage_only',
            'privacy_rights',
            'consent_management',
            'safety_legal_obligation',
            'clinical_research',
            'data_review',
            'medical_coding',
            'clinical_ai_assistance',
            'risk_based_monitoring',
            'ivdr_laboratory',
            'clinical_export',
            'ordinary_read',
            'legal_claims',
            'substantial_public_interest',
        ], array_column(SubjectProcessingPurpose::cases(), 'value'));

        $allowed = array_values(array_map(
            fn (SubjectProcessingPurpose $purpose): string => $purpose->value,
            array_filter(
                SubjectProcessingPurpose::cases(),
                fn (SubjectProcessingPurpose $purpose): bool => $purpose->isAllowedDuringRestriction(),
            ),
        ));
        $this->assertSame([
            'storage_only',
            'privacy_rights',
            'consent_management',
            'safety_legal_obligation',
        ], $allowed);
    }

    #[Test]
    public function active_restriction_defaults_to_deny_but_keeps_rights_consent_storage_and_mandatory_safety_available(): void
    {
        $guard = app(PrivacyProcessingGuard::class);

        foreach ([
            SubjectProcessingPurpose::StorageOnly,
            SubjectProcessingPurpose::PrivacyRights,
            SubjectProcessingPurpose::ConsentManagement,
            SubjectProcessingPurpose::SafetyLegalObligation,
        ] as $purpose) {
            $guard->assertSubjectProcessingAllowed($this->subjectWithRestriction(true), $purpose);
        }

        foreach ([
            SubjectProcessingPurpose::ClinicalResearch,
            SubjectProcessingPurpose::DataReview,
            SubjectProcessingPurpose::MedicalCoding,
            SubjectProcessingPurpose::ClinicalAiAssistance,
            SubjectProcessingPurpose::RiskBasedMonitoring,
            SubjectProcessingPurpose::IvdrLaboratory,
            SubjectProcessingPurpose::ClinicalExport,
            SubjectProcessingPurpose::OrdinaryRead,
        ] as $purpose) {
            try {
                $guard->assertSubjectProcessingAllowed($this->subjectWithRestriction(true), $purpose);
                $this->fail("Purpose {$purpose->value} must be denied during an active restriction.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('privacy_restriction', $exception->errors());
                $this->assertStringContainsString($purpose->value, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function legal_claims_and_public_interest_are_blocked_without_a_controlled_derogation_record(): void
    {
        $guard = app(PrivacyProcessingGuard::class);

        foreach ([
            SubjectProcessingPurpose::LegalClaims,
            SubjectProcessingPurpose::SubstantialPublicInterest,
        ] as $purpose) {
            try {
                $guard->assertSubjectProcessingAllowed($this->subjectWithRestriction(false), $purpose);
                $this->fail("Purpose {$purpose->value} must require a controlled derogation workflow.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('privacy_restriction', $exception->errors());
                $this->assertStringContainsString('supporting evidence', $exception->getMessage());
                $this->assertStringContainsString('immutable audit trail', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function operational_review_uses_the_central_guard_before_reading_clinical_state(): void
    {
        try {
            app(OperationalGate::class)->assertReviewAllowed($this->subjectWithRestriction(true));
            $this->fail('Operational review must be denied for a restricted participant.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('privacy_restriction', $exception->errors());
            $this->assertArrayNotHasKey('operational_state', $exception->errors());
            $this->assertStringContainsString('data_review', $exception->getMessage());
        }
    }

    private function subjectWithRestriction(bool $active): Subject
    {
        /** @var Subject&MockInterface $subject */
        $subject = Mockery::mock(Subject::class)->makePartial();
        $subject->shouldReceive('hasActiveProcessingRestriction')->andReturn($active);

        return $subject;
    }
}
