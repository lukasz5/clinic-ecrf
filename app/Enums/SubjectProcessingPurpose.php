<?php

namespace App\Enums;

/**
 * Closed catalog of purposes evaluated when an Article 18 restriction is active.
 *
 * New purposes are denied by design until they are added here and explicitly
 * classified. The two derogation purposes remain blocked until Clinic has a
 * dedicated evidence, approval and audit workflow for the individual use.
 */
enum SubjectProcessingPurpose: string
{
    case StorageOnly = 'storage_only';
    case PrivacyRights = 'privacy_rights';
    case ConsentManagement = 'consent_management';
    case SafetyLegalObligation = 'safety_legal_obligation';

    case ClinicalResearch = 'clinical_research';
    case DataReview = 'data_review';
    case MedicalCoding = 'medical_coding';
    case ClinicalAiAssistance = 'clinical_ai_assistance';
    case RiskBasedMonitoring = 'risk_based_monitoring';
    case IvdrLaboratory = 'ivdr_laboratory';
    case ClinicalExport = 'clinical_export';
    case OrdinaryRead = 'ordinary_read';

    case LegalClaims = 'legal_claims';
    case SubstantialPublicInterest = 'substantial_public_interest';

    public function isAllowedDuringRestriction(): bool
    {
        return in_array($this, [
            self::StorageOnly,
            self::PrivacyRights,
            self::ConsentManagement,
            self::SafetyLegalObligation,
        ], true);
    }

    public function requiresControlledDerogation(): bool
    {
        return in_array($this, [
            self::LegalClaims,
            self::SubstantialPublicInterest,
        ], true);
    }
}
