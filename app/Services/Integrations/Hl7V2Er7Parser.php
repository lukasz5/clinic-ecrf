<?php

namespace App\Services\Integrations;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Hl7V2Er7Parser
{
    public function parse(string $body): array
    {
        $body = trim($body, "\x0B\x1C\r\n");
        $body = str_replace(["\r\n", "\n"], "\r", $body);
        $segments = array_values(array_filter(explode("\r", $body), static fn (string $segment): bool => $segment !== ''));
        if ($segments === [] || ! str_starts_with($segments[0], 'MSH')) {
            throw ValidationException::withMessages(['hl7' => 'HL7 v2 message must start with an MSH segment.']);
        }
        if (count($segments) > (int) config('clinic.hl7_gate.hl7_v2_max_segments', 2000)) {
            throw ValidationException::withMessages(['hl7' => 'HL7 v2 message exceeds the segment limit.']);
        }

        $separator = $segments[0][3] ?? '';
        if ($separator === '' || ctype_alnum($separator)) {
            throw ValidationException::withMessages(['hl7' => 'MSH field separator is invalid.']);
        }

        $parsed = [];
        foreach ($segments as $line => $segment) {
            $fields = explode($separator, $segment);
            if (count($fields) > (int) config('clinic.hl7_gate.hl7_v2_max_fields', 250)) {
                throw ValidationException::withMessages(['hl7' => 'HL7 v2 segment '.($line + 1).' exceeds the field limit.']);
            }
            $name = $fields[0] ?? '';
            if (preg_match('/^[A-Z0-9]{3}$/', $name) !== 1) {
                throw ValidationException::withMessages(['hl7' => 'HL7 v2 segment '.($line + 1).' has an invalid identifier.']);
            }
            $parsed[] = ['name' => $name, 'fields' => array_slice($fields, 1)];
        }

        $msh = $parsed[0]['fields'];
        $messageType = (string) ($msh[7] ?? '');
        $controlId = (string) ($msh[8] ?? '');
        $version = (string) ($msh[10] ?? '');
        $componentSeparator = (string) (($msh[0] ?? '')[0] ?? '^');
        if ($messageType === '' || $controlId === '' || preg_match('/^[A-Za-z0-9._:-]{1,255}$/', $controlId) !== 1) {
            throw ValidationException::withMessages(['hl7' => 'MSH-9 message type and MSH-10 control ID are required.']);
        }

        $observations = [];
        $subjectTokens = [];
        $pidSegmentCount = 0;
        $hasDirectIdentifiers = false;
        $hasUnapprovedFields = false;
        $policyErrors = [];
        foreach ($parsed as $segment) {
            if ($segment['name'] === 'PID') {
                $pidSegmentCount++;
                $pid = $segment['fields'];
                $identifier = (string) ($pid[2] ?? '');
                $components = explode($componentSeparator, $identifier);
                $namespace = (string) ($components[3] ?? '');
                $token = (string) ($components[0] ?? '');
                $nonEmptyComponents = array_keys(array_filter(
                    $components,
                    static fn (mixed $value): bool => trim((string) $value) !== '',
                ));
                if ($namespace === 'CLINIC_SUBJECT'
                    && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $token) === 1
                    && $nonEmptyComponents === [0, 3]
                    && ! str_contains($identifier, '~')) {
                    $subjectTokens[] = $token;
                } elseif ($identifier !== '') {
                    $hasDirectIdentifiers = true;
                    $policyErrors[] = ['code' => 'pid-identifier-not-tokenized', 'segment' => 'PID', 'field' => 3];
                }
                foreach ($pid as $fieldIndex => $field) {
                    // PID-1 is the set ID and PID-3 may contain only the
                    // CLINIC_SUBJECT token defined above. Every other populated
                    // PID field is quarantined as direct identity.
                    if (! in_array($fieldIndex, [0, 2], true) && trim((string) $field) !== '') {
                        $hasDirectIdentifiers = true;
                        $policyErrors[] = ['code' => 'pid-direct-identity', 'segment' => 'PID', 'field' => $fieldIndex + 1];
                    }
                }
            }
            if ($segment['name'] === 'NK1' && collect(array_slice($segment['fields'], 1))
                ->contains(fn (mixed $field): bool => trim((string) $field) !== '')) {
                $hasDirectIdentifiers = true;
                $policyErrors[] = ['code' => 'next-of-kin-identity', 'segment' => 'NK1'];
            }
            if ($segment['name'] === 'PV1' && collect(array_slice($segment['fields'], 1))
                ->contains(fn (mixed $field): bool => trim((string) $field) !== '')) {
                $hasDirectIdentifiers = true;
                $policyErrors[] = ['code' => 'encounter-or-provider-identity', 'segment' => 'PV1'];
            }
            if ($segment['name'] === 'ORC' && trim((string) ($segment['fields'][11] ?? '')) !== '') {
                $hasDirectIdentifiers = true;
                $policyErrors[] = ['code' => 'provider-identity', 'segment' => 'ORC', 'field' => 12];
            }
            if ($segment['name'] === 'OBR'
                && (trim((string) ($segment['fields'][15] ?? '')) !== ''
                    || trim((string) ($segment['fields'][27] ?? '')) !== '')) {
                $hasDirectIdentifiers = true;
                $policyErrors[] = ['code' => 'provider-identity', 'segment' => 'OBR'];
            }
            if ($segment['name'] === 'OBR') {
                foreach ($segment['fields'] as $fieldIndex => $field) {
                    // Controlled ORU subset: set ID, placer/filler IDs,
                    // observation code, clinically relevant timestamps/status.
                    if (! in_array($fieldIndex, [0, 1, 2, 3, 6, 21, 24], true)
                        && trim((string) $field) !== '') {
                        $hasUnapprovedFields = true;
                        $policyErrors[] = ['code' => 'obr-field-not-allowed', 'segment' => 'OBR', 'field' => $fieldIndex + 1];
                    }
                }
            }
            if ($segment['name'] === 'NTE' && collect($segment['fields'])
                ->contains(fn (mixed $field): bool => trim((string) $field) !== '')) {
                $hasDirectIdentifiers = true;
                $policyErrors[] = ['code' => 'uncontrolled-narrative', 'segment' => 'NTE'];
            }
            if ($segment['name'] === 'OBX') {
                $fields = $segment['fields'];
                foreach ([15, 22, 24] as $providerFieldIndex) {
                    if (trim((string) ($fields[$providerFieldIndex] ?? '')) !== '') {
                        $hasDirectIdentifiers = true;
                        $policyErrors[] = ['code' => 'provider-identity', 'segment' => 'OBX', 'field' => $providerFieldIndex + 1];
                    }
                }
                foreach ($fields as $fieldIndex => $field) {
                    if (! in_array($fieldIndex, [0, 1, 2, 3, 4, 5, 6, 7, 8, 10, 13], true)
                        && trim((string) $field) !== '') {
                        $hasUnapprovedFields = true;
                        $policyErrors[] = ['code' => 'obx-field-not-allowed', 'segment' => 'OBX', 'field' => $fieldIndex + 1];
                    }
                }
                $identifier = explode($componentSeparator, (string) ($fields[2] ?? ''));
                $observations[] = [
                    'set_id' => $fields[0] ?? null,
                    'value_type' => $fields[1] ?? null,
                    'code' => $identifier[0] ?? null,
                    'display' => $identifier[1] ?? null,
                    'code_system' => $identifier[2] ?? null,
                    'value' => $fields[4] ?? null,
                    'unit' => $fields[5] ?? null,
                    'reference_range' => $fields[6] ?? null,
                    'abnormal_flags' => $fields[7] ?? null,
                    'result_status' => $fields[10] ?? null,
                    'observed_at' => $fields[13] ?? null,
                ];
            }
        }
        $subjectTokens = array_values(array_unique($subjectTokens));
        if ($pidSegmentCount !== 1 || count($subjectTokens) !== 1) {
            $policyErrors[] = ['code' => 'subject-token-cardinality', 'segment' => 'PID'];
        }

        return [
            'standard' => 'HL7 v2 ER7',
            'version' => $version,
            'message_type' => $messageType,
            'control_id' => $controlId,
            'sending_application' => $msh[1] ?? null,
            'sending_facility' => $msh[2] ?? null,
            'subject_token' => count($subjectTokens) === 1 ? $subjectTokens[0] : null,
            'subject_tokens' => $subjectTokens,
            'pid_segment_count' => $pidSegmentCount,
            'has_direct_identifiers' => $hasDirectIdentifiers,
            'has_unapproved_fields' => $hasUnapprovedFields,
            'policy_errors' => array_values(array_unique($policyErrors, SORT_REGULAR)),
            'observations' => $observations,
            'segments' => $parsed,
        ];
    }

    public function acknowledgement(array $parsed, string $code, string $message): string
    {
        $controlId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string) ($parsed['control_id'] ?? 'UNKNOWN')) ?: 'UNKNOWN';
        $messageType = explode('^', (string) ($parsed['message_type'] ?? 'ORU^R01'));
        $trigger = $messageType[1] ?? 'R01';
        $safeMessage = str_replace(["\r", "\n", '|'], [' ', ' ', '/'], $message);

        return 'MSH|^~\\&|CLINIC|ECRF|'
            .($parsed['sending_application'] ?? '').'|'.($parsed['sending_facility'] ?? '').'|'
            .now('UTC')->format('YmdHis').'||ACK^'.$trigger.'|'.Str::uuid()."|P|2.5.1\r"
            .'MSA|'.$code.'|'.$controlId.'|'.$safeMessage."\r";
    }
}
