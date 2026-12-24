<?php

namespace App\Services\Privacy;

use App\Models\AccessReviewItem;
use App\Models\AiReviewCase;
use App\Models\AiReviewEvent;
use App\Models\AuditEvent;
use App\Models\BlindBreakRequest;
use App\Models\ClinicalExport;
use App\Models\ClinicalReconciliationItem;
use App\Models\CrfFormExpectation;
use App\Models\CrfFormExpectationEvent;
use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Models\CrfRuleExecution;
use App\Models\CrfSignature;
use App\Models\CrfSignatureInvalidation;
use App\Models\CrfUnlockRequest;
use App\Models\DataQuery;
use App\Models\DataReviewMark;
use App\Models\DeviceAccountabilityEntry;
use App\Models\DeviceIncident;
use App\Models\E2bOutbox;
use App\Models\E2bReceipt;
use App\Models\E2bTransmission;
use App\Models\EligibilityAssessment;
use App\Models\EmergencyUnblindDisclosure;
use App\Models\EmergencyUnblindReview;
use App\Models\ImpAccountabilityEntry;
use App\Models\ImpBatch;
use App\Models\ImpProduct;
use App\Models\ImpReconciliation;
use App\Models\ImpShipment;
use App\Models\ImpSupplyEvent;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Models\MedicalCodingAssignment;
use App\Models\ParticipantEvidenceEnvelope;
use App\Models\PerformanceResult;
use App\Models\PrivacyRequest;
use App\Models\PrivacyRequestEvent;
use App\Models\ProtocolAmendment;
use App\Models\ProtocolDeviation;
use App\Models\PvReconciliationItem;
use App\Models\QueryEvent;
use App\Models\ReconsentTask;
use App\Models\RecordRetentionPolicy;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedDeviceUnitEvent;
use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedIvdrAnalysisPopulation;
use App\Models\RegulatedIvdrAnalysisSnapshot;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabQcResult;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedMdrCapa;
use App\Models\RegulatedMdrCapaAction;
use App\Models\RegulatedMdrCapaEffectivenessReview;
use App\Models\RegulatedMdrReportabilitySnapshot;
use App\Models\RegulatedMdrSafetyVersion;
use App\Models\RegulatedSafetyAssessment;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\RegulatedSafetyFollowup;
use App\Models\RegulatedSafetyMedicalReview;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedSpecimenVolumeEvent;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\RtmsScheduleSlot;
use App\Models\SafetyEvent;
use App\Models\SoftFreeze;
use App\Models\SpecimenCustodyEvent;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectProcessingRestriction;
use App\Models\SubjectVisit;
use App\Models\SusarSnapshot;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

/**
 * Produces disclosure manifests, not database dumps. Every query starts from
 * the requested principal and follows an explicit lineage edge. Clinical
 * values are projected and decrypted field-by-field; network, credential,
 * third-party and direct-identity values remain redacted.
 */
final class PrivacyDiscoveryService
{
    /**
     * Each resource has its own disclosure projection. This deliberately is
     * not a shared "safe column" list: adding a column to one table can never
     * make it appear in a DSAR for another table by accident.
     *
     * Foreign keys and user identifiers are omitted. `record_ref` and the
     * lineage statement retain verifiable linkage without disclosing raw IDs.
     *
     * @var array<string, array<int, string>>
     */
    private const RESOURCE_FIELDS = [
        'subjects' => ['uuid', 'subject_key', 'status', 'year_month_of_birth', 'sex_at_birth', 'screened_at', 'enrolled_at', 'withdrawn_at', 'attributes', 'created_at', 'updated_at'],
        'subject_consents' => ['uuid', 'country_code', 'language_code', 'consent_type', 'document_version', 'document_sha256', 'status', 'method', 'authentication_method', 'authenticated_at', 'decision_at', 'effective_at', 'withdrawn_at', 'decision_evidence', 'decision_evidence_sha256', 'created_at'],
        'eligibility_assessments' => ['uuid', 'criteria_version', 'eligible', 'responses', 'attestation', 'assessed_at', 'created_at'],
        'reconsent_tasks' => ['uuid', 'status', 'due_at', 'decided_at', 'created_at', 'updated_at'],
        'protocol_deviations' => ['uuid', 'deviation_number', 'category', 'title', 'description', 'priority', 'status', 'detected_at', 'due_at', 'corrective_action', 'resolution_notes', 'resolved_at', 'closed_at', 'created_at', 'updated_at'],
        'soft_freezes' => ['uuid', 'scope_type', 'status', 'reason', 'frozen_at', 'release_reason', 'released_at', 'created_at', 'updated_at'],
        'legal_holds' => ['uuid', 'scope_type', 'reason', 'status', 'placed_at', 'released_at', 'release_reason', 'created_at', 'updated_at'],
        'privacy_requests' => ['uuid', 'scope_type', 'request_type', 'purpose_code', 'privacy_record_class', 'request_sha256', 'status', 'requested_at', 'due_at', 'completed_at', 'restriction_outcome', 'retention_outcome', 'resolution_code', 'resolution_evidence', 'resolution_evidence_sha256', 'artifact_sha256', 'created_at', 'updated_at'],
        'privacy_request_events' => ['uuid', 'sequence', 'event_type', 'source', 'evidence', 'evidence_sha256', 'occurred_at', 'previous_hash', 'event_hash', 'created_at'],
        'subject_processing_restrictions' => ['uuid', 'status', 'reason_code', 'evidence_sha256', 'placed_at', 'released_at', 'created_at', 'updated_at'],
        'subject_visits' => ['uuid', 'code', 'name', 'sequence', 'visit_type', 'occurrence_number', 'schedule_source', 'status', 'status_reason', 'window_opens_at', 'target_date', 'actual_date', 'window_closes_at', 'started_at', 'completed_at', 'created_at', 'updated_at'],
        'crf_form_expectations' => ['uuid', 'expectation_key', 'required', 'status', 'window_opens_at', 'target_date', 'window_closes_at', 'reason_code', 'reason_text', 'status_changed_at', 'fulfilled_at', 'definition_sha256', 'created_at', 'updated_at'],
        'crf_form_expectation_events' => ['uuid', 'from_status', 'to_status', 'reason_code', 'reason_text', 'occurred_at', 'evidence_sha256', 'created_at'],
        'crf_form_instances' => ['uuid', 'status', 'source', 'revision', 'signature_generation', 'data', 'data_sha256', 'validation_errors', 'started_at', 'completed_at', 'signed_at', 'locked_at', 'created_at', 'updated_at'],
        'crf_repeating_group_rows' => ['uuid', 'group_path', 'position', 'revision', 'status', 'data', 'data_sha256', 'tombstoned_at', 'tombstone_reason', 'created_at', 'updated_at'],
        'crf_rule_executions' => ['uuid', 'instance_revision', 'trigger', 'scope', 'rule_id', 'status', 'severity', 'engine_version', 'input_snapshot', 'output_snapshot', 'input_sha256', 'schema_sha256', 'output_sha256', 'executed_at', 'created_at'],
        'crf_signatures' => ['uuid', 'meaning', 'statement', 'generation', 'signature_version', 'attestation_code', 'authentication_method', 'authenticated_at', 'data_sha256', 'form_schema_sha256', 'signed_record_sha256', 'study_build_manifest_sha256', 'reason', 'signature_sha256', 'signed_at', 'created_at'],
        'crf_signature_invalidations' => ['uuid', 'reason', 'invalidated_at', 'created_at'],
        'data_queries' => ['uuid', 'field_path', 'status', 'priority', 'question', 'response', 'due_at', 'escalation_level', 'opened_at', 'answered_at', 'resolved_at', 'escalated_at', 'closed_at', 'reopened_count', 'reopened_at', 'lifecycle_version', 'created_at', 'updated_at'],
        'query_events' => ['uuid', 'event_type', 'status_before', 'status_after', 'lifecycle_version', 'reason', 'details', 'occurred_at', 'previous_event_hash', 'event_hash', 'created_at'],
        'data_review_marks' => ['uuid', 'review_type', 'field_path', 'scope_key', 'revision', 'data_sha256', 'status', 'reviewed_at', 'notes', 'invalidated_at', 'invalidation_reason', 'created_at', 'updated_at'],
        'crf_unlock_requests' => ['uuid', 'generation', 'status', 'request_reason', 'requested_at', 'decision_reason', 'decided_at', 'new_generation', 'created_at', 'updated_at'],
        'safety_events' => ['uuid', 'event_number', 'type', 'term', 'narrative', 'severity', 'serious', 'seriousness_criteria', 'causality', 'expectedness', 'outcome', 'onset_at', 'resolved_at', 'reported_at', 'status', 'created_at', 'updated_at'],
        'regulated_safety_cases' => ['uuid', 'case_number', 'classification', 'causality', 'expectedness', 'outcome', 'seriousness_criteria', 'sponsor_awareness_at', 'initial_due_at', 'deadline_policy_version', 'initial_finalized_at', 'next_follow_up_due_at', 'last_follow_up_at', 'status', 'version', 'initial_snapshot', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_safety_followups' => ['uuid', 'sequence', 'information_received_at', 'narrative', 'causality', 'expectedness', 'outcome', 'source_references', 'due_at', 'deadline_policy_version', 'finalized_at', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_safety_case_versions' => ['uuid', 'version', 'version_type', 'schema_version', 'canonical_payload', 'payload_sha256', 'recorded_at', 'created_at'],
        'regulated_safety_assessments' => ['uuid', 'assessment_type', 'serious', 'seriousness_criteria', 'causality', 'expectedness', 'rationale', 'assessed_at', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_safety_medical_reviews' => ['uuid', 'sequence', 'decision', 'notes', 'reviewed_at', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_susar_snapshots' => ['uuid', 'decision', 'fatal_or_life_threatening', 'clock_started_at', 'initial_due_at', 'follow_up_due_at', 'deadline_policy_version', 'snapshot_payload', 'payload_sha256', 'finalized_at', 'created_at', 'updated_at'],
        'regulated_e2b_transmissions' => ['uuid', 'message_identifier', 'report_type', 'receiver_identifier', 'payload_sha256', 'status', 'attempts', 'next_attempt_at', 'ack_code', 'acknowledged_at', 'source_snapshot_sha256', 'validation_status', 'validator_profile', 'validator_version', 'validation_report', 'approved_at', 'queued_at', 'created_at', 'updated_at'],
        'regulated_e2b_outbox' => ['uuid', 'sequence', 'status', 'attempts', 'max_attempts', 'available_at', 'delivered_at', 'dead_lettered_at', 'created_at', 'updated_at'],
        'regulated_e2b_receipts' => ['uuid', 'receipt_type', 'sequence', 'adapter_identifier', 'signed_at', 'request_body_sha256', 'signature_sha256', 'receipt_payload', 'receipt_sha256', 'received_at', 'created_at'],
        'regulated_pv_reconciliation_items' => ['uuid', 'sequence', 'case_number', 'external_message_identifier', 'external_ack_code', 'local_ack_code', 'discrepancy_type', 'status', 'due_at', 'source_line_snapshot', 'source_line_sha256', 'resolution_code', 'resolution_notes', 'resolution_evidence_sha256', 'resolved_at', 'created_at', 'updated_at'],
        'regulated_rtms_randomizations' => ['uuid', 'stratum_code', 'eligibility_snapshot_sha256', 'allocation_method', 'status', 'randomized_at', 'created_at', 'updated_at'],
        'regulated_rtms_schedule_slots' => ['uuid', 'sequence', 'stratum_code', 'row_sha256', 'status', 'consumed_at', 'created_at', 'updated_at'],
        'regulated_rtms_kits' => ['uuid', 'kit_code', 'blinded_label', 'lot_number', 'expires_at', 'status', 'supply_binding_sha256', 'created_at', 'updated_at'],
        'regulated_blind_break_requests' => ['uuid', 'status', 'approved_at', 'unblinded_at', 'created_at', 'updated_at'],
        'regulated_emergency_unblind_disclosures' => ['uuid', 'emergency_attested', 'reauthentication_method', 'mfa_verified', 'reauthenticated_at', 'disclosed_at', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_emergency_unblind_reviews' => ['uuid', 'decision', 'reviewed_at', 'payload_sha256', 'created_at', 'updated_at'],
        'regulated_imp_products' => ['uuid', 'product_code', 'blinded_name', 'status', 'created_at', 'updated_at'],
        'regulated_imp_batches' => ['uuid', 'batch_number', 'expires_at', 'released_quantity', 'qp_status', 'qp_evidence_sha256', 'qp_decided_at', 'created_at', 'updated_at'],
        'regulated_imp_shipments' => ['uuid', 'shipment_number', 'origin_depot', 'quantity', 'status', 'dispatch_sha256', 'dispatched_at', 'receipt_sha256', 'received_at', 'temperature_excursion', 'temperature_sha256', 'quarantine_decided_at', 'quarantine_decision_sha256', 'created_at', 'updated_at'],
        'regulated_imp_supply_events' => ['uuid', 'sequence', 'event_type', 'quantity', 'previous_event_sha256', 'event_sha256', 'occurred_at', 'created_at'],
        'regulated_imp_accountability' => ['uuid', 'sequence', 'action', 'quantity', 'balance_after', 'reason', 'recorded_at', 'witness_evidence_sha256', 'previous_event_sha256', 'event_sha256', 'created_at', 'updated_at'],
        'regulated_imp_reconciliations' => ['uuid', 'reconciliation_type', 'cutoff_at', 'counts_snapshot', 'unresolved_items', 'unresolved_count', 'snapshot_sha256', 'status', 'approved_at', 'created_at', 'updated_at'],
        'regulated_devices' => ['uuid', 'device_identifier', 'udi_di', 'name', 'model', 'version', 'manufacturer', 'risk_class', 'status', 'created_at', 'updated_at'],
        'regulated_device_incidents' => ['uuid', 'incident_number', 'type', 'description', 'severity', 'serious', 'causality', 'reportability', 'occurred_at', 'awareness_at', 'vigilance_due_at', 'deadline_policy_version', 'reported_at', 'status', 'created_at', 'updated_at'],
        'regulated_device_accountability' => ['uuid', 'unit_identifier', 'sequence', 'action', 'condition_notes', 'occurred_at', 'created_at', 'updated_at'],
        'regulated_device_unit_events' => ['uuid', 'sequence', 'action', 'reason', 'condition_notes', 'occurred_at', 'previous_hash', 'event_hash', 'created_at', 'updated_at'],
        'regulated_device_units' => ['uuid', 'unit_identifier', 'udi_pi', 'serial_number', 'lot_number', 'batch_number', 'role', 'status', 'event_sequence', 'ledger_hash', 'registered_at', 'created_at', 'updated_at'],
        'regulated_mdr_safety_versions' => ['uuid', 'version', 'version_type', 'classification', 'schema_version', 'canonical_payload', 'payload_sha256', 'recorded_at', 'created_at', 'updated_at'],
        'regulated_mdr_reportability_snapshots' => ['uuid', 'classification', 'reportability', 'clock_started_at', 'initial_due_at', 'follow_up_due_at', 'deadline_policy_version', 'snapshot_payload', 'payload_sha256', 'finalized_at', 'created_at', 'updated_at'],
        'regulated_mdr_capas' => ['uuid', 'sequence', 'root_cause', 'root_cause_method', 'target_close_date', 'definition_sha256', 'status', 'opened_at', 'accepted_at', 'created_at', 'updated_at'],
        'regulated_mdr_capa_actions' => ['uuid', 'sequence', 'action_type', 'description', 'due_date', 'status', 'completion_evidence', 'completion_sha256', 'completed_at', 'created_at', 'updated_at'],
        'regulated_mdr_capa_effectiveness_reviews' => ['uuid', 'sequence', 'outcome', 'evidence', 'payload_sha256', 'reviewed_at', 'created_at', 'updated_at'],
        'regulated_specimens' => ['uuid', 'accession_number', 'specimen_type', 'container_type', 'additive', 'initial_volume', 'volume_balance', 'volume_unit', 'volume_sequence', 'volume_hash', 'collected_at', 'status', 'custody_hash', 'created_at', 'updated_at'],
        'regulated_specimen_chain' => ['uuid', 'event_type', 'from_location', 'to_location', 'custodian', 'temperature_c', 'occurred_at', 'notes', 'previous_hash', 'event_hash', 'created_at', 'updated_at'],
        'regulated_specimen_volume_events' => ['uuid', 'sequence', 'action', 'delta_volume', 'balance_after', 'volume_unit', 'reason', 'occurred_at', 'previous_hash', 'event_hash', 'created_at', 'updated_at'],
        'regulated_performance_results' => ['uuid', 'endpoint_code', 'replicate', 'assay_name', 'result_value', 'unit', 'interpretation', 'validity', 'invalid_reason', 'source_message_identifier', 'source_payload_sha256', 'measured_at', 'reviewed_at', 'created_at', 'updated_at'],
        'regulated_ivdr_result_sources' => ['uuid', 'source_mode', 'external_identifier', 'source_payload_sha256', 'proposed_value', 'proposed_unit', 'snapshot_payload', 'snapshot_sha256', 'status', 'staged_at', 'reviewed_at', 'review_reason', 'created_at', 'updated_at'],
        'regulated_lab_runs' => ['uuid', 'run_number', 'reagent_lot', 'calibrator_lot', 'control_lot', 'started_at', 'completed_at', 'status', 'created_at', 'updated_at'],
        'regulated_lab_qc_results' => ['uuid', 'sequence', 'control_name', 'control_lot', 'observed_value', 'expected_min', 'expected_max', 'passed', 'occurred_at', 'created_at', 'updated_at'],
        'regulated_lab_qc_decisions' => ['uuid', 'version', 'decision', 'reason', 'decided_at', 'approved_at', 'created_at', 'updated_at'],
        'regulated_ivdr_analysis_population' => ['uuid', 'disposition', 'validity', 'exclusion_reason', 'source_snapshot_sha256', 'created_at', 'updated_at'],
        'regulated_ivdr_analysis_snapshots' => ['uuid', 'version', 'denominator', 'included_count', 'excluded_count', 'valid_count', 'invalid_count', 'indeterminate_count', 'snapshot_payload', 'snapshot_sha256', 'status', 'approved_at', 'created_at', 'updated_at'],
        'medical_coding_assignments' => ['uuid', 'source_type', 'source_field', 'version', 'source_term', 'source_term_sha256', 'code', 'preferred_term', 'code_metadata', 'rationale', 'status', 'reviewed_at', 'superseded_at', 'created_at', 'updated_at'],
        'clinical_reconciliation_items' => ['uuid', 'source_record_key', 'target_field_path', 'source_value', 'normalized_value', 'source_value_sha256', 'status', 'discrepancies', 'review_reason', 'expected_crf_revision', 'reviewed_at', 'applied_at', 'created_at', 'updated_at'],
        'inbound_clinical_messages' => ['uuid', 'external_message_id', 'fhir_resource_type', 'transport', 'message_type', 'declared_profile', 'status', 'payload_sha256', 'canonical_sha256', 'validation_status', 'validation_errors', 'received_at', 'processed_at', 'payload_purged_at', 'legal_hold', 'created_at', 'updated_at'],
        'participant_evidence_envelopes' => ['uuid', 'evidence_type', 'contract_version', 'observed_at', 'received_at', 'offline_captured', 'timezone_offset_minutes', 'payload_sha256', 'canonical_sha256', 'validation_errors', 'status', 'reviewed_at', 'review_reason', 'created_at', 'updated_at'],
        'clinical_exports' => ['uuid', 'export_type', 'purpose_code', 'recipient_code', 'privacy_record_class', 'privacy_transfer_code', 'privacy_policy_snapshot_sha256', 'status', 'requested_at', 'started_at', 'completed_at', 'expires_at', 'artifact_sha256', 'artifact_bytes', 'record_counts', 'created_at', 'updated_at'],
        'ai_review_cases' => ['uuid', 'use_case', 'status', 'source_type', 'input_sha256', 'input_classification', 'input_manifest', 'dlp_summary', 'findings', 'risk_level', 'provider', 'model', 'prompt_sha256', 'output_sha256', 'confidence', 'abstained', 'input_tokens', 'output_tokens', 'latency_ms', 'decision', 'decision_reason', 'lifecycle_version', 'requested_at', 'generated_at', 'failed_at', 'error_code', 'reviewed_at', 'created_at', 'updated_at'],
        'ai_review_events' => ['uuid', 'event_type', 'payload', 'occurred_at', 'previous_hash', 'event_hash', 'created_at'],
        'audit_events' => ['uuid', 'event_type', 'entity_type', 'reason', 'occurred_at', 'previous_hash', 'event_hash', 'created_at'],
        'users' => ['uuid', 'name', 'email', 'tenant_role', 'status', 'last_login_at', 'created_at', 'updated_at'],
        'study_memberships' => ['role', 'is_active', 'training_confirmed_at', 'training_expires_at', 'last_access_reviewed_at', 'access_review_due_at', 'created_at', 'updated_at'],
        'access_review_items' => ['snapshot_role', 'snapshot_active', 'snapshot_training_expires_at', 'decision', 'approved_role', 'notes', 'reviewed_at', 'created_at', 'updated_at'],
        'regulated_access_grants' => ['uuid', 'scope', 'status', 'is_active', 'training_confirmed_at', 'expires_at', 'requested_at', 'approved_at', 'created_at', 'updated_at'],
        'protocol_amendments' => ['uuid', 'amendment_number', 'title', 'classification', 'status', 'effective_at', 'created_at', 'updated_at'],
        'record_retention_policies' => ['uuid', 'record_class', 'retention_years', 'status', 'effective_at', 'approved_at', 'created_at', 'updated_at'],
        'study_build_releases' => ['uuid', 'version', 'status', 'manifest_sha256', 'approved_at', 'activated_at', 'created_at', 'updated_at'],
        'regulated_execution_releases' => ['uuid', 'profile', 'version', 'status', 'manifest_sha256', 'approved_at', 'created_at', 'updated_at'],
    ];

    /** @var array<string, array<string, string>> */
    private const RESOURCE_CASTS = [
        'subjects' => ['attributes' => 'encrypted:array', 'year_month_of_birth' => 'date:Y-m'],
        'subject_consents' => ['decision_evidence' => 'encrypted:array'],
        'eligibility_assessments' => ['eligible' => 'boolean', 'responses' => 'encrypted:array'],
        'protocol_deviations' => ['description' => 'encrypted', 'corrective_action' => 'encrypted', 'resolution_notes' => 'encrypted'],
        'soft_freezes' => ['reason' => 'encrypted', 'release_reason' => 'encrypted'],
        'legal_holds' => ['reason' => 'encrypted', 'release_reason' => 'encrypted'],
        'privacy_requests' => ['resolution_evidence' => 'encrypted:array'],
        'privacy_request_events' => ['evidence' => 'encrypted:array'],
        'crf_form_instances' => ['data' => 'encrypted:array', 'validation_errors' => 'array'],
        'crf_repeating_group_rows' => ['data' => 'encrypted:array'],
        'crf_rule_executions' => ['input_snapshot' => 'encrypted:array', 'output_snapshot' => 'encrypted:array'],
        'crf_signature_invalidations' => ['reason' => 'encrypted'],
        'data_queries' => ['question' => 'encrypted', 'response' => 'encrypted'],
        'query_events' => ['reason' => 'encrypted', 'details' => 'encrypted:array'],
        'data_review_marks' => ['notes' => 'encrypted', 'invalidation_reason' => 'encrypted'],
        'crf_unlock_requests' => ['request_reason' => 'encrypted', 'decision_reason' => 'encrypted'],
        'safety_events' => ['narrative' => 'encrypted', 'serious' => 'boolean', 'seriousness_criteria' => 'array'],
        'regulated_safety_cases' => ['seriousness_criteria' => 'array', 'initial_snapshot' => 'encrypted:array'],
        'regulated_safety_followups' => ['narrative' => 'encrypted', 'source_references' => 'encrypted:array'],
        'regulated_safety_case_versions' => ['canonical_payload' => 'encrypted:array'],
        'regulated_safety_assessments' => ['serious' => 'boolean', 'seriousness_criteria' => 'array', 'rationale' => 'encrypted'],
        'regulated_safety_medical_reviews' => ['notes' => 'encrypted'],
        'regulated_susar_snapshots' => ['fatal_or_life_threatening' => 'boolean', 'snapshot_payload' => 'encrypted:array'],
        'regulated_e2b_transmissions' => ['validation_report' => 'encrypted:array'],
        'regulated_e2b_receipts' => ['receipt_payload' => 'encrypted:array'],
        'regulated_pv_reconciliation_items' => ['source_line_snapshot' => 'encrypted:array', 'resolution_notes' => 'encrypted'],
        'regulated_blind_break_requests' => ['reason' => 'encrypted'],
        'regulated_emergency_unblind_disclosures' => ['reason' => 'encrypted'],
        'regulated_emergency_unblind_reviews' => ['notes' => 'encrypted'],
        'regulated_imp_products' => ['description' => 'encrypted'],
        'regulated_imp_accountability' => ['reason' => 'encrypted'],
        'regulated_imp_reconciliations' => ['counts_snapshot' => 'encrypted:array', 'unresolved_items' => 'encrypted:array'],
        'regulated_device_incidents' => ['description' => 'encrypted', 'serious' => 'boolean'],
        'regulated_device_accountability' => ['condition_notes' => 'encrypted'],
        'regulated_device_unit_events' => ['reason' => 'encrypted', 'condition_notes' => 'encrypted'],
        'regulated_mdr_safety_versions' => ['canonical_payload' => 'encrypted:array'],
        'regulated_mdr_reportability_snapshots' => ['snapshot_payload' => 'encrypted:array'],
        'regulated_mdr_capas' => ['root_cause' => 'encrypted'],
        'regulated_mdr_capa_actions' => ['description' => 'encrypted', 'completion_evidence' => 'encrypted:array'],
        'regulated_mdr_capa_effectiveness_reviews' => ['evidence' => 'encrypted:array'],
        'regulated_specimen_chain' => ['notes' => 'encrypted'],
        'regulated_specimen_volume_events' => ['reason' => 'encrypted'],
        'regulated_performance_results' => ['result_value' => 'encrypted'],
        'regulated_ivdr_result_sources' => ['proposed_value' => 'encrypted', 'snapshot_payload' => 'encrypted:array', 'review_reason' => 'encrypted'],
        'regulated_lab_qc_decisions' => ['reason' => 'encrypted'],
        'regulated_ivdr_analysis_population' => ['exclusion_reason' => 'encrypted'],
        'regulated_ivdr_analysis_snapshots' => ['snapshot_payload' => 'encrypted:array'],
        'medical_coding_assignments' => ['source_term' => 'encrypted', 'preferred_term' => 'encrypted', 'rationale' => 'encrypted', 'code_metadata' => 'array'],
        'clinical_reconciliation_items' => ['source_value' => 'encrypted:array', 'normalized_value' => 'encrypted:array', 'discrepancies' => 'encrypted:array', 'review_reason' => 'encrypted'],
        'inbound_clinical_messages' => ['validation_errors' => 'array'],
        'participant_evidence_envelopes' => ['validation_errors' => 'array', 'review_reason' => 'encrypted'],
        'clinical_exports' => ['record_counts' => 'array'],
        'ai_review_cases' => ['input_manifest' => 'encrypted:array', 'dlp_summary' => 'encrypted:array', 'findings' => 'encrypted:array', 'abstained' => 'boolean'],
        'ai_review_events' => ['payload' => 'array'],
        'access_review_items' => ['notes' => 'encrypted'],
    ];

    /** Direct subject foreign-key tables covered by the subject graph. */
    private const SUBJECT_RESOURCE_TABLES = [
        'clinical_exports', 'clinical_reconciliation_items', 'crf_form_expectations',
        'eligibility_assessments', 'legal_holds', 'participant_evidence_envelopes',
        'privacy_requests', 'protocol_deviations', 'reconsent_tasks',
        'regulated_device_accountability', 'regulated_device_incidents',
        'regulated_device_unit_events', 'regulated_device_units',
        'regulated_imp_accountability', 'regulated_rtms_randomizations',
        'regulated_rtms_schedule_slots', 'regulated_safety_cases',
        'regulated_specimens', 'safety_events', 'soft_freezes', 'subject_consents',
        'subject_processing_restrictions', 'subject_visits', 'subjects',
    ];

    /** Tables with staff foreign keys that have a scoped, typed staff projection. */
    private const STAFF_INCLUDED_RESOURCE_TABLES = [
        'users', 'study_memberships', 'access_review_items', 'regulated_access_grants',
        'audit_events', 'ai_review_cases', 'clinical_exports', 'crf_form_expectation_events',
        'crf_form_expectations', 'crf_form_instances', 'crf_repeating_group_rows',
        'crf_rule_executions', 'crf_signatures', 'crf_unlock_requests',
        'data_review_marks', 'medical_coding_assignments', 'privacy_request_events', 'privacy_requests',
        'protocol_amendments', 'query_events', 'record_retention_policies',
        'regulated_device_accountability', 'regulated_device_incidents',
        'regulated_device_unit_events', 'regulated_device_units', 'regulated_devices',
        'regulated_execution_releases', 'regulated_lab_qc_decisions',
        'regulated_mdr_reportability_snapshots', 'regulated_performance_results',
        'regulated_safety_assessments', 'regulated_safety_case_versions',
        'regulated_safety_cases', 'regulated_safety_medical_reviews',
        'regulated_specimens', 'study_build_releases',
    ];

    /**
     * Explicit default-deny catalogue for user-linked tables not projected as
     * staff-owned data. Their user FK is an actor/witness reference on a row
     * that can contain another person's clinical or security data.
     */
    private const STAFF_EXCLUDED_RESOURCE_TABLES = [
        'access_review_campaigns', 'ai_review_events', 'ai_use_case_releases',
        'archive_checkpoints', 'clinical_mapping_versions',
        'clinical_reconciliation_items', 'clinical_reconstruction_imports',
        'consent_documents', 'crf_forms', 'crf_signature_invalidations',
        'data_queries', 'eligibility_assessments', 'legacy_study_build_binding_plans',
        'legal_holds', 'login_mfa_challenges', 'monitoring_capa_actions',
        'monitoring_finding_events', 'monitoring_findings', 'monitoring_plan_releases',
        'monitoring_risk_snapshots', 'participant_evidence_envelopes',
        'personal_data_incident_events', 'personal_data_incidents', 'privacy_host_outbox',
        'privacy_policy_releases', 'protocol_deviations', 'reconsent_tasks',
        'regulated_access_grant_events', 'regulated_artifacts', 'regulated_assays', 'regulated_blind_break_requests',
        'regulated_ctis_clock_events', 'regulated_ctis_notifications',
        'regulated_ctis_submission_receipts', 'regulated_e2b_transmissions',
        'regulated_emergency_unblind_disclosures', 'regulated_emergency_unblind_reviews',
        'regulated_imp_accountability', 'regulated_imp_batches', 'regulated_imp_products',
        'regulated_imp_reconciliations', 'regulated_imp_shipments',
        'regulated_imp_supply_events', 'regulated_ivdr_analysis_snapshots',
        'regulated_ivdr_result_sources', 'regulated_lab_qc_results',
        'regulated_lab_runs', 'regulated_mdr_capa_actions',
        'regulated_mdr_capa_effectiveness_reviews', 'regulated_mdr_capas',
        'regulated_mdr_safety_versions', 'regulated_plan_endpoints',
        'regulated_plan_jurisdictions', 'regulated_plan_versions',
        'regulated_pv_reconciliation_items', 'regulated_pv_reconciliation_runs',
        'regulated_pv_reconciliations', 'regulated_reporting_packages',
        'regulated_rtms_designs', 'regulated_rtms_randomizations',
        'regulated_rtms_schedule_slots', 'regulated_rtms_schedules',
        'regulated_safety_followups', 'regulated_specimen_chain',
        'regulated_specimen_volume_events', 'regulated_study_profiles',
        'regulated_submission_receipts', 'regulated_submissions',
        'regulated_susar_snapshots', 'safety_events', 'soft_freezes', 'studies',
        'study_archive_requests', 'study_build_activations', 'study_build_consent_requirements',
        'study_closeout_approvals', 'study_closeout_snapshots', 'study_sites',
        'study_unlock_requests', 'subject_consents', 'subjects',
        'terminology_releases', 'user_invitations', 'visit_templates',
    ];

    /** @return array<string, mixed> */
    public function forSubject(Subject $subject): array
    {
        $subject->loadMissing('study');
        $groups = [];
        $entityIds = [];
        $add = function (string $name, string $table, Builder $query, string $lineage) use (&$groups, &$entityIds): array {
            $groups[$name] = $this->records($table, $query, $lineage);
            $ids = $this->ids($table, $query);
            $entityIds[$table] = array_values(array_unique([
                ...($entityIds[$table] ?? []),
                ...$ids,
            ]));

            return $ids;
        };

        $add('subject', 'subjects', DB::table('subjects')->where('id', $subject->id), 'requested subject');
        $add('consents', 'subject_consents', DB::table('subject_consents')->where('subject_id', $subject->id), 'subject_id');
        $add('eligibility', 'eligibility_assessments', DB::table('eligibility_assessments')->where('subject_id', $subject->id), 'subject_id');
        $add('reconsent', 'reconsent_tasks', DB::table('reconsent_tasks')->where('subject_id', $subject->id), 'subject_id');
        $deviationIds = $add('deviations', 'protocol_deviations', DB::table('protocol_deviations')->where('subject_id', $subject->id), 'subject_id');
        $add('soft_freezes', 'soft_freezes', DB::table('soft_freezes')->where('subject_id', $subject->id), 'subject_id');
        $add('legal_holds', 'legal_holds', DB::table('legal_holds')->where('subject_id', $subject->id), 'subject_id');
        $privacyRequestIds = $add('privacy_requests', 'privacy_requests', DB::table('privacy_requests')->where('subject_id', $subject->id), 'subject_id');
        $add('privacy_request_events', 'privacy_request_events', $this->whereIn('privacy_request_events', 'privacy_request_id', $privacyRequestIds), 'privacy request -> subject');
        $add('processing_restrictions', 'subject_processing_restrictions', DB::table('subject_processing_restrictions')->where('subject_id', $subject->id), 'subject_id');

        $visitIds = $add('visits', 'subject_visits', DB::table('subject_visits')->where('subject_id', $subject->id), 'subject_id');
        $expectationIds = $add('crf_expectations', 'crf_form_expectations', DB::table('crf_form_expectations')->where('subject_id', $subject->id), 'subject_id');
        $add('crf_expectation_events', 'crf_form_expectation_events', $this->whereIn('crf_form_expectation_events', 'crf_form_expectation_id', $expectationIds), 'expectation -> subject');
        $instanceIds = $add('crf_instances', 'crf_form_instances', $this->whereIn('crf_form_instances', 'subject_visit_id', $visitIds), 'visit -> subject');
        foreach ([
            'crf_repeating_group_rows' => 'crf_form_instance_id',
            'crf_rule_executions' => 'crf_form_instance_id',
            'crf_signatures' => 'crf_form_instance_id',
            'data_queries' => 'crf_form_instance_id',
            'data_review_marks' => 'crf_form_instance_id',
            'crf_unlock_requests' => 'crf_form_instance_id',
        ] as $table => $foreign) {
            $childIds = $add($table, $table, $this->whereIn($table, $foreign, $instanceIds), "{$foreign} -> visit -> subject");
            if ($table === 'crf_signatures') {
                $add('crf_signature_invalidations', 'crf_signature_invalidations', $this->whereIn('crf_signature_invalidations', 'crf_signature_id', $childIds), 'signature -> CRF -> visit -> subject');
            } elseif ($table === 'data_queries') {
                $add('query_events', 'query_events', $this->whereIn('query_events', 'data_query_id', $childIds), 'query -> CRF -> visit -> subject');
            }
        }

        $safetyEventIds = $add('safety_events', 'safety_events', DB::table('safety_events')->where('subject_id', $subject->id), 'subject_id');
        $caseIds = $add('safety_cases', 'regulated_safety_cases', DB::table('regulated_safety_cases')->where('subject_id', $subject->id), 'subject_id');
        $followupIds = $add('safety_followups', 'regulated_safety_followups', $this->whereIn('regulated_safety_followups', 'safety_case_id', $caseIds), 'safety case -> subject');
        $versionIds = $add('safety_case_versions', 'regulated_safety_case_versions', $this->whereIn('regulated_safety_case_versions', 'safety_case_id', $caseIds), 'safety case -> subject');
        $add('safety_assessments', 'regulated_safety_assessments', $this->whereIn('regulated_safety_assessments', 'safety_case_version_id', $versionIds), 'safety version -> case -> subject');
        $add('safety_medical_reviews', 'regulated_safety_medical_reviews', $this->whereIn('regulated_safety_medical_reviews', 'safety_case_version_id', $versionIds), 'safety version -> case -> subject');
        $susarIds = $add('susar_snapshots', 'regulated_susar_snapshots', $this->whereIn('regulated_susar_snapshots', 'safety_case_version_id', $versionIds), 'safety version -> case -> subject');
        $transmissionQuery = $this->whereInAny('regulated_e2b_transmissions', [
            'safety_case_id' => $caseIds,
            'safety_case_version_id' => $versionIds,
            'safety_followup_id' => $followupIds,
            'susar_snapshot_id' => $susarIds,
        ]);
        $transmissionIds = $add('e2b_transmissions', 'regulated_e2b_transmissions', $transmissionQuery, 'safety case/version/SUSAR -> subject');
        $add('e2b_outbox', 'regulated_e2b_outbox', $this->whereIn('regulated_e2b_outbox', 'transmission_id', $transmissionIds), 'E2B transmission -> safety case -> subject');
        $add('e2b_receipts', 'regulated_e2b_receipts', $this->whereIn('regulated_e2b_receipts', 'transmission_id', $transmissionIds), 'E2B transmission -> safety case -> subject');
        $add('pv_reconciliation_items', 'regulated_pv_reconciliation_items', $this->whereInAny('regulated_pv_reconciliation_items', [
            'safety_case_version_id' => $versionIds,
            'e2b_transmission_id' => $transmissionIds,
        ]), 'safety version/E2B transmission -> subject');

        $randomizationIds = $add('randomization', 'regulated_rtms_randomizations', DB::table('regulated_rtms_randomizations')->where('subject_id', $subject->id), 'subject_id');
        $add('rtms_slots', 'regulated_rtms_schedule_slots', DB::table('regulated_rtms_schedule_slots')->where('consumed_subject_id', $subject->id), 'consumed_subject_id');
        $accountabilityIds = $add('imp_accountability', 'regulated_imp_accountability', DB::table('regulated_imp_accountability')->where('subject_id', $subject->id), 'subject_id');
        $kitIds = array_values(array_unique([
            ...$this->values('regulated_rtms_randomizations', 'kit_id', $randomizationIds),
            ...$this->values('regulated_imp_accountability', 'kit_id', $accountabilityIds),
        ]));
        $kitIds = $add('rtms_kits', 'regulated_rtms_kits', $this->whereIn('regulated_rtms_kits', 'id', $kitIds), 'subject randomization/accountability -> blinded kit');
        $batchIds = $this->values('regulated_rtms_kits', 'imp_batch_id', $kitIds);
        $shipmentIds = $this->values('regulated_rtms_kits', 'imp_shipment_id', $kitIds);
        $shipmentIds = $add('imp_shipments', 'regulated_imp_shipments', $this->whereInAny('regulated_imp_shipments', [
            'id' => $shipmentIds,
            'imp_batch_id' => $batchIds,
        ]), 'subject-linked kit -> shipment/batch');
        $batchIds = array_values(array_unique([
            ...$batchIds,
            ...$this->values('regulated_imp_shipments', 'imp_batch_id', $shipmentIds),
        ]));
        $batchIds = $add('imp_batches', 'regulated_imp_batches', $this->whereIn('regulated_imp_batches', 'id', $batchIds), 'subject-linked kit/shipment -> batch');
        $productIds = $this->values('regulated_imp_batches', 'imp_product_id', $batchIds);
        $add('imp_products', 'regulated_imp_products', $this->whereIn('regulated_imp_products', 'id', $productIds), 'batch -> blinded IMP product; treatment arm excluded');
        $add('imp_supply_events', 'regulated_imp_supply_events', $this->whereIn('regulated_imp_supply_events', 'imp_shipment_id', $shipmentIds), 'shipment -> subject-linked kit');
        $add('imp_reconciliations', 'regulated_imp_reconciliations', $this->whereIn('regulated_imp_reconciliations', 'imp_batch_id', $batchIds), 'batch -> subject-linked kit');

        $add('blind_break_requests', 'regulated_blind_break_requests', $this->whereIn('regulated_blind_break_requests', 'randomization_id', $randomizationIds), 'randomization -> subject');
        $disclosureQuery = $this->whereIn('regulated_emergency_unblind_disclosures', 'randomization_id', $randomizationIds);
        if (Schema::hasColumn('regulated_emergency_unblind_disclosures', 'study_id')) {
            $disclosureQuery->where('study_id', $subject->study_id);
        }
        $disclosureIds = $add('unblind_disclosures', 'regulated_emergency_unblind_disclosures', $disclosureQuery, 'randomization -> subject; treatment arm and allocation secrets excluded');
        $add('unblind_reviews', 'regulated_emergency_unblind_reviews', $this->whereIn('regulated_emergency_unblind_reviews', 'disclosure_id', $disclosureIds), 'disclosure -> randomization -> subject');

        $deviceIncidentIds = $add('device_incidents', 'regulated_device_incidents', DB::table('regulated_device_incidents')->where('subject_id', $subject->id), 'subject_id');
        $deviceAccountabilityIds = $add('device_accountability', 'regulated_device_accountability', DB::table('regulated_device_accountability')->where('subject_id', $subject->id), 'subject_id');
        $unitEventIds = $add('device_unit_events', 'regulated_device_unit_events', DB::table('regulated_device_unit_events')->where('subject_id', $subject->id), 'subject_id');
        $unitIds = $this->values('regulated_device_unit_events', 'device_unit_id', $unitEventIds);
        $unitIds = array_values(array_unique([...$unitIds, ...$this->columnValues(DB::table('regulated_device_units')->where('current_subject_id', $subject->id), 'id')]));
        $unitIds = $add('device_units', 'regulated_device_units', $this->whereIn('regulated_device_units', 'id', $unitIds), 'current subject or subject-linked unit event');
        $deviceIds = array_values(array_unique([
            ...$this->values('regulated_device_incidents', 'device_id', $deviceIncidentIds),
            ...$this->values('regulated_device_accountability', 'device_id', $deviceAccountabilityIds),
            ...$this->values('regulated_device_units', 'device_id', $unitIds),
        ]));
        $add('devices', 'regulated_devices', $this->whereIn('regulated_devices', 'id', $deviceIds), 'incident/accountability/unit -> device metadata');
        $mdrVersionIds = $add('mdr_safety_versions', 'regulated_mdr_safety_versions', $this->whereIn('regulated_mdr_safety_versions', 'device_incident_id', $deviceIncidentIds), 'device incident -> subject');
        $add('mdr_safety_assessments', 'regulated_safety_assessments', $this->whereIn('regulated_safety_assessments', 'mdr_safety_version_id', $mdrVersionIds), 'MDR safety version -> device incident -> subject');
        $reportabilityIds = $add('mdr_reportability', 'regulated_mdr_reportability_snapshots', $this->whereInAny('regulated_mdr_reportability_snapshots', [
            'device_incident_id' => $deviceIncidentIds, 'mdr_safety_version_id' => $mdrVersionIds,
        ]), 'MDR version/incident -> subject');
        $capaIds = $add('mdr_capa', 'regulated_mdr_capas', $this->whereIn('regulated_mdr_capas', 'reportability_snapshot_id', $reportabilityIds), 'reportability -> incident -> subject');
        $actionIds = $add('mdr_capa_actions', 'regulated_mdr_capa_actions', $this->whereIn('regulated_mdr_capa_actions', 'mdr_capa_id', $capaIds), 'CAPA -> reportability -> subject');
        $add('mdr_capa_reviews', 'regulated_mdr_capa_effectiveness_reviews', $this->whereInAny('regulated_mdr_capa_effectiveness_reviews', [
            'mdr_capa_id' => $capaIds, 'mdr_capa_action_id' => $actionIds,
        ]), 'CAPA/action -> incident -> subject');

        $specimenIds = $add('specimens', 'regulated_specimens', DB::table('regulated_specimens')->where('subject_id', $subject->id), 'subject_id');
        $add('specimen_chain', 'regulated_specimen_chain', $this->whereIn('regulated_specimen_chain', 'specimen_id', $specimenIds), 'specimen -> subject');
        $add('specimen_volume', 'regulated_specimen_volume_events', $this->whereInAny('regulated_specimen_volume_events', [
            'specimen_id' => $specimenIds, 'related_specimen_id' => $specimenIds,
        ]), 'specimen -> subject');
        $resultIds = $add('performance_results', 'regulated_performance_results', $this->whereIn('regulated_performance_results', 'specimen_id', $specimenIds), 'specimen -> subject');
        $sourceIds = $add('ivdr_result_sources', 'regulated_ivdr_result_sources', $this->whereIn('regulated_ivdr_result_sources', 'specimen_id', $specimenIds), 'specimen -> subject');
        $labRunIds = array_values(array_unique([
            ...$this->ids('regulated_lab_runs', $this->whereIn('regulated_lab_runs', 'specimen_id', $specimenIds)),
            ...$this->values('regulated_ivdr_result_sources', 'lab_run_id', $sourceIds),
            ...$this->values('regulated_performance_results', 'lab_run_id', $resultIds),
        ]));
        $labRunIds = $add('lab_runs', 'regulated_lab_runs', $this->whereIn('regulated_lab_runs', 'id', $labRunIds), 'direct specimen/run or result source -> subject');
        $add('lab_qc_results', 'regulated_lab_qc_results', $this->whereIn('regulated_lab_qc_results', 'lab_run_id', $labRunIds), 'lab run -> specimen result -> subject');
        $add('lab_qc_decisions', 'regulated_lab_qc_decisions', $this->whereIn('regulated_lab_qc_decisions', 'lab_run_id', $labRunIds), 'lab run -> specimen result -> subject');

        $populationIds = $add('ivdr_analysis_population', 'regulated_ivdr_analysis_population', $this->whereInAny('regulated_ivdr_analysis_population', [
            'specimen_id' => $specimenIds,
            'performance_result_id' => $resultIds,
        ]), 'specimen/performance result -> subject');
        $analysisSnapshotIds = $this->values('regulated_ivdr_analysis_population', 'analysis_snapshot_id', $populationIds);
        $add('ivdr_analysis_snapshots', 'regulated_ivdr_analysis_snapshots', $this->whereIn('regulated_ivdr_analysis_snapshots', 'id', $analysisSnapshotIds), 'analysis population -> specimen -> subject');

        $codingQuery = $this->whereSourceRecord('medical_coding_assignments', [
            'safety_event' => $safetyEventIds,
            'device_incident' => $deviceIncidentIds,
            'protocol_deviation' => $deviationIds,
        ]);
        if (Schema::hasColumn('medical_coding_assignments', 'study_id')) {
            $codingQuery->where('study_id', $subject->study_id);
        }
        $add('medical_coding', 'medical_coding_assignments', $codingQuery, 'coded safety/device/deviation source -> subject');

        $reconciliationIds = $add('integration_reconciliation', 'clinical_reconciliation_items', DB::table('clinical_reconciliation_items')->where('subject_id', $subject->id), 'subject_id');
        $messageIds = $this->values('clinical_reconciliation_items', 'inbound_clinical_message_id', $reconciliationIds);
        $add('integration_messages', 'inbound_clinical_messages', $this->whereIn('inbound_clinical_messages', 'id', $messageIds), 'reconciliation -> subject; payload excluded');
        $add('participant_evidence', 'participant_evidence_envelopes', DB::table('participant_evidence_envelopes')->where('subject_id', $subject->id), 'subject_id; payload excluded');
        $add('clinical_exports', 'clinical_exports', DB::table('clinical_exports')->where('subject_id', $subject->id), 'subject_id; artifact path and manifest excluded');

        $aiCaseIds = $add('ai_cases', 'ai_review_cases', $this->aiCasesForSubject($subject), 'unambiguous hashed CRF/coding source -> subject');
        $add('ai_case_events', 'ai_review_events', $this->whereIn('ai_review_events', 'ai_review_case_id', $aiCaseIds), 'AI case -> unambiguous subject source');

        $add('audit_events', 'audit_events', $this->auditEventsForSubject($subject, $entityIds), 'tenant + study + subject graph entity; payload, actor and network identifiers excluded');

        $manifest = [
            'contract' => 'clinic-privacy-subject-disclosure.v1',
            'scope' => ['subject_uuid' => $subject->uuid, 'study_uuid' => $subject->study->uuid],
            'record_groups' => $groups,
            'excluded' => [
                ['class' => 'study_site_aggregate_artifacts', 'reason' => 'not uniquely attributable to the requested subject'],
                ['class' => 'study_level_reporting_packages', 'reason' => 'may disclose other subjects; subject-linked descendants are listed instead'],
                ['class' => 'raw_integration_payloads', 'reason' => 'controlled payloads may contain third-party identifiers; hashes and lineage only'],
                ['class' => 'direct_identity_vault', 'reason' => 'identity resolution remains in the separately controlled identity vault'],
            ],
        ];

        return [...$manifest, 'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest))];
    }

    /** @return array<string, mixed> */
    public function forStaff(User $user, Study $study): array
    {
        $user->loadMissing('tenant');
        if ((int) $user->tenant_id !== (int) $study->tenant_id) {
            throw ValidationException::withMessages([
                'study' => 'Staff privacy discovery must be scoped to a study in the requested user tenant.',
            ]);
        }

        $groups = [];
        $membershipQuery = DB::table('study_memberships')
            ->where('study_id', $study->id)
            ->where('user_id', $user->id);
        $membershipIds = $this->ids('study_memberships', $membershipQuery);
        $groups['profile'] = $this->records(
            'users',
            DB::table('users')->where('id', $user->id)->where('tenant_id', $study->tenant_id),
            'requested user in requested study tenant; own name/email included, credentials excluded',
            true,
        );
        $groups['memberships'] = $this->records('study_memberships', $membershipQuery, 'requested user + requested study');
        $accessReviewQuery = $this->whereInAny('access_review_items', [
            'study_membership_id' => $membershipIds, 'reviewed_by' => [$user->id],
        ]);
        if (Schema::hasColumn('access_review_items', 'study_id')) {
            $accessReviewQuery->where('study_id', $study->id);
        }
        $groups['access_review_items'] = $this->records('access_review_items', $accessReviewQuery, 'requested user + requested study membership/review decision');
        $grantQuery = $this->whereInAny('regulated_access_grants', [
            'user_id' => [$user->id], 'training_confirmed_by' => [$user->id], 'requested_by' => [$user->id],
            'approved_by' => [$user->id], 'granted_by' => [$user->id],
        ]);
        if (Schema::hasColumn('regulated_access_grants', 'study_id')) {
            $grantQuery->where('study_id', $study->id);
        }
        $groups['regulated_access_grants'] = $this->records('regulated_access_grants', $grantQuery, 'requested user + requested study delegation/training/approval');

        $actorTables = [
            'crf_signatures' => ['signer_id'],
            'crf_form_expectations' => ['status_changed_by'],
            'crf_form_expectation_events' => ['actor_id'],
            'crf_form_instances' => ['last_changed_by'],
            'crf_repeating_group_rows' => ['created_by', 'last_changed_by', 'tombstoned_by'],
            'crf_rule_executions' => ['executed_by'],
            'clinical_exports' => ['requested_by'],
            'protocol_amendments' => ['created_by', 'approved_by'],
            'record_retention_policies' => ['created_by', 'approved_by'],
            'study_build_releases' => ['generated_by', 'approved_by'],
            'regulated_execution_releases' => ['created_by', 'approved_by'],
            'regulated_safety_cases' => ['created_by', 'finalized_by'],
            'regulated_safety_case_versions' => ['created_by'],
            'regulated_mdr_reportability_snapshots' => ['owner_id', 'finalized_by'],
            'regulated_lab_qc_decisions' => ['decided_by', 'approved_by'],
            'regulated_devices' => ['registered_by'],
            'regulated_device_incidents' => ['reported_by'],
            'regulated_device_accountability' => ['recorded_by'],
            'regulated_device_unit_events' => ['recorded_by', 'witnessed_by'],
            'regulated_device_units' => ['registered_by'],
            'regulated_specimens' => ['created_by'],
            'regulated_performance_results' => ['recorded_by', 'reviewed_by'],
            'medical_coding_assignments' => ['coded_by', 'reviewed_by'],
            'ai_review_cases' => ['requested_by', 'reviewed_by'],
            'privacy_request_events' => ['actor_user_id'],
            'privacy_requests' => ['staff_user_id'],
        ];
        foreach ($actorTables as $table => $columns) {
            $query = $this->whereInAny($table, array_fill_keys($columns, [$user->id]));
            if (Schema::hasColumn($table, 'study_id')) {
                $query->where('study_id', $study->id);
            } else {
                $query->whereRaw('1 = 0');
            }
            if (Schema::hasColumn($table, 'tenant_id')) {
                $query->where('tenant_id', $study->tenant_id);
            }
            $groups[$table] = $this->records($table, $query, 'requested user actor + explicit tenant/study scope');
        }

        $instanceIds = $this->ids('crf_form_instances', DB::table('crf_form_instances')->where('study_id', $study->id));
        $dataQueryIds = $this->ids('data_queries', $this->whereIn('data_queries', 'crf_form_instance_id', $instanceIds));
        $caseVersionIds = $this->ids('regulated_safety_case_versions', DB::table('regulated_safety_case_versions')->where('study_id', $study->id));
        foreach ([
            'data_review_marks' => [$this->whereIn('data_review_marks', 'crf_form_instance_id', $instanceIds), ['reviewed_by']],
            'crf_unlock_requests' => [$this->whereIn('crf_unlock_requests', 'crf_form_instance_id', $instanceIds), ['requested_by', 'decided_by']],
            'query_events' => [$this->whereIn('query_events', 'data_query_id', $dataQueryIds), ['actor_id']],
            'regulated_safety_assessments' => [$this->whereIn('regulated_safety_assessments', 'safety_case_version_id', $caseVersionIds), ['assessed_by']],
            'regulated_safety_medical_reviews' => [$this->whereIn('regulated_safety_medical_reviews', 'safety_case_version_id', $caseVersionIds), ['reviewed_by']],
        ] as $table => [$studyQuery, $columns]) {
            $eligibleColumns = array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn($table, $column),
            ));
            if ($eligibleColumns === []) {
                $studyQuery->whereRaw('1 = 0');
            } else {
                $studyQuery->where(function (Builder $actorQuery) use ($eligibleColumns, $user): void {
                    foreach ($eligibleColumns as $column) {
                        $actorQuery->orWhere($column, $user->id);
                    }
                });
            }
            $groups[$table] = $this->records($table, $studyQuery, 'requested user actor + parent entity constrained to requested study');
        }

        $groups['audit_events'] = $this->records('audit_events', DB::table('audit_events')
            ->where('tenant_id', $study->tenant_id)
            ->where('study_id', $study->id)
            ->where('actor_id', $user->id), 'requested actor + tenant + study; payload, IP and user agent excluded');

        $manifest = [
            'contract' => 'clinic-privacy-staff-disclosure.v1',
            'scope' => ['user_uuid' => $user->uuid, 'tenant_uuid' => $user->tenant?->uuid, 'study_uuid' => $study->uuid],
            'record_groups' => $groups,
            'redactions' => ['other_user_identifiers', 'credentials', 'authentication_challenges', 'network_identifiers', 'unblinded_allocations'],
        ];

        return [...$manifest, 'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest))];
    }

    /** @return array<string, array{included: bool, reason: string}> */
    public static function subjectResourceClassifications(): array
    {
        $classified = [];
        foreach (self::SUBJECT_RESOURCE_TABLES as $table) {
            $classified[$table] = [
                'included' => true,
                'reason' => 'Explicit subject foreign-key edge is included in the tenant/study-scoped disclosure graph.',
            ];
        }
        ksort($classified);

        return $classified;
    }

    /** @return array<string, array{included: bool, reason: string}> */
    public static function staffResourceClassifications(): array
    {
        $classified = [];
        foreach (self::STAFF_INCLUDED_RESOURCE_TABLES as $table) {
            $classified[$table] = [
                'included' => true,
                'reason' => 'A typed projection is available with explicit tenant and study scoping.',
            ];
        }
        foreach (self::STAFF_EXCLUDED_RESOURCE_TABLES as $table) {
            $classified[$table] = [
                'included' => false,
                'reason' => 'The user foreign key is an actor/witness reference on shared clinical, security or study evidence; raw disclosure could expose another person and is represented by scoped audit metadata instead.',
            ];
        }
        ksort($classified);

        return $classified;
    }

    /** @param array<string, array<int, int>> $sources */
    private function whereSourceRecord(string $table, array $sources): Builder
    {
        $query = DB::table($table);
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, 'source_type')
            || ! Schema::hasColumn($table, 'source_id')) {
            return $query->whereRaw('1 = 0');
        }

        $eligible = collect($sources)->filter(fn (array $ids): bool => $ids !== []);
        if ($eligible->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scope) use ($eligible): void {
            foreach ($eligible as $sourceType => $ids) {
                $scope->orWhere(function (Builder $edge) use ($sourceType, $ids): void {
                    $edge->where('source_type', $sourceType)->whereIn('source_id', $ids);
                });
            }
        });
    }

    private function aiCasesForSubject(Subject $subject): Builder
    {
        $query = DB::table('ai_review_cases');
        if (! Schema::hasTable('ai_review_cases')) {
            return $query->whereRaw('1 = 0');
        }

        /** @var array<string, array<string, array<int, int>>> $sourceMaps */
        $sourceMaps = [
            'rule_finding' => [],
            'validation_finding' => [],
            'coding_assignment' => [],
        ];

        if (Schema::hasTable('crf_rule_executions')
            && Schema::hasTable('crf_form_instances')
            && Schema::hasTable('subject_visits')) {
            $ruleRows = DB::table('crf_rule_executions as rule')
                ->join('crf_form_instances as instance', 'instance.id', '=', 'rule.crf_form_instance_id')
                ->join('subject_visits as visit', 'visit.id', '=', 'instance.subject_visit_id')
                ->where('rule.study_id', $subject->study_id)
                ->get(['rule.id', 'rule.uuid', 'visit.subject_id']);
            $this->indexHashedSources($sourceMaps['rule_finding'], $ruleRows);
            $this->indexHashedSources($sourceMaps['validation_finding'], $ruleRows);
        }
        if (Schema::hasTable('crf_form_instances') && Schema::hasTable('subject_visits')) {
            $instanceRows = DB::table('crf_form_instances as instance')
                ->join('subject_visits as visit', 'visit.id', '=', 'instance.subject_visit_id')
                ->where('instance.study_id', $subject->study_id)
                ->get(['instance.id', 'instance.uuid', 'visit.subject_id']);
            $this->indexHashedSources($sourceMaps['validation_finding'], $instanceRows);
        }
        if (Schema::hasTable('data_queries')
            && Schema::hasTable('crf_form_instances')
            && Schema::hasTable('subject_visits')) {
            $queryRows = DB::table('data_queries as data_query')
                ->join('crf_form_instances as instance', 'instance.id', '=', 'data_query.crf_form_instance_id')
                ->join('subject_visits as visit', 'visit.id', '=', 'instance.subject_visit_id')
                ->where('instance.study_id', $subject->study_id)
                ->get(['data_query.id', 'data_query.uuid', 'visit.subject_id']);
            $this->indexHashedSources($sourceMaps['validation_finding'], $queryRows);
        }

        if (Schema::hasTable('medical_coding_assignments')) {
            foreach ([
                'safety_event' => 'safety_events',
                'device_incident' => 'regulated_device_incidents',
                'protocol_deviation' => 'protocol_deviations',
            ] as $sourceType => $sourceTable) {
                if (! Schema::hasTable($sourceTable) || ! Schema::hasColumn($sourceTable, 'subject_id')) {
                    continue;
                }
                $codingRows = DB::table('medical_coding_assignments as coding')
                    ->join("{$sourceTable} as source", 'source.id', '=', 'coding.source_id')
                    ->where('coding.study_id', $subject->study_id)
                    ->where('coding.source_type', $sourceType)
                    ->whereNotNull('source.subject_id')
                    ->get(['coding.id', 'coding.uuid', 'source.subject_id']);
                $this->indexHashedSources($sourceMaps['coding_assignment'], $codingRows);
            }
        }

        $allowed = [];
        foreach ($sourceMaps as $sourceType => $hashSubjects) {
            foreach ($hashSubjects as $hash => $subjectIds) {
                $subjectIds = array_values(array_unique($subjectIds));
                if ($subjectIds === [(int) $subject->id]) {
                    $allowed[$sourceType][] = $hash;
                }
            }
        }
        $allowed = array_filter($allowed);
        if ($allowed === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('tenant_id', $subject->study->tenant_id)
            ->where('study_id', $subject->study_id)
            ->where(function (Builder $sourceScope) use ($allowed): void {
                foreach ($allowed as $sourceType => $hashes) {
                    $sourceScope->orWhere(function (Builder $edge) use ($sourceType, $hashes): void {
                        $edge->where('source_type', $sourceType)->whereIn('source_id', $hashes);
                    });
                }
            });
    }

    /**
     * @param  array<string, array<int, int>>  $index
     * @param  Collection<int, object>  $rows
     */
    private function indexHashedSources(array &$index, Collection $rows): void
    {
        foreach ($rows as $row) {
            foreach ([(string) $row->id, (string) $row->uuid] as $sourceReference) {
                $hash = hash('sha256', $sourceReference);
                $index[$hash][] = (int) $row->subject_id;
            }
        }
    }

    /** @param array<string, array<int, int>> $entityIds */
    private function auditEventsForSubject(Subject $subject, array $entityIds): Builder
    {
        $query = DB::table('audit_events');
        if (! Schema::hasTable('audit_events')) {
            return $query->whereRaw('1 = 0');
        }

        $edges = [];
        foreach ($entityIds as $table => $ids) {
            $modelClass = $this->resourceModelClass($table);
            if ($modelClass !== null && $ids !== []) {
                $edges[] = [$modelClass, array_map('strval', $ids)];
            }
        }
        if ($edges === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('tenant_id', $subject->study->tenant_id)
            ->where('study_id', $subject->study_id)
            ->where(function (Builder $scope) use ($edges): void {
                foreach ($edges as [$entityType, $ids]) {
                    $scope->orWhere(function (Builder $edge) use ($entityType, $ids): void {
                        $edge->where('entity_type', $entityType)->whereIn('entity_id', $ids);
                    });
                }
            });
    }

    /** @return class-string<Model>|null */
    private function resourceModelClass(string $table): ?string
    {
        return match ($table) {
            'subjects' => Subject::class,
            'subject_consents' => SubjectConsent::class,
            'eligibility_assessments' => EligibilityAssessment::class,
            'reconsent_tasks' => ReconsentTask::class,
            'protocol_deviations' => ProtocolDeviation::class,
            'soft_freezes' => SoftFreeze::class,
            'legal_holds' => LegalHold::class,
            'privacy_requests' => PrivacyRequest::class,
            'privacy_request_events' => PrivacyRequestEvent::class,
            'subject_processing_restrictions' => SubjectProcessingRestriction::class,
            'subject_visits' => SubjectVisit::class,
            'crf_form_expectations' => CrfFormExpectation::class,
            'crf_form_expectation_events' => CrfFormExpectationEvent::class,
            'crf_form_instances' => CrfFormInstance::class,
            'crf_repeating_group_rows' => CrfRepeatingGroupRow::class,
            'crf_rule_executions' => CrfRuleExecution::class,
            'crf_signatures' => CrfSignature::class,
            'crf_signature_invalidations' => CrfSignatureInvalidation::class,
            'data_queries' => DataQuery::class,
            'query_events' => QueryEvent::class,
            'data_review_marks' => DataReviewMark::class,
            'crf_unlock_requests' => CrfUnlockRequest::class,
            'safety_events' => SafetyEvent::class,
            'regulated_safety_cases' => RegulatedSafetyCase::class,
            'regulated_safety_followups' => RegulatedSafetyFollowup::class,
            'regulated_safety_case_versions' => RegulatedSafetyCaseVersion::class,
            'regulated_safety_assessments' => RegulatedSafetyAssessment::class,
            'regulated_safety_medical_reviews' => RegulatedSafetyMedicalReview::class,
            'regulated_susar_snapshots' => SusarSnapshot::class,
            'regulated_e2b_transmissions' => E2bTransmission::class,
            'regulated_e2b_outbox' => E2bOutbox::class,
            'regulated_e2b_receipts' => E2bReceipt::class,
            'regulated_pv_reconciliation_items' => PvReconciliationItem::class,
            'regulated_rtms_randomizations' => RtmsRandomization::class,
            'regulated_rtms_schedule_slots' => RtmsScheduleSlot::class,
            'regulated_rtms_kits' => RtmsKit::class,
            'regulated_blind_break_requests' => BlindBreakRequest::class,
            'regulated_emergency_unblind_disclosures' => EmergencyUnblindDisclosure::class,
            'regulated_emergency_unblind_reviews' => EmergencyUnblindReview::class,
            'regulated_imp_products' => ImpProduct::class,
            'regulated_imp_batches' => ImpBatch::class,
            'regulated_imp_shipments' => ImpShipment::class,
            'regulated_imp_supply_events' => ImpSupplyEvent::class,
            'regulated_imp_accountability' => ImpAccountabilityEntry::class,
            'regulated_imp_reconciliations' => ImpReconciliation::class,
            'regulated_devices' => RegulatedDevice::class,
            'regulated_device_incidents' => DeviceIncident::class,
            'regulated_device_accountability' => DeviceAccountabilityEntry::class,
            'regulated_device_unit_events' => RegulatedDeviceUnitEvent::class,
            'regulated_device_units' => RegulatedDeviceUnit::class,
            'regulated_mdr_safety_versions' => RegulatedMdrSafetyVersion::class,
            'regulated_mdr_reportability_snapshots' => RegulatedMdrReportabilitySnapshot::class,
            'regulated_mdr_capas' => RegulatedMdrCapa::class,
            'regulated_mdr_capa_actions' => RegulatedMdrCapaAction::class,
            'regulated_mdr_capa_effectiveness_reviews' => RegulatedMdrCapaEffectivenessReview::class,
            'regulated_specimens' => RegulatedSpecimen::class,
            'regulated_specimen_chain' => SpecimenCustodyEvent::class,
            'regulated_specimen_volume_events' => RegulatedSpecimenVolumeEvent::class,
            'regulated_performance_results' => PerformanceResult::class,
            'regulated_ivdr_result_sources' => RegulatedIvdrResultSource::class,
            'regulated_lab_runs' => RegulatedLabRun::class,
            'regulated_lab_qc_results' => RegulatedLabQcResult::class,
            'regulated_lab_qc_decisions' => RegulatedLabQcDecision::class,
            'regulated_ivdr_analysis_population' => RegulatedIvdrAnalysisPopulation::class,
            'regulated_ivdr_analysis_snapshots' => RegulatedIvdrAnalysisSnapshot::class,
            'medical_coding_assignments' => MedicalCodingAssignment::class,
            'clinical_reconciliation_items' => ClinicalReconciliationItem::class,
            'inbound_clinical_messages' => InboundClinicalMessage::class,
            'participant_evidence_envelopes' => ParticipantEvidenceEnvelope::class,
            'clinical_exports' => ClinicalExport::class,
            'ai_review_cases' => AiReviewCase::class,
            'ai_review_events' => AiReviewEvent::class,
            'audit_events' => AuditEvent::class,
            'users' => User::class,
            'study_memberships' => StudyMembership::class,
            'access_review_items' => AccessReviewItem::class,
            'regulated_access_grants' => RegulatedAccessGrant::class,
            'protocol_amendments' => ProtocolAmendment::class,
            'record_retention_policies' => RecordRetentionPolicy::class,
            'study_build_releases' => StudyBuildRelease::class,
            'regulated_execution_releases' => RegulatedExecutionRelease::class,
            default => null,
        };
    }

    /** @param array<int, int|string> $values */
    private function whereIn(string $table, string $column, array $values): Builder
    {
        $query = DB::table($table);
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || $values === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($column, $values);
    }

    /** @param array<string, array<int, int|string>> $edges */
    private function whereInAny(string $table, array $edges): Builder
    {
        $query = DB::table($table);
        if (! Schema::hasTable($table)) {
            return $query->whereRaw('1 = 0');
        }
        $eligible = collect($edges)->filter(fn (array $values, string $column): bool => $values !== [] && Schema::hasColumn($table, $column));
        if ($eligible->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scope) use ($eligible): void {
            foreach ($eligible as $column => $values) {
                $scope->orWhereIn($column, $values);
            }
        });
    }

    /** @return array<int, int> */
    private function ids(string $table, Builder $query): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        return $this->columnValues($query, 'id');
    }

    /** @param array<int, int> $rowIds @return array<int, int> */
    private function values(string $table, string $column, array $rowIds): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || $rowIds === []) {
            return [];
        }

        return $this->columnValues(DB::table($table)->whereIn('id', $rowIds), $column);
    }

    /** @return array<int, int> */
    private function columnValues(Builder $query, string $column): array
    {
        return $query->clone()->whereNotNull($column)->pluck($column)->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /** @return array<string, mixed> */
    private function records(string $table, Builder $query, string $lineage, bool $allowRequestedPrincipalIdentifiers = false): array
    {
        if (! Schema::hasTable($table)) {
            return ['lineage' => $lineage, 'count' => 0, 'records' => [], 'availability' => 'table_not_installed'];
        }

        $projection = self::RESOURCE_FIELDS[$table] ?? null;
        if ($projection === null) {
            return ['lineage' => $lineage, 'count' => 0, 'records' => [], 'availability' => 'projection_not_classified'];
        }

        $available = Schema::getColumnListing($table);
        $columns = array_values(array_intersect($projection, $available));
        $ids = $this->ids($table, $query);
        if ($ids === []) {
            return [
                'lineage' => $lineage,
                'count' => 0,
                'records' => [],
                'availability' => 'included',
                'projection' => $columns,
            ];
        }

        $modelClass = $this->resourceModelClass($table);
        $projector = $modelClass !== null
            ? new $modelClass
            : new class extends Model
            {
                public $timestamps = false;

                protected $guarded = [];
            };
        $projector->setTable($table);
        $projector->setConnection(DB::connection()->getName());
        $casts = array_intersect_key(self::RESOURCE_CASTS[$table] ?? [], array_flip($columns));
        if ($casts !== []) {
            $projector->mergeCasts($casts);
        }

        $rows = $projector->newQuery()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get(['id', ...$columns])
            ->map(function (Model $row) use ($table, $columns, $allowRequestedPrincipalIdentifiers): array {
                $values = [];
                foreach ($columns as $column) {
                    try {
                        $value = $row->getAttribute($column);
                    } catch (Throwable) {
                        // A legacy or corrupt ciphertext is never emitted as a
                        // fallback. The record stays discoverable, but the
                        // individual value is marked unavailable.
                        $value = '[UNAVAILABLE]';
                    }
                    $values[$column] = $this->normalizeDisclosureValue(
                        $value,
                        $column,
                        $allowRequestedPrincipalIdentifiers,
                        0,
                    );
                }

                return [
                    'record_ref' => hash('sha256', $table.'|'.$row->getKey().'|'.($values['uuid'] ?? 'no-uuid')),
                    ...$values,
                ];
            })->all();

        return [
            'lineage' => $lineage,
            'count' => count($rows),
            'records' => $rows,
            'availability' => 'included',
            'projection' => $columns,
        ];
    }

    private function normalizeDisclosureValue(mixed $value, string $key, bool $allowDirectIdentifiers, int $depth): mixed
    {
        if (! $allowDirectIdentifiers && $this->isDirectIdentifierKey($key, $depth)) {
            return '[REDACTED]';
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if ($value instanceof DateTimeInterface) {
            if ($key === 'year_month_of_birth') {
                return $value->format('Y-m');
            }

            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $nestedKey => $nestedValue) {
                $safe[$nestedKey] = $this->normalizeDisclosureValue(
                    $nestedValue,
                    (string) $nestedKey,
                    $allowDirectIdentifiers,
                    $depth + 1,
                );
            }

            return $safe;
        }
        if (is_object($value) && method_exists($value, 'toArray')) {
            return $this->normalizeDisclosureValue($value->toArray(), $key, $allowDirectIdentifiers, $depth);
        }

        $string = (string) $value;
        if ($allowDirectIdentifiers) {
            return $string;
        }

        return $this->redactDirectIdentifiers($string);
    }

    private function isDirectIdentifierKey(string $key, int $depth): bool
    {
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $key) ?? $key);
        if ($depth > 0 && in_array($key, ['name', 'initials'], true)) {
            return true;
        }

        return preg_match(
            '/(?:^|_)(?:password|passphrase|remember_token|access_token|refresh_token|api_key|secret|credential|private_key|identity_vault_reference|treatment_arm|arm|allocation|allocation_code|first_name|last_name|full_name|patient_name|participant_name|subject_name|initials|email|email_address|phone|phone_number|mobile|address|street_address|postal_address|date_of_birth|birth_date|dob|pesel|mrn|medical_record_number|national_id|passport|social_security_number|external_identifier|source_record_key|ip_address|user_agent|custodian)(?:_|$)/',
            $key,
        ) === 1;
    }

    private function redactDirectIdentifiers(string $value): string
    {
        $value = preg_replace(
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            '[REDACTED-EMAIL]',
            $value,
        ) ?? $value;
        $value = preg_replace(
            '/\b(?:PESEL|MRN|NATIONAL[ _-]?ID|PASSPORT)\s*[:#-]?\s*[A-Z0-9-]{5,}\b/i',
            '[REDACTED-IDENTIFIER]',
            $value,
        ) ?? $value;
        $value = preg_replace('/(?<!\d)\d{11}(?!\d)/', '[REDACTED-IDENTIFIER]', $value) ?? $value;
        $value = preg_replace(
            '/(?<![\dA-Z])(?:\+\d{1,3}[ .-]?)?(?:\d[ .-]?){9,12}(?![\dA-Z])/i',
            '[REDACTED-PHONE]',
            $value,
        ) ?? $value;

        return $value;
    }
}
