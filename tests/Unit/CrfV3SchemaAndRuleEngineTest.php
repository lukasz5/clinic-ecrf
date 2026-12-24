<?php

namespace Tests\Unit;

use App\Services\Crf\CrfRuleEngine;
use App\Services\Crf\CrfSchemaValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CrfV3SchemaAndRuleEngineTest extends TestCase
{
    public function test_v3_validates_repeating_groups_and_applies_safe_aggregate_calculation(): void
    {
        $schema = $this->schema();
        $validator = app(CrfSchemaValidator::class);

        $this->assertSame($schema, $validator->validateDefinition($schema));
        $this->assertSame([], $validator->validateGroupData($schema, 'doses', [
            'drug' => 'IMP', 'amount' => 2.25,
        ]));

        $result = app(CrfRuleEngine::class)->applyCalculations($schema, ['reported_total' => 4.75], [
            ['uuid' => 'row-a', 'group_path' => 'doses', 'status' => 'active', 'data' => ['drug' => 'IMP', 'amount' => 2.25]],
            ['uuid' => 'row-b', 'group_path' => 'doses', 'status' => 'active', 'data' => ['drug' => 'IMP', 'amount' => 2.5]],
            ['uuid' => 'row-c', 'group_path' => 'doses', 'status' => 'tombstoned', 'data' => ['drug' => 'IMP', 'amount' => 100]],
        ]);

        $this->assertSame(4.75, $result['data']['calculated_total']);
        $this->assertSame('passed', $result['results'][0]['status']);
    }

    public function test_v3_rejects_calculation_outside_the_declared_schema(): void
    {
        $schema = $this->schema();
        $schema['calculations'][0]['expression']['group'] = 'undeclared_group';

        $this->expectException(ValidationException::class);
        app(CrfSchemaValidator::class)->validateDefinition($schema);
    }

    private function schema(): array
    {
        return [
            'version' => 'clinic-crf.v3',
            'fields' => [
                ['path' => 'reported_total', 'label' => 'Reported total', 'type' => 'number'],
                ['path' => 'calculated_total', 'label' => 'Calculated total', 'type' => 'number', 'source' => 'derived'],
            ],
            'groups' => [[
                'path' => 'doses',
                'label' => 'Doses',
                'min_rows' => 1,
                'max_rows' => 20,
                'fields' => [
                    ['path' => 'drug', 'label' => 'Drug', 'type' => 'string', 'required' => true],
                    ['path' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true, 'min' => 0],
                ],
                'rules' => [[
                    'id' => 'positive-dose',
                    'path' => 'amount',
                    'message' => 'Dose must be positive.',
                    'assert' => ['field' => 'amount', 'operator' => 'gt', 'value' => 0],
                ]],
            ]],
            'calculations' => [[
                'id' => 'sum-doses',
                'target' => 'calculated_total',
                'precision' => 2,
                'expression' => ['group' => 'doses', 'aggregate' => 'sum', 'field' => 'amount'],
            ]],
            'cross_form_rules' => [[
                'id' => 'reported-matches-baseline',
                'path' => 'reported_total',
                'message' => 'Reported total must match baseline.',
                'source_form_code' => 'BASELINE',
                'source_field' => 'expected_total',
                'operator' => 'eq',
                'severity' => 'error',
            ]],
        ];
    }
}
