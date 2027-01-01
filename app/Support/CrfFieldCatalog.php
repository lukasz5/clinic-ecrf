<?php

namespace App\Support;

use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Everything in a filled form that a person can point at: a field, a table, or
 * one field of one table row. A row field has the path `table.row-uuid.field`,
 * the same one that validation errors use.
 */
final class CrfFieldCatalog
{
    private const ROW_PATH = '/^([a-z][a-z0-9_]*)\.([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.(.+)$/';

    private const MISSING_CODES = [
        'unknown' => 'Nieznane',
        'not_done' => 'Nie wykonano',
        'not_applicable' => 'Nie dotyczy',
        'withheld' => 'Nie ujawniono',
        'other' => 'Inny powód',
    ];

    /** @return list<array<string, mixed>> */
    public static function groups(CrfFormInstance $instance): array
    {
        $schema = $instance->form->schema_definition;

        return ($schema['version'] ?? null) === 'clinic-crf.v3' ? array_values($schema['groups'] ?? []) : [];
    }

    /** @return list<string> paths of the fields that the server calculates */
    public static function calculated(CrfFormInstance $instance): array
    {
        $schema = $instance->form->schema_definition;

        return ($schema['version'] ?? null) === 'clinic-crf.v3' ? array_column($schema['calculations'] ?? [], 'target') : [];
    }

    /** @return Collection<int, CrfRepeatingGroupRow> */
    public static function rows(CrfFormInstance $instance, string $groupPath, string $status = 'active'): Collection
    {
        return $instance->repeatingGroupRows->where('group_path', $groupPath)->where('status', $status)->sortBy('position')->values();
    }

    /**
     * Targets of a data query or a source data review. Deleted rows are left
     * out, because their content can no longer be corrected.
     *
     * @return array<string, string> label by path
     */
    public static function targets(CrfFormInstance $instance): array
    {
        $targets = collect($instance->form->schema_definition['fields'] ?? [])->pluck('label', 'path')->all();
        foreach (self::groups($instance) as $group) {
            $targets[$group['path']] = self::groupLabel($group);
            foreach (self::rows($instance, $group['path']) as $row) {
                foreach ($group['fields'] as $field) {
                    $targets["{$group['path']}.{$row->uuid}.{$field['path']}"] = self::rowLabel($group, $row, $field);
                }
            }
        }

        return $targets;
    }

    /** A readable name, also for a deleted row; an unknown path is returned unchanged. */
    public static function label(CrfFormInstance $instance, string $path): string
    {
        $field = collect($instance->form->schema_definition['fields'] ?? [])->firstWhere('path', $path);
        if ($field !== null) {
            return (string) $field['label'];
        }
        $group = collect(self::groups($instance))->firstWhere('path', $path);
        if ($group !== null) {
            return self::groupLabel($group);
        }
        [$group, $row, $field] = self::rowField($instance, $path);

        return $field === null ? $path : self::rowLabel($group, $row, $field);
    }

    /** What the record holds under the path when a query is opened. */
    public static function value(CrfFormInstance $instance, string $path): mixed
    {
        if (collect(self::groups($instance))->contains('path', $path)) {
            return ['active_rows' => self::rows($instance, $path)->count()];
        }
        [, $row, $field] = self::rowField($instance, $path);

        return $field === null ? Arr::get($instance->data ?? [], $path) : Arr::get($row->data, $field['path']);
    }

    public static function missingLabel(string $code): string
    {
        return self::MISSING_CODES[$code] ?? $code;
    }

    /** One stored answer as plain text, for tables and printed copies. */
    public static function display(array $field, mixed $value, string $timezone, string $timeFormat = 'Y-m-d H:i'): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if (is_array($value) && is_array($value['__missing'] ?? null)) {
            $reason = trim((string) ($value['__missing']['reason'] ?? ''));

            return 'Brak danych: '.self::missingLabel((string) ($value['__missing']['code'] ?? '')).($reason === '' ? '' : " ({$reason})");
        }
        if (is_bool($value)) {
            return $value ? 'Tak' : 'Nie';
        }
        if (($field['type'] ?? null) === 'partial_date' && is_array($value)) {
            // A day without a month must not read as a year and a month.
            $parts = [$value['year'] ?? null, $value['month'] ?? null, $value['day'] ?? null];
            while ($parts !== [] && end($parts) === null) {
                array_pop($parts);
            }

            return implode('-', array_map(fn (mixed $part): string => is_scalar($part) ? str_pad((string) $part, 2, '0', STR_PAD_LEFT) : '??', $parts));
        }
        if (($field['type'] ?? null) === 'datetime' && is_string($value)) {
            return self::localTime($value, $timezone, $timeFormat);
        }
        if (is_array($value)) {
            return array_is_list($value) && collect($value)->every(fn (mixed $item): bool => is_scalar($item))
                ? implode(', ', $value)
                : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    /**
     * Contents of the form controls for one field. Input rejected by the server
     * comes back as it was typed; otherwise the stored answer is shown.
     *
     * @param  array<string, mixed>|null  $submitted
     * @return array{value: string, values: list<string>, missing_code: string, missing_reason: string, partial_year: string, partial_month: string, partial_day: string}
     */
    public static function controls(array $field, array $data, string $timezone, ?array $submitted = null): array
    {
        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        if ($submitted !== null) {
            return [
                ...array_map($text, [
                    'value' => $submitted['value'] ?? null,
                    'missing_code' => $submitted['missing_code'] ?? null,
                    'missing_reason' => $submitted['missing_reason'] ?? null,
                    'partial_year' => $submitted['partial_year'] ?? null,
                    'partial_month' => $submitted['partial_month'] ?? null,
                    'partial_day' => $submitted['partial_day'] ?? null,
                ]),
                'values' => array_values(array_filter((array) ($submitted['values'] ?? []), 'is_string')),
            ];
        }
        $value = data_get($data, $field['path']);
        $missing = is_array($value) && is_array($value['__missing'] ?? null) ? $value['__missing'] : null;
        $value = $missing === null ? $value : null;
        $partial = $field['type'] === 'partial_date' && is_array($value) ? $value : [];

        return [
            'value' => match (true) {
                is_bool($value) => $value ? '1' : '0',
                $field['type'] === 'datetime' && is_string($value) && $value !== '' => self::localTime($value, $timezone, 'Y-m-d\TH:i'),
                default => $text($value),
            },
            'values' => $field['type'] === 'multichoice' ? array_values(array_filter((array) $value, 'is_string')) : [],
            'missing_code' => $text($missing['code'] ?? null),
            'missing_reason' => $text($missing['reason'] ?? null),
            'partial_year' => $text($partial['year'] ?? null),
            'partial_month' => $text($partial['month'] ?? null),
            'partial_day' => $text($partial['day'] ?? null),
        ];
    }

    public static function localTime(string $value, string $timezone, string $format): string
    {
        try {
            return Carbon::parse($value)->setTimezone($timezone)->format($format);
        } catch (Throwable) {
            return $value;
        }
    }

    private static function groupLabel(array $group): string
    {
        return "{$group['label']} (cała tabela)";
    }

    private static function rowLabel(array $group, CrfRepeatingGroupRow $row, array $field): string
    {
        return "{$group['label']}, wiersz {$row->position}: {$field['label']}";
    }

    /** @return array{?array<string, mixed>, ?CrfRepeatingGroupRow, ?array<string, mixed>} */
    private static function rowField(CrfFormInstance $instance, string $path): array
    {
        if (preg_match(self::ROW_PATH, $path, $match) !== 1) {
            return [null, null, null];
        }
        $group = collect(self::groups($instance))->firstWhere('path', $match[1]);
        $row = $instance->repeatingGroupRows->where('group_path', $match[1])->firstWhere('uuid', $match[2]);
        $field = collect($group['fields'] ?? [])->firstWhere('path', $match[3]);

        return $row === null || $field === null ? [null, null, null] : [$group, $row, $field];
    }
}
