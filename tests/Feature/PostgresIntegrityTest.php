<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\InboundClinicalMessage;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Integrations\ClinicalMappingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific integrity evidence.');
        }
    }

    public function test_required_append_only_and_definition_triggers_exist(): void
    {
        $names = collect(DB::select(<<<'SQL'
            SELECT tgname
            FROM pg_trigger
            WHERE NOT tgisinternal
              AND tgname IN (
                'audit_events_append_only',
                'crf_signatures_append_only',
                'subject_consents_append_only',
                'published_crf_definition_immutable',
                'approved_mapping_versions_immutable',
                'approved_retention_policies_immutable',
                'decided_reconciliation_items_immutable',
                'clinical_reconciliation_items_no_delete',
                'protocol_amendments_protect_production',
                'reconsent_tasks_protect_terminal',
                'protocol_deviations_protect_closed',
                'soft_freezes_protect_release',
                'access_review_items_protect_decision',
                'released_legal_holds_immutable',
                'legal_holds_append_only',
                'verified_archive_checkpoints_immutable',
                'archive_checkpoints_worm_evidence_complete',
                'archive_checkpoints_append_only',
                'regulated_study_profiles_controlled_lifecycle',
                'regulated_access_grants_controlled_lifecycle',
                'regulated_safety_initial_immutable',
                'regulated_e2b_payload_immutable',
                'regulated_e2b_receipts_append_only',
                'regulated_imp_accountability_append_only',
                'regulated_device_accountability_append_only',
                'regulated_specimen_chain_append_only'
              )
            SQL))->pluck('tgname');

        $this->assertEqualsCanonicalizing([
            'audit_events_append_only',
            'crf_signatures_append_only',
            'subject_consents_append_only',
            'published_crf_definition_immutable',
            'approved_mapping_versions_immutable',
            'approved_retention_policies_immutable',
            'decided_reconciliation_items_immutable',
            'clinical_reconciliation_items_no_delete',
            'protocol_amendments_protect_production',
            'reconsent_tasks_protect_terminal',
            'protocol_deviations_protect_closed',
            'soft_freezes_protect_release',
            'access_review_items_protect_decision',
            'released_legal_holds_immutable',
            'legal_holds_append_only',
            'verified_archive_checkpoints_immutable',
            'archive_checkpoints_worm_evidence_complete',
            'archive_checkpoints_append_only',
            'regulated_study_profiles_controlled_lifecycle',
            'regulated_access_grants_controlled_lifecycle',
            'regulated_safety_initial_immutable',
            'regulated_e2b_payload_immutable',
            'regulated_e2b_receipts_append_only',
            'regulated_imp_accountability_append_only',
            'regulated_device_accountability_append_only',
            'regulated_specimen_chain_append_only',
        ], $names->all());
    }

    public function test_database_rejects_raw_audit_mutation(): void
    {
        [$tenant] = $this->domain();
        $event = app(AuditTrailService::class)
            ->record($tenant, null, null, 'postgres.test', 'test');

        $this->expectException(QueryException::class);
        DB::table('audit_events')->where('id', $event->id)->update(['reason' => 'forbidden']);
    }

    public function test_database_rejects_published_form_demotion(): void
    {
        [, , $study] = $this->domain();
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'IMMUTABLE',
            'name' => 'Immutable form',
            'version' => 1,
            'status' => 'published',
            'schema_definition' => ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'ok', 'label' => 'OK', 'type' => 'boolean']]],
            'schema_sha256' => str_repeat('a', 64),
            'published_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('crf_forms')->where('id', $form->id)->update(['status' => 'draft']);
    }

    public function test_null_safe_membership_uniqueness_rejects_second_global_role(): void
    {
        [, $user, $study] = $this->domain();
        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'study_site_id' => null,
            'role' => StudyRole::DataManager,
            'is_active' => true,
        ]);

        $this->expectException(QueryException::class);
        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'study_site_id' => null,
            'role' => StudyRole::Auditor,
            'is_active' => true,
        ]);
    }

    public function test_composite_foreign_key_rejects_subject_in_site_from_another_study(): void
    {
        [$tenant, , $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'OTHER');
        $otherSite = $this->site($otherStudy, 'B01');

        $this->expectException(QueryException::class);
        Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $otherSite->id,
            'subject_key' => 'INVALID-001',
            'status' => 'screened',
            'screened_at' => now(),
        ]);
    }

    public function test_mapping_version_allocation_uses_parent_lock_without_postgres_aggregate_lock_error(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $form = $this->form($study, 'MAP');
        $integration = $this->integration($tenant, $study, 'mapping-allocation');
        $request = Request::create('/postgres/mapping-allocation', 'POST');
        $request->setUserResolver(fn () => $user);
        $service = app(ClinicalMappingService::class);

        $first = $service->create($integration, $form, [
            'name' => 'Mapping one', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value',
            'target_field_path' => 'result.value', 'transform_definition' => ['type' => 'number'],
        ], $user, $request);
        $second = $service->create($integration, $form, [
            'name' => 'Mapping two', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value',
            'target_field_path' => 'result.value', 'transform_definition' => ['type' => 'number'],
        ], $user, $request);

        $this->assertSame(1, $first->version);
        $this->assertSame(2, $second->version);
    }

    public function test_mapping_composite_fk_rejects_integration_from_another_study(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'MAP-OTHER');
        $form = $this->form($otherStudy, 'MAP');
        $integration = $this->integration($tenant, $study, 'wrong-study');

        $this->expectException(QueryException::class);
        $this->rawMapping($integration, $otherStudy, $form, $user, 1);
    }

    public function test_mapping_composite_fk_rejects_form_from_another_study(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'FORM-OTHER');
        $form = $this->form($otherStudy, 'MAP');
        $integration = $this->integration($tenant, $study, 'wrong-form');

        $this->expectException(QueryException::class);
        $this->rawMapping($integration, $study, $form, $user, 1);
    }

    public function test_reconciliation_composite_fk_rejects_message_from_another_integration(): void
    {
        $domain = $this->interoperabilityDomain();

        $this->expectException(QueryException::class);
        $this->rawReconciliation(
            $domain['integrationOne'],
            $domain['messageTwo'],
            $domain['mapping'],
            $domain['subject'],
            $domain['instanceOne'],
            $domain['formOne'],
        );
    }

    public function test_reconciliation_composite_fk_rejects_instance_for_another_form(): void
    {
        $domain = $this->interoperabilityDomain();

        $this->expectException(QueryException::class);
        $this->rawReconciliation(
            $domain['integrationOne'],
            $domain['messageOne'],
            $domain['mapping'],
            $domain['subject'],
            $domain['instanceTwo'],
            $domain['formOne'],
        );
    }

    public function test_profile_a_composite_foreign_key_rejects_deviation_scope_from_another_study(): void
    {
        [$tenant, , $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'DEV-OTHER');
        $otherSite = $this->site($otherStudy, 'D02');
        $otherSubject = $this->subject($otherStudy, $otherSite, 'DEV-OTHER-001');

        $this->expectException(QueryException::class);
        DB::table('protocol_deviations')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $otherSite->id,
            'subject_id' => $otherSubject->id,
            'deviation_number' => 'DEV-CROSS-STUDY',
            'category' => 'other',
            'title' => 'Invalid cross-study scope',
            'description' => 'Cross-study data must be rejected by the database.',
            'priority' => 'medium',
            'status' => 'open',
            'detected_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_profile_a_composite_foreign_key_rejects_form_freeze_from_another_study(): void
    {
        [$tenant, , $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'FORM-OTHER');
        $otherSite = $this->site($otherStudy, 'F02');
        $otherSubject = $this->subject($otherStudy, $otherSite, 'FORM-OTHER-001');
        $visitId = DB::table('subject_visits')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $otherStudy->id,
            'subject_id' => $otherSubject->id,
            'code' => 'BASE',
            'name' => 'Baseline',
            'sequence' => 1,
            'status' => 'planned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $formId = DB::table('crf_forms')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $otherStudy->id,
            'code' => 'BASE',
            'name' => 'Baseline',
            'version' => 1,
            'status' => 'draft',
            'schema_definition' => '{}',
            'schema_sha256' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $instanceId = DB::table('crf_form_instances')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $otherStudy->id,
            'subject_visit_id' => $visitId,
            'crf_form_id' => $formId,
            'status' => 'not_started',
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('soft_freezes')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'scope_type' => 'form',
            'crf_form_instance_id' => $instanceId,
            'status' => 'active',
            'reason' => 'Invalid cross-study form freeze.',
            'frozen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_profile_a_composite_foreign_key_rejects_reconsent_subject_from_another_study(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'RC-OTHER');
        $otherSite = $this->site($otherStudy, 'R02');
        $otherSubject = $this->subject($otherStudy, $otherSite, 'RC-OTHER-001');
        $documentId = $this->consentDocumentId($study, $user);
        $amendmentId = $this->amendmentId($study, $documentId, $user, 'draft');

        $this->expectException(QueryException::class);
        DB::table('reconsent_tasks')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'protocol_amendment_id' => $amendmentId,
            'subject_id' => $otherSubject->id,
            'consent_document_id' => $documentId,
            'status' => 'pending',
            'due_at' => now()->addWeek(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_closed_protocol_deviation_mutation(): void
    {
        [, , $study, $site] = $this->domain();
        $deviationId = DB::table('protocol_deviations')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'deviation_number' => 'DEV-CLOSED',
            'category' => 'other',
            'title' => 'Closed deviation',
            'description' => 'Closed protocol deviation immutable evidence.',
            'priority' => 'medium',
            'status' => 'closed',
            'detected_at' => now()->subDay(),
            'resolution_notes' => 'Verified and closed.',
            'closed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('protocol_deviations')->where('id', $deviationId)->update(['priority' => 'critical']);
    }

    public function test_database_rejects_released_soft_freeze_mutation(): void
    {
        [, $user, $study] = $this->domain();
        $freezeId = DB::table('soft_freezes')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'scope_type' => 'study',
            'status' => 'released',
            'reason' => 'Frozen for review.',
            'frozen_at' => now()->subDay(),
            'release_reason' => 'Review completed.',
            'released_by' => $user->id,
            'released_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('soft_freezes')->where('id', $freezeId)->update(['reason' => 'forbidden']);
    }

    public function test_database_rejects_terminal_reconsent_task_mutation(): void
    {
        [, $user, $study, $site] = $this->domain();
        $subject = $this->subject($study, $site, 'RC-TERMINAL-001');
        $documentId = $this->consentDocumentId($study, $user);
        $amendmentId = $this->amendmentId($study, $documentId, $user, 'production');
        $consentId = DB::table('subject_consents')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'consent_document_id' => $documentId,
            'consent_type' => 'main_icf',
            'document_version' => '2.0',
            'document_sha256' => str_repeat('b', 64),
            'status' => 'given',
            'method' => 'paper',
            'decision_at' => now(),
            'effective_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $taskId = DB::table('reconsent_tasks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'protocol_amendment_id' => $amendmentId,
            'subject_id' => $subject->id,
            'consent_document_id' => $documentId,
            'status' => 'completed',
            'due_at' => now()->addWeek(),
            'subject_consent_id' => $consentId,
            'decided_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('reconsent_tasks')->where('id', $taskId)->update(['status' => 'pending']);
    }

    public function test_database_rejects_production_protocol_amendment_mutation(): void
    {
        [, $user, $study] = $this->domain();
        $documentId = $this->consentDocumentId($study, $user);
        $amendmentId = $this->amendmentId($study, $documentId, $user, 'production');

        $this->expectException(QueryException::class);
        DB::table('protocol_amendments')->where('id', $amendmentId)->update(['title' => 'forbidden']);
    }

    public function test_regulated_grant_composite_fk_rejects_site_from_another_study(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'GRANT-OTHER');
        $otherSite = $this->site($otherStudy, 'G02');

        $this->expectException(QueryException::class);
        DB::table('regulated_access_grants')->insert([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'study_site_id' => $otherSite->id,
            'scope' => 'pv.case',
            'status' => 'pending',
            'is_active' => false,
            'training_evidence_reference' => 'encrypted-reference',
            'requested_by' => $user->id,
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_active_regulated_grant_without_independent_approver(): void
    {
        [, $user, $study] = $this->domain();

        $this->expectException(QueryException::class);
        DB::table('regulated_access_grants')->insert([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'scope' => 'pv.transmit',
            'status' => 'active',
            'is_active' => true,
            'training_evidence_reference' => 'encrypted-reference',
            'training_confirmed_at' => now(),
            'training_confirmed_by' => $user->id,
            'requested_by' => $user->id,
            'requested_at' => now()->subMinute(),
            'approved_by' => $user->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_first_worm_verification_without_complete_provider_receipt(): void
    {
        [$tenant, $creator, $study] = $this->domain();
        $checkpointId = DB::table('archive_checkpoints')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study->id,
            'status' => 'pending_worm_evidence',
            'artifact_sha256' => str_repeat('a', 64),
            'manifest_sha256' => str_repeat('b', 64),
            'storage_disk' => 'qualified-worm-archive',
            'object_key' => 'regulated-archives/test.zip',
            'retention_until' => now()->addYears(5),
            'created_by' => $creator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('archive_checkpoints')->where('id', $checkpointId)->update([
            'status' => 'worm_evidence_recorded',
            'verified_by' => $creator->id,
            'verified_at' => now(),
            'object_lock_mode' => 'COMPLIANCE',
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_verified_archive_insert_with_null_provider_signature_hash(): void
    {
        [$tenant, $creator, $study] = $this->domain();
        $verifier = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Independent archive verifier',
            'email' => Str::lower(Str::random(8)).'@pg.test',
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);

        $this->expectException(QueryException::class);
        DB::table('archive_checkpoints')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study->id,
            'status' => 'worm_evidence_recorded',
            'artifact_sha256' => str_repeat('a', 64),
            'manifest_sha256' => str_repeat('b', 64),
            'storage_disk' => 'qualified-worm-archive',
            'object_key' => 'regulated-archives/insert-test.zip',
            'worm_provider' => 'qualified-object-store',
            'object_version_id' => 'object-version-insert-1',
            'provider_receipt_id' => 'provider-receipt-insert-1',
            'provider_receipt' => 'encrypted-provider-receipt',
            'provider_signature_sha256' => null,
            'provider_verified_at' => now(),
            'object_lock_mode' => 'COMPLIANCE',
            'retention_until' => now()->addYears(5),
            'created_by' => $creator->id,
            'verified_by' => $verifier->id,
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_first_worm_update_with_null_object_lock_mode(): void
    {
        [$tenant, $creator, $study] = $this->domain();
        $verifier = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Independent archive verifier',
            'email' => Str::lower(Str::random(8)).'@pg.test',
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);
        $checkpointId = DB::table('archive_checkpoints')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study->id,
            'status' => 'pending_worm_evidence',
            'artifact_sha256' => str_repeat('a', 64),
            'manifest_sha256' => str_repeat('b', 64),
            'storage_disk' => 'qualified-worm-archive',
            'object_key' => 'regulated-archives/update-test.zip',
            'retention_until' => now()->addYears(5),
            'created_by' => $creator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('archive_checkpoints')->where('id', $checkpointId)->update([
            'status' => 'worm_evidence_recorded',
            'worm_provider' => 'qualified-object-store',
            'object_version_id' => 'object-version-update-1',
            'provider_receipt_id' => 'provider-receipt-update-1',
            'provider_receipt' => 'encrypted-provider-receipt',
            'provider_signature_sha256' => str_repeat('c', 64),
            'provider_verified_at' => now(),
            'object_lock_mode' => null,
            'retention_until' => now()->addYears(6),
            'verified_by' => $verifier->id,
            'verified_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_regulated_safety_composite_fk_rejects_event_subject_from_another_study(): void
    {
        [$tenant, $user, $study] = $this->domain();
        $otherStudy = $this->study($tenant, 'SAFETY-OTHER');
        $otherSite = $this->site($otherStudy, 'S02');
        $otherSubject = $this->subject($otherStudy, $otherSite, 'SAFETY-OTHER-001');
        $eventId = DB::table('safety_events')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $otherSubject->id,
            'event_number' => 'AE-X',
            'type' => 'sae',
            'term' => 'Cross-study event',
            'severity' => 'severe',
            'serious' => true,
            'onset_at' => now()->subDay(),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('regulated_safety_cases')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'safety_event_id' => $eventId,
            'subject_id' => $otherSubject->id,
            'case_number' => 'PV-CROSS-STUDY',
            'classification' => 'sae',
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'outcome' => 'unknown',
            'sponsor_awareness_at' => now(),
            'initial_due_at' => now()->addDay(),
            'deadline_policy_version' => 'conservative-operational-v1',
            'status' => 'open',
            'initial_snapshot' => '{}',
            'payload_sha256' => hash('sha256', '{}'),
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_rtms_composite_fk_rejects_kit_from_another_site(): void
    {
        [, $user, $study, $site] = $this->domain();
        $otherSite = $this->site($study, 'A02');
        $subject = $this->subject($study, $otherSite, 'ALLOC-SITE-002');
        $kitId = DB::table('regulated_rtms_kits')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'kit_code' => 'KIT-SITE-A',
            'blinded_label' => 'Pack A',
            'treatment_arm' => 'encrypted',
            'status' => 'available',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('regulated_rtms_randomizations')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $otherSite->id,
            'subject_id' => $subject->id,
            'kit_id' => $kitId,
            'randomization_number' => 'ALLOC-CROSS-SITE',
            'stratification' => '{}',
            'treatment_arm' => 'encrypted',
            'allocation_method' => 'fefo_dispensing_not_randomization',
            'status' => 'dispensed',
            'randomized_at' => now(),
            'randomized_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_mdr_composite_fk_rejects_subject_from_another_site(): void
    {
        [, $user, $study, $site] = $this->domain();
        $otherSite = $this->site($study, 'M02');
        $subject = $this->subject($study, $otherSite, 'MDR-SITE-002');
        $deviceId = DB::table('regulated_devices')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'device_identifier' => 'DEVICE-A',
            'name' => 'Device A',
            'manufacturer' => 'Manufacturer',
            'status' => 'active',
            'registered_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('regulated_device_incidents')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'device_id' => $deviceId,
            'subject_id' => $subject->id,
            'incident_number' => 'INC-CROSS-SITE',
            'type' => 'device_deficiency',
            'description' => 'encrypted',
            'severity' => 'moderate',
            'serious' => false,
            'reportability' => 'reportable',
            'occurred_at' => now()->subHour(),
            'awareness_at' => now(),
            'vigilance_due_at' => now()->addHours(72),
            'deadline_policy_version' => 'conservative-operational-v1',
            'status' => 'open',
            'reported_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_ivdr_composite_fk_rejects_analyzer_from_another_study(): void
    {
        [$tenant, $user, $study, $site] = $this->domain();
        $subject = $this->subject($study, $site, 'IVDR-001');
        $specimenId = DB::table('regulated_specimens')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_id' => $subject->id,
            'accession_number' => 'ACC-PG-001',
            'specimen_type' => 'plasma',
            'collected_at' => now(),
            'status' => 'collected',
            'custody_hash' => str_repeat('0', 64),
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherStudy = $this->study($tenant, 'IVDR-OTHER');
        $otherSite = $this->site($otherStudy, 'I02');
        $analyzerId = DB::table('regulated_analyzers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $otherStudy->id,
            'study_site_id' => $otherSite->id,
            'analyzer_identifier' => 'AN-OTHER',
            'manufacturer' => 'Manufacturer',
            'model' => 'Analyzer',
            'status' => 'qualified',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('regulated_performance_results')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'specimen_id' => $specimenId,
            'analyzer_id' => $analyzerId,
            'endpoint_code' => 'ENDPOINT',
            'replicate' => 1,
            'assay_name' => 'Assay',
            'validity' => 'valid',
            'source_payload_sha256' => str_repeat('a', 64),
            'measured_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'PostgreSQL Integrity',
            'slug' => 'pg-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'PG User',
            'email' => Str::lower(Str::random(8)).'@pg.test',
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);
        $study = $this->study($tenant, 'PG');
        $site = $this->site($study, 'A01');

        return [$tenant, $user, $study, $site];
    }

    private function subject(Study $study, StudySite $site, string $key): Subject
    {
        return Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => $key,
            'status' => 'active',
            'screened_at' => now(),
        ]);
    }

    private function consentDocumentId(Study $study, User $user): int
    {
        return DB::table('consent_documents')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'consent_type' => 'main_icf',
            'version' => '2.0-'.Str::lower(Str::random(6)),
            'title' => 'Approved re-consent document',
            'document_sha256' => str_repeat('b', 64),
            'status' => 'approved',
            'requires_reconsent' => true,
            'effective_from' => now()->subDay(),
            'created_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function amendmentId(Study $study, int $documentId, User $user, string $status): int
    {
        return DB::table('protocol_amendments')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'sequence' => 1,
            'from_version' => 1,
            'to_version' => 2,
            'title' => 'Protocol amendment',
            'summary' => 'Controlled protocol amendment integrity fixture.',
            'base_snapshot' => '{}',
            'proposed_snapshot' => '{}',
            'diff' => '[]',
            'impact_analysis' => '{}',
            'risk_level' => 'medium',
            'requires_reconsent' => true,
            'reconsent_due_days' => 30,
            'consent_document_id' => $documentId,
            'status' => $status,
            'created_by' => $user->id,
            'production_approved_by' => $status === 'production' ? $user->id : null,
            'production_at' => $status === 'production' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function study(Tenant $tenant, string $prefix): Study
    {
        return Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => $prefix.'-'.Str::upper(Str::random(5)),
            'protocol_number' => $prefix.'-PROT-'.Str::upper(Str::random(6)),
            'title' => 'PostgreSQL study',
            'sponsor_name' => 'PostgreSQL Sponsor',
            'status' => 'active',
        ]);
    }

    private function site(Study $study, string $code): StudySite
    {
        return StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => $code,
            'name' => $code,
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
        ]);
    }

    private function form(Study $study, string $code): CrfForm
    {
        $schema = [
            'version' => 'clinic-crf.v1',
            'fields' => [['path' => 'result.value', 'label' => 'Result', 'type' => 'number']],
        ];

        return CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'code' => $code.'-'.Str::upper(Str::random(4)), 'name' => 'Mapping form',
            'version' => 1, 'status' => 'published', 'schema_definition' => $schema,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)), 'published_at' => now(),
        ]);
    }

    private function integration(Tenant $tenant, Study $study, string $suffix): ClinicalIntegration
    {
        return ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'name' => 'PG integration '.$suffix, 'type' => 'fhir_r4',
            'key_id' => 'clinic_'.Str::lower(Str::random(24)), 'shared_secret' => Str::random(64),
            'status' => 'active', 'allowed_resource_types' => ['Observation'],
        ]);
    }

    private function rawMapping(
        ClinicalIntegration $integration,
        Study $study,
        CrfForm $form,
        User $user,
        int $version,
    ): ClinicalMappingVersion {
        return ClinicalMappingVersion::query()->create([
            'uuid' => (string) Str::uuid(), 'clinical_integration_id' => $integration->id,
            'study_id' => $study->id, 'crf_form_id' => $form->id, 'version' => $version,
            'name' => 'Raw mapping', 'source_standard' => 'fhir_r4',
            'source_expression' => 'normalized.observations.0.value',
            'target_field_path' => 'result.value', 'transform_definition' => ['type' => 'number'],
            'definition_sha256' => hash('sha256', Str::random()), 'status' => 'draft', 'created_by' => $user->id,
        ]);
    }

    private function interoperabilityDomain(): array
    {
        [$tenant, $user, $study, $site] = $this->domain();
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PG-INT-001', 'status' => 'active', 'screened_at' => now(),
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1, 'status' => 'started',
        ]);
        $formOne = $this->form($study, 'ONE');
        $formTwo = $this->form($study, 'TWO');
        $instanceOne = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $formOne->id, 'status' => 'not_started', 'source' => 'manual',
            'revision' => 0, 'data' => [], 'validation_errors' => [],
        ]);
        $instanceTwo = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_visit_id' => $visit->id,
            'crf_form_id' => $formTwo->id, 'status' => 'not_started', 'source' => 'manual',
            'revision' => 0, 'data' => [], 'validation_errors' => [],
        ]);
        $integrationOne = $this->integration($tenant, $study, 'one');
        $integrationTwo = $this->integration($tenant, $study, 'two');
        $mapping = $this->rawMapping($integrationOne, $study, $formOne, $user, 1);
        $messageOne = $this->message($integrationOne, 'one');
        $messageTwo = $this->message($integrationTwo, 'two');

        return compact(
            'tenant', 'user', 'study', 'site', 'subject', 'visit', 'formOne', 'formTwo',
            'instanceOne', 'instanceTwo', 'integrationOne', 'integrationTwo', 'mapping',
            'messageOne', 'messageTwo',
        );
    }

    private function message(ClinicalIntegration $integration, string $suffix): InboundClinicalMessage
    {
        return $integration->messages()->create([
            'uuid' => (string) Str::uuid(), 'nonce' => 'nonce_'.Str::random(24),
            'external_message_id' => 'PG-MESSAGE-'.$suffix, 'transport' => 'fhir_r4',
            'fhir_resource_type' => 'Observation', 'message_type' => 'Observation',
            'status' => 'received', 'validation_status' => 'locally_validated',
            'validation_errors' => [], 'payload_sha256' => hash('sha256', 'payload-'.$suffix),
            'canonical_sha256' => hash('sha256', 'canonical-'.$suffix),
            'payload' => ['resourceType' => 'Observation'], 'normalized_payload' => [],
            'received_at' => now(), 'purge_after' => now()->addDay(),
        ]);
    }

    private function rawReconciliation(
        ClinicalIntegration $integration,
        InboundClinicalMessage $message,
        ClinicalMappingVersion $mapping,
        Subject $subject,
        CrfFormInstance $instance,
        CrfForm $form,
    ): void {
        DB::table('clinical_reconciliation_items')->insert([
            'uuid' => (string) Str::uuid(), 'clinical_integration_id' => $integration->id,
            'inbound_clinical_message_id' => $message->id, 'clinical_mapping_version_id' => $mapping->id,
            'study_id' => $subject->study_id, 'subject_id' => $subject->id,
            'crf_form_instance_id' => $instance->id, 'crf_form_id' => $form->id,
            'source_record_key' => $message->external_message_id, 'target_field_path' => 'result.value',
            'source_value_sha256' => hash('sha256', 'source'), 'status' => 'pending',
            'expected_crf_revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
