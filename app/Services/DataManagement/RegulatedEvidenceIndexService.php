<?php

namespace App\Services\DataManagement;

use App\Models\Study;
use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RegulatedEvidenceIndexService
{
    /** @return array<string, mixed> */
    public function forStudy(Study $study): array
    {
        $collections = [];
        foreach ($this->descriptors() as $key => $descriptor) {
            $collections[$key] = $this->collection($study, $descriptor);
        }

        return $this->envelope($study->uuid, $collections);
    }

    /** @return array<string, mixed> */
    public function empty(?string $studyUuid = null, string $reason = 'source_scope_not_available'): array
    {
        $collections = [];
        foreach ($this->descriptors() as $key => $descriptor) {
            $collections[$key] = $this->emptyCollection($descriptor, false, $reason);
        }

        return $this->envelope($studyUuid, $collections);
    }

    /** @param array<string, mixed> $index
     * @return array<int, string>
     */
    public function verificationErrors(array $index): array
    {
        $errors = [];
        if (($index['contract'] ?? null) !== 'clinic-regulated-evidence-index.v1') {
            $errors[] = 'Unsupported regulated evidence index contract.';
        }

        $collections = $index['collections'] ?? null;
        if (! is_array($collections)) {
            $errors[] = 'Regulated evidence collections are missing.';
            $collections = [];
        }

        $expectedDescriptors = $this->descriptors();
        foreach ($expectedDescriptors as $name => $descriptor) {
            if (! array_key_exists($name, $collections)) {
                $errors[] = "Regulated evidence collection {$name} is missing.";

                continue;
            }
            if (is_array($collections[$name])
                && (($collections[$name]['profile'] ?? null) !== $descriptor['profile']
                    || ($collections[$name]['source_table'] ?? null) !== $descriptor['table'])) {
                $errors[] = "Regulated evidence collection identity mismatch for {$name}.";
            }
        }
        foreach (array_diff(array_keys($collections), array_keys($expectedDescriptors)) as $name) {
            $errors[] = "Unexpected regulated evidence collection {$name}.";
        }

        $total = 0;
        foreach ($collections as $name => $collection) {
            if (! is_array($collection)) {
                $errors[] = "Invalid regulated evidence collection {$name}.";

                continue;
            }
            $records = $collection['records'] ?? null;
            if (! is_array($records)) {
                $errors[] = "Invalid regulated evidence records for {$name}.";
                $records = [];
            }
            $available = $collection['available'] ?? null;
            if (! is_bool($available)
                || ($available && ($collection['unavailable_reason'] ?? null) !== null)
                || (! $available && $records !== [])) {
                $errors[] = "Invalid regulated evidence availability state for {$name}.";
            }
            $recordCount = count($records);
            $total += $recordCount;
            if (($collection['record_count'] ?? null) !== $recordCount) {
                $errors[] = "Regulated evidence count mismatch for {$name}.";
            }
            $recordsHash = hash('sha256', CanonicalJson::encode($records));
            if (! isset($collection['records_sha256'])
                || ! hash_equals((string) $collection['records_sha256'], $recordsHash)) {
                $errors[] = "Regulated evidence records hash mismatch for {$name}.";
            }
            $collectionHash = $collection['collection_sha256'] ?? null;
            unset($collection['collection_sha256']);
            $expectedCollectionHash = hash('sha256', CanonicalJson::encode($collection));
            if (! is_string($collectionHash) || ! hash_equals($collectionHash, $expectedCollectionHash)) {
                $errors[] = "Regulated evidence collection hash mismatch for {$name}.";
            }

            foreach ($records as $record) {
                if (! is_array($record)) {
                    $errors[] = "Invalid regulated evidence record for {$name}.";

                    continue;
                }
                if (! is_string($record['uuid'] ?? null) || ! Str::isUuid($record['uuid'])) {
                    $errors[] = "Invalid regulated evidence UUID for {$name}.";
                }
                if (! is_array($record['status'] ?? null)
                    || ! is_array($record['hashes'] ?? null)
                    || ! is_array($record['lineage'] ?? null)) {
                    $errors[] = "Invalid regulated evidence record shape for {$name}.";
                }
                foreach (($record['hashes'] ?? []) as $field => $hash) {
                    if (! is_string($hash) || ! preg_match('/^[0-9a-f]{64}$/', $hash)) {
                        $errors[] = "Invalid regulated evidence hash {$field} for {$name}.";
                    }
                }
            }
        }

        if (($index['total_records'] ?? null) !== $total) {
            $errors[] = 'Regulated evidence total count mismatch.';
        }
        $indexHash = $index['index_sha256'] ?? null;
        unset($index['index_sha256']);
        $expectedIndexHash = hash('sha256', CanonicalJson::encode($index));
        if (! is_string($indexHash) || ! hash_equals($indexHash, $expectedIndexHash)) {
            $errors[] = 'Regulated evidence index hash mismatch.';
        }

        return array_values(array_unique($errors));
    }

    /** @param array<string, mixed> $descriptor
     * @return array<string, mixed>
     */
    private function collection(Study $study, array $descriptor): array
    {
        $table = $descriptor['table'];
        $dependencies = array_merge([$table], $descriptor['dependencies'] ?? []);
        foreach ($dependencies as $dependency) {
            if (! Schema::hasTable($dependency)) {
                return $this->emptyCollection($descriptor, false, 'table_or_scope_not_deployed');
            }
        }

        $columns = array_fill_keys(Schema::getColumnListing($table), true);
        $scope = $descriptor['scope'] ?? ['type' => 'direct', 'study_column' => 'study_id'];
        if ($scope['type'] === 'direct' && ! isset($columns[$scope['study_column']])) {
            return $this->emptyCollection($descriptor, false, 'study_scope_not_deployed');
        }

        $fields = array_values(array_unique(array_merge(
            ['id', 'uuid'],
            $descriptor['state_fields'] ?? [],
            $descriptor['hash_fields'] ?? [],
            $descriptor['lineage_fields'] ?? [],
        )));
        $fields = array_values(array_filter($fields, fn (string $field): bool => isset($columns[$field])));
        if (! in_array('id', $fields, true) || ! in_array('uuid', $fields, true)) {
            return $this->emptyCollection($descriptor, false, 'record_identity_not_deployed');
        }

        $query = DB::table($table.' as evidence');
        if (! $this->scopeToStudy($query, $scope, $study->id)) {
            return $this->emptyCollection($descriptor, false, 'study_scope_not_deployed');
        }
        $rows = $query->orderBy('evidence.id')->get(
            array_map(fn (string $field): string => 'evidence.'.$field.' as '.$field, $fields),
        );

        $records = $rows->map(function (object $row) use ($descriptor): array {
            $values = (array) $row;

            return [
                'record_id' => (int) $values['id'],
                'uuid' => (string) $values['uuid'],
                'status' => $this->selectedValues($values, $descriptor['state_fields'] ?? []),
                'hashes' => $this->selectedValues($values, $descriptor['hash_fields'] ?? [], true),
                'lineage' => $this->selectedValues($values, $descriptor['lineage_fields'] ?? []),
            ];
        })->all();

        return $this->sealCollection([
            'profile' => $descriptor['profile'],
            'source_table' => $table,
            'available' => true,
            'unavailable_reason' => null,
            'record_count' => count($records),
            'records_sha256' => hash('sha256', CanonicalJson::encode($records)),
            'records' => $records,
        ]);
    }

    /** @param array<string, mixed> $scope */
    private function scopeToStudy(Builder $query, array $scope, int $studyId): bool
    {
        if ($scope['type'] === 'direct') {
            $query->where('evidence.'.$scope['study_column'], $studyId);

            return true;
        }

        foreach ($scope['joins'] ?? [] as $join) {
            $query->join($join['table'].' as '.$join['alias'], $join['first'], '=', $join['second']);
        }
        if (! isset($scope['study_column'])) {
            return false;
        }
        $query->where($scope['study_column'], $studyId);

        return true;
    }

    /** @param array<string, mixed> $values
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    private function selectedValues(array $values, array $fields, bool $hashesOnly = false): array
    {
        $selected = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $values) || $values[$field] === null) {
                continue;
            }
            $value = $values[$field];
            $selected[$field] = $hashesOnly && is_string($value) ? strtolower($value) : $value;
        }

        return $selected;
    }

    /** @param array<string, mixed> $descriptor
     * @return array<string, mixed>
     */
    private function emptyCollection(array $descriptor, bool $available, ?string $reason): array
    {
        return $this->sealCollection([
            'profile' => $descriptor['profile'],
            'source_table' => $descriptor['table'],
            'available' => $available,
            'unavailable_reason' => $reason,
            'record_count' => 0,
            'records_sha256' => hash('sha256', CanonicalJson::encode([])),
            'records' => [],
        ]);
    }

    /** @param array<string, mixed> $collection
     * @return array<string, mixed>
     */
    private function sealCollection(array $collection): array
    {
        $collection['collection_sha256'] = hash('sha256', CanonicalJson::encode($collection));

        return $collection;
    }

    /** @param array<string, array<string, mixed>> $collections
     * @return array<string, mixed>
     */
    private function envelope(?string $studyUuid, array $collections): array
    {
        $index = [
            'contract' => 'clinic-regulated-evidence-index.v1',
            'study_uuid' => $studyUuid,
            'collections' => $collections,
            'total_records' => collect($collections)->sum(fn (array $collection): int => $collection['record_count']),
        ];
        $index['index_sha256'] = hash('sha256', CanonicalJson::encode($index));

        return $index;
    }

    /** @return array<string, array<string, mixed>> */
    private function descriptors(): array
    {
        $e2bChild = $this->joinedScope(
            'regulated_e2b_transmissions',
            'transmission',
            'transmission.id',
            'evidence.transmission_id',
            'transmission.study_id',
        );
        $pvItem = $this->joinedScope(
            'regulated_pv_reconciliation_runs',
            'reconciliation_run',
            'reconciliation_run.id',
            'evidence.reconciliation_run_id',
            'reconciliation_run.study_id',
        );
        $unblindReview = $this->joinedScope(
            'regulated_emergency_unblind_disclosures',
            'disclosure',
            'disclosure.id',
            'evidence.disclosure_id',
            'disclosure.study_id',
        );
        $monitoringChild = $this->joinedScope(
            'monitoring_findings',
            'finding',
            'finding.id',
            'evidence.monitoring_finding_id',
            'finding.study_id',
        );

        return [
            'common.integration_reconciliation' => $this->direct(
                'common', 'clinical_reconciliation_items', ['status'], ['source_value_sha256'],
                ['clinical_integration_id', 'inbound_clinical_message_id', 'clinical_mapping_version_id', 'subject_id', 'crf_form_instance_id', 'crf_form_id'],
            ),
            'common.participant_evidence' => $this->direct(
                'common', 'participant_evidence_envelopes', ['status'], ['payload_sha256', 'canonical_sha256'],
                ['clinical_integration_id', 'study_site_id', 'subject_id', 'consent_document_id'],
            ),
            'common.medical_coding' => $this->direct(
                'common', 'medical_coding_assignments', ['status'], ['source_term_sha256'],
                ['source_type', 'source_id', 'source_field', 'version', 'terminology_release_id'],
            ),
            'b.safety_case_versions' => $this->direct(
                'B', 'regulated_safety_case_versions', ['version_type'], ['payload_sha256'],
                ['safety_case_id', 'source_followup_id', 'version'],
            ),
            'b.susar_snapshots' => $this->direct(
                'B', 'regulated_susar_snapshots', ['decision'], ['payload_sha256'],
                ['safety_case_version_id'],
            ),
            'b.e2b_transmissions' => $this->direct(
                'B', 'regulated_e2b_transmissions', ['status', 'validation_status'], ['payload_sha256', 'source_snapshot_sha256'],
                ['safety_case_id', 'safety_followup_id', 'safety_case_version_id', 'susar_snapshot_id'],
            ),
            'b.e2b_outbox' => $this->joined(
                'B', 'regulated_e2b_outbox', ['status'], [], ['transmission_id', 'sequence'], $e2bChild,
            ),
            'b.e2b_receipts' => $this->joined(
                'B', 'regulated_e2b_receipts', ['receipt_type'], ['request_body_sha256', 'signature_sha256', 'receipt_sha256'],
                ['transmission_id', 'sequence'], $e2bChild,
            ),
            'b.pv_reconciliations' => $this->direct(
                'B', 'regulated_pv_reconciliations', ['status'], ['evidence_sha256'], [],
            ),
            'b.pv_reconciliation_runs' => $this->direct(
                'B', 'regulated_pv_reconciliation_runs', ['status'], ['source_snapshot_sha256'], [],
            ),
            'b.pv_reconciliation_items' => $this->joined(
                'B', 'regulated_pv_reconciliation_items', ['status', 'discrepancy_type'], ['source_line_sha256', 'resolution_evidence_sha256'],
                ['reconciliation_run_id', 'sequence', 'safety_case_version_id', 'e2b_transmission_id'], $pvItem,
            ),
            'b.imp_shipments' => $this->direct(
                'B', 'regulated_imp_shipments', ['status'],
                ['dispatch_sha256', 'receipt_sha256', 'temperature_sha256', 'quarantine_decision_sha256'],
                ['imp_batch_id', 'destination_site_id'],
            ),
            'b.imp_supply_events' => $this->direct(
                'B', 'regulated_imp_supply_events', ['event_type'], ['previous_event_sha256', 'event_sha256'],
                ['imp_shipment_id', 'sequence'],
            ),
            'b.imp_accountability' => $this->direct(
                'B', 'regulated_imp_accountability', ['action'], ['witness_evidence_sha256', 'previous_event_sha256', 'event_sha256'],
                ['kit_id', 'subject_id', 'study_site_id', 'sequence'],
            ),
            'b.imp_reconciliations' => $this->direct(
                'B', 'regulated_imp_reconciliations', ['status'], ['snapshot_sha256'],
                ['study_site_id', 'imp_batch_id', 'reconciliation_type'],
            ),
            'b.emergency_unblind_disclosures' => $this->direct(
                'B', 'regulated_emergency_unblind_disclosures', [], ['payload_sha256'], ['randomization_id'],
            ),
            'b.emergency_unblind_reviews' => $this->joined(
                'B', 'regulated_emergency_unblind_reviews', ['decision'], ['payload_sha256'], ['disclosure_id'], $unblindReview,
            ),
            'c.execution_releases' => $this->direct(
                'C', 'regulated_execution_releases', ['status', 'plan_type'], ['manifest_sha256'],
                ['plan_version_id', 'study_build_release_id', 'version'],
            ),
            'c.device_units' => $this->direct(
                'C', 'regulated_device_units', ['status', 'role'], ['ledger_hash'],
                ['device_id', 'study_site_id', 'execution_release_id', 'current_subject_id'],
            ),
            'c.device_unit_events' => $this->direct(
                'C', 'regulated_device_unit_events', ['action'], ['previous_hash', 'event_hash'],
                ['device_unit_id', 'study_site_id', 'execution_release_id', 'subject_id', 'sequence'],
            ),
            'c.device_incidents' => $this->direct(
                'C', 'regulated_device_incidents', ['status', 'reportability', 'severity'], [],
                ['device_id', 'subject_id', 'study_site_id', 'execution_release_id'],
            ),
            'c.mdr_safety_versions' => $this->direct(
                'C', 'regulated_mdr_safety_versions', ['classification', 'version_type'], ['payload_sha256'],
                ['study_site_id', 'execution_release_id', 'device_incident_id', 'device_id', 'device_unit_id', 'version'],
            ),
            'c.mdr_reportability' => $this->direct(
                'C', 'regulated_mdr_reportability_snapshots', ['reportability', 'classification'], ['payload_sha256'],
                ['study_site_id', 'execution_release_id', 'mdr_safety_version_id', 'device_incident_id'],
            ),
            'c.mdr_capas' => $this->direct(
                'C', 'regulated_mdr_capas', ['status'], ['definition_sha256'],
                ['study_site_id', 'execution_release_id', 'reportability_snapshot_id', 'sequence'],
            ),
            'c.mdr_capa_actions' => $this->direct(
                'C', 'regulated_mdr_capa_actions', ['status', 'action_type'], ['completion_sha256'], ['capa_id', 'sequence'],
            ),
            'c.mdr_capa_effectiveness' => $this->direct(
                'C', 'regulated_mdr_capa_effectiveness_reviews', ['outcome'], ['payload_sha256'], ['capa_id', 'sequence'],
            ),
            'd.specimens' => $this->direct(
                'D', 'regulated_specimens', ['status'], ['custody_hash', 'volume_hash'],
                ['subject_id', 'study_site_id', 'parent_specimen_id', 'execution_release_id'],
            ),
            'd.specimen_chain' => $this->direct(
                'D', 'regulated_specimen_chain', ['event_type'], ['previous_hash', 'event_hash'],
                ['specimen_id', 'study_site_id', 'execution_release_id'],
            ),
            'd.specimen_volume_events' => $this->direct(
                'D', 'regulated_specimen_volume_events', ['action'], ['previous_hash', 'event_hash'],
                ['specimen_id', 'study_site_id', 'execution_release_id', 'related_specimen_id', 'sequence'],
            ),
            'd.assays' => $this->direct(
                'D', 'regulated_assays', ['status'], ['definition_sha256'],
                ['execution_release_id', 'plan_version_id', 'plan_endpoint_id', 'version'],
            ),
            'd.lab_runs' => $this->direct(
                'D', 'regulated_lab_runs', ['status'], [],
                ['study_site_id', 'specimen_id', 'analyzer_id', 'assay_id', 'execution_release_id'],
            ),
            'd.lab_qc_results' => $this->direct(
                'D', 'regulated_lab_qc_results', ['passed'], [], ['lab_run_id', 'sequence'],
            ),
            'd.lab_qc_decisions' => $this->direct(
                'D', 'regulated_lab_qc_decisions', ['decision'], [], ['lab_run_id', 'version'],
            ),
            'd.ivdr_result_sources' => $this->direct(
                'D', 'regulated_ivdr_result_sources', ['status', 'source_mode'], ['source_payload_sha256', 'snapshot_sha256'],
                ['study_site_id', 'execution_release_id', 'plan_version_id', 'plan_endpoint_id', 'lab_run_id', 'specimen_id', 'clinical_integration_id', 'inbound_clinical_message_id', 'clinical_mapping_version_id'],
            ),
            'd.performance_results' => $this->direct(
                'D', 'regulated_performance_results', ['validity', 'interpretation'], ['source_payload_sha256'],
                ['specimen_id', 'study_site_id', 'execution_release_id', 'result_source_id', 'lab_run_id', 'plan_endpoint_id', 'qc_decision_id'],
            ),
            'd.ivdr_analysis_snapshots' => $this->direct(
                'D', 'regulated_ivdr_analysis_snapshots', ['status'], ['snapshot_sha256'],
                ['execution_release_id', 'plan_version_id', 'plan_endpoint_id', 'version'],
            ),
            'monitoring.plan_releases' => $this->direct(
                'monitoring', 'monitoring_plan_releases', ['status'], ['plan_sha256'],
                ['study_build_release_id', 'version'],
            ),
            'monitoring.risk_snapshots' => $this->direct(
                'monitoring', 'monitoring_risk_snapshots', ['risk_level'], ['snapshot_sha256'],
                ['study_site_id', 'monitoring_plan_release_id', 'study_build_release_id', 'scope_key'],
            ),
            'monitoring.findings' => $this->direct(
                'monitoring', 'monitoring_findings', ['status', 'severity', 'category'], ['last_event_hash'],
                ['study_site_id', 'monitoring_plan_release_id', 'risk_snapshot_id', 'finding_number', 'lifecycle_version'],
            ),
            'monitoring.finding_events' => $this->joined(
                'monitoring', 'monitoring_finding_events', ['action', 'status_after'], ['previous_hash', 'event_hash'],
                ['monitoring_finding_id', 'sequence', 'lifecycle_version'], $monitoringChild,
            ),
            'monitoring.capa_actions' => $this->joined(
                'monitoring', 'monitoring_capa_actions', ['status', 'action_type'], ['completion_evidence_sha256'],
                ['monitoring_finding_id', 'sequence', 'lifecycle_version'], $monitoringChild,
            ),
        ];
    }

    /** @param array<int, string> $states
     * @param  array<int, string>  $hashes
     * @param  array<int, string>  $lineage
     * @return array<string, mixed>
     */
    private function direct(string $profile, string $table, array $states, array $hashes, array $lineage): array
    {
        return [
            'profile' => $profile,
            'table' => $table,
            'state_fields' => $states,
            'hash_fields' => $hashes,
            'lineage_fields' => $lineage,
            'scope' => ['type' => 'direct', 'study_column' => 'study_id'],
        ];
    }

    /** @param array<int, string> $states
     * @param  array<int, string>  $hashes
     * @param  array<int, string>  $lineage
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private function joined(string $profile, string $table, array $states, array $hashes, array $lineage, array $scope): array
    {
        return [
            'profile' => $profile,
            'table' => $table,
            'state_fields' => $states,
            'hash_fields' => $hashes,
            'lineage_fields' => $lineage,
            'scope' => $scope,
            'dependencies' => $scope['dependencies'],
        ];
    }

    /** @return array<string, mixed> */
    private function joinedScope(
        string $table,
        string $alias,
        string $first,
        string $second,
        string $studyColumn,
    ): array {
        return [
            'type' => 'joined',
            'dependencies' => [$table],
            'joins' => [[
                'table' => $table,
                'alias' => $alias,
                'first' => $first,
                'second' => $second,
            ]],
            'study_column' => $studyColumn,
        ];
    }
}
