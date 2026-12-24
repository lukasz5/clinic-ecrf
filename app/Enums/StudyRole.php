<?php

namespace App\Enums;

enum StudyRole: string
{
    case SponsorAdmin = 'sponsor_admin';
    case DataManager = 'data_manager';
    case Monitor = 'monitor';
    case Investigator = 'investigator';
    case StudyCoordinator = 'study_coordinator';
    case MedicalCoder = 'medical_coder';
    case SafetyOfficer = 'safety_officer';
    case Auditor = 'auditor';
    case ReadOnly = 'read_only';

    public function abilities(): array
    {
        return match ($this) {
            self::SponsorAdmin => [
                'study.read', 'study.manage', 'subject.read', 'form.read', 'form.manage',
                'data.read', 'data.lock', 'query.manage', 'audit.read', 'audit.payload.read', 'export.manage',
            ],
            self::DataManager => [
                'study.read', 'study.manage', 'subject.read', 'subject.manage',
                'form.read', 'form.manage', 'data.read', 'data.capture', 'data.lock',
                'query.manage', 'query.respond', 'audit.read', 'audit.payload.read', 'export.manage',
            ],
            self::Monitor => [
                'study.read', 'subject.read', 'form.read', 'data.read',
                'query.manage', 'monitoring.verify', 'audit.read', 'audit.payload.read',
            ],
            self::Investigator => [
                'study.read', 'subject.read', 'subject.manage', 'subject.enroll',
                'form.read', 'data.read', 'data.capture', 'data.sign',
                'query.respond', 'safety.manage', 'consent.manage',
            ],
            self::StudyCoordinator => [
                'study.read', 'subject.read', 'subject.manage', 'subject.enroll',
                'form.read', 'data.read', 'data.capture', 'query.respond',
                'safety.manage', 'consent.manage',
            ],
            self::MedicalCoder => ['study.read', 'subject.read', 'data.read', 'coding.manage'],
            self::SafetyOfficer => ['study.read', 'subject.read', 'data.read', 'safety.manage', 'audit.read', 'audit.payload.read'],
            self::Auditor => ['study.read', 'subject.read', 'form.read', 'data.read', 'audit.read', 'audit.payload.read'],
            self::ReadOnly => ['study.read', 'subject.read', 'form.read', 'data.read'],
        };
    }

    public function allows(string $ability): bool
    {
        $abilities = $this->abilities();

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }
}
