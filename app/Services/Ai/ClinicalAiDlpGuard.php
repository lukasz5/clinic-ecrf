<?php

namespace App\Services\Ai;

use App\Services\Audit\CanonicalJson;
use Illuminate\Validation\ValidationException;

class ClinicalAiDlpGuard
{
    private const ALLOWED_KEYS = [
        'protocol_metadata' => [
            'contract', 'protocol_code', 'protocol_version', 'phase', 'design', 'therapeutic_area',
            'objectives', 'objective_code', 'objective_type', 'text', 'endpoints', 'endpoint_code',
            'endpoint_type', 'timepoint', 'visits', 'visit_code', 'visit_name', 'day', 'window_before',
            'window_after', 'forms', 'form_code', 'form_name', 'fields', 'field_code', 'path', 'label',
            'type', 'unit', 'required', 'options', 'eligibility_criteria', 'criterion_code', 'category',
            'operator', 'value', 'amendment_summary', 'section_codes', 'schema_version', 'metadata_sha256',
        ],
        'crf_metadata' => [
            'contract', 'form_code', 'form_name', 'schema_version', 'schema_sha256', 'field_count',
            'fields', 'field_code', 'path', 'label', 'type', 'required', 'options', 'unit', 'range',
            'min', 'max', 'precision', 'visibility', 'calculation', 'rules', 'rule_code', 'severity',
            'message', 'visit_code', 'repeating_groups', 'group_code', 'max_rows', 'metadata_sha256',
        ],
        'deidentified_issue_context' => [
            'contract', 'finding_code', 'field_path', 'rule_code', 'value_class', 'expected_category',
            'observed_category', 'query_status', 'visit_code', 'form_code', 'metric_bucket', 'days_open',
            'severity', 'count', 'has_prior_query', 'reason_code', 'context_codes',
        ],
        'terminology_candidate' => [
            'contract', 'terminology', 'release', 'term', 'term_tokens', 'language', 'candidate_codes',
            'code', 'preferred_term', 'match_score', 'context_codes',
        ],
        'aggregate_metrics' => [
            'contract', 'metrics', 'metric_key', 'value', 'unit', 'period_start', 'period_end', 'scope',
            'site_code', 'count', 'denominator', 'rate', 'threshold', 'bucket',
        ],
    ];

    private const FORBIDDEN_KEYS = [
        'name', 'first_name', 'last_name', 'full_name', 'email', 'phone', 'telephone',
        'address', 'street', 'postal_code', 'pesel', 'national_id', 'passport',
        'identity_vault_reference', 'subject_key', 'screening_number', 'randomization_number',
        'date_of_birth', 'birth_date', 'medical_record_number', 'mrn',
    ];

    /** @return array{classification:string,bytes:int,keys_scanned:int,values_scanned:int,direct_identifiers_detected:bool,scanner_version:string} */
    public function inspect(string $classification, array $payload, bool $containsDirectIdentifiers): array
    {
        if ($containsDirectIdentifiers) {
            throw ValidationException::withMessages([
                'contains_direct_identifiers' => 'Dane z bezpośrednimi identyfikatorami nie mogą wejść do warstwy AI.',
            ]);
        }

        $bytes = strlen(CanonicalJson::encode($payload));
        if ($bytes === 0 || $bytes > (int) config('clinic.ai.max_input_bytes', 262144)) {
            throw ValidationException::withMessages([
                'input_payload' => 'Pakiet AI jest pusty albo przekracza bezpieczny limit rozmiaru.',
            ]);
        }

        $keys = 0;
        $values = 0;
        $findings = [];
        if (! isset(self::ALLOWED_KEYS[$classification]) && $classification !== 'ai_output') {
            throw ValidationException::withMessages([
                'input_classification' => 'Klasyfikacja wejścia nie ma zatwierdzonego schematu DLP.',
            ]);
        }
        $this->walk($classification, $payload, '', 0, $keys, $values, $findings);
        if ($findings !== []) {
            throw ValidationException::withMessages([
                'input_payload' => 'Pakiet AI zawiera dane lub pola zabronione przez politykę DLP: '.implode(', ', array_slice($findings, 0, 5)).'.',
            ]);
        }

        return [
            'classification' => $classification,
            'bytes' => $bytes,
            'keys_scanned' => $keys,
            'values_scanned' => $values,
            'direct_identifiers_detected' => false,
            'scanner_version' => 'clinic-ai-dlp.v2',
        ];
    }

    private function walk(
        string $classification,
        mixed $value,
        string $path,
        int $depth,
        int &$keys,
        int &$values,
        array &$findings,
    ): void {
        if ($depth > 12 || $keys > 5000 || $values > 10000) {
            $findings[] = $path === '' ? 'payload_complexity' : $path.'.payload_complexity';

            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $normalized = strtolower((string) $key);
                $childPath = $path === '' ? $normalized : $path.'.'.$normalized;
                $keys++;
                if (in_array($normalized, self::FORBIDDEN_KEYS, true)) {
                    $findings[] = $childPath;
                }
                if (! is_int($key) && $classification !== 'ai_output'
                    && ! in_array($normalized, self::ALLOWED_KEYS[$classification], true)) {
                    $findings[] = 'unsupported_field:'.$childPath;
                }
                $this->walk($classification, $child, $childPath, $depth + 1, $keys, $values, $findings);
            }

            return;
        }

        $values++;
        if (! is_string($value) || $value === '') {
            return;
        }

        if (strlen($value) > 4000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
            || filter_var($value, FILTER_VALIDATE_EMAIL)
            || preg_match('/\b\d{11}\b/u', $value) === 1
            || preg_match('/\b(?:\+?48[ -]?)?(?:\d[ -]?){9}\b/u', $value) === 1
            || preg_match('/\b[A-Z]{1,4}[- ]?\d{6,12}\b/u', $value) === 1) {
            $findings[] = $path === '' ? 'value' : $path;
        }
    }
}
