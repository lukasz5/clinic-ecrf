<?php

namespace App\Services\Regulated;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Versioned EU CTR worklist policy for the local CTIS evidence companion.
 * It creates deadlines and evidence only; it does not submit to CTIS.
 */
final class CtrRegulatoryDeadlinePolicy
{
    public const VERSION = 'eu-ctr-companion-v1';

    public const TYPES = [
        'serious_breach',
        'urgent_safety_measure',
        'unexpected_event',
        'asr',
        'dsur',
    ];

    /** @return array{deadline:CarbonImmutable,snapshot:array<string,mixed>} */
    public function resolve(string $type, CarbonImmutable $startedAt, ?string $explicitDeadline): array
    {
        [$mode, $days, $basis] = match ($type) {
            'serious_breach' => ['derived_calendar_days', 7, 'sponsor_awareness'],
            'urgent_safety_measure' => ['derived_calendar_days', 7, 'measure_taken'],
            'unexpected_event' => ['derived_calendar_days', 15, 'sponsor_awareness'],
            'asr', 'dsur' => ['explicit_sponsor_calendar', null, 'approved_safety_reporting_calendar'],
            default => throw ValidationException::withMessages(['notification_type' => 'Nieobsługiwany typ obowiązku CTR.']),
        };

        if ($days !== null) {
            $deadline = $startedAt->addDays($days);
        } else {
            if ($explicitDeadline === null || trim($explicitDeadline) === '') {
                throw ValidationException::withMessages([
                    'deadline_at' => 'ASR/DSUR wymaga terminu z zatwierdzonego kalendarza sponsora.',
                ]);
            }
            $deadline = CarbonImmutable::parse($explicitDeadline)->utc();
        }

        if ($deadline->lte($startedAt)) {
            throw ValidationException::withMessages(['deadline_at' => 'Termin musi przypadać po rozpoczęciu zegara.']);
        }

        return [
            'deadline' => $deadline,
            'snapshot' => [
                'version' => self::VERSION,
                'jurisdiction' => 'EU_CTR_536_2014',
                'channel' => 'CTIS_manual_companion',
                'notification_type' => $type,
                'clock_basis' => $basis,
                'deadline_mode' => $mode,
                'calendar_days' => $days,
                'clock_started_at' => $startedAt->toIso8601String(),
                'deadline_at' => $deadline->toIso8601String(),
                'automatic_submission' => false,
            ],
        ];
    }
}
