<?php

namespace Tests\Unit;

use App\Services\Crf\CrfSchemaValidator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CrfSchemaValidatorTest extends TestCase
{
    #[Test]
    public function it_rejects_unknown_data_empty_required_lists_invalid_precision_and_datetime_without_zone(): void
    {
        $validator = app(CrfSchemaValidator::class);
        $schema = [
            'version' => 'clinic-crf.v1',
            'fields' => [
                ['path' => 'symptoms', 'label' => 'Objawy', 'type' => 'multichoice', 'required' => true, 'options' => ['a', 'b']],
                ['path' => 'measurement', 'label' => 'Pomiar', 'type' => 'number', 'precision' => 2],
                ['path' => 'observed_at', 'label' => 'Czas', 'type' => 'datetime'],
            ],
        ];

        $errors = $validator->validateData($schema, [
            'symptoms' => [],
            'measurement' => 1.234,
            'observed_at' => '2026-07-13 12:00:00',
            'undeclared' => 'must fail',
        ]);

        $this->assertArrayHasKey('symptoms', $errors);
        $this->assertArrayHasKey('measurement', $errors);
        $this->assertArrayHasKey('observed_at', $errors);
        $this->assertArrayHasKey('undeclared', $errors);
    }

    #[Test]
    public function it_rejects_colliding_definition_paths(): void
    {
        $this->expectException(ValidationException::class);

        app(CrfSchemaValidator::class)->validateDefinition([
            'version' => 'clinic-crf.v1',
            'fields' => [
                ['path' => 'vitals', 'label' => 'Vitals', 'type' => 'text'],
                ['path' => 'vitals.systolic', 'label' => 'Systolic', 'type' => 'integer'],
            ],
        ]);
    }

    #[Test]
    public function it_validates_v2_partial_missing_conditional_and_cross_field_rules_without_eval(): void
    {
        $validator = app(CrfSchemaValidator::class);
        $schema = [
            'version' => 'clinic-crf.v2',
            'fields' => [
                ['path' => 'sex', 'label' => 'Sex', 'type' => 'choice', 'required' => true, 'options' => ['female', 'male']],
                [
                    'path' => 'pregnancy_status', 'label' => 'Pregnancy', 'type' => 'choice',
                    'options' => ['yes', 'no'], 'missing_codes' => ['not_done'],
                    'missing_reason_required' => true,
                    'visible_when' => ['field' => 'sex', 'operator' => 'eq', 'value' => 'female'],
                    'required_when' => ['field' => 'sex', 'operator' => 'eq', 'value' => 'female'],
                ],
                ['path' => 'onset', 'label' => 'Onset', 'type' => 'partial_date'],
                ['path' => 'systolic', 'label' => 'Systolic', 'type' => 'integer'],
                ['path' => 'diastolic', 'label' => 'Diastolic', 'type' => 'integer'],
            ],
            'rules' => [[
                'id' => 'blood-pressure-order',
                'path' => 'systolic',
                'message' => 'Systolic must exceed diastolic.',
                'when' => ['all' => [
                    ['field' => 'systolic', 'operator' => 'present'],
                    ['field' => 'diastolic', 'operator' => 'present'],
                ]],
                'assert' => ['field' => 'systolic', 'operator' => 'gt', 'compare_field' => 'diastolic'],
            ]],
        ];

        $this->assertSame($schema, $validator->validateDefinition($schema));
        $this->assertSame([], $validator->validateData($schema, [
            'sex' => 'female',
            'pregnancy_status' => ['__missing' => ['code' => 'not_done', 'reason' => 'Test not performed']],
            'onset' => ['year' => 2026, 'month' => 2],
            'systolic' => 120,
            'diastolic' => 80,
        ]));

        $errors = $validator->validateData($schema, [
            'sex' => 'female',
            'pregnancy_status' => ['__missing' => ['code' => 'not_done']],
            'onset' => ['year' => 2026, 'month' => 2, 'day' => 30],
            'systolic' => 70,
            'diastolic' => 80,
        ]);
        $this->assertArrayHasKey('pregnancy_status', $errors);
        $this->assertArrayHasKey('onset', $errors);
        $this->assertContains('Systolic must exceed diastolic.', $errors['systolic']);

        $hiddenValue = $validator->validateData($schema, [
            'sex' => 'male',
            'pregnancy_status' => 'no',
        ]);
        $this->assertArrayHasKey('pregnancy_status', $hiddenValue);
    }

    #[Test]
    public function it_rejects_v2_conditions_referencing_unknown_fields(): void
    {
        $this->expectException(ValidationException::class);

        app(CrfSchemaValidator::class)->validateDefinition([
            'version' => 'clinic-crf.v2',
            'fields' => [[
                'path' => 'known', 'label' => 'Known', 'type' => 'string',
                'visible_when' => ['field' => 'unknown', 'operator' => 'eq', 'value' => 'yes'],
            ]],
        ]);
    }

    #[Test]
    public function it_keeps_definition_numbers_and_multichoice_values_strict_across_php_and_json_schema(): void
    {
        $validator = app(CrfSchemaValidator::class);

        try {
            $validator->validateDefinition([
                'version' => 'clinic-crf.v2',
                'fields' => [[
                    'path' => 'weight',
                    'label' => 'Weight',
                    'type' => 'number',
                    'min' => '0',
                ]],
            ]);
            $this->fail('A numeric JSON string must not be accepted as a numeric contract value.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fields.0.min', $exception->errors());
        }

        $schema = [
            'version' => 'clinic-crf.v2',
            'fields' => [[
                'path' => 'symptoms',
                'label' => 'Symptoms',
                'type' => 'multichoice',
                'options' => ['1', '2'],
            ]],
        ];

        $errors = $validator->validateData($schema, ['symptoms' => [1]]);
        $this->assertArrayHasKey('symptoms', $errors);
        $this->assertContains('Jedna z wartości nie należy do kontrolowanego słownika.', $errors['symptoms']);
    }

    #[Test]
    public function it_rejects_blank_choice_options_reserved_by_the_reader_placeholder(): void
    {
        try {
            app(CrfSchemaValidator::class)->validateDefinition([
                'version' => 'clinic-crf.v2',
                'fields' => [[
                    'path' => 'result',
                    'label' => 'Result',
                    'type' => 'choice',
                    'options' => ['yes', '   '],
                ]],
            ]);
            $this->fail('Blank option values must not be accepted by the shared contract.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fields.0.options.1', $exception->errors());
        }
    }

    #[Test]
    public function it_rejects_runtime_reserved_paths_loose_json_scalars_and_nested_in_operands(): void
    {
        try {
            app(CrfSchemaValidator::class)->validateDefinition([
                'version' => 'clinic-crf.v2',
                'fields' => [[
                    'path' => 'safe.constructor',
                    'label' => 'Unsafe field',
                    'type' => 'number',
                    'required' => 1,
                    'precision' => '2',
                    'missing_reason_required' => 0,
                    'visible_when' => [
                        'field' => 'safe.constructor',
                        'operator' => 'in',
                        'value' => [['nested' => true]],
                    ],
                ]],
            ]);
            $this->fail('Loose or runtime-unsafe JSON contract values must be rejected.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $this->assertArrayHasKey('fields.0.path', $errors);
            $this->assertArrayHasKey('fields.0.required', $errors);
            $this->assertArrayHasKey('fields.0.precision', $errors);
            $this->assertArrayHasKey('fields.0.missing_reason_required', $errors);
            $this->assertArrayHasKey('fields.0.visible_when.value', $errors);
        }
    }

    #[Test]
    public function it_uses_utf16_string_order_and_unicode_code_point_lengths_like_the_reader(): void
    {
        $schema = [
            'version' => 'clinic-crf.v2',
            'fields' => [
                ['path' => 'left', 'label' => 'Left', 'type' => 'string'],
                ['path' => 'right', 'label' => 'Right', 'type' => 'string'],
                [
                    'path' => 'details',
                    'label' => 'Details',
                    'type' => 'string',
                    'max_length' => 1,
                    'required_when' => ['field' => 'left', 'operator' => 'lt', 'compare_field' => 'right'],
                ],
            ],
        ];

        $required = app(CrfSchemaValidator::class)->validateData($schema, [
            'left' => '𐀀',
            'right' => '',
        ]);
        $this->assertArrayHasKey('details', $required);
        $this->assertSame([], app(CrfSchemaValidator::class)->validateData($schema, [
            'left' => '𐀀',
            'right' => '',
            'details' => '😀',
        ]));
    }

    #[Test]
    public function it_accepts_shape_preserving_terminology_objects_and_rejects_scalars(): void
    {
        $terminology = new \stdClass;
        $terminology->{'0'} = 'Zero';
        $schema = [
            'version' => 'clinic-crf.v2',
            'fields' => [[
                'path' => 'grade',
                'label' => 'Grade',
                'type' => 'choice',
                'options' => ['0'],
                'terminology' => $terminology,
            ]],
            'rules' => [],
        ];

        $this->assertSame($schema, app(CrfSchemaValidator::class)->validateDefinition($schema));

        $schema['fields'][0]['terminology'] = 'not-a-json-container';
        try {
            app(CrfSchemaValidator::class)->validateDefinition($schema);
            $this->fail('A scalar terminology value must not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fields.0.terminology', $exception->errors());
        }
    }
}
