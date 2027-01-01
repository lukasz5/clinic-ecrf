<?php

namespace App\Services\Crf;

use App\Support\CrfFieldCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

class CrfInputNormalizer
{
    /** Request rules for the `fields` rows that the form screens send. */
    public const FIELD_RULES = [
        'fields' => ['required_without:data', 'array'],
        'fields.*' => ['array'],
        'fields.*.path' => ['required_with:fields', 'string'],
        'fields.*.value' => ['sometimes', 'nullable'],
        'fields.*.values' => ['sometimes', 'array'],
        'fields.*.values.*' => ['string', 'max:500'],
        'fields.*.missing_code' => ['sometimes', 'nullable', 'string', 'max:40'],
        'fields.*.missing_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        'fields.*.partial_year' => ['sometimes', 'nullable', 'string', 'max:4'],
        'fields.*.partial_month' => ['sometimes', 'nullable', 'string', 'max:2'],
        'fields.*.partial_day' => ['sometimes', 'nullable', 'string', 'max:2'],
    ];

    /**
     * Convert schema-driven HTML rows into the nested, typed CRF payload.
     * Paths and types always come from the published schema, never from the browser.
     * The stored answers let an untouched time keep its seconds and offset.
     */
    public function normalize(array $schema, array $rows, string $timezone, array $stored = []): array
    {
        $definitions = collect($schema['fields'] ?? [])->keyBy('path');
        $advanced = in_array($schema['version'] ?? null, ['clinic-crf.v2', 'clinic-crf.v3'], true);
        $payload = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            $path = is_array($row) ? ($row['path'] ?? null) : null;
            if (! is_string($path) || ! $definitions->has($path)) {
                throw ValidationException::withMessages([
                    "fields.$index.path" => 'Pole nie należy do opublikowanej wersji CRF.',
                ]);
            }
            if (isset($seen[$path])) {
                throw ValidationException::withMessages([
                    "fields.$index.path" => 'Pole CRF zostało przesłane więcej niż raz.',
                ]);
            }
            $seen[$path] = true;
            $definition = $definitions->get($path);
            $missingCode = trim((string) ($row['missing_code'] ?? ''));
            $missingReason = trim((string) ($row['missing_reason'] ?? ''));
            $hasPartialInput = collect(['partial_year', 'partial_month', 'partial_day'])
                ->contains(fn (string $key): bool => isset($row[$key]) && $row[$key] !== '');
            $value = $definition['type'] === 'multichoice'
                ? array_values(array_filter((array) ($row['values'] ?? []), fn ($item): bool => is_string($item) && $item !== ''))
                : ($row['value'] ?? null);
            $hasValue = ! ($value === null || $value === '' || $value === []);

            if ($missingCode !== '') {
                if (! $advanced || ! in_array($missingCode, $definition['missing_codes'] ?? [], true)) {
                    throw ValidationException::withMessages([
                        "fields.$index.missing_code" => 'Kod braku danych nie jest dozwolony dla tego pola.',
                    ]);
                }
                if ($hasValue || $hasPartialInput) {
                    throw ValidationException::withMessages([
                        "fields.$index.missing_code" => 'Nie można jednocześnie podać wartości i kodu braku danych.',
                    ]);
                }
                if (($definition['missing_reason_required'] ?? false) && $missingReason === '') {
                    throw ValidationException::withMessages([
                        "fields.$index.missing_reason" => 'Ten kod braku danych wymaga udokumentowanego powodu.',
                    ]);
                }
                Arr::set($payload, $path, [
                    '__missing' => array_filter([
                        'code' => $missingCode,
                        'reason' => $missingReason !== '' ? $missingReason : null,
                    ], fn ($item): bool => $item !== null),
                ]);

                continue;
            }
            if ($missingReason !== '') {
                throw ValidationException::withMessages([
                    "fields.$index.missing_code" => 'Powód braku danych wymaga wybrania kodu.',
                ]);
            }

            if ($definition['type'] === 'partial_date') {
                if (! $advanced) {
                    throw ValidationException::withMessages([
                        "fields.$index.value" => 'Data częściowa wymaga schematu clinic-crf.v2 albo nowszego.',
                    ]);
                }
                if (! $hasPartialInput && ! $hasValue) {
                    continue;
                }
                $partial = $hasPartialInput
                    ? $this->partialDateFromParts($row, $index)
                    : $this->partialDateFromString($value, $index);
                Arr::set($payload, $path, $partial);

                continue;
            }

            if (! $hasValue) {
                continue;
            }

            $normalized = match ($definition['type']) {
                'integer' => $this->integer($value, $index),
                'number' => $this->number($value, $index),
                'boolean' => $this->boolean($value, $index),
                'datetime' => $this->dateTime($value, $timezone, $index, Arr::get($stored, $path)),
                'multichoice' => $value,
                default => is_scalar($value) ? (string) $value : throw ValidationException::withMessages([
                    "fields.$index.value" => 'Nieprawidłowa wartość pola CRF.',
                ]),
            };

            Arr::set($payload, $path, $normalized);
        }

        return $payload;
    }

    private function partialDateFromParts(array $row, int|string $index): array
    {
        $year = $this->partialInteger($row['partial_year'] ?? null, "fields.$index.partial_year", 4);
        $month = $this->optionalPartialInteger($row['partial_month'] ?? null, "fields.$index.partial_month", 2);
        $day = $this->optionalPartialInteger($row['partial_day'] ?? null, "fields.$index.partial_day", 2);

        return array_filter([
            'year' => $year,
            'month' => $month,
            'day' => $day,
        ], fn ($item): bool => $item !== null);
    }

    private function partialDateFromString(mixed $value, int|string $index): array
    {
        if (! is_string($value)
            || preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $value, $matches) !== 1) {
            throw ValidationException::withMessages([
                "fields.$index.value" => 'Data częściowa musi mieć format RRRR, RRRR-MM albo RRRR-MM-DD.',
            ]);
        }

        return array_filter([
            'year' => (int) $matches[1],
            'month' => isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : null,
            'day' => isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : null,
        ], fn ($item): bool => $item !== null);
    }

    private function partialInteger(mixed $value, string $key, int $maxDigits): int
    {
        if (! is_scalar($value) || preg_match('/^\d{1,'.$maxDigits.'}$/', (string) $value) !== 1) {
            throw ValidationException::withMessages([$key => 'Wymagana jest poprawna część daty.']);
        }

        return (int) $value;
    }

    private function optionalPartialInteger(mixed $value, string $key, int $maxDigits): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->partialInteger($value, $key, $maxDigits);
    }

    private function integer(mixed $value, int|string $index): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw ValidationException::withMessages(["fields.$index.value" => 'Wymagana jest liczba całkowita.']);
        }

        return (int) $value;
    }

    private function number(mixed $value, int|string $index): float|int
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(["fields.$index.value" => 'Wymagana jest wartość liczbowa.']);
        }

        $number = (float) $value;

        return floor($number) === $number ? (int) $number : $number;
    }

    private function boolean(mixed $value, int|string $index): bool
    {
        return match ((string) $value) {
            '1' => true,
            '0' => false,
            default => throw ValidationException::withMessages(["fields.$index.value" => 'Wybierz Tak albo Nie.']),
        };
    }

    private function dateTime(mixed $value, string $timezone, int|string $index, mixed $stored): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages(["fields.$index.value" => 'Nieprawidłowa data i czas.']);
        }

        // The screen shows minutes of local time; the record may hold more than that.
        if (is_string($stored) && CrfSchemaValidator::validDateTime($stored) && CrfFieldCatalog::localTime($stored, $timezone, 'Y-m-d\TH:i') === $value) {
            return $stored;
        }

        try {
            return Carbon::createFromFormat('Y-m-d\TH:i', $value, $timezone)->toIso8601String();
        } catch (Throwable) {
            throw ValidationException::withMessages(["fields.$index.value" => 'Nieprawidłowa data i czas.']);
        }
    }
}
