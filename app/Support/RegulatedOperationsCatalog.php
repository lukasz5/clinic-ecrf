<?php

namespace App\Support;

final class RegulatedOperationsCatalog
{
    /**
     * Explicit allow-list for operational read models. Every selected column is
     * intentionally non-payload data; encrypted narratives, treatment arms,
     * allocation codes, signatures and source payloads never enter the query.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function resources(): array
    {
        return [
            'b-safety-versions' => self::resource(
                'B', 'Bezpieczeństwo CTR/PV', 'Wersje safety v2', 'pv_any',
                'regulated_safety_case_versions as item', 'item.study_id', 'subjects.study_site_id', 'item.recorded_at',
                [
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'item.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('cases.case_number', "@'recorded'", '@NULL', 'item.created_by', 'item.payload_sha256', 'subjects.study_site_id'),
                [
                    'version' => 'item.version', 'version_type' => 'item.version_type',
                    'schema_version' => 'item.schema_version', 'recorded_at' => 'item.recorded_at',
                ],
            ),
            'b-safety-assessments' => self::resource(
                'B', 'Bezpieczeństwo CTR/PV', 'Oceny investigator/sponsor', 'pv_any',
                'regulated_safety_assessments as item', 'versions.study_id', 'subjects.study_site_id', 'item.assessed_at',
                [
                    ['join', 'regulated_safety_case_versions as versions', 'versions.id', '=', 'item.safety_case_version_id'],
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'versions.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [['not_null', 'item.safety_case_version_id']],
                self::columns('cases.case_number', "@'assessed'", '@NULL', 'item.assessed_by', 'item.payload_sha256', 'subjects.study_site_id'),
                [
                    'assessment_type' => 'item.assessment_type', 'serious' => 'item.serious',
                    'causality' => 'item.causality', 'expectedness' => 'item.expectedness',
                    'assessed_at' => 'item.assessed_at', 'version_uuid' => 'versions.uuid',
                ],
            ),
            'b-medical-reviews' => self::resource(
                'B', 'Bezpieczeństwo CTR/PV', 'Niezależne przeglądy medyczne', 'pv_any',
                'regulated_safety_medical_reviews as item', 'versions.study_id', 'subjects.study_site_id', 'item.reviewed_at',
                [
                    ['join', 'regulated_safety_case_versions as versions', 'versions.id', '=', 'item.safety_case_version_id'],
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'versions.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('cases.case_number', 'item.decision', '@NULL', 'item.reviewed_by', 'item.payload_sha256', 'subjects.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'reviewed_at' => 'item.reviewed_at',
                    'version_uuid' => 'versions.uuid',
                ],
            ),
            'b-susar-snapshots' => self::resource(
                'B', 'Bezpieczeństwo CTR/PV', 'Snapshoty SUSAR i terminy', 'pv_any',
                'regulated_susar_snapshots as item', 'item.study_id', 'subjects.study_site_id', 'item.finalized_at',
                [
                    ['join', 'regulated_safety_case_versions as versions', 'versions.id', '=', 'item.safety_case_version_id'],
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'versions.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('cases.case_number', 'item.decision', 'item.initial_due_at', 'item.finalized_by', 'item.payload_sha256', 'subjects.study_site_id'),
                [
                    'fatal_or_life_threatening' => 'item.fatal_or_life_threatening',
                    'follow_up_due_at' => 'item.follow_up_due_at',
                    'deadline_policy_version' => 'item.deadline_policy_version',
                    'finalized_at' => 'item.finalized_at', 'version_uuid' => 'versions.uuid',
                ],
            ),
            'b-e2b-transmissions' => self::resource(
                'B', 'E2B i reconciliation', 'Transmisje E2B(R3)', 'e2b_global',
                'regulated_e2b_transmissions as item', 'item.study_id', 'subjects.study_site_id', 'item.created_at',
                [
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'item.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('item.message_identifier', 'item.status', 'item.next_attempt_at', '@COALESCE(item.approved_by, item.created_by)', 'item.payload_sha256', 'subjects.study_site_id'),
                [
                    'report_type' => 'item.report_type', 'validation_status' => 'item.validation_status',
                    'attempts' => 'item.attempts', 'ack_code' => 'item.ack_code',
                    'queued_at' => 'item.queued_at', 'acknowledged_at' => 'item.acknowledged_at',
                    'source_snapshot_sha256' => 'item.source_snapshot_sha256',
                ],
            ),
            'b-e2b-outbox' => self::resource(
                'B', 'E2B i reconciliation', 'Transactional outbox E2B', 'e2b_global',
                'regulated_e2b_outbox as item', 'transmissions.study_id', 'subjects.study_site_id', 'item.created_at',
                [
                    ['join', 'regulated_e2b_transmissions as transmissions', 'transmissions.id', '=', 'item.transmission_id'],
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'transmissions.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('transmissions.message_identifier', 'item.status', 'item.available_at', '@NULL', 'transmissions.payload_sha256', 'subjects.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'attempts' => 'item.attempts',
                    'max_attempts' => 'item.max_attempts', 'lease_expires_at' => 'item.lease_expires_at',
                    'delivered_at' => 'item.delivered_at', 'dead_lettered_at' => 'item.dead_lettered_at',
                ],
            ),
            'b-e2b-receipts' => self::resource(
                'B', 'E2B i reconciliation', 'Potwierdzenia adaptera E2B', 'e2b_global',
                'regulated_e2b_receipts as item', 'transmissions.study_id', 'subjects.study_site_id', 'item.received_at',
                [
                    ['join', 'regulated_e2b_transmissions as transmissions', 'transmissions.id', '=', 'item.transmission_id'],
                    ['join', 'regulated_safety_cases as cases', 'cases.id', '=', 'transmissions.safety_case_id'],
                    ['join', 'subjects', 'subjects.id', '=', 'cases.subject_id'],
                ],
                [],
                self::columns('transmissions.message_identifier', 'item.receipt_type', '@NULL', '@NULL', 'item.receipt_sha256', 'subjects.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'adapter_identifier' => 'item.adapter_identifier',
                    'signed_at' => 'item.signed_at', 'received_at' => 'item.received_at',
                    'request_body_sha256' => 'item.request_body_sha256',
                    'signature_sha256' => 'item.signature_sha256',
                ],
            ),
            'b-pv-reconciliation-runs' => self::resource(
                'B', 'E2B i reconciliation', 'Uzgodnienia PV v2', 'pv_global',
                'regulated_pv_reconciliation_runs as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.source_system', 'item.status', '@NULL', 'item.performed_by', 'item.source_snapshot_sha256', '@NULL'),
                [
                    'period_from' => 'item.period_from', 'period_to' => 'item.period_to',
                    'line_count' => 'item.line_count', 'unresolved_count' => 'item.unresolved_count',
                    'signature_algorithm' => 'item.signature_algorithm', 'approved_at' => 'item.approved_at',
                ],
            ),
            'b-pv-reconciliation-items' => self::resource(
                'B', 'E2B i reconciliation', 'Rozbieżności PV v2', 'pv_global',
                'regulated_pv_reconciliation_items as item', 'runs.study_id', null, 'item.created_at',
                [['join', 'regulated_pv_reconciliation_runs as runs', 'runs.id', '=', 'item.reconciliation_run_id']],
                [],
                self::columns('item.case_number', 'item.status', 'item.due_at', 'item.owner_id', 'item.source_line_sha256', '@NULL'),
                [
                    'sequence' => 'item.sequence', 'discrepancy_type' => 'item.discrepancy_type',
                    'resolution_code' => 'item.resolution_code',
                    'resolution_evidence_sha256' => 'item.resolution_evidence_sha256',
                    'resolved_at' => 'item.resolved_at', 'run_uuid' => 'runs.uuid',
                ],
            ),
            'b-reporting-packages' => self::resource(
                'B', 'E2B i reconciliation', 'Pakiety DSUR/ASR', 'pv_global',
                'regulated_reporting_packages as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.package_type', 'item.status', '@NULL', 'item.prepared_by', 'item.snapshot_sha256', '@NULL'),
                [
                    'reporting_period_from' => 'item.reporting_period_from',
                    'reporting_period_to' => 'item.reporting_period_to',
                    'data_cutoff_at' => 'item.data_cutoff_at', 'approved_at' => 'item.approved_at',
                ],
            ),
            'b-rtms-kits' => self::resource(
                'B', 'RTSM i IMP', 'Zaślepione zestawy RTSM', 'rtms_operational_any',
                'regulated_rtms_kits as item', 'item.study_id', 'item.study_site_id', 'item.created_at',
                [], [],
                self::columns('item.blinded_label', 'item.status', 'item.expires_at', '@NULL', 'item.supply_binding_sha256', 'item.study_site_id'),
                [
                    'kit_code' => 'item.kit_code', 'lot_number' => 'item.lot_number',
                    'created_at' => 'item.created_at',
                ],
            ),
            'b-rtms-randomizations' => self::resource(
                'B', 'RTSM i IMP', 'Bezpieczny rejestr randomizacji RTSM', 'rtms_operational_any',
                'regulated_rtms_randomizations as item', 'item.study_id', 'item.study_site_id', 'item.randomized_at',
                [], [],
                self::columns('item.randomization_number', 'item.status', '@NULL', '@NULL', 'item.eligibility_snapshot_sha256', 'item.study_site_id'),
                ['randomized_at' => 'item.randomized_at'],
            ),
            'b-rtms-designs' => self::resource(
                'B', 'RTSM i IMP', 'Wersje designu RTSM', 'rtms_unblinded_global',
                'regulated_rtms_designs as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                [
                    'version' => 'item.version', 'profile_snapshot_sha256' => 'item.profile_snapshot_sha256',
                    'build_manifest_sha256' => 'item.build_manifest_sha256', 'approved_at' => 'item.approved_at',
                ],
            ),
            'b-rtms-schedules' => self::resource(
                'B', 'RTSM i IMP', 'Podpisane harmonogramy RTSM', 'rtms_unblinded_global',
                'regulated_rtms_schedules as item', 'item.study_id', null, 'item.created_at',
                [['join', 'regulated_rtms_designs as designs', 'designs.id', '=', 'item.rtms_design_id']],
                [],
                self::columns('item.source_name', 'item.status', '@NULL', 'item.imported_by', 'item.schedule_sha256', '@NULL'),
                [
                    'row_count' => 'item.row_count', 'signature_algorithm' => 'item.signature_algorithm',
                    'signing_key_id' => 'item.signing_key_id', 'design_uuid' => 'designs.uuid',
                    'approved_at' => 'item.approved_at',
                ],
            ),
            'b-rtms-schedule-slots' => self::resource(
                'B', 'RTSM i IMP', 'Sloty harmonogramu RTSM', 'rtms_unblinded_global',
                'regulated_rtms_schedule_slots as item', 'item.study_id', null, 'item.sequence',
                [['join', 'regulated_rtms_schedules as schedules', 'schedules.id', '=', 'item.rtms_schedule_id']],
                [],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.consumed_by', 'item.row_sha256', '@NULL'),
                [
                    'sequence' => 'item.sequence', 'consumed_at' => 'item.consumed_at',
                    'schedule_uuid' => 'schedules.uuid',
                ],
            ),
            'b-imp-products' => self::resource(
                'B', 'RTSM i IMP', 'Produkty IMP', 'imp_global',
                'regulated_imp_products as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.blinded_name', 'item.status', '@NULL', 'item.created_by', '@NULL', '@NULL'),
                ['product_code' => 'item.product_code', 'created_at' => 'item.created_at'],
            ),
            'b-imp-batches' => self::resource(
                'B', 'RTSM i IMP', 'Partie IMP i decyzje QP', 'imp_global',
                'regulated_imp_batches as item', 'item.study_id', null, 'item.created_at',
                [['join', 'regulated_imp_products as products', 'products.id', '=', 'item.imp_product_id']],
                [],
                self::columns('item.batch_number', 'item.qp_status', 'item.expires_at', '@COALESCE(item.qp_decided_by, item.created_by)', 'item.qp_evidence_sha256', '@NULL'),
                [
                    'released_quantity' => 'item.released_quantity', 'product_uuid' => 'products.uuid',
                    'product_name' => 'products.blinded_name', 'qp_decided_at' => 'item.qp_decided_at',
                ],
            ),
            'b-imp-shipments' => self::resource(
                'B', 'RTSM i IMP', 'Wysyłki IMP', 'imp_any',
                'regulated_imp_shipments as item', 'item.study_id', 'item.destination_site_id', 'item.created_at',
                [], [],
                self::columns('item.shipment_number', 'item.status', '@NULL', '@COALESCE(item.received_by, item.dispatched_by)', 'item.dispatch_sha256', 'item.destination_site_id'),
                [
                    'quantity' => 'item.quantity', 'dispatched_at' => 'item.dispatched_at',
                    'received_at' => 'item.received_at', 'temperature_excursion' => 'item.temperature_excursion',
                    'receipt_sha256' => 'item.receipt_sha256', 'temperature_sha256' => 'item.temperature_sha256',
                    'quarantine_decision_sha256' => 'item.quarantine_decision_sha256',
                ],
            ),
            'b-imp-supply-events' => self::resource(
                'B', 'RTSM i IMP', 'Ledger wysyłek IMP', 'imp_any',
                'regulated_imp_supply_events as item', 'item.study_id', 'shipments.destination_site_id', 'item.occurred_at',
                [['join', 'regulated_imp_shipments as shipments', 'shipments.id', '=', 'item.imp_shipment_id']],
                [],
                self::columns('shipments.shipment_number', 'item.event_type', '@NULL', 'item.actor_id', 'item.event_sha256', 'shipments.destination_site_id'),
                [
                    'sequence' => 'item.sequence', 'quantity' => 'item.quantity',
                    'previous_event_sha256' => 'item.previous_event_sha256',
                    'occurred_at' => 'item.occurred_at', 'witnessed_by' => 'item.witnessed_by',
                ],
            ),
            'b-imp-accountability' => self::resource(
                'B', 'RTSM i IMP', 'Ledger rozliczalności IMP', 'imp_any',
                'regulated_imp_accountability as item', 'item.study_id', 'item.study_site_id', 'item.recorded_at',
                [], [],
                self::columns('item.uuid', 'item.action', '@NULL', 'item.recorded_by', 'item.event_sha256', 'item.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'quantity' => 'item.quantity',
                    'balance_after' => 'item.balance_after', 'recorded_at' => 'item.recorded_at',
                ],
            ),
            'b-imp-reconciliations' => self::resource(
                'B', 'RTSM i IMP', 'Reconciliation IMP', 'imp_global',
                'regulated_imp_reconciliations as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.reconciliation_type', 'item.status', '@NULL', 'item.prepared_by', 'item.snapshot_sha256', 'item.study_site_id'),
                [
                    'cutoff_at' => 'item.cutoff_at', 'unresolved_count' => 'item.unresolved_count',
                    'approved_at' => 'item.approved_at',
                ],
            ),

            'c-cip-plans' => self::resource(
                'C', 'CIP i execution release', 'Wersje CIP', 'manage_c',
                'regulated_plan_versions as item', 'item.study_id', null, 'item.created_at',
                [], [['=', 'item.plan_type', 'cip']],
                self::columns('item.reference_code', 'item.status', '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                ['version' => 'item.version', 'title' => 'item.title', 'approved_at' => 'item.approved_at'],
            ),
            'c-cip-endpoints' => self::resource(
                'C', 'CIP i execution release', 'Endpointy CIP', 'manage_c',
                'regulated_plan_endpoints as item', 'item.study_id', null, 'item.created_at',
                [['join', 'regulated_plan_versions as plans', 'plans.id', '=', 'item.plan_version_id']],
                [['=', 'plans.plan_type', 'cip']],
                self::columns('item.endpoint_code', "@'defined'", '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                [
                    'endpoint_role' => 'item.endpoint_role', 'endpoint_domain' => 'item.endpoint_domain',
                    'unit' => 'item.unit', 'plan_uuid' => 'plans.uuid',
                ],
            ),
            'c-execution-releases' => self::resource(
                'C', 'CIP i execution release', 'CIP execution releases', 'manage_c',
                'regulated_execution_releases as item', 'item.study_id', null, 'item.created_at',
                [], [['=', 'item.plan_type', 'cip']],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.created_by', 'item.manifest_sha256', '@NULL'),
                [
                    'version' => 'item.version', 'plan_version_id' => 'item.plan_version_id',
                    'study_build_release_id' => 'item.study_build_release_id', 'approved_at' => 'item.approved_at',
                ],
            ),
            'c-devices' => self::resource(
                'C', 'Urządzenia i vigilance', 'Rejestr urządzeń', 'mdr_any',
                'regulated_devices as item', 'item.study_id', 'item.study_site_id', 'item.created_at',
                [], [],
                self::columns('item.device_identifier', 'item.status', '@NULL', 'item.registered_by', '@NULL', 'item.study_site_id'),
                ['name' => 'item.name', 'model' => 'item.model', 'risk_class' => 'item.risk_class'],
            ),
            'c-device-incidents' => self::resource(
                'C', 'Urządzenia i vigilance', 'Incydenty MDR', 'mdr_any',
                'regulated_device_incidents as item', 'item.study_id', 'item.study_site_id', 'item.created_at',
                [], [],
                self::columns('item.incident_number', 'item.status', 'item.vigilance_due_at', 'item.reported_by', '@NULL', 'item.study_site_id'),
                [
                    'type' => 'item.type', 'severity' => 'item.severity', 'serious' => 'item.serious',
                    'reportability' => 'item.reportability', 'occurred_at' => 'item.occurred_at',
                ],
            ),
            'c-device-units' => self::resource(
                'C', 'Urządzenia i vigilance', 'Jednostki fizyczne urządzeń', 'mdr_any',
                'regulated_device_units as item', 'item.study_id', 'item.study_site_id', 'item.registered_at',
                [], [],
                self::columns('item.unit_identifier', 'item.status', '@NULL', 'item.registered_by', 'item.ledger_hash', 'item.study_site_id'),
                [
                    'role' => 'item.role', 'event_sequence' => 'item.event_sequence',
                    'registered_at' => 'item.registered_at', 'execution_release_id' => 'item.execution_release_id',
                ],
            ),
            'c-device-unit-events' => self::resource(
                'C', 'Urządzenia i vigilance', 'Ledger jednostek urządzeń', 'mdr_any',
                'regulated_device_unit_events as item', 'item.study_id', 'item.study_site_id', 'item.occurred_at',
                [['join', 'regulated_device_units as units', 'units.id', '=', 'item.device_unit_id']],
                [],
                self::columns('units.unit_identifier', 'item.action', '@NULL', 'item.recorded_by', 'item.event_hash', 'item.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'previous_hash' => 'item.previous_hash',
                    'occurred_at' => 'item.occurred_at', 'witnessed_by' => 'item.witnessed_by',
                ],
            ),
            'c-mdr-safety-versions' => self::resource(
                'C', 'MDR safety i CAPA', 'Wersje MDR safety', 'mdr_any',
                'regulated_mdr_safety_versions as item', 'item.study_id', 'item.study_site_id', 'item.recorded_at',
                [['join', 'regulated_device_incidents as incidents', 'incidents.id', '=', 'item.device_incident_id']],
                [],
                self::columns('incidents.incident_number', 'item.classification', '@NULL', 'item.created_by', 'item.payload_sha256', 'item.study_site_id'),
                [
                    'version' => 'item.version', 'version_type' => 'item.version_type',
                    'schema_version' => 'item.schema_version', 'recorded_at' => 'item.recorded_at',
                ],
            ),
            'c-mdr-assessments' => self::resource(
                'C', 'MDR safety i CAPA', 'Oceny MDR investigator/sponsor', 'mdr_any',
                'regulated_safety_assessments as item', 'versions.study_id', 'versions.study_site_id', 'item.assessed_at',
                [
                    ['join', 'regulated_mdr_safety_versions as versions', 'versions.id', '=', 'item.mdr_safety_version_id'],
                    ['join', 'regulated_device_incidents as incidents', 'incidents.id', '=', 'versions.device_incident_id'],
                ],
                [['not_null', 'item.mdr_safety_version_id']],
                self::columns('incidents.incident_number', "@'assessed'", '@NULL', 'item.assessed_by', 'item.payload_sha256', 'versions.study_site_id'),
                [
                    'assessment_type' => 'item.assessment_type', 'serious' => 'item.serious',
                    'causality' => 'item.causality', 'expectedness' => 'item.expectedness',
                    'assessed_at' => 'item.assessed_at', 'version_uuid' => 'versions.uuid',
                ],
            ),
            'c-mdr-reportability' => self::resource(
                'C', 'MDR safety i CAPA', 'Snapshoty reportability MDR', 'mdr_any',
                'regulated_mdr_reportability_snapshots as item', 'item.study_id', 'item.study_site_id', 'item.finalized_at',
                [['join', 'regulated_device_incidents as incidents', 'incidents.id', '=', 'item.device_incident_id']],
                [],
                self::columns('incidents.incident_number', 'item.reportability', 'item.initial_due_at', 'item.owner_id', 'item.payload_sha256', 'item.study_site_id'),
                [
                    'classification' => 'item.classification', 'follow_up_due_at' => 'item.follow_up_due_at',
                    'deadline_policy_version' => 'item.deadline_policy_version', 'finalized_at' => 'item.finalized_at',
                ],
            ),
            'c-mdr-capas' => self::resource(
                'C', 'MDR safety i CAPA', 'CAPA MDR', 'mdr_any',
                'regulated_mdr_capas as item', 'item.study_id', 'item.study_site_id', 'item.opened_at',
                [], [],
                self::columns('item.uuid', 'item.status', 'item.target_close_date', 'item.owner_id', 'item.definition_sha256', 'item.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'root_cause_method' => 'item.root_cause_method',
                    'opened_at' => 'item.opened_at', 'accepted_at' => 'item.accepted_at',
                ],
            ),
            'c-mdr-capa-actions' => self::resource(
                'C', 'MDR safety i CAPA', 'Działania CAPA MDR', 'mdr_any',
                'regulated_mdr_capa_actions as item', 'item.study_id', 'capas.study_site_id', 'item.created_at',
                [['join', 'regulated_mdr_capas as capas', 'capas.id', '=', 'item.capa_id']],
                [],
                self::columns('item.uuid', 'item.status', 'item.due_date', 'item.owner_id', 'item.completion_sha256', 'capas.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'action_type' => 'item.action_type',
                    'completed_at' => 'item.completed_at', 'capa_uuid' => 'capas.uuid',
                ],
            ),
            'c-mdr-effectiveness' => self::resource(
                'C', 'MDR safety i CAPA', 'Skuteczność CAPA MDR', 'mdr_any',
                'regulated_mdr_capa_effectiveness_reviews as item', 'item.study_id', 'capas.study_site_id', 'item.reviewed_at',
                [['join', 'regulated_mdr_capas as capas', 'capas.id', '=', 'item.capa_id']],
                [],
                self::columns('capas.uuid', 'item.outcome', '@NULL', 'item.reviewed_by', 'item.payload_sha256', 'capas.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'reviewed_at' => 'item.reviewed_at',
                    'capa_uuid' => 'capas.uuid',
                ],
            ),

            'd-psp-plans' => self::resource(
                'D', 'PSP i execution release', 'Wersje PSP', 'manage_d',
                'regulated_plan_versions as item', 'item.study_id', null, 'item.created_at',
                [], [['=', 'item.plan_type', 'psp']],
                self::columns('item.reference_code', 'item.status', '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                ['version' => 'item.version', 'title' => 'item.title', 'approved_at' => 'item.approved_at'],
            ),
            'd-psp-endpoints' => self::resource(
                'D', 'PSP i execution release', 'Endpointy PSP', 'manage_d',
                'regulated_plan_endpoints as item', 'item.study_id', null, 'item.created_at',
                [['join', 'regulated_plan_versions as plans', 'plans.id', '=', 'item.plan_version_id']],
                [['=', 'plans.plan_type', 'psp']],
                self::columns('item.endpoint_code', "@'defined'", '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                [
                    'endpoint_role' => 'item.endpoint_role', 'endpoint_domain' => 'item.endpoint_domain',
                    'unit' => 'item.unit', 'plan_uuid' => 'plans.uuid',
                ],
            ),
            'd-execution-releases' => self::resource(
                'D', 'PSP i execution release', 'PSP execution releases', 'manage_d',
                'regulated_execution_releases as item', 'item.study_id', null, 'item.created_at',
                [], [['=', 'item.plan_type', 'psp']],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.created_by', 'item.manifest_sha256', '@NULL'),
                [
                    'version' => 'item.version', 'plan_version_id' => 'item.plan_version_id',
                    'study_build_release_id' => 'item.study_build_release_id', 'approved_at' => 'item.approved_at',
                ],
            ),
            'd-analyzers' => self::resource(
                'D', 'Próbki i laboratorium', 'Analizatory', 'ivdr_any',
                'regulated_analyzers as item', 'item.study_id', 'item.study_site_id', 'item.created_at',
                [], [],
                self::columns('item.analyzer_identifier', 'item.status', '@NULL', '@NULL', 'item.calibration_evidence_sha256', 'item.study_site_id'),
                [
                    'manufacturer' => 'item.manufacturer', 'model' => 'item.model',
                    'software_version' => 'item.software_version', 'last_calibrated_at' => 'item.last_calibrated_at',
                ],
            ),
            'd-specimens' => self::resource(
                'D', 'Próbki i laboratorium', 'Próbki i aliquoty', 'ivdr_any',
                'regulated_specimens as item', 'item.study_id', 'item.study_site_id', 'item.collected_at',
                [['left_join', 'regulated_specimens as parents', 'parents.id', '=', 'item.parent_specimen_id']],
                [],
                self::columns('item.accession_number', 'item.status', '@NULL', 'item.created_by', 'item.custody_hash', 'item.study_site_id'),
                [
                    'specimen_type' => 'item.specimen_type', 'parent_uuid' => 'parents.uuid',
                    'volume_balance' => 'item.volume_balance', 'volume_unit' => 'item.volume_unit',
                    'collected_at' => 'item.collected_at', 'volume_hash' => 'item.volume_hash',
                ],
            ),
            'd-specimen-custody' => self::resource(
                'D', 'Próbki i laboratorium', 'Łańcuch custody próbek', 'ivdr_any',
                'regulated_specimen_chain as item', 'item.study_id', 'item.study_site_id', 'item.occurred_at',
                [['join', 'regulated_specimens as specimens', 'specimens.id', '=', 'item.specimen_id']],
                [],
                self::columns('specimens.accession_number', 'item.event_type', '@NULL', 'item.recorded_by', 'item.event_hash', 'item.study_site_id'),
                [
                    'occurred_at' => 'item.occurred_at', 'previous_hash' => 'item.previous_hash',
                    'specimen_uuid' => 'specimens.uuid',
                ],
            ),
            'd-specimen-volume-events' => self::resource(
                'D', 'Próbki i laboratorium', 'Ledger objętości próbek', 'ivdr_any',
                'regulated_specimen_volume_events as item', 'item.study_id', 'item.study_site_id', 'item.occurred_at',
                [['join', 'regulated_specimens as specimens', 'specimens.id', '=', 'item.specimen_id']],
                [],
                self::columns('specimens.accession_number', 'item.action', '@NULL', 'item.recorded_by', 'item.event_hash', 'item.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'delta_volume' => 'item.delta_volume',
                    'balance_after' => 'item.balance_after', 'volume_unit' => 'item.volume_unit',
                    'occurred_at' => 'item.occurred_at', 'previous_hash' => 'item.previous_hash',
                ],
            ),
            'd-assays' => self::resource(
                'D', 'Próbki i laboratorium', 'Kontrolowane definicje assay', 'ivdr_global',
                'regulated_assays as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.assay_code', 'item.status', '@NULL', 'item.created_by', 'item.definition_sha256', '@NULL'),
                [
                    'name' => 'item.name', 'version' => 'item.version', 'unit' => 'item.unit',
                    'plan_endpoint_id' => 'item.plan_endpoint_id',
                ],
            ),
            'd-lab-runs' => self::resource(
                'D', 'Próbki i laboratorium', 'Runy laboratoryjne', 'ivdr_any',
                'regulated_lab_runs as item', 'item.study_id', 'item.study_site_id', 'item.started_at',
                [['join', 'regulated_specimens as specimens', 'specimens.id', '=', 'item.specimen_id']],
                [],
                self::columns('item.run_number', 'item.status', '@NULL', 'item.recorded_by', '@NULL', 'item.study_site_id'),
                [
                    'specimen_uuid' => 'specimens.uuid', 'started_at' => 'item.started_at',
                    'completed_at' => 'item.completed_at', 'execution_release_id' => 'item.execution_release_id',
                ],
            ),
            'd-lab-qc-results' => self::resource(
                'D', 'Próbki i laboratorium', 'Wyniki QC', 'ivdr_any',
                'regulated_lab_qc_results as item', 'item.study_id', 'runs.study_site_id', 'item.occurred_at',
                [['join', 'regulated_lab_runs as runs', 'runs.id', '=', 'item.lab_run_id']],
                [],
                self::columns('runs.run_number', "@CASE WHEN item.passed THEN 'passed' ELSE 'failed' END", '@NULL', 'item.recorded_by', '@NULL', 'runs.study_site_id'),
                [
                    'sequence' => 'item.sequence', 'control_name' => 'item.control_name',
                    'occurred_at' => 'item.occurred_at', 'run_uuid' => 'runs.uuid',
                ],
            ),
            'd-lab-qc-decisions' => self::resource(
                'D', 'Próbki i laboratorium', 'Decyzje i override QC', 'ivdr_any',
                'regulated_lab_qc_decisions as item', 'item.study_id', 'runs.study_site_id', 'item.decided_at',
                [['join', 'regulated_lab_runs as runs', 'runs.id', '=', 'item.lab_run_id']],
                [],
                self::columns('runs.run_number', 'item.decision', '@NULL', 'item.decided_by', '@NULL', 'runs.study_site_id'),
                [
                    'version' => 'item.version', 'decided_at' => 'item.decided_at',
                    'approved_at' => 'item.approved_at', 'run_uuid' => 'runs.uuid',
                ],
            ),
            'd-result-sources' => self::resource(
                'D', 'Wyniki i analiza', 'Kontrolowane źródła wyników', 'ivdr_any',
                'regulated_ivdr_result_sources as item', 'item.study_id', 'item.study_site_id', 'item.staged_at',
                [], [],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.staged_by', 'item.snapshot_sha256', 'item.study_site_id'),
                [
                    'source_mode' => 'item.source_mode', 'source_payload_sha256' => 'item.source_payload_sha256',
                    'staged_at' => 'item.staged_at', 'reviewed_at' => 'item.reviewed_at',
                    'lab_run_id' => 'item.lab_run_id', 'plan_endpoint_id' => 'item.plan_endpoint_id',
                ],
            ),
            'd-performance-results' => self::resource(
                'D', 'Wyniki i analiza', 'Wyniki działania', 'ivdr_any',
                'regulated_performance_results as item', 'item.study_id', 'item.study_site_id', 'item.measured_at',
                [], [],
                self::columns('item.endpoint_code', 'item.validity', '@NULL', '@COALESCE(item.reviewed_by, item.recorded_by)', 'item.source_payload_sha256', 'item.study_site_id'),
                [
                    'replicate' => 'item.replicate', 'assay_name' => 'item.assay_name',
                    'unit' => 'item.unit', 'measured_at' => 'item.measured_at',
                    'reviewed_at' => 'item.reviewed_at', 'result_source_id' => 'item.result_source_id',
                ],
            ),
            'd-analysis-snapshots' => self::resource(
                'D', 'Wyniki i analiza', 'Snapshoty analizy IVDR', 'ivdr_global',
                'regulated_ivdr_analysis_snapshots as item', 'item.study_id', null, 'item.created_at',
                [], [],
                self::columns('item.uuid', 'item.status', '@NULL', 'item.created_by', 'item.snapshot_sha256', '@NULL'),
                [
                    'version' => 'item.version', 'denominator' => 'item.denominator',
                    'included_count' => 'item.included_count', 'excluded_count' => 'item.excluded_count',
                    'valid_count' => 'item.valid_count', 'invalid_count' => 'item.invalid_count',
                    'indeterminate_count' => 'item.indeterminate_count', 'approved_at' => 'item.approved_at',
                    'plan_endpoint_id' => 'item.plan_endpoint_id',
                ],
            ),
            'd-analysis-population' => self::resource(
                'D', 'Wyniki i analiza', 'Lineage populacji analitycznej', 'ivdr_global',
                'regulated_ivdr_analysis_population as item', 'item.study_id', null, 'item.created_at',
                [['join', 'regulated_ivdr_analysis_snapshots as snapshots', 'snapshots.id', '=', 'item.analysis_snapshot_id']],
                [],
                self::columns('snapshots.uuid', 'item.disposition', '@NULL', '@NULL', 'item.source_snapshot_sha256', '@NULL'),
                [
                    'validity' => 'item.validity', 'specimen_id' => 'item.specimen_id',
                    'performance_result_id' => 'item.performance_result_id',
                    'analysis_uuid' => 'snapshots.uuid',
                ],
            ),
        ];
    }

    /** @return array<string, string> */
    private static function columns(
        string $reference,
        string $status,
        string $dueAt,
        string $ownerId,
        string $hash,
        string $siteId,
    ): array {
        return [
            'reference' => $reference,
            'status' => $status,
            'due_at' => $dueAt,
            'owner_id' => $ownerId,
            'hash' => $hash,
            'site_id' => $siteId,
        ];
    }

    /**
     * @param  array<int, array<int, string>>  $joins
     * @param  array<int, array<int, mixed>>  $where
     * @param  array<string, string>  $columns
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    private static function resource(
        string $profile,
        string $group,
        string $label,
        string $access,
        string $table,
        string $studyColumn,
        ?string $siteColumn,
        string $order,
        array $joins,
        array $where,
        array $columns,
        array $metadata,
    ): array {
        return compact(
            'profile', 'group', 'label', 'access', 'table', 'studyColumn',
            'siteColumn', 'order', 'joins', 'where', 'columns', 'metadata',
        );
    }
}
