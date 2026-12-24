<?php

namespace Tests\Unit;

use App\Services\Crf\CrfInputNormalizer;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CrfInputNormalizerTest extends TestCase
{
    #[Test]
    public function it_builds_a_typed_nested_payload_from_schema_driven_rows(): void
    {
        $schema = ['fields' => [
            ['path' => 'vitals.systolic', 'type' => 'integer'],
            ['path' => 'eligible', 'type' => 'boolean'],
            ['path' => 'visit.occurred_at', 'type' => 'datetime'],
            ['path' => 'symptoms', 'type' => 'multichoice'],
        ]];

        $payload = app(CrfInputNormalizer::class)->normalize($schema, [
            ['path' => 'vitals.systolic', 'value' => '125'],
            ['path' => 'eligible', 'value' => '0'],
            ['path' => 'visit.occurred_at', 'value' => '2026-07-13T09:15'],
            ['path' => 'symptoms', 'values' => ['pain', 'fatigue']],
        ], 'Europe/Warsaw');

        $this->assertSame(125, $payload['vitals']['systolic']);
        $this->assertFalse($payload['eligible']);
        $this->assertSame('2026-07-13T09:15:00+02:00', $payload['visit']['occurred_at']);
        $this->assertSame(['pain', 'fatigue'], $payload['symptoms']);
    }

    #[Test]
    public function it_rejects_a_path_not_present_in_the_published_schema(): void
    {
        $this->expectException(ValidationException::class);

        app(CrfInputNormalizer::class)->normalize(
            ['fields' => [['path' => 'allowed', 'type' => 'string']]],
            [['path' => 'injected', 'value' => 'secret']],
            'UTC',
        );
    }

    #[Test]
    public function it_normalizes_v2_partial_dates_and_explicit_missing_evidence(): void
    {
        $schema = [
            'version' => 'clinic-crf.v2',
            'fields' => [
                ['path' => 'onset', 'type' => 'partial_date'],
                [
                    'path' => 'measurement', 'type' => 'number',
                    'missing_codes' => ['not_done'], 'missing_reason_required' => true,
                ],
            ],
        ];

        $payload = app(CrfInputNormalizer::class)->normalize($schema, [
            ['path' => 'onset', 'partial_year' => '2026', 'partial_month' => '07'],
            ['path' => 'measurement', 'missing_code' => 'not_done', 'missing_reason' => 'Device unavailable'],
        ], 'Europe/Warsaw');

        $this->assertSame(['year' => 2026, 'month' => 7], $payload['onset']);
        $this->assertSame([
            '__missing' => ['code' => 'not_done', 'reason' => 'Device unavailable'],
        ], $payload['measurement']);
    }

    #[Test]
    public function it_rejects_value_and_missing_code_in_the_same_v2_response(): void
    {
        $this->expectException(ValidationException::class);

        app(CrfInputNormalizer::class)->normalize([
            'version' => 'clinic-crf.v2',
            'fields' => [[
                'path' => 'measurement', 'type' => 'number', 'missing_codes' => ['not_done'],
            ]],
        ], [[
            'path' => 'measurement', 'value' => '12', 'missing_code' => 'not_done',
        ]], 'UTC');
    }
}
