<?php

namespace App\Services\Regulated;

use Carbon\CarbonImmutable;

final class SusarDeadlinePolicy
{
    public const VERSION = 'eu-ctr-susar-calendar-v1';

    /** @return array{fatal_or_life_threatening:bool,initial_due_at:?CarbonImmutable,follow_up_due_at:?CarbonImmutable,policy:array<string,mixed>} */
    public function resolve(CarbonImmutable $awarenessAt, bool $isSusar, array $seriousnessCriteria): array
    {
        $fatal = in_array('death', $seriousnessCriteria, true)
            || in_array('life_threatening', $seriousnessCriteria, true);

        if (! $isSusar) {
            return [
                'fatal_or_life_threatening' => $fatal,
                'initial_due_at' => null,
                'follow_up_due_at' => null,
                'policy' => [
                    'version' => self::VERSION,
                    'decision' => 'not_susar',
                    'clock_basis' => 'sponsor_awareness',
                    'clock_started_at' => $awarenessAt->toIso8601String(),
                ],
            ];
        }

        $initialDays = $fatal ? 7 : 15;
        $initialDueAt = $awarenessAt->addDays($initialDays);
        $followUpDueAt = $fatal ? $initialDueAt->addDays(8) : null;

        return [
            'fatal_or_life_threatening' => $fatal,
            'initial_due_at' => $initialDueAt,
            'follow_up_due_at' => $followUpDueAt,
            'policy' => [
                'version' => self::VERSION,
                'decision' => 'susar',
                'clock_basis' => 'sponsor_awareness',
                'clock_started_at' => $awarenessAt->toIso8601String(),
                'fatal_or_life_threatening' => $fatal,
                'initial_calendar_days' => $initialDays,
                'additional_follow_up_calendar_days' => $fatal ? 8 : null,
                'initial_due_at' => $initialDueAt->toIso8601String(),
                'follow_up_due_at' => $followUpDueAt?->toIso8601String(),
            ],
        ];
    }
}
