<?php

namespace Tests\Unit;

use App\Services\Regulated\E2bAcknowledgementParser;
use App\Services\Regulated\E2bR3DocumentBuilder;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class E2bR3ContractTest extends TestCase
{
    private const MESSAGE_ID = 'E2B-1-PV20260001-V1-ABCDEF1234567890';

    public function test_local_draft_matches_the_golden_xml(): void
    {
        $xml = (new E2bR3DocumentBuilder)->build($this->snapshot(), self::MESSAGE_ID, 'EVHUMAN');

        self::assertSame(file_get_contents($this->fixture('susar-initial.xml')), $xml);
        self::assertStringContainsString('profile="clinic-e2b-r3-local-draft-v2"', $xml);
    }

    public function test_ack_and_error_ack_fixtures_are_parsed_and_correlated(): void
    {
        $parser = new E2bAcknowledgementParser;

        $accepted = $parser->parse(file_get_contents($this->fixture('ack-aa.xml')));
        self::assertSame('ACK', $accepted['code']);
        self::assertSame(self::MESSAGE_ID, $accepted['message_identifier']);
        self::assertNull($accepted['message']);

        $rejected = $parser->parse(file_get_contents($this->fixture('ack-ae.xml')));
        self::assertSame('NACK', $rejected['code']);
        self::assertSame('BATCH_VALIDATION_ERROR', $rejected['errors'][0]['code']);
        self::assertSame('Receiver business-rule validation failed.', $rejected['message']);
    }

    public function test_ack_parser_rejects_dtd_and_external_entities(): void
    {
        $this->expectException(ValidationException::class);

        (new E2bAcknowledgementParser)->parse(
            '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><MCCI_IN000002UV01>&xxe;</MCCI_IN000002UV01>',
        );
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__).'/Fixtures/e2b/'.$name;
    }

    private function snapshot(): array
    {
        return [
            'decision' => 'susar',
            'finalized_at' => '2026-07-13T10:00:00+00:00',
            'canonical_safety' => [
                'case' => ['case_number' => 'PV-2026-0001', 'sponsor_awareness_at' => '2026-07-10T09:30:00+00:00'],
                'patient' => ['subject_key' => 'PL01-001', 'sex' => 'F', 'age' => 42, 'age_unit' => 'a'],
                'reporter' => ['qualification' => 'physician', 'country_code' => 'PL'],
                'reaction' => [
                    'verbatim_term' => 'Anaphylactic reaction',
                    'meddra_code' => '10002198',
                    'meddra_version' => '27.1',
                    'narrative' => 'Acute reaction after administration & observed clinically.',
                    'onset_at' => '2026-07-10T08:00:00+00:00',
                    'outcome' => 'recovering',
                ],
                'suspect_products' => [[
                    'product_name' => 'Investigational Product A',
                    'active_substance' => 'Substance A',
                    'product_code' => 'IMP-A',
                    'dose' => 50,
                    'dose_unit' => 'mg',
                    'route' => 'oral',
                    'action_taken' => 'drug_withdrawn',
                ]],
            ],
            'sponsor_assessment' => [
                'seriousness_criteria' => ['life_threatening'],
                'causality' => 'probable',
                'expectedness' => 'unexpected',
            ],
        ];
    }
}
