<?php

namespace App\Services\Crf;

use Illuminate\Support\Arr;

class CrfRuleEngine
{
    public const VERSION = 'clinic-rule-engine.v1';

    public function applyCalculations(array $schema, array $data, array $rows): array
    {
        $results = [];
        foreach ($schema['calculations'] ?? [] as $calculation) {
            if (! is_array($calculation) || ! isset($calculation['id'], $calculation['target'], $calculation['expression'])) {
                continue;
            }
            [$valid, $value, $error] = $this->evaluate($calculation['expression'], $data, $rows, 0, 0);
            if ($valid && is_float($value) && isset($calculation['precision'])) {
                $value = round($value, (int) $calculation['precision']);
            }
            if ($valid) {
                Arr::set($data, $calculation['target'], $value);
            }
            $results[] = [
                'id' => $calculation['id'],
                'target' => $calculation['target'],
                'status' => $valid ? 'passed' : 'failed',
                'value' => $valid ? $value : null,
                'message' => $error,
                'expression' => $calculation['expression'],
            ];
        }

        return ['data' => $data, 'results' => $results];
    }

    private function evaluate(array $expression, array $data, array $rows, int $depth, int $nodes): array
    {
        $nodes++;
        if ($depth > 8 || $nodes > 100) {
            return [false, null, 'Przekroczono bezpieczny limit złożoności kalkulacji.'];
        }
        if (array_key_exists('value', $expression)) {
            return [true, $expression['value'], null];
        }
        if (array_key_exists('field', $expression) && ! array_key_exists('group', $expression)) {
            return [true, Arr::get($data, (string) $expression['field']), null];
        }
        if (isset($expression['group'], $expression['aggregate'])) {
            return $this->aggregate($expression, $rows);
        }

        $operator = $expression['operator'] ?? null;
        $operands = $expression['operands'] ?? [];
        $values = [];
        foreach ($operands as $operand) {
            if (! is_array($operand)) {
                return [false, null, 'Nieprawidłowy argument kalkulacji.'];
            }
            [$valid, $value, $error] = $this->evaluate($operand, $data, $rows, $depth + 1, $nodes);
            if (! $valid) {
                return [false, null, $error];
            }
            $values[] = $value;
        }

        if ($operator === 'coalesce') {
            return [true, collect($values)->first(fn ($value): bool => $value !== null), null];
        }
        if (in_array($operator, ['min', 'max'], true)) {
            $values = array_values(array_filter($values, fn ($value): bool => is_int($value) || is_float($value)));
            if ($values === []) {
                return [true, null, null];
            }

            return [true, $operator === 'min' ? min($values) : max($values), null];
        }
        if (collect($values)->contains(fn ($value): bool => ! is_int($value) && ! is_float($value))) {
            return [false, null, 'Operacja arytmetyczna otrzymała wartość nienumeryczną.'];
        }

        return match ($operator) {
            'add' => [true, array_sum($values), null],
            'multiply' => [true, array_reduce($values, fn ($carry, $value) => $carry * $value, 1), null],
            'subtract' => [true, $values[0] - $values[1], null],
            'divide' => ($values[1] ?? 0) == 0
                ? [false, null, 'Dzielenie przez zero jest niedozwolone.']
                : [true, $values[0] / $values[1], null],
            default => [false, null, 'Nieobsługiwany operator kalkulacji.'],
        };
    }

    private function aggregate(array $expression, array $rows): array
    {
        $group = (string) $expression['group'];
        $field = $expression['field'] ?? null;
        $matching = collect($rows)->filter(fn ($row): bool => ($row['group_path'] ?? null) === $group
            && ($row['status'] ?? 'active') === 'active');
        if ($expression['aggregate'] === 'count') {
            if ($field === null) {
                return [true, $matching->count(), null];
            }

            return [true, $matching->filter(fn ($row): bool => Arr::has($row['data'] ?? [], (string) $field)
                && Arr::get($row['data'] ?? [], (string) $field) !== null)->count(), null];
        }

        $values = $matching->map(fn ($row) => Arr::get($row['data'] ?? [], (string) $field))
            ->filter(fn ($value): bool => $value !== null)
            ->values();
        if ($values->contains(fn ($value): bool => ! is_int($value) && ! is_float($value))) {
            return [false, null, 'Agregacja otrzymała wartość nienumeryczną.'];
        }
        if ($values->isEmpty()) {
            return [true, null, null];
        }

        return match ($expression['aggregate']) {
            'sum' => [true, $values->sum(), null],
            'min' => [true, $values->min(), null],
            'max' => [true, $values->max(), null],
            'avg' => [true, $values->avg(), null],
            default => [false, null, 'Nieobsługiwana agregacja.'],
        };
    }
}
