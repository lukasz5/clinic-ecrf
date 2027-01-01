<?php

namespace App\Services\Crf;

use DateTimeImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class CrfSchemaValidator
{
    private const V1_TYPES = ['string', 'text', 'integer', 'number', 'boolean', 'date', 'datetime', 'choice', 'multichoice'];

    private const V2_TYPES = [...self::V1_TYPES, 'partial_date'];

    private const MISSING_CODES = ['unknown', 'not_done', 'not_applicable', 'withheld', 'other'];

    private const CONDITION_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in', 'present', 'missing'];

    public function validateDefinition(array $schema): array
    {
        $version = $schema['version'] ?? null;
        $v2 = $version === 'clinic-crf.v2';
        $v3 = $version === 'clinic-crf.v3';
        $advanced = $v2 || $v3;
        $fieldKeys = [
            'path', 'label', 'type', 'required', 'unit', 'min', 'max', 'precision',
            'options', 'terminology', 'source', 'min_length', 'max_length',
        ];
        if ($advanced) {
            array_push(
                $fieldKeys,
                'missing_codes',
                'missing_reason_required',
                'visible_when',
                'required_when',
            );
        }

        $rules = [
            'version' => ['required', 'string', 'in:clinic-crf.v1,clinic-crf.v2,clinic-crf.v3'],
            'fields' => ['required', 'array', 'min:1', 'max:500'],
            'fields.*' => ['required', 'array:'.implode(',', $fieldKeys)],
            'fields.*.path' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*$/', 'distinct', 'max:120'],
            'fields.*.label' => ['required', 'string', 'max:500'],
            'fields.*.type' => ['required', 'string', 'in:'.implode(',', $advanced ? self::V2_TYPES : self::V1_TYPES)],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.unit' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fields.*.min' => ['sometimes', 'numeric'],
            'fields.*.max' => ['sometimes', 'numeric'],
            'fields.*.precision' => ['sometimes', 'integer', 'between:0,10'],
            'fields.*.options' => ['sometimes', 'array', 'min:1'],
            'fields.*.options.*' => ['string', 'max:200', 'not_regex:/^\s*$/u'],
            'fields.*.source' => ['sometimes', 'string', 'in:site,subject,device,ehr,derived'],
            'fields.*.min_length' => ['sometimes', 'integer', 'between:0,100000'],
            'fields.*.max_length' => ['sometimes', 'integer', 'between:1,100000'],
        ];
        if ($advanced) {
            $rules += [
                'fields.*.missing_codes' => ['sometimes', 'array', 'min:1'],
                'fields.*.missing_codes.*' => ['string', 'in:'.implode(',', self::MISSING_CODES)],
                'fields.*.missing_reason_required' => ['sometimes', 'boolean'],
                'fields.*.visible_when' => ['sometimes', 'array'],
                'fields.*.required_when' => ['sometimes', 'array'],
                'rules' => ['sometimes', 'array', 'max:500'],
                'rules.*' => ['required', 'array:id,path,message,assert,when'],
                'rules.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/', 'distinct', 'max:120'],
                'rules.*.path' => ['required', 'string', 'max:120'],
                'rules.*.message' => ['required', 'string', 'max:1000'],
                'rules.*.assert' => ['required', 'array'],
                'rules.*.when' => ['sometimes', 'array'],
            ];
        }
        if ($v3) {
            $rules += [
                'groups' => ['sometimes', 'array', 'max:100'],
                'groups.*' => ['required', 'array:path,label,min_rows,max_rows,fields,rules'],
                'groups.*.path' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct', 'max:120'],
                'groups.*.label' => ['required', 'string', 'max:500'],
                'groups.*.min_rows' => ['sometimes', 'integer', 'between:0,10000'],
                'groups.*.max_rows' => ['sometimes', 'integer', 'between:1,10000'],
                'groups.*.fields' => ['required', 'array', 'min:1', 'max:200'],
                'groups.*.fields.*' => ['required', 'array:'.implode(',', $fieldKeys)],
                'groups.*.fields.*.path' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*$/', 'max:120'],
                'groups.*.fields.*.label' => ['required', 'string', 'max:500'],
                'groups.*.fields.*.type' => ['required', 'string', 'in:'.implode(',', self::V2_TYPES)],
                'groups.*.fields.*.required' => ['sometimes', 'boolean'],
                'groups.*.fields.*.unit' => ['sometimes', 'nullable', 'string', 'max:40'],
                'groups.*.fields.*.min' => ['sometimes', 'numeric'],
                'groups.*.fields.*.max' => ['sometimes', 'numeric'],
                'groups.*.fields.*.precision' => ['sometimes', 'integer', 'between:0,10'],
                'groups.*.fields.*.options' => ['sometimes', 'array', 'min:1'],
                'groups.*.fields.*.options.*' => ['string', 'max:200', 'not_regex:/^\s*$/u'],
                'groups.*.fields.*.source' => ['sometimes', 'string', 'in:site,subject,device,ehr'],
                'groups.*.fields.*.min_length' => ['sometimes', 'integer', 'between:0,100000'],
                'groups.*.fields.*.max_length' => ['sometimes', 'integer', 'between:1,100000'],
                'groups.*.fields.*.missing_codes' => ['sometimes', 'array', 'min:1'],
                'groups.*.fields.*.missing_codes.*' => ['string', 'in:'.implode(',', self::MISSING_CODES)],
                'groups.*.fields.*.missing_reason_required' => ['sometimes', 'boolean'],
                'groups.*.fields.*.visible_when' => ['sometimes', 'array'],
                'groups.*.fields.*.required_when' => ['sometimes', 'array'],
                'groups.*.rules' => ['sometimes', 'array', 'max:200'],
                'groups.*.rules.*' => ['required', 'array:id,path,message,assert,when'],
                'groups.*.rules.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/', 'max:120'],
                'groups.*.rules.*.path' => ['required', 'string', 'max:120'],
                'groups.*.rules.*.message' => ['required', 'string', 'max:1000'],
                'groups.*.rules.*.assert' => ['required', 'array'],
                'groups.*.rules.*.when' => ['sometimes', 'array'],
                'calculations' => ['sometimes', 'array', 'max:200'],
                'calculations.*' => ['required', 'array:id,target,expression,precision'],
                'calculations.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/', 'distinct', 'max:120'],
                'calculations.*.target' => ['required', 'string', 'max:120'],
                'calculations.*.expression' => ['required', 'array'],
                'calculations.*.precision' => ['sometimes', 'integer', 'between:0,10'],
                'cross_form_rules' => ['sometimes', 'array', 'max:200'],
                'cross_form_rules.*' => ['required', 'array:id,path,message,source_form_code,source_field,operator,severity'],
                'cross_form_rules.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/', 'distinct', 'max:120'],
                'cross_form_rules.*.path' => ['required', 'string', 'max:120'],
                'cross_form_rules.*.message' => ['required', 'string', 'max:1000'],
                'cross_form_rules.*.source_form_code' => ['required', 'string', 'max:60'],
                'cross_form_rules.*.source_field' => ['required', 'string', 'max:120'],
                'cross_form_rules.*.operator' => ['required', 'string', 'in:eq,neq,gt,gte,lt,lte'],
                'cross_form_rules.*.severity' => ['sometimes', 'string', 'in:error,warning'],
            ];
        }

        $validator = Validator::make($schema, $rules);
        $validator->after(function ($validator) use ($schema, $advanced, $v3): void {
            $allowedTopLevel = $v3
                ? ['version', 'fields', 'rules', 'groups', 'calculations', 'cross_form_rules']
                : ($advanced ? ['version', 'fields', 'rules'] : ['version', 'fields']);
            foreach (array_diff(array_keys($schema), $allowedTopLevel) as $unknownKey) {
                $validator->errors()->add((string) $unknownKey, "Nieobsługiwany element definicji CRF: {$unknownKey}.");
            }

            $paths = array_values(array_filter(array_column($schema['fields'] ?? [], 'path'), 'is_string'));
            foreach ($schema['fields'] ?? [] as $index => $field) {
                if (! is_array($field)) {
                    continue;
                }
                foreach (['min', 'max'] as $numericKey) {
                    if (array_key_exists($numericKey, $field) && ! is_int($field[$numericKey]) && ! is_float($field[$numericKey])) {
                        $validator->errors()->add("fields.$index.$numericKey", 'Wymagana jest liczba JSON, nie tekst liczbowy.');
                    }
                    if (array_key_exists($numericKey, $field) && (is_int($field[$numericKey]) || is_float($field[$numericKey]))
                        && abs($field[$numericKey]) > 9007199254740991) {
                        $validator->errors()->add("fields.$index.$numericKey", 'Liczba przekracza bezpieczny zakres interoperacyjny JSON.');
                    }
                }
                foreach (['precision', 'min_length', 'max_length'] as $integerKey) {
                    if (array_key_exists($integerKey, $field) && ! is_int($field[$integerKey])) {
                        $validator->errors()->add("fields.$index.$integerKey", 'Wymagana jest liczba całkowita JSON, nie tekst liczbowy.');
                    }
                }
                foreach (['required', 'missing_reason_required'] as $booleanKey) {
                    if (array_key_exists($booleanKey, $field) && ! is_bool($field[$booleanKey])) {
                        $validator->errors()->add("fields.$index.$booleanKey", 'Wymagana jest wartość logiczna JSON true albo false.');
                    }
                }
                if (isset($field['path']) && is_string($field['path'])
                    && collect(explode('.', $field['path']))->contains(
                        fn (string $segment): bool => in_array($segment, ['__proto__', 'prototype', 'constructor'], true)
                    )) {
                    $validator->errors()->add("fields.$index.path", 'Ścieżka zawiera zarezerwowany segment runtime.');
                }
                if (array_key_exists('terminology', $field) && $this->containsUnsafeNumber($field['terminology'])) {
                    $validator->errors()->add("fields.$index.terminology", 'Terminologia zawiera liczbę poza bezpiecznym zakresem interoperacyjnym JSON.');
                }
                if (array_key_exists('terminology', $field)
                    && ! is_array($field['terminology'])
                    && ! $field['terminology'] instanceof stdClass) {
                    $validator->errors()->add("fields.$index.terminology", 'Terminologia musi być obiektem albo tablicą JSON.');
                }
                if (in_array($field['type'] ?? null, ['choice', 'multichoice'], true) && empty($field['options'])) {
                    $validator->errors()->add("fields.$index.options", 'Pole wyboru wymaga listy opcji.');
                }
                $this->assertUniqueLists($field, "fields.$index", fn (string $key, string $message) => $validator->errors()->add($key, $message));
                foreach ($field['options'] ?? [] as $optionIndex => $option) {
                    if (is_string($option) && trim($option) === '') {
                        $validator->errors()->add("fields.$index.options.$optionIndex", 'Opcja musi zawierać niepustą wartość.');
                    }
                }
                if (isset($field['min'], $field['max']) && $field['min'] > $field['max']) {
                    $validator->errors()->add("fields.$index.max", 'Maksimum nie może być mniejsze od minimum.');
                }
                if (isset($field['min_length'], $field['max_length']) && $field['min_length'] > $field['max_length']) {
                    $validator->errors()->add("fields.$index.max_length", 'Maksymalna długość nie może być mniejsza od minimalnej.');
                }
                if (($field['missing_reason_required'] ?? false) && empty($field['missing_codes'])) {
                    $validator->errors()->add("fields.$index.missing_codes", 'Wymaganie powodu wymaga co najmniej jednego dozwolonego kodu braku danych.');
                }
                if (($field['type'] ?? null) === 'partial_date'
                    && collect(['min', 'max', 'precision', 'options', 'min_length', 'max_length'])->contains(fn (string $key): bool => array_key_exists($key, $field))) {
                    $validator->errors()->add("fields.$index.type", 'Data częściowa nie obsługuje ograniczeń liczbowych, tekstowych ani listy opcji.');
                }
                foreach ($paths as $otherIndex => $otherPath) {
                    if ($otherIndex !== $index && is_string($otherPath) && isset($field['path'])
                        && str_starts_with($otherPath, $field['path'].'.')) {
                        $validator->errors()->add("fields.$index.path", 'Ścieżka koliduje z polem zagnieżdżonym.');
                    }
                }
                if ($advanced) {
                    foreach (['visible_when', 'required_when'] as $conditionName) {
                        if (isset($field[$conditionName]) && is_array($field[$conditionName])) {
                            $nodes = 0;
                            $this->validateConditionDefinition(
                                $field[$conditionName],
                                $paths,
                                "fields.$index.$conditionName",
                                fn (string $key, string $message) => $validator->errors()->add($key, $message),
                                0,
                                $nodes,
                            );
                        }
                    }
                }
            }

            if (! $advanced) {
                return;
            }
            foreach ($schema['rules'] ?? [] as $index => $rule) {
                if (! is_array($rule)) {
                    continue;
                }
                if (isset($rule['path']) && ! in_array($rule['path'], $paths, true)) {
                    $validator->errors()->add("rules.$index.path", 'Reguła musi wskazywać pole z tej wersji formularza.');
                }
                foreach (['assert', 'when'] as $conditionName) {
                    if (isset($rule[$conditionName]) && is_array($rule[$conditionName])) {
                        $nodes = 0;
                        $this->validateConditionDefinition(
                            $rule[$conditionName],
                            $paths,
                            "rules.$index.$conditionName",
                            fn (string $key, string $message) => $validator->errors()->add($key, $message),
                            0,
                            $nodes,
                        );
                    }
                }
            }

            if (! $v3) {
                return;
            }
            $groups = [];
            foreach ($schema['groups'] ?? [] as $groupIndex => $group) {
                if (! is_array($group)) {
                    continue;
                }
                $groupPath = $group['path'] ?? null;
                if (is_string($groupPath)) {
                    $groups[$groupPath] = $group;
                    if (collect($paths)->contains(fn (string $path): bool => explode('.', $path)[0] === $groupPath)) {
                        $validator->errors()->add("groups.$groupIndex.path", 'Ścieżka tabeli koliduje z polem formularza.');
                    }
                }
                if (isset($group['min_rows'], $group['max_rows']) && $group['min_rows'] > $group['max_rows']) {
                    $validator->errors()->add("groups.$groupIndex.max_rows", 'Maksymalna liczba wierszy nie może być mniejsza od minimalnej.');
                }
                $groupPaths = array_values(array_filter(array_column($group['fields'] ?? [], 'path'), 'is_string'));
                // Queries, reviews and rule results store `table.row-uuid.name` in 160 characters.
                foreach (['fields' => $groupPaths, 'rules' => array_filter(array_column($group['rules'] ?? [], 'id'), 'is_string')] as $part => $names) {
                    if (is_string($groupPath) && collect($names)->contains(fn (string $name): bool => strlen($groupPath) + strlen($name) > 122)) {
                        $validator->errors()->add("groups.$groupIndex.$part", 'Ścieżka tabeli razem ze ścieżką pola albo kodem reguły może mieć najwyżej 122 znaki.');
                    }
                }
                if (count($groupPaths) !== count(array_unique($groupPaths))) {
                    $validator->errors()->add("groups.$groupIndex.fields", 'Ścieżki pól w grupie muszą być unikalne.');
                }
                if (collect($groupPaths)->contains(fn (string $path): bool => collect($groupPaths)->contains(
                    fn (string $other): bool => str_starts_with($other, $path.'.'),
                ))) {
                    $validator->errors()->add("groups.$groupIndex.fields", 'Ścieżka pola w grupie koliduje z polem zagnieżdżonym.');
                }
                foreach ($group['fields'] ?? [] as $fieldIndex => $field) {
                    if (! is_array($field)) {
                        continue;
                    }
                    if (array_key_exists('terminology', $field)
                        && ! is_array($field['terminology'])
                        && ! $field['terminology'] instanceof stdClass) {
                        $validator->errors()->add("groups.$groupIndex.fields.$fieldIndex.terminology", 'Terminologia musi być obiektem albo tablicą JSON.');
                    }
                    if (array_key_exists('terminology', $field) && $this->containsUnsafeNumber($field['terminology'])) {
                        $validator->errors()->add("groups.$groupIndex.fields.$fieldIndex.terminology", 'Terminologia zawiera liczbę poza bezpiecznym zakresem interoperacyjnym JSON.');
                    }
                    if (in_array($field['type'] ?? null, ['choice', 'multichoice'], true) && empty($field['options'])) {
                        $validator->errors()->add("groups.$groupIndex.fields.$fieldIndex.options", 'Pole wyboru wymaga listy opcji.');
                    }
                    $this->assertUniqueLists($field, "groups.$groupIndex.fields.$fieldIndex", fn (string $key, string $message) => $validator->errors()->add($key, $message));
                    foreach ($field['options'] ?? [] as $optionIndex => $option) {
                        if (is_string($option) && trim($option) === '') {
                            $validator->errors()->add("groups.$groupIndex.fields.$fieldIndex.options.$optionIndex", 'Opcja musi zawierać niepustą wartość.');
                        }
                    }
                    foreach (['visible_when', 'required_when'] as $conditionName) {
                        if (isset($field[$conditionName]) && is_array($field[$conditionName])) {
                            $nodes = 0;
                            $this->validateConditionDefinition(
                                $field[$conditionName],
                                $groupPaths,
                                "groups.$groupIndex.fields.$fieldIndex.$conditionName",
                                fn (string $key, string $message) => $validator->errors()->add($key, $message),
                                0,
                                $nodes,
                            );
                        }
                    }
                }
                foreach ($group['rules'] ?? [] as $ruleIndex => $rule) {
                    if (! is_array($rule)) {
                        continue;
                    }
                    if (isset($rule['path']) && ! in_array($rule['path'], $groupPaths, true)) {
                        $validator->errors()->add("groups.$groupIndex.rules.$ruleIndex.path", 'Reguła musi wskazywać pole tej grupy.');
                    }
                    foreach (['assert', 'when'] as $conditionName) {
                        if (isset($rule[$conditionName]) && is_array($rule[$conditionName])) {
                            $nodes = 0;
                            $this->validateConditionDefinition(
                                $rule[$conditionName],
                                $groupPaths,
                                "groups.$groupIndex.rules.$ruleIndex.$conditionName",
                                fn (string $key, string $message) => $validator->errors()->add($key, $message),
                                0,
                                $nodes,
                            );
                        }
                    }
                }
            }
            $calculationTargets = [];
            foreach ($schema['calculations'] ?? [] as $index => $calculation) {
                if (! is_array($calculation)) {
                    continue;
                }
                $target = $calculation['target'] ?? null;
                if (is_string($target)) {
                    if (in_array($target, $calculationTargets, true)) {
                        $validator->errors()->add("calculations.$index.target", 'Pole może być celem tylko jednej kalkulacji.');
                    }
                    $calculationTargets[] = $target;
                }
                $targetField = collect($schema['fields'] ?? [])->firstWhere('path', $target);
                if (! is_array($targetField) || ($targetField['source'] ?? null) !== 'derived') {
                    $validator->errors()->add("calculations.$index.target", 'Cel kalkulacji musi być polem formularza ze źródłem derived.');
                }
                if (isset($calculation['expression']) && is_array($calculation['expression'])) {
                    $nodes = 0;
                    $this->validateExpressionDefinition(
                        $calculation['expression'],
                        $paths,
                        $groups,
                        "calculations.$index.expression",
                        fn (string $key, string $message) => $validator->errors()->add($key, $message),
                        0,
                        $nodes,
                    );
                }
            }
            foreach ($schema['fields'] ?? [] as $fieldIndex => $field) {
                if (is_array($field) && ($field['source'] ?? null) === 'derived'
                    && ! in_array($field['path'] ?? null, $calculationTargets, true)) {
                    $validator->errors()->add("fields.$fieldIndex.source", 'Każde pole derived wymaga dokładnie jednej kalkulacji serwerowej.');
                }
            }
            foreach ($schema['cross_form_rules'] ?? [] as $index => $rule) {
                if (is_array($rule) && isset($rule['path']) && ! in_array($rule['path'], $paths, true)) {
                    $validator->errors()->add("cross_form_rules.$index.path", 'Reguła musi wskazywać pole formularza bieżącego.');
                }
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $schema;
    }

    public function validateData(array $schema, array $data): array
    {
        $errors = [];
        $advanced = in_array($schema['version'] ?? null, ['clinic-crf.v2', 'clinic-crf.v3'], true);
        $knownPaths = array_values(array_filter(array_column($schema['fields'] ?? [], 'path'), 'is_string'));
        foreach ($this->unknownPaths($data, $knownPaths) as $path) {
            $errors[$path][] = 'Pole nie należy do opublikowanego schematu CRF.';
        }

        foreach ($schema['fields'] ?? [] as $field) {
            if (! is_array($field) || ! isset($field['path'], $field['type'])) {
                continue;
            }
            $path = $field['path'];
            $present = Arr::has($data, $path);
            $value = Arr::get($data, $path);
            $empty = ! $present || $value === null || $value === '' || (is_array($value) && $value === []);

            $visible = ! $advanced
                || ! isset($field['visible_when'])
                || $this->evaluateCondition($field['visible_when'], $data);
            if (! $visible) {
                if (! $empty) {
                    $errors[$path][] = 'Pole nie jest aktywne dla bieżących odpowiedzi i nie może zawierać wartości.';
                }

                continue;
            }

            $required = (bool) ($field['required'] ?? false)
                || ($advanced && isset($field['required_when']) && $this->evaluateCondition($field['required_when'], $data));
            if ($required && $empty) {
                $errors[$path][] = 'Pole jest wymagane.';

                continue;
            }
            if ($empty) {
                continue;
            }

            if ($advanced && is_array($value) && array_key_exists('__missing', $value)) {
                $this->validateMissingValue($field, $value, $path, $errors);

                continue;
            }

            $typeValid = match ($field['type']) {
                'string', 'text', 'date', 'datetime', 'choice' => is_string($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'multichoice' => is_array($value) && array_is_list($value),
                'partial_date' => is_array($value) && ! array_is_list($value),
                default => false,
            };
            if (! $typeValid) {
                $errors[$path][] = 'Nieprawidłowy typ wartości.';

                continue;
            }

            if (in_array($field['type'], ['integer', 'number'], true)) {
                if (isset($field['min']) && $value < $field['min']) {
                    $errors[$path][] = "Wartość jest mniejsza niż {$field['min']}.";
                }
                if (isset($field['max']) && $value > $field['max']) {
                    $errors[$path][] = "Wartość jest większa niż {$field['max']}.";
                }
                if ($field['type'] === 'number' && isset($field['precision'])) {
                    $scale = 10 ** (int) $field['precision'];
                    if (abs(($value * $scale) - round($value * $scale)) > 0.00000001) {
                        $errors[$path][] = "Wartość może mieć maksymalnie {$field['precision']} miejsc po przecinku.";
                    }
                }
            }

            if (in_array($field['type'], ['string', 'text'], true)) {
                $length = mb_strlen($value);
                $absoluteMax = $field['type'] === 'text' ? 100000 : 4000;
                $maxLength = min((int) ($field['max_length'] ?? $absoluteMax), $absoluteMax);
                if (isset($field['min_length']) && $length < (int) $field['min_length']) {
                    $errors[$path][] = "Wartość jest krótsza niż {$field['min_length']} znaków.";
                }
                if ($length > $maxLength) {
                    $errors[$path][] = "Wartość jest dłuższa niż {$maxLength} znaków.";
                }
            }

            if ($field['type'] === 'choice' && ! in_array($value, $field['options'] ?? [], true)) {
                $errors[$path][] = 'Wartość nie należy do kontrolowanego słownika.';
            }
            if ($field['type'] === 'multichoice' && collect($value)->contains(
                fn (mixed $entry): bool => ! is_string($entry) || ! in_array($entry, $field['options'] ?? [], true)
            )) {
                $errors[$path][] = 'Jedna z wartości nie należy do kontrolowanego słownika.';
            }
            if ($field['type'] === 'date' && ! $this->validDate($value, 'Y-m-d')) {
                $errors[$path][] = 'Data musi mieć format RRRR-MM-DD.';
            }
            if ($field['type'] === 'datetime' && ! self::validDateTime($value)) {
                $errors[$path][] = 'Data i czas muszą być zgodne z ISO 8601 i zawierać strefę czasową.';
            }
            if ($field['type'] === 'partial_date') {
                $this->validatePartialDate($value, $path, $errors);
            }
        }

        if ($advanced) {
            foreach ($this->ruleResults($schema, $data) as $result) {
                if ($result['status'] === 'failed') {
                    $errors[$result['path']][] = $result['message'];
                }
            }
        }

        return $errors;
    }

    public function validateGroupData(array $schema, string $groupPath, array $data): array
    {
        $group = $this->groupDefinition($schema, $groupPath);
        if (! $group) {
            return [$groupPath => ['Grupa powtarzalna nie należy do opublikowanego schematu CRF.']];
        }

        return $this->validateData([
            'version' => 'clinic-crf.v2',
            'fields' => $group['fields'] ?? [],
            'rules' => $group['rules'] ?? [],
        ], $data);
    }

    public function groupDefinition(array $schema, string $groupPath): ?array
    {
        if (($schema['version'] ?? null) !== 'clinic-crf.v3') {
            return null;
        }

        $group = collect($schema['groups'] ?? [])->first(
            fn ($item): bool => is_array($item) && ($item['path'] ?? null) === $groupPath,
        );

        return is_array($group) ? $group : null;
    }

    public function conditionMatches(array $condition, array $data): bool
    {
        return $this->evaluateCondition($condition, $data);
    }

    public function ruleResults(array $schema, array $data): array
    {
        $results = [];
        foreach ($schema['rules'] ?? [] as $rule) {
            if (! is_array($rule) || ! isset($rule['id'], $rule['path'], $rule['message'], $rule['assert'])) {
                continue;
            }
            if (isset($rule['when']) && ! $this->evaluateCondition($rule['when'], $data)) {
                $results[] = [
                    'id' => $rule['id'], 'path' => $rule['path'], 'message' => $rule['message'],
                    'status' => 'not_applicable', 'severity' => $rule['severity'] ?? 'error',
                ];

                continue;
            }
            $results[] = [
                'id' => $rule['id'], 'path' => $rule['path'], 'message' => $rule['message'],
                'status' => $this->evaluateCondition($rule['assert'], $data) ? 'passed' : 'failed',
                'severity' => $rule['severity'] ?? 'error',
            ];
        }

        return $results;
    }

    /** Uniqueness applies inside one list: two fields may both offer yes and no. */
    private function assertUniqueLists(array $field, string $key, callable $fail): void
    {
        foreach (['options', 'missing_codes'] as $list) {
            $values = is_array($field[$list] ?? null) ? array_filter($field[$list], 'is_string') : [];
            if (count($values) !== count(array_unique($values))) {
                $fail("$key.$list", 'Ta sama wartość występuje na liście więcej niż raz.');
            }
        }
    }

    private function validateMissingValue(array $field, array $value, string $path, array &$errors): void
    {
        if (array_keys($value) !== ['__missing'] || ! is_array($value['__missing']) || array_is_list($value['__missing'])) {
            $errors[$path][] = 'Brak danych musi mieć kontrolowaną strukturę kodu i powodu.';

            return;
        }
        $missing = $value['__missing'];
        if (array_diff(array_keys($missing), ['code', 'reason']) !== []) {
            $errors[$path][] = 'Brak danych zawiera nieobsługiwane atrybuty.';
        }
        $code = $missing['code'] ?? null;
        $reason = $missing['reason'] ?? null;
        if (! is_string($code) || ! in_array($code, $field['missing_codes'] ?? [], true)) {
            $errors[$path][] = 'Kod braku danych nie jest dozwolony dla tego pola.';
        }
        if ($reason !== null && ! is_string($reason)) {
            $errors[$path][] = 'Powód braku danych musi być tekstem.';
        } elseif (is_string($reason) && mb_strlen($reason) > 1000) {
            $errors[$path][] = 'Powód braku danych może mieć maksymalnie 1000 znaków.';
        }
        if (($field['missing_reason_required'] ?? false) && trim((string) $reason) === '') {
            $errors[$path][] = 'Ten kod braku danych wymaga udokumentowanego powodu.';
        }
    }

    private function validatePartialDate(array $value, string $path, array &$errors): void
    {
        if (array_diff(array_keys($value), ['year', 'month', 'day']) !== []) {
            $errors[$path][] = 'Data częściowa zawiera nieobsługiwane elementy.';
        }
        $year = $value['year'] ?? null;
        $month = $value['month'] ?? null;
        $day = $value['day'] ?? null;
        if (! is_int($year) || $year < 1000 || $year > 9999) {
            $errors[$path][] = 'Data częściowa wymaga czterocyfrowego roku.';

            return;
        }
        if ($month !== null && (! is_int($month) || $month < 1 || $month > 12)) {
            $errors[$path][] = 'Miesiąc daty częściowej musi mieścić się w zakresie 1–12.';
        }
        if ($day !== null && $month === null) {
            $errors[$path][] = 'Dzień daty częściowej wymaga podania miesiąca.';
        } elseif ($day !== null && (! is_int($day) || ! checkdate((int) $month, $day, $year))) {
            $errors[$path][] = 'Dzień nie istnieje w podanym miesiącu i roku.';
        }
    }

    private function validateConditionDefinition(
        array $condition,
        array $paths,
        string $key,
        callable $addError,
        int $depth,
        int &$nodes,
    ): void {
        $nodes++;
        if ($depth > 8 || $nodes > 100) {
            $addError($key, 'Warunek przekracza bezpieczny limit złożoności.');

            return;
        }
        $composite = array_values(array_intersect(['all', 'any', 'not'], array_keys($condition)));
        if ($composite !== []) {
            if (count($composite) !== 1 || count($condition) !== 1) {
                $addError($key, 'Warunek złożony musi zawierać dokładnie jeden operator all, any albo not.');

                return;
            }
            $operator = $composite[0];
            $children = $condition[$operator];
            if ($operator === 'not') {
                if (! is_array($children) || array_is_list($children)) {
                    $addError($key.'.not', 'Operator not wymaga pojedynczego obiektu warunku.');

                    return;
                }
                $this->validateConditionDefinition($children, $paths, $key.'.not', $addError, $depth + 1, $nodes);

                return;
            }
            if (! is_array($children) || ! array_is_list($children) || $children === []) {
                $addError($key.'.'.$operator, 'Operator '.$operator.' wymaga niepustej listy warunków.');

                return;
            }
            foreach ($children as $index => $child) {
                if (! is_array($child) || array_is_list($child)) {
                    $addError($key.'.'.$operator.'.'.$index, 'Element musi być obiektem warunku.');

                    continue;
                }
                $this->validateConditionDefinition($child, $paths, $key.'.'.$operator.'.'.$index, $addError, $depth + 1, $nodes);
            }

            return;
        }

        if (array_diff(array_keys($condition), ['field', 'operator', 'value', 'compare_field']) !== []) {
            $addError($key, 'Warunek zawiera nieobsługiwane atrybuty.');
        }
        $field = $condition['field'] ?? null;
        $operator = $condition['operator'] ?? null;
        if (! is_string($field) || ! in_array($field, $paths, true)) {
            $addError($key.'.field', 'Warunek musi wskazywać pole z tej wersji formularza.');
        }
        if (! is_string($operator) || ! in_array($operator, self::CONDITION_OPERATORS, true)) {
            $addError($key.'.operator', 'Nieobsługiwany operator warunku.');

            return;
        }
        $hasValue = array_key_exists('value', $condition);
        $hasCompareField = array_key_exists('compare_field', $condition);
        if (in_array($operator, ['present', 'missing'], true)) {
            if ($hasValue || $hasCompareField) {
                $addError($key, 'Operator '.$operator.' nie przyjmuje wartości porównawczej.');
            }

            return;
        }
        if ($hasValue === $hasCompareField) {
            $addError($key, 'Warunek wymaga dokładnie jednej wartości albo pola porównawczego.');

            return;
        }
        if ($hasCompareField && (! is_string($condition['compare_field']) || ! in_array($condition['compare_field'], $paths, true))) {
            $addError($key.'.compare_field', 'Pole porównawcze nie istnieje w tej wersji formularza.');
        }
        if (in_array($operator, ['in', 'not_in'], true)
            && (! $hasValue || ! is_array($condition['value']) || ! array_is_list($condition['value']) || $condition['value'] === [])) {
            $addError($key.'.value', 'Operator '.$operator.' wymaga niepustej listy wartości.');
        }
        if (in_array($operator, ['in', 'not_in'], true) && $hasValue && is_array($condition['value'])
            && collect($condition['value'])->contains(fn (mixed $value): bool => $value !== null && ! is_scalar($value))) {
            $addError($key.'.value', 'Lista porównawcza może zawierać wyłącznie wartości skalarne.');
        }
        if ($hasValue && $this->containsUnsafeNumber($condition['value'])) {
            $addError($key.'.value', 'Liczba przekracza bezpieczny zakres interoperacyjny JSON.');
        }
        if (! in_array($operator, ['in', 'not_in'], true) && $hasValue && is_array($condition['value'])) {
            $addError($key.'.value', 'Ten operator wymaga wartości skalarnej.');
        }
    }

    private function validateExpressionDefinition(
        array $expression,
        array $paths,
        array $groups,
        string $key,
        callable $addError,
        int $depth,
        int &$nodes,
    ): void {
        $nodes++;
        if ($depth > 8 || $nodes > 100) {
            $addError($key, 'Wyrażenie przekracza bezpieczny limit złożoności.');

            return;
        }
        if (array_is_list($expression)) {
            $addError($key, 'Węzeł wyrażenia musi być obiektem.');

            return;
        }
        if (array_key_exists('value', $expression)) {
            if (count($expression) !== 1 || is_array($expression['value']) || is_object($expression['value'])) {
                $addError($key, 'Stała wyrażenia musi być pojedynczą wartością skalarną.');
            }

            return;
        }
        if (array_key_exists('field', $expression) && ! array_key_exists('group', $expression)) {
            if (count($expression) !== 1 || ! is_string($expression['field']) || ! in_array($expression['field'], $paths, true)) {
                $addError($key.'.field', 'Wyrażenie wskazuje nieznane pole formularza.');
            }

            return;
        }
        if (array_key_exists('group', $expression)) {
            if (array_diff(array_keys($expression), ['group', 'aggregate', 'field']) !== []) {
                $addError($key, 'Agregacja zawiera nieobsługiwane atrybuty.');
            }
            $groupPath = $expression['group'] ?? null;
            $aggregate = $expression['aggregate'] ?? null;
            if (! is_string($groupPath) || ! isset($groups[$groupPath])) {
                $addError($key.'.group', 'Agregacja wskazuje nieznaną grupę powtarzalną.');

                return;
            }
            if (! is_string($aggregate) || ! in_array($aggregate, ['sum', 'count', 'min', 'max', 'avg'], true)) {
                $addError($key.'.aggregate', 'Nieobsługiwana funkcja agregująca.');
            }
            $field = $expression['field'] ?? null;
            $groupPaths = array_values(array_filter(array_column($groups[$groupPath]['fields'] ?? [], 'path'), 'is_string'));
            if ($aggregate !== 'count' && (! is_string($field) || ! in_array($field, $groupPaths, true))) {
                $addError($key.'.field', 'Agregacja wymaga pola z wybranej grupy.');
            }
            if ($aggregate === 'count' && $field !== null && (! is_string($field) || ! in_array($field, $groupPaths, true))) {
                $addError($key.'.field', 'Pole agregacji count nie istnieje w wybranej grupie.');
            }

            return;
        }

        $operator = $expression['operator'] ?? null;
        $operands = $expression['operands'] ?? null;
        if (array_diff(array_keys($expression), ['operator', 'operands']) !== []
            || ! is_string($operator)
            || ! in_array($operator, ['add', 'subtract', 'multiply', 'divide', 'coalesce', 'min', 'max'], true)
            || ! is_array($operands)
            || ! array_is_list($operands)
            || $operands === []
            || count($operands) > 10) {
            $addError($key, 'Nieprawidłowa operacja bezpiecznego wyrażenia.');

            return;
        }
        if (in_array($operator, ['subtract', 'divide'], true) && count($operands) !== 2) {
            $addError($key.'.operands', 'Operator '.$operator.' wymaga dokładnie dwóch argumentów.');
        }
        foreach ($operands as $index => $operand) {
            if (! is_array($operand) || array_is_list($operand)) {
                $addError($key.'.operands.'.$index, 'Argument musi być węzłem wyrażenia.');

                continue;
            }
            $this->validateExpressionDefinition(
                $operand,
                $paths,
                $groups,
                $key.'.operands.'.$index,
                $addError,
                $depth + 1,
                $nodes,
            );
        }
    }

    private function evaluateCondition(array $condition, array $data): bool
    {
        if (array_key_exists('all', $condition)) {
            return collect($condition['all'])->every(fn ($child): bool => is_array($child) && $this->evaluateCondition($child, $data));
        }
        if (array_key_exists('any', $condition)) {
            return collect($condition['any'])->contains(fn ($child): bool => is_array($child) && $this->evaluateCondition($child, $data));
        }
        if (array_key_exists('not', $condition)) {
            return is_array($condition['not']) && ! $this->evaluateCondition($condition['not'], $data);
        }

        $path = $condition['field'] ?? '';
        $operator = $condition['operator'] ?? '';
        $present = is_string($path) && Arr::has($data, $path);
        $left = $present ? Arr::get($data, $path) : null;
        $leftMissing = $this->isMissingMarker($left);
        if ($operator === 'present') {
            return $present && ! $leftMissing && $left !== null && $left !== '' && $left !== [];
        }
        if ($operator === 'missing') {
            return $leftMissing;
        }
        if (! $present || $leftMissing) {
            return false;
        }
        $right = array_key_exists('compare_field', $condition)
            ? Arr::get($data, (string) $condition['compare_field'])
            : ($condition['value'] ?? null);
        if ($this->isMissingMarker($right)) {
            return false;
        }
        $left = $this->comparableValue($left);
        $right = $this->comparableValue($right);

        return match ($operator) {
            'eq' => $left === $right,
            'neq' => $left !== $right,
            'gt' => $this->orderedCompare($left, $right, fn ($comparison): bool => $comparison > 0),
            'gte' => $this->orderedCompare($left, $right, fn ($comparison): bool => $comparison >= 0),
            'lt' => $this->orderedCompare($left, $right, fn ($comparison): bool => $comparison < 0),
            'lte' => $this->orderedCompare($left, $right, fn ($comparison): bool => $comparison <= 0),
            'in' => is_array($right) && in_array($left, $right, true),
            'not_in' => is_array($right) && ! in_array($left, $right, true),
            default => false,
        };
    }

    private function orderedCompare(mixed $left, mixed $right, callable $accept): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return $accept($left <=> $right);
        }
        if (is_string($left) && is_string($right)) {
            return $accept(ClinicCrfUtf16Order::compare($left, $right));
        }

        return false;
    }

    private function comparableValue(mixed $value): mixed
    {
        if (is_array($value) && isset($value['year']) && is_int($value['year'])) {
            $date = sprintf('%04d', $value['year']);
            if (isset($value['month']) && is_int($value['month'])) {
                $date .= sprintf('-%02d', $value['month']);
            }
            if (isset($value['day']) && is_int($value['day'])) {
                $date .= sprintf('-%02d', $value['day']);
            }

            return $date;
        }

        return $value;
    }

    private function containsUnsafeNumber(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return abs($value) > 9007199254740991;
        }
        if (is_array($value)) {
            return collect($value)->contains(fn (mixed $item): bool => $this->containsUnsafeNumber($item));
        }
        if (is_object($value)) {
            return collect(get_object_vars($value))->contains(fn (mixed $item): bool => $this->containsUnsafeNumber($item));
        }

        return false;
    }

    private function isMissingMarker(mixed $value): bool
    {
        return is_array($value) && array_key_exists('__missing', $value);
    }

    private function validDate(string $value, string $format): bool
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value);

        return $date !== false && $date->format($format) === $value;
    }

    public static function validDateTime(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return false;
        }

        try {
            new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();

            return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        } catch (Throwable) {
            return false;
        }
    }

    private function unknownPaths(array $data, array $knownPaths, string $prefix = ''): array
    {
        $unknown = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (in_array($path, $knownPaths, true)) {
                continue;
            }

            $hasKnownChild = collect($knownPaths)->contains(
                fn (string $knownPath): bool => str_starts_with($knownPath, $path.'.'),
            );
            if ($hasKnownChild && is_array($value) && ! array_is_list($value)) {
                $unknown = [...$unknown, ...$this->unknownPaths($value, $knownPaths, $path)];
            } else {
                $unknown[] = $path;
            }
        }

        return $unknown;
    }
}
