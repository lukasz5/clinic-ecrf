<?php

namespace Tests\Unit;

use App\Services\Regulated\CtrRegulatoryDeadlinePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CtrRegulatoryDeadlinePolicyTest extends TestCase
{
    #[DataProvider('derivedDeadlines')]
    public function test_event_deadlines_are_deterministic_calendar_day_snapshots(string $type, int $days): void
    {
        $started = CarbonImmutable::parse('2026-07-13T12:30:00Z');
        $resolved = (new CtrRegulatoryDeadlinePolicy)->resolve($type, $started, '2030-01-01T00:00:00Z');

        $this->assertSame($started->addDays($days)->toIso8601String(), $resolved['deadline']->toIso8601String());
        $this->assertSame('derived_calendar_days', $resolved['snapshot']['deadline_mode']);
        $this->assertSame($days, $resolved['snapshot']['calendar_days']);
        $this->assertFalse($resolved['snapshot']['automatic_submission']);
    }

    public static function derivedDeadlines(): array
    {
        return [
            'serious breach' => ['serious_breach', 7],
            'urgent safety measure' => ['urgent_safety_measure', 7],
            'unexpected event' => ['unexpected_event', 15],
        ];
    }

    public function test_asr_and_dsur_fail_closed_without_sponsor_calendar_deadline(): void
    {
        $this->expectException(ValidationException::class);

        (new CtrRegulatoryDeadlinePolicy)->resolve('asr', CarbonImmutable::now('UTC'), null);
    }
}
