<?php

namespace Tests\Unit;

use App\Services\Marketing\BlogStateMap;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class BlogStateMapTest extends TestCase
{
    public function test_every_minute_around_a_change_selects_the_right_state(): void
    {
        $starts = ['2026-12-28T07:00', '2026-12-31T07:00', '2027-01-03T07:00', '2027-10-20T22:59', '2030-01-01T00:00'];
        $states = [];
        foreach ($starts as $index => $start) {
            $states[] = ['name' => sprintf('%02d', $index + 1), 'from' => CarbonImmutable::parse($start, 'UTC')];
        }
        $map = (new BlogStateMap)->toNginx($states);

        foreach ($states as $index => $state) {
            if ($index === 0) {
                continue;
            }
            foreach ([-525600, -1441, -61, -60, -1] as $minutes) {
                $moment = $state['from']->addMinutes($minutes);
                $expected = collect($states)->filter(fn (array $other): bool => $other['from']->lessThanOrEqualTo($moment))->last()['name'] ?? '01';
                self::assertSame($expected, $this->select($map, $moment), $moment->toIso8601String());
            }
            self::assertSame($states[$index - 1]['name'], $this->select($map, $state['from']->subSecond()));
            self::assertSame($state['name'], $this->select($map, $state['from']));
            self::assertSame($state['name'], $this->select($map, $state['from']->addSecond()));
        }

        self::assertSame('01', $this->select($map, CarbonImmutable::parse('1970-01-01', 'UTC')));
        self::assertSame('05', $this->select($map, CarbonImmutable::parse('2099-12-31', 'UTC')));
    }

    public function test_a_single_state_needs_no_conditions(): void
    {
        $map = (new BlogStateMap)->toNginx([['name' => '00', 'from' => null]]);

        self::assertStringContainsString("map \$time_iso8601 \$clinic_site_state {\n    default \"00\";\n}\n", $map);
    }

    public function test_later_states_need_a_date(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new BlogStateMap)->toNginx([['name' => '01', 'from' => null], ['name' => '02', 'from' => null]]);
    }

    private function select(string $map, CarbonImmutable $moment): string
    {
        preg_match_all('/^\s+"~([^"]+)" "(\d{2})";$/m', $map, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $pattern, $state]) {
            if (preg_match('#'.$pattern.'#', $moment->format('Y-m-d\TH:i:sP')) === 1) {
                return $state;
            }
        }
        preg_match('/default "(\d{2})";/', $map, $default);

        return $default[1];
    }
}
