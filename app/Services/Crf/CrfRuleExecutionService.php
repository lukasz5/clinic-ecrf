<?php

namespace App\Services\Crf;

use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Models\CrfRuleExecution;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class CrfRuleExecutionService
{
    public function __construct(
        private readonly CrfSchemaValidator $validator,
        private readonly CrfRuleEngine $engine,
    ) {}

    public function evaluate(CrfFormInstance $instance, array $data): array
    {
        $instance->loadMissing('form', 'visit');
        $schema = $instance->form->schema_definition;
        $rows = CrfRepeatingGroupRow::query()
            ->where('crf_form_instance_id', $instance->id)
            ->orderBy('group_path')->orderBy('position')->orderBy('id')
            ->get()
            ->map(fn (CrfRepeatingGroupRow $row): array => [
                'uuid' => $row->uuid,
                'group_path' => $row->group_path,
                'position' => $row->position,
                'revision' => $row->revision,
                'status' => $row->status,
                'data' => $row->data,
                'data_sha256' => $row->data_sha256,
            ])->all();

        $calculated = $this->engine->applyCalculations($schema, $data, $rows);
        $data = $calculated['data'];
        // A result left empty by a documented missing-data code is no mistake of the site: nobody can type it.
        $unavailable = array_column(array_filter($calculated['results'], fn (array $result): bool => $result['status'] === 'not_applicable'), 'target');
        $errors = array_diff_key($this->validator->validateData($schema, $data), array_flip($unavailable));
        $executions = [];

        foreach ($calculated['results'] as $result) {
            if ($result['status'] === 'failed') {
                $errors[$result['target']][] = $result['message'] ?? 'Nie można obliczyć wartości pochodnej.';
            }
            $executions[] = [
                'scope' => 'calculation',
                'rule_id' => $result['id'],
                'status' => $result['status'],
                'severity' => 'error',
                'input' => ['expression' => $result['expression'], 'data' => $data, 'rows' => $rows],
                'output' => ['target' => $result['target'], 'value' => $result['value'], 'message' => $result['message']],
            ];
        }

        foreach ($this->validator->ruleResults($schema, $data) as $result) {
            $executions[] = [
                'scope' => 'form',
                'rule_id' => $result['id'],
                'status' => in_array($result['path'], $unavailable, true) ? 'not_applicable' : $result['status'],
                'severity' => $result['severity'],
                'input' => ['data' => $data],
                'output' => ['path' => $result['path'], 'message' => $result['message']],
            ];
        }

        foreach ($schema['groups'] ?? [] as $group) {
            if (! is_array($group) || ! isset($group['path'])) {
                continue;
            }
            $activeRows = collect($rows)->where('group_path', $group['path'])->where('status', 'active')->values();
            $minimum = (int) ($group['min_rows'] ?? 0);
            $maximum = isset($group['max_rows']) ? (int) $group['max_rows'] : null;
            $countPassed = $activeRows->count() >= $minimum && ($maximum === null || $activeRows->count() <= $maximum);
            if (! $countPassed) {
                $errors[$group['path']][] = $activeRows->count() < $minimum
                    ? "Za mało wierszy: jest {$activeRows->count()}, wymagane minimum to {$minimum}."
                    : "Za dużo wierszy: jest {$activeRows->count()}, dozwolone maksimum to {$maximum}.";
            }
            $executions[] = [
                'scope' => 'group_cardinality',
                'rule_id' => $group['path'].'.cardinality',
                'status' => $countPassed ? 'passed' : 'failed',
                'severity' => 'error',
                'input' => ['group_path' => $group['path'], 'count' => $activeRows->count()],
                'output' => ['min_rows' => $minimum, 'max_rows' => $maximum],
            ];
            foreach ($activeRows as $row) {
                $rowErrors = $this->validator->validateGroupData($schema, $group['path'], $row['data']);
                foreach ($rowErrors as $path => $messages) {
                    foreach ($messages as $message) {
                        $errors[$group['path'].'.'.$row['uuid'].'.'.$path][] = $message;
                    }
                }
                foreach ($this->validator->ruleResults([
                    'version' => 'clinic-crf.v2',
                    'fields' => $group['fields'] ?? [],
                    'rules' => $group['rules'] ?? [],
                ], $row['data']) as $result) {
                    $executions[] = [
                        'scope' => 'group_row',
                        'rule_id' => $group['path'].'.'.$row['uuid'].'.'.$result['id'],
                        'status' => $result['status'],
                        'severity' => $result['severity'],
                        'input' => ['row_uuid' => $row['uuid'], 'data' => $row['data']],
                        'output' => ['path' => $result['path'], 'message' => $result['message']],
                    ];
                }
            }
        }

        foreach ($schema['cross_form_rules'] ?? [] as $rule) {
            if (! is_array($rule) || ! isset($rule['id'], $rule['path'], $rule['source_form_code'], $rule['source_field'], $rule['operator'])) {
                continue;
            }
            $source = CrfFormInstance::query()
                ->where('study_id', $instance->study_id)
                ->where('study_build_release_id', $instance->study_build_release_id)
                ->where('id', '<>', $instance->id)
                ->whereHas('visit', fn ($query) => $query->where('subject_id', $instance->visit->subject_id))
                ->whereHas('form', fn ($query) => $query->where('code', $rule['source_form_code']))
                ->with('form')
                ->orderByDesc('revision')->orderByDesc('id')
                ->first();
            $localPresent = Arr::has($data, $rule['path']) && ! in_array($rule['path'], $unavailable, true);
            $sourcePresent = $source && Arr::has($source->data ?? [], $rule['source_field']);
            $passed = $localPresent && $sourcePresent
                ? $this->validator->conditionMatches([
                    'field' => $rule['path'],
                    'operator' => $rule['operator'],
                    'value' => Arr::get($source->data ?? [], $rule['source_field']),
                ], $data)
                : null;
            $status = $passed === null ? 'not_applicable' : ($passed ? 'passed' : 'failed');
            $severity = $rule['severity'] ?? 'error';
            if ($status === 'failed' && $severity === 'error') {
                $errors[$rule['path']][] = $rule['message'];
            }
            $executions[] = [
                'scope' => 'cross_form',
                'rule_id' => $rule['id'],
                'status' => $status,
                'severity' => $severity,
                'input' => [
                    'local_path' => $rule['path'],
                    'local_value' => Arr::get($data, $rule['path']),
                    'source_form_code' => $rule['source_form_code'],
                    'source_field' => $rule['source_field'],
                    'source_instance_uuid' => $source?->uuid,
                    'source_revision' => $source?->revision,
                    'source_data_sha256' => $source?->data_sha256,
                    'source_value' => $source ? Arr::get($source->data ?? [], $rule['source_field']) : null,
                ],
                'output' => ['operator' => $rule['operator'], 'message' => $rule['message']],
            ];
        }

        return ['data' => $data, 'errors' => $errors, 'executions' => $executions];
    }

    public function persist(
        CrfFormInstance $instance,
        int $revision,
        string $trigger,
        User $actor,
        array $executions,
    ): void {
        foreach ($executions as $execution) {
            // The hash has to match the snapshot as it is read back from the database.
            $input = $this->asStored($execution['input'] ?? []);
            $output = $this->asStored($execution['output'] ?? []);
            CrfRuleExecution::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $instance->study_id,
                'crf_form_instance_id' => $instance->id,
                'study_build_release_id' => $instance->study_build_release_id,
                'crf_form_id' => $instance->crf_form_id,
                'instance_revision' => $revision,
                'trigger' => $trigger,
                'scope' => $execution['scope'],
                'rule_id' => $execution['rule_id'],
                'status' => $execution['status'],
                'severity' => $execution['severity'] ?? 'error',
                'engine_version' => CrfRuleEngine::VERSION,
                'input_snapshot' => $input,
                'output_snapshot' => $output,
                'input_sha256' => hash('sha256', CanonicalJson::encode($input)),
                'schema_sha256' => $instance->form->schema_sha256,
                'output_sha256' => hash('sha256', CanonicalJson::encode($output)),
                'executed_by' => $actor->id,
                'executed_at' => now(),
            ]);
        }
    }

    private function asStored(array $snapshot): array
    {
        return json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }
}
