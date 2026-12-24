<?php

namespace Tests\Unit;

use App\Services\Regulated\SusarDeadlinePolicy;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SusarDeadlinePolicyTest extends TestCase
{
    #[DataProvider('susarDeadlines')]
    public function test_it_derives_eu_ctr_calendar_deadlines(array $criteria, int $initialDays, ?int $additionalDays): void
    {
        $startedAt = CarbonImmutable::parse('2026-07-01T12:00:00+00:00');
        $resolved = (new SusarDeadlinePolicy)->resolve($startedAt, true, $criteria);

        self::assertSame($startedAt->addDays($initialDays)->toIso8601String(), $resolved['initial_due_at']?->toIso8601String());
        self::assertSame(
            $additionalDays === null ? null : $startedAt->addDays($initialDays + $additionalDays)->toIso8601String(),
            $resolved['follow_up_due_at']?->toIso8601String(),
        );
        self::assertSame(SusarDeadlinePolicy::VERSION, $resolved['policy']['version']);
    }

    public static function susarDeadlines(): array
    {
        return [
            'fatal initial within 7 days and follow-up within 8 more' => [['death'], 7, 8],
            'life threatening initial within 7 days and follow-up within 8 more' => [['life_threatening'], 7, 8],
            'other SUSAR within 15 days' => [['hospitalization'], 15, null],
        ];
    }

    public function test_non_susar_has_no_submission_clock(): void
    {
        $resolved = (new SusarDeadlinePolicy)->resolve(
            CarbonImmutable::parse('2026-07-01T12:00:00+00:00'),
            false,
            ['life_threatening'],
        );

        self::assertNull($resolved['initial_due_at']);
        self::assertNull($resolved['follow_up_due_at']);
        self::assertSame('not_susar', $resolved['policy']['decision']);
    }
}
