<?php

namespace App\Services\Regulated;

/**
 * Conservative internal escalation clocks. They are operational safeguards,
 * not a substitute for the sponsor's validated safety-management plan or an
 * authority-specific reporting assessment.
 */
final class RegulatedDeadlinePolicy
{
    public const VERSION = 'conservative-operational-v1';

    public function safetyInitialHours(string $classification, bool $serious, string $expectedness): int
    {
        if ($serious || in_array($classification, ['sae', 'aesi'], true) || $expectedness === 'unexpected') {
            return 24;
        }

        return 72;
    }

    public function safetyFollowUpHours(string $classification): int
    {
        return in_array($classification, ['sae', 'aesi'], true) ? 48 : 72;
    }

    public function mdrVigilanceHours(string $reportability, string $type, bool $serious, string $severity): ?int
    {
        if ($reportability !== 'reportable') {
            return null;
        }

        if ($serious || $severity === 'fatal' || $type === 'serious_adverse_device_effect') {
            return 24;
        }

        return 72;
    }
}
