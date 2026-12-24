<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('privacy_policy_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('contract_version')->default('clinic-privacy-ops.v1');
            $table->json('purpose_codes');
            $table->string('article_6_basis', 80);
            $table->string('article_9_condition', 80);
            $table->json('record_classes');
            $table->json('recipients');
            $table->json('transfers');
            $table->string('definition_sha256', 64);
            $table->string('status', 30)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'version'], 'privacy_policy_study_version_unique');
            $table->index(['study_id', 'status', 'effective_at'], 'privacy_policy_active_index');
            $table->foreign(['study_id', 'tenant_id'], 'privacy_policy_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
        });

        Schema::create('privacy_policy_processing_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('privacy_policy_release_id')->constrained()->restrictOnDelete();
            $table->string('purpose_code', 120);
            $table->string('article_6_basis', 80);
            $table->string('article_9_condition', 80);
            $table->json('record_classes');
            $table->json('recipients');
            $table->json('transfers');
            $table->string('rule_sha256', 64);
            $table->timestamps();
            $table->unique(['privacy_policy_release_id', 'purpose_code'], 'privacy_policy_rule_purpose_unique');
            $table->index(['purpose_code', 'privacy_policy_release_id'], 'privacy_policy_rule_lookup_index');
        });

        Schema::create('privacy_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('privacy_policy_release_id')->constrained()->restrictOnDelete();
            $table->string('external_request_id', 160);
            $table->string('adapter_identifier', 160);
            $table->string('scope_type', 20);
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('request_type', 40);
            $table->string('purpose_code', 120);
            $table->string('privacy_record_class', 120)->default('data_subject_rights');
            $table->string('identity_assertion_sha256', 64);
            $table->string('request_sha256', 64);
            $table->string('status', 30)->default('received');
            $table->timestamp('requested_at');
            $table->timestamp('due_at');
            $table->timestamp('completed_at')->nullable();
            $table->string('restriction_outcome', 80)->nullable();
            $table->string('retention_outcome', 80)->nullable();
            $table->string('resolution_code', 120)->nullable();
            $table->text('resolution_evidence')->nullable();
            $table->string('resolution_evidence_sha256', 64)->nullable();
            $table->string('artifact_disk', 120)->nullable();
            $table->string('artifact_path', 1000)->nullable();
            $table->string('artifact_sha256', 64)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'external_request_id'], 'privacy_request_external_unique');
            $table->index(['study_id', 'status', 'due_at'], 'privacy_request_worklist_index');
            $table->index(['subject_id', 'request_type'], 'privacy_request_subject_index');
            $table->index(['staff_user_id', 'request_type'], 'privacy_request_staff_index');
            $table->foreign(['study_id', 'tenant_id'], 'privacy_request_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'privacy_request_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('privacy_request_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('privacy_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event_type', 80);
            $table->string('source', 30);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('evidence')->nullable();
            $table->string('evidence_sha256', 64);
            $table->timestamp('occurred_at', 6);
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['privacy_request_id', 'sequence'], 'privacy_request_event_sequence_unique');
            $table->index(['study_id', 'occurred_at'], 'privacy_request_event_study_index');
        });

        Schema::create('subject_processing_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('placed_by_request_id')->constrained('privacy_requests')->restrictOnDelete();
            $table->foreignId('released_by_request_id')->nullable()->constrained('privacy_requests')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->string('reason_code', 120);
            $table->string('evidence_sha256', 64);
            $table->timestamp('placed_at');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['subject_id', 'status'], 'privacy_restriction_subject_index');
            $table->foreign(['study_id', 'tenant_id'], 'privacy_restriction_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'privacy_restriction_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('personal_data_incidents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('legal_hold_id')->nullable()->constrained('legal_holds')->restrictOnDelete();
            $table->string('external_incident_id', 160)->nullable();
            $table->string('category', 60);
            $table->string('severity', 20);
            $table->string('status', 30)->default('open');
            $table->string('risk_to_rights', 20)->nullable();
            $table->boolean('authority_notification_required')->nullable();
            $table->boolean('data_subject_notification_required')->nullable();
            $table->string('triage_decision_code', 120)->nullable();
            $table->string('triage_evidence_sha256', 64)->nullable();
            $table->timestamp('triaged_at', 6)->nullable();
            $table->string('notification_delay_reason_code', 120)->nullable();
            $table->string('notification_delay_evidence_sha256', 64)->nullable();
            $table->json('affected_data_categories');
            $table->unsignedBigInteger('affected_subjects_count')->nullable();
            $table->unsignedBigInteger('affected_records_count')->nullable();
            $table->timestamp('detected_at', 6);
            $table->timestamp('aware_at', 6);
            $table->timestamp('processor_notify_due_at', 6);
            $table->timestamp('processor_notified_at', 6)->nullable();
            $table->timestamp('controller_72h_due_at', 6);
            $table->timestamp('authority_notified_at', 6)->nullable();
            $table->timestamp('data_subjects_notified_at', 6)->nullable();
            $table->timestamp('contained_at', 6)->nullable();
            $table->timestamp('resolved_at', 6)->nullable();
            $table->text('evidence_manifest');
            $table->string('evidence_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'external_incident_id'], 'privacy_incident_external_unique');
            $table->index(['tenant_id', 'status', 'controller_72h_due_at'], 'privacy_incident_clock_index');
            $table->foreign(['study_id', 'tenant_id'], 'privacy_incident_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
        });

        Schema::create('personal_data_incident_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('personal_data_incident_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event_type', 80);
            $table->string('source', 30);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('evidence');
            $table->string('evidence_sha256', 64);
            $table->timestamp('occurred_at', 6);
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['personal_data_incident_id', 'sequence'], 'privacy_incident_event_sequence_unique');
            $table->index(['tenant_id', 'occurred_at'], 'privacy_incident_event_tenant_index');
        });

        Schema::create('privacy_host_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('privacy_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('privacy_request_event_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('personal_data_incident_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('personal_data_incident_event_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source_event_hash', 64);
            $table->uuid('idempotency_key')->unique();
            $table->text('payload');
            $table->string('payload_sha256', 64);
            $table->string('status', 30)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(8);
            $table->timestamp('available_at', 6);
            $table->timestamp('claimed_at', 6)->nullable();
            $table->timestamp('lease_expires_at', 6)->nullable();
            $table->string('claim_token_sha256', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->string('ack_nonce', 120)->nullable()->unique();
            $table->string('ack_body_sha256', 64)->nullable();
            $table->string('ack_signature_sha256', 64)->nullable();
            $table->text('ack_receipt')->nullable();
            $table->timestamp('acknowledged_at', 6)->nullable();
            $table->timestamp('dead_lettered_at', 6)->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at', 'lease_expires_at'], 'privacy_host_outbox_dispatch_index');
            $table->unique('privacy_request_event_id', 'privacy_outbox_request_event_unique');
            $table->unique('personal_data_incident_event_id', 'privacy_outbox_incident_event_unique');
            $table->unique('source_event_hash', 'privacy_outbox_source_hash_unique');
        });

        Schema::create('privacy_adapter_nonces', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('adapter_identifier', 160);
            $table->string('nonce', 120)->unique();
            $table->string('request_method', 16);
            $table->string('request_path', 1000);
            $table->string('request_body_sha256', 64);
            $table->timestamp('signed_at', 6);
            $table->timestamp('consumed_at', 6);
            $table->timestamps();
            $table->index(['adapter_identifier', 'consumed_at'], 'privacy_adapter_nonce_index');
        });

        if (DB::getDriverName() === 'sqlite') {
            // Additive raw ALTER avoids Laravel's table-rebuild rename, which
            // would temporarily invalidate the archive guards installed by 000200.
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN privacy_policy_release_id INTEGER NULL REFERENCES privacy_policy_releases(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN privacy_request_id INTEGER NULL REFERENCES privacy_requests(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN purpose_code VARCHAR(120) NULL');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN recipient_code VARCHAR(120) NULL');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN privacy_record_class VARCHAR(120) NULL');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN privacy_transfer_code VARCHAR(160) NULL');
            DB::statement('ALTER TABLE clinical_exports ADD COLUMN privacy_policy_snapshot_sha256 VARCHAR(64) NULL');
            DB::statement('CREATE INDEX clinical_export_privacy_request_index ON clinical_exports (privacy_request_id, status)');
            DB::statement('CREATE UNIQUE INDEX clinical_export_privacy_request_unique ON clinical_exports (privacy_request_id) WHERE privacy_request_id IS NOT NULL');
        } else {
            Schema::table('clinical_exports', function (Blueprint $table): void {
                $table->foreignId('privacy_policy_release_id')->nullable()->after('subject_id')
                    ->constrained()->restrictOnDelete();
                $table->foreignId('privacy_request_id')->nullable()->after('privacy_policy_release_id')
                    ->constrained()->restrictOnDelete();
                $table->string('purpose_code', 120)->nullable()->after('export_type');
                $table->string('recipient_code', 120)->nullable()->after('purpose_code');
                $table->string('privacy_record_class', 120)->nullable()->after('recipient_code');
                $table->string('privacy_transfer_code', 160)->nullable()->after('privacy_record_class');
                $table->string('privacy_policy_snapshot_sha256', 64)->nullable()->after('privacy_transfer_code');
                $table->index(['privacy_request_id', 'status'], 'clinical_export_privacy_request_index');
                $table->unique('privacy_request_id', 'clinical_export_privacy_request_unique');
            });
        }

        $this->installIntegrityControls();
    }

    private function installIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE privacy_policy_releases ADD CONSTRAINT privacy_policy_status_check
                    CHECK (status IN ('draft','approved'));
                ALTER TABLE privacy_policy_releases ADD CONSTRAINT privacy_policy_contract_check
                    CHECK (contract_version = 'clinic-privacy-ops.v1');
                ALTER TABLE privacy_policy_releases ADD CONSTRAINT privacy_policy_hash_check
                    CHECK (definition_sha256 ~ '^[0-9a-f]{64}$');
                ALTER TABLE privacy_policy_releases ADD CONSTRAINT privacy_policy_article_6_check
                    CHECK (article_6_basis IN ('consent','contract','legal_obligation','vital_interests','public_task','legitimate_interests'));
                ALTER TABLE privacy_policy_releases ADD CONSTRAINT privacy_policy_article_9_check
                    CHECK (article_9_condition IN ('explicit_consent','employment_social_security','vital_interests','not_for_profit','manifestly_public','legal_claims','substantial_public_interest','health_social_care','public_health','research_statistics'));
                ALTER TABLE privacy_policy_processing_rules ADD CONSTRAINT privacy_policy_rule_purpose_check
                    CHECK (purpose_code ~ '^[a-z0-9_.:-]{2,120}$');
                ALTER TABLE privacy_policy_processing_rules ADD CONSTRAINT privacy_policy_rule_article_6_check
                    CHECK (article_6_basis IN ('consent','contract','legal_obligation','vital_interests','public_task','legitimate_interests'));
                ALTER TABLE privacy_policy_processing_rules ADD CONSTRAINT privacy_policy_rule_article_9_check
                    CHECK (article_9_condition IN ('explicit_consent','employment_social_security','vital_interests','not_for_profit','manifestly_public','legal_claims','substantial_public_interest','health_social_care','public_health','research_statistics'));
                ALTER TABLE privacy_policy_processing_rules ADD CONSTRAINT privacy_policy_rule_hash_check
                    CHECK (rule_sha256 ~ '^[0-9a-f]{64}$');
                ALTER TABLE privacy_policy_processing_rules ADD CONSTRAINT privacy_policy_rule_arrays_check
                    CHECK (jsonb_typeof(record_classes::jsonb) = 'array' AND jsonb_array_length(record_classes::jsonb) > 0
                        AND jsonb_typeof(recipients::jsonb) = 'array' AND jsonb_typeof(transfers::jsonb) = 'array');
                ALTER TABLE privacy_requests ADD CONSTRAINT privacy_request_scope_check CHECK (
                    (scope_type = 'subject' AND subject_id IS NOT NULL AND staff_user_id IS NULL)
                    OR (scope_type = 'staff' AND subject_id IS NULL AND staff_user_id IS NOT NULL)
                );
                ALTER TABLE privacy_requests ADD CONSTRAINT privacy_request_type_check
                    CHECK (request_type IN ('access','portability','restriction','rectification','disposition','objection'));
                ALTER TABLE privacy_requests ADD CONSTRAINT privacy_request_status_check
                    CHECK (status IN ('received','in_progress','restricted','completed','rejected'));
                ALTER TABLE privacy_requests ADD CONSTRAINT privacy_request_external_id_check
                    CHECK (external_request_id ~ '^[A-Za-z0-9._:-]{1,160}$');
                ALTER TABLE privacy_requests ADD CONSTRAINT privacy_request_hashes_check
                    CHECK (identity_assertion_sha256 ~ '^[0-9a-f]{64}$' AND request_sha256 ~ '^[0-9a-f]{64}$');
                ALTER TABLE subject_processing_restrictions ADD CONSTRAINT privacy_restriction_status_check
                    CHECK (status IN ('active','released'));
                CREATE UNIQUE INDEX privacy_one_active_subject_restriction
                    ON subject_processing_restrictions (subject_id) WHERE status = 'active';
                ALTER TABLE personal_data_incidents ADD CONSTRAINT privacy_incident_status_check
                    CHECK (status IN ('open','triage','contained','monitoring','resolved','false_positive'));
                ALTER TABLE personal_data_incidents ADD CONSTRAINT privacy_incident_risk_check
                    CHECK (risk_to_rights IS NULL OR risk_to_rights IN ('unlikely','likely','high'));
                ALTER TABLE personal_data_incidents ADD CONSTRAINT privacy_incident_external_id_check
                    CHECK (external_incident_id ~ '^[A-Za-z0-9._:-]{1,160}$');
                ALTER TABLE privacy_host_outbox ADD CONSTRAINT privacy_outbox_status_check
                    CHECK (status IN ('pending','claimed','acknowledged','dead_letter'));
                ALTER TABLE privacy_host_outbox ADD CONSTRAINT privacy_outbox_attempts_check
                    CHECK (max_attempts BETWEEN 1 AND 20 AND attempts <= max_attempts);
                ALTER TABLE privacy_host_outbox ADD CONSTRAINT privacy_outbox_one_parent_check CHECK (
                    (privacy_request_id IS NOT NULL AND personal_data_incident_id IS NULL
                        AND privacy_request_event_id IS NOT NULL AND personal_data_incident_event_id IS NULL)
                    OR (privacy_request_id IS NULL AND personal_data_incident_id IS NOT NULL
                        AND privacy_request_event_id IS NULL AND personal_data_incident_event_id IS NOT NULL)
                );
                ALTER TABLE clinical_exports ADD CONSTRAINT clinical_export_privacy_binding_check CHECK (
                    (privacy_policy_release_id IS NULL AND privacy_request_id IS NULL AND purpose_code IS NULL
                        AND recipient_code IS NULL AND privacy_record_class IS NULL AND privacy_transfer_code IS NULL
                        AND privacy_policy_snapshot_sha256 IS NULL)
                    OR (privacy_policy_release_id IS NOT NULL AND purpose_code IS NOT NULL
                        AND recipient_code IS NOT NULL AND privacy_record_class IS NOT NULL
                        AND privacy_policy_snapshot_sha256 ~ '^[0-9a-f]{64}$')
                );

                CREATE OR REPLACE FUNCTION clinic_privacy_policy_rule_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'privacy processing rules are immutable evidence';
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM privacy_policy_releases p
                        WHERE p.id = NEW.privacy_policy_release_id AND p.status = 'draft') THEN
                        RAISE EXCEPTION 'processing rules may only be attached atomically to a draft policy';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_policy_processing_rule_guard
                    BEFORE INSERT OR UPDATE OR DELETE ON privacy_policy_processing_rules
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_policy_rule_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_policy_guard() RETURNS trigger AS $$
                DECLARE expected_version integer;
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id)
                            OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                                AND m.user_id = NEW.created_by AND m.study_site_id IS NULL AND m.is_active IS TRUE
                                AND m.role IN ('sponsor_admin','data_manager') AND m.training_confirmed_at IS NOT NULL
                                AND (m.training_expires_at IS NULL OR m.training_expires_at > CURRENT_TIMESTAMP)
                                AND (m.access_review_due_at IS NULL OR m.access_review_due_at > CURRENT_TIMESTAMP)
                                AND NOT EXISTS (SELECT 1 FROM access_review_items ari
                                    JOIN access_review_campaigns arc ON arc.id = ari.access_review_campaign_id
                                    WHERE ari.study_membership_id = m.id AND ari.decision = 'pending'
                                        AND arc.status = 'open' AND arc.due_at < CURRENT_TIMESTAMP))
                            OR jsonb_array_length(NEW.purpose_codes::jsonb) = 0
                            OR jsonb_array_length(NEW.record_classes::jsonb) = 0
                            OR jsonb_array_length(NEW.recipients::jsonb) = 0 THEN
                            RAISE EXCEPTION 'invalid privacy policy scope or empty governance arrays';
                        END IF;
                        SELECT COALESCE(MAX(version), 0) + 1 INTO expected_version
                            FROM privacy_policy_releases WHERE study_id = NEW.study_id;
                        IF NEW.version <> expected_version OR NEW.status <> 'draft'
                            OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.effective_at IS NOT NULL THEN
                            RAISE EXCEPTION 'invalid privacy policy release sequence or initial state';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' OR OLD.status = 'approved' THEN
                        RAISE EXCEPTION 'privacy policy releases are immutable evidence';
                    END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                        OR NEW.study_id IS DISTINCT FROM OLD.study_id OR NEW.version IS DISTINCT FROM OLD.version
                        OR NEW.contract_version IS DISTINCT FROM OLD.contract_version
                        OR NEW.purpose_codes::jsonb IS DISTINCT FROM OLD.purpose_codes::jsonb
                        OR NEW.article_6_basis IS DISTINCT FROM OLD.article_6_basis
                        OR NEW.article_9_condition IS DISTINCT FROM OLD.article_9_condition
                        OR NEW.record_classes::jsonb IS DISTINCT FROM OLD.record_classes::jsonb
                        OR NEW.recipients::jsonb IS DISTINCT FROM OLD.recipients::jsonb
                        OR NEW.transfers::jsonb IS DISTINCT FROM OLD.transfers::jsonb
                        OR NEW.definition_sha256 IS DISTINCT FROM OLD.definition_sha256
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by
                        OR NEW.status <> 'approved' OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.effective_at IS NULL
                        OR NEW.approved_by = OLD.created_by
                        OR NOT EXISTS (SELECT 1 FROM privacy_policy_processing_rules r WHERE r.privacy_policy_release_id = NEW.id)
                        OR EXISTS (SELECT 1 FROM jsonb_array_elements_text(NEW.purpose_codes::jsonb) p(code)
                            WHERE NOT EXISTS (SELECT 1 FROM privacy_policy_processing_rules r
                                WHERE r.privacy_policy_release_id = NEW.id AND r.purpose_code = p.code))
                        OR EXISTS (SELECT 1 FROM privacy_policy_processing_rules r
                            WHERE r.privacy_policy_release_id = NEW.id AND NOT (NEW.purpose_codes::jsonb ? r.purpose_code))
                        OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                            AND m.user_id = NEW.approved_by AND m.study_site_id IS NULL AND m.is_active IS TRUE
                            AND m.role IN ('sponsor_admin','data_manager') AND m.training_confirmed_at IS NOT NULL
                            AND (m.training_expires_at IS NULL OR m.training_expires_at > CURRENT_TIMESTAMP)
                            AND (m.access_review_due_at IS NULL OR m.access_review_due_at > CURRENT_TIMESTAMP)
                            AND NOT EXISTS (SELECT 1 FROM access_review_items ari
                                JOIN access_review_campaigns arc ON arc.id = ari.access_review_campaign_id
                                WHERE ari.study_membership_id = m.id AND ari.decision = 'pending'
                                    AND arc.status = 'open' AND arc.due_at < CURRENT_TIMESTAMP)) THEN
                        RAISE EXCEPTION 'invalid or non-independent privacy policy approval';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER privacy_policy_release_guard
                    BEFORE INSERT OR UPDATE OR DELETE ON privacy_policy_releases
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_policy_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_request_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.due_at <> NEW.requested_at + interval '1 month'
                            OR NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id)
                            OR NOT EXISTS (SELECT 1 FROM privacy_policy_releases p WHERE p.id = NEW.privacy_policy_release_id
                                AND p.study_id = NEW.study_id AND p.tenant_id = NEW.tenant_id AND p.status = 'approved'
                                AND p.effective_at <= NEW.requested_at AND EXISTS (
                                    SELECT 1 FROM privacy_policy_processing_rules pr
                                    WHERE pr.privacy_policy_release_id = p.id AND pr.purpose_code = NEW.purpose_code
                                        AND pr.record_classes::jsonb ? NEW.privacy_record_class))
                            OR (NEW.scope_type = 'subject' AND NOT EXISTS (SELECT 1 FROM subjects s WHERE s.id = NEW.subject_id AND s.study_id = NEW.study_id))
                            OR (NEW.scope_type = 'staff' AND (NOT EXISTS (SELECT 1 FROM users u WHERE u.id = NEW.staff_user_id AND u.tenant_id = NEW.tenant_id)
                                OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                                    AND m.user_id = NEW.staff_user_id AND m.is_active IS TRUE)))
                            OR NEW.status <> 'received' OR NEW.completed_at IS NOT NULL
                            OR NEW.restriction_outcome IS NOT NULL OR NEW.retention_outcome IS NOT NULL
                            OR NEW.resolution_code IS NOT NULL OR NEW.resolution_evidence IS NOT NULL
                            OR NEW.resolution_evidence_sha256 IS NOT NULL OR NEW.artifact_disk IS NOT NULL
                            OR NEW.artifact_path IS NOT NULL OR NEW.artifact_sha256 IS NOT NULL THEN
                            RAISE EXCEPTION 'invalid privacy request scope, policy or deadline';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'privacy requests are append-preserved evidence'; END IF;
                    IF OLD.status IN ('completed','rejected') THEN RAISE EXCEPTION 'terminal privacy request is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                        OR NEW.study_id IS DISTINCT FROM OLD.study_id OR NEW.privacy_policy_release_id IS DISTINCT FROM OLD.privacy_policy_release_id
                        OR NEW.external_request_id IS DISTINCT FROM OLD.external_request_id OR NEW.adapter_identifier IS DISTINCT FROM OLD.adapter_identifier
                        OR NEW.scope_type IS DISTINCT FROM OLD.scope_type OR NEW.subject_id IS DISTINCT FROM OLD.subject_id
                        OR NEW.staff_user_id IS DISTINCT FROM OLD.staff_user_id OR NEW.request_type IS DISTINCT FROM OLD.request_type
                        OR NEW.purpose_code IS DISTINCT FROM OLD.purpose_code OR NEW.privacy_record_class IS DISTINCT FROM OLD.privacy_record_class
                        OR NEW.identity_assertion_sha256 IS DISTINCT FROM OLD.identity_assertion_sha256
                        OR NEW.request_sha256 IS DISTINCT FROM OLD.request_sha256 OR NEW.requested_at IS DISTINCT FROM OLD.requested_at
                        OR (NEW.due_at IS DISTINCT FROM OLD.due_at AND (
                            NEW.due_at <= OLD.due_at OR NEW.due_at > NEW.requested_at + interval '3 months'
                            OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'due_extended' AND e.occurred_at <= NEW.requested_at + interval '1 month')
                            OR (SELECT COUNT(*) FROM privacy_request_events e
                                WHERE e.privacy_request_id = NEW.id AND e.event_type = 'due_extended') <> 1))
                        OR (OLD.status = 'received' AND NEW.status NOT IN ('received','in_progress','restricted','completed','rejected'))
                        OR (OLD.status = 'in_progress' AND NEW.status NOT IN ('in_progress','restricted','completed','rejected'))
                        OR (OLD.status = 'restricted' AND NEW.status NOT IN ('restricted','in_progress','completed','rejected'))
                        OR (NEW.status IS DISTINCT FROM OLD.status AND NOT EXISTS (
                            SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND ((NEW.status = 'restricted' AND e.event_type = 'restriction_placed')
                                    OR (NEW.status = 'in_progress' AND e.event_type IN ('discovered','export_queued','restriction_released'))
                                    OR (NEW.status = 'completed' AND e.event_type IN ('export_completed','rectification_decided','disposition_decided','completed'))
                                    OR (NEW.status = 'rejected' AND e.event_type = 'rejected'))
                        ))
                        OR (NEW.restriction_outcome IS DISTINCT FROM OLD.restriction_outcome AND NOT EXISTS (
                            SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type IN ('restriction_placed','restriction_released')))
                        OR (NEW.retention_outcome IS DISTINCT FROM OLD.retention_outcome AND NOT EXISTS (
                            SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'disposition_decided'))
                        OR ((NEW.resolution_code IS DISTINCT FROM OLD.resolution_code
                                OR NEW.resolution_evidence IS DISTINCT FROM OLD.resolution_evidence
                                OR NEW.resolution_evidence_sha256 IS DISTINCT FROM OLD.resolution_evidence_sha256)
                            AND NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type IN ('export_completed','rectification_decided','disposition_decided','completed','rejected')))
                        OR ((NEW.artifact_disk IS DISTINCT FROM OLD.artifact_disk OR NEW.artifact_path IS DISTINCT FROM OLD.artifact_path
                                OR NEW.artifact_sha256 IS DISTINCT FROM OLD.artifact_sha256)
                            AND NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'export_completed'))
                        OR (NEW.status IN ('completed','rejected') AND (NEW.completed_at IS NULL OR NEW.resolution_code IS NULL
                            OR NEW.resolution_evidence IS NULL OR NEW.resolution_evidence_sha256 !~ '^[0-9a-f]{64}$'))
                        OR (NEW.status = 'completed' AND (
                            (NEW.request_type IN ('access','portability') AND (NEW.artifact_disk IS NULL OR NEW.artifact_path IS NULL
                                OR NEW.artifact_sha256 !~ '^[0-9a-f]{64}$' OR NOT EXISTS (
                                    SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                        AND e.event_type = 'export_completed')))
                            OR (NEW.request_type = 'rectification' AND NOT EXISTS (
                                SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                    AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                    AND e.event_type = 'rectification_decided'))
                            OR (NEW.request_type = 'disposition' AND (NEW.retention_outcome IS NULL OR NOT EXISTS (
                                SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                    AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                    AND e.event_type = 'disposition_decided')))
                            OR (NEW.request_type IN ('restriction','objection') AND (NEW.restriction_outcome IS NULL OR NOT EXISTS (
                                SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                    AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                    AND e.event_type = 'completed')))
                        )) THEN
                        RAISE EXCEPTION 'invalid privacy request mutation or lifecycle transition';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER privacy_request_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_requests
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_request_guard();

                CREATE OR REPLACE FUNCTION clinic_clinical_export_privacy_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' AND (
                        NEW.privacy_policy_release_id IS DISTINCT FROM OLD.privacy_policy_release_id
                        OR NEW.privacy_request_id IS DISTINCT FROM OLD.privacy_request_id
                        OR NEW.purpose_code IS DISTINCT FROM OLD.purpose_code
                        OR NEW.recipient_code IS DISTINCT FROM OLD.recipient_code
                        OR NEW.privacy_record_class IS DISTINCT FROM OLD.privacy_record_class
                        OR NEW.privacy_transfer_code IS DISTINCT FROM OLD.privacy_transfer_code
                        OR NEW.privacy_policy_snapshot_sha256 IS DISTINCT FROM OLD.privacy_policy_snapshot_sha256
                    ) THEN RAISE EXCEPTION 'clinical export privacy binding is immutable'; END IF;
                    IF EXISTS (SELECT 1 FROM privacy_policy_releases p WHERE p.study_id = NEW.study_id
                        AND p.status = 'approved' AND p.effective_at <= NEW.requested_at)
                        AND NEW.privacy_policy_release_id IS NULL THEN
                        RAISE EXCEPTION 'effective privacy policy requires an exact export binding';
                    END IF;
                    IF NEW.privacy_policy_release_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM privacy_policy_releases p WHERE p.id = NEW.privacy_policy_release_id
                            AND p.tenant_id = NEW.tenant_id AND p.study_id = NEW.study_id
                            AND p.status = 'approved' AND p.effective_at <= NEW.requested_at
                            AND p.definition_sha256 = NEW.privacy_policy_snapshot_sha256
                            AND EXISTS (SELECT 1 FROM privacy_policy_processing_rules pr
                                WHERE pr.privacy_policy_release_id = p.id AND pr.purpose_code = NEW.purpose_code
                                    AND pr.record_classes::jsonb ? NEW.privacy_record_class
                                    AND pr.recipients::jsonb ? NEW.recipient_code
                                    AND (NEW.privacy_transfer_code IS NULL OR pr.transfers::jsonb ? NEW.privacy_transfer_code))
                    ) THEN RAISE EXCEPTION 'clinical export privacy policy binding is invalid'; END IF;
                    IF NEW.privacy_request_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM privacy_requests r WHERE r.id = NEW.privacy_request_id
                            AND r.study_id = NEW.study_id AND r.subject_id IS NOT DISTINCT FROM NEW.subject_id
                            AND r.privacy_policy_release_id = NEW.privacy_policy_release_id
                            AND r.purpose_code = NEW.purpose_code AND r.privacy_record_class = NEW.privacy_record_class
                            AND r.scope_type = 'subject' AND r.request_type IN ('access','portability')
                            AND NEW.export_type = 'privacy_rights_export'
                    ) THEN RAISE EXCEPTION 'clinical export privacy request scope mismatch'; END IF;
                    IF (NEW.export_type = 'privacy_rights_export') <> (NEW.privacy_request_id IS NOT NULL) THEN
                        RAISE EXCEPTION 'rights exports require exactly one access or portability request';
                    END IF;
                    IF NEW.privacy_request_id IS NULL AND (
                        (NEW.subject_id IS NOT NULL AND EXISTS (SELECT 1 FROM subject_processing_restrictions r
                            WHERE r.subject_id = NEW.subject_id AND r.status = 'active'))
                        OR (NEW.subject_id IS NULL AND NEW.export_type = 'study_export' AND EXISTS (
                            SELECT 1 FROM subject_processing_restrictions r WHERE r.study_id = NEW.study_id AND r.status = 'active'))
                    ) THEN RAISE EXCEPTION 'ordinary exports cannot bypass an active processing restriction'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER clinical_export_privacy_guard BEFORE INSERT OR UPDATE ON clinical_exports
                    FOR EACH ROW EXECUTE FUNCTION clinic_clinical_export_privacy_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_event_guard() RETURNS trigger AS $$
                DECLARE expected_sequence integer; expected_previous varchar(64); parent_tenant bigint; parent_study bigint; parent_request_type varchar(40); parent_aware_at timestamp;
                BEGIN
                    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'privacy lifecycle events are append-only'; END IF;
                    IF TG_TABLE_NAME = 'privacy_request_events' THEN
                        SELECT tenant_id, study_id, request_type INTO parent_tenant, parent_study, parent_request_type
                            FROM privacy_requests WHERE id = NEW.privacy_request_id FOR UPDATE;
                        SELECT COALESCE(MAX(sequence),0)+1, (ARRAY_AGG(event_hash ORDER BY sequence DESC))[1]
                            INTO expected_sequence, expected_previous FROM privacy_request_events WHERE privacy_request_id = NEW.privacy_request_id;
                        IF (NEW.event_type IN ('export_queued','export_completed') AND parent_request_type NOT IN ('access','portability'))
                            OR (NEW.event_type IN ('restriction_placed','restriction_released','completed') AND parent_request_type NOT IN ('restriction','objection'))
                            OR (NEW.event_type = 'rectification_decided' AND parent_request_type <> 'rectification')
                            OR (NEW.event_type = 'disposition_decided' AND parent_request_type <> 'disposition')
                            OR (NEW.event_type = 'due_extended' AND EXISTS (SELECT 1 FROM privacy_request_events e
                                WHERE e.privacy_request_id = NEW.privacy_request_id AND e.event_type = 'due_extended')) THEN
                            RAISE EXCEPTION 'privacy request event is incompatible with request type or prior extension';
                        END IF;
                    ELSE
                        SELECT tenant_id, study_id, aware_at INTO parent_tenant, parent_study, parent_aware_at
                            FROM personal_data_incidents WHERE id = NEW.personal_data_incident_id FOR UPDATE;
                        SELECT COALESCE(MAX(sequence),0)+1, (ARRAY_AGG(event_hash ORDER BY sequence DESC))[1]
                            INTO expected_sequence, expected_previous FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.personal_data_incident_id;
                    END IF;
                    IF parent_tenant IS NULL OR NEW.tenant_id <> parent_tenant OR NEW.study_id IS DISTINCT FROM parent_study
                        OR NEW.sequence <> expected_sequence OR NEW.previous_hash IS DISTINCT FROM expected_previous
                        OR NEW.evidence_sha256 !~ '^[0-9a-f]{64}$' OR NEW.event_hash !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'invalid privacy event scope or hash-chain sequence';
                    END IF;
                    IF TG_TABLE_NAME = 'personal_data_incident_events'
                        AND (NEW.occurred_at < parent_aware_at OR NEW.occurred_at > CURRENT_TIMESTAMP + interval '5 minutes') THEN
                        RAISE EXCEPTION 'incident event time is outside the controller-awareness window';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER privacy_request_events_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_request_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_event_guard();
                CREATE TRIGGER personal_data_incident_events_guard BEFORE INSERT OR UPDATE OR DELETE ON personal_data_incident_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_event_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_restriction_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.status <> 'active' OR NEW.released_at IS NOT NULL OR NEW.released_by_request_id IS NOT NULL
                            OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.placed_by_request_id
                                AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.subject_id = NEW.subject_id
                                AND r.scope_type = 'subject' AND r.request_type IN ('restriction','objection'))
                            OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.placed_by_request_id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.placed_by_request_id)
                                AND e.event_type = 'restriction_placed') THEN
                            RAISE EXCEPTION 'invalid subject processing restriction scope';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' OR OLD.status = 'released' THEN RAISE EXCEPTION 'processing restriction evidence is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                        OR NEW.study_id IS DISTINCT FROM OLD.study_id OR NEW.subject_id IS DISTINCT FROM OLD.subject_id
                        OR NEW.placed_by_request_id IS DISTINCT FROM OLD.placed_by_request_id
                        OR NEW.reason_code IS DISTINCT FROM OLD.reason_code OR NEW.evidence_sha256 IS DISTINCT FROM OLD.evidence_sha256
                        OR NEW.placed_at IS DISTINCT FROM OLD.placed_at OR NEW.status <> 'released'
                        OR NEW.released_at IS NULL OR NEW.released_by_request_id IS NULL
                        OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.released_by_request_id
                            AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.subject_id = NEW.subject_id
                            AND r.scope_type = 'subject' AND r.request_type IN ('restriction','objection'))
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.released_by_request_id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.released_by_request_id)
                            AND e.event_type = 'restriction_released') THEN
                        RAISE EXCEPTION 'invalid processing restriction release';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER subject_processing_restriction_guard
                    BEFORE INSERT OR UPDATE OR DELETE ON subject_processing_restrictions
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_restriction_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_incident_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.detected_at > NEW.aware_at OR NEW.processor_notify_due_at < NEW.aware_at
                            OR NEW.controller_72h_due_at <> NEW.aware_at + interval '72 hours'
                            OR NEW.aware_at > CURRENT_TIMESTAMP + interval '5 minutes'
                            OR (NEW.study_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id))
                            OR (NEW.legal_hold_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM legal_holds h WHERE h.id = NEW.legal_hold_id
                                AND h.tenant_id = NEW.tenant_id AND h.study_id IS NOT DISTINCT FROM NEW.study_id AND h.status = 'active'
                                AND h.scope_type = 'personal_data_incident' AND h.scope_id = NEW.uuid::text))
                            OR NEW.status <> 'open' OR NEW.risk_to_rights IS NOT NULL OR NEW.triaged_at IS NOT NULL
                            OR NEW.authority_notification_required IS NOT NULL OR NEW.data_subject_notification_required IS NOT NULL
                            OR NEW.processor_notified_at IS NOT NULL OR NEW.authority_notified_at IS NOT NULL
                            OR NEW.data_subjects_notified_at IS NOT NULL OR NEW.contained_at IS NOT NULL OR NEW.resolved_at IS NOT NULL THEN
                            RAISE EXCEPTION 'invalid personal-data incident scope, initial state or regulatory clocks';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' OR OLD.status IN ('resolved','false_positive') THEN RAISE EXCEPTION 'personal-data incident evidence is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                        OR NEW.study_id IS DISTINCT FROM OLD.study_id OR NEW.legal_hold_id IS DISTINCT FROM OLD.legal_hold_id
                        OR NEW.external_incident_id IS DISTINCT FROM OLD.external_incident_id OR NEW.category IS DISTINCT FROM OLD.category
                        OR NEW.severity IS DISTINCT FROM OLD.severity
                        OR NEW.affected_data_categories::jsonb IS DISTINCT FROM OLD.affected_data_categories::jsonb
                        OR NEW.affected_subjects_count IS DISTINCT FROM OLD.affected_subjects_count
                        OR NEW.affected_records_count IS DISTINCT FROM OLD.affected_records_count
                        OR NEW.detected_at IS DISTINCT FROM OLD.detected_at OR NEW.aware_at IS DISTINCT FROM OLD.aware_at
                        OR NEW.processor_notify_due_at IS DISTINCT FROM OLD.processor_notify_due_at
                        OR NEW.controller_72h_due_at IS DISTINCT FROM OLD.controller_72h_due_at
                        OR NEW.evidence_sha256 IS DISTINCT FROM OLD.evidence_sha256 OR NEW.evidence_manifest IS DISTINCT FROM OLD.evidence_manifest
                        OR (OLD.triaged_at IS NOT NULL AND (NEW.risk_to_rights IS DISTINCT FROM OLD.risk_to_rights
                            OR NEW.authority_notification_required IS DISTINCT FROM OLD.authority_notification_required
                            OR NEW.data_subject_notification_required IS DISTINCT FROM OLD.data_subject_notification_required
                            OR NEW.triage_decision_code IS DISTINCT FROM OLD.triage_decision_code
                            OR NEW.triage_evidence_sha256 IS DISTINCT FROM OLD.triage_evidence_sha256
                            OR NEW.triaged_at IS DISTINCT FROM OLD.triaged_at))
                        OR ((NEW.triaged_at IS NULL) <> (NEW.risk_to_rights IS NULL))
                        OR (NEW.triaged_at IS NOT NULL AND (NEW.authority_notification_required IS NULL
                            OR NEW.data_subject_notification_required IS NULL OR NEW.triage_decision_code IS NULL
                            OR NEW.triage_evidence_sha256 !~ '^[0-9a-f]{64}$'))
                        OR (NEW.risk_to_rights = 'unlikely' AND (NEW.authority_notification_required OR NEW.data_subject_notification_required))
                        OR (NEW.risk_to_rights = 'likely' AND (NOT NEW.authority_notification_required OR NEW.data_subject_notification_required))
                        OR (NEW.risk_to_rights = 'high' AND (NOT NEW.authority_notification_required OR NOT NEW.data_subject_notification_required))
                        OR NEW.triaged_at < NEW.aware_at OR NEW.triaged_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR NEW.contained_at < NEW.aware_at OR NEW.processor_notified_at < NEW.aware_at
                        OR NEW.authority_notified_at < NEW.aware_at OR NEW.data_subjects_notified_at < NEW.aware_at
                        OR NEW.resolved_at < NEW.aware_at
                        OR NEW.contained_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR NEW.processor_notified_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR NEW.authority_notified_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR NEW.data_subjects_notified_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR NEW.resolved_at > CURRENT_TIMESTAMP + interval '5 minutes'
                        OR (NEW.status IN ('resolved','false_positive') AND (NEW.triaged_at IS NULL OR NEW.contained_at IS NULL
                            OR NEW.processor_notified_at IS NULL
                            OR (NEW.authority_notification_required AND NEW.authority_notified_at IS NULL)
                            OR (NEW.data_subject_notification_required AND NEW.data_subjects_notified_at IS NULL)))
                        OR (NEW.authority_notified_at > NEW.controller_72h_due_at
                            AND (NEW.notification_delay_reason_code IS NULL
                                OR NEW.notification_delay_evidence_sha256 !~ '^[0-9a-f]{64}$'))
                        OR (OLD.status = 'open' AND NEW.status NOT IN ('open','triage'))
                        OR (OLD.status = 'triage' AND NEW.status NOT IN ('triage','contained','monitoring'))
                        OR (OLD.status IN ('contained','monitoring') AND NEW.status NOT IN ('contained','monitoring','resolved','false_positive'))
                        OR (NEW.status IS DISTINCT FROM OLD.status AND NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                AND ((NEW.status = 'triage' AND e.event_type = 'triage')
                                    OR (NEW.status = 'contained' AND e.event_type = 'contained')
                                    OR (NEW.status = 'monitoring' AND e.event_type = 'monitoring')
                                    OR (NEW.status IN ('resolved','false_positive') AND e.event_type = NEW.status))))
                        OR (NEW.processor_notified_at IS DISTINCT FROM OLD.processor_notified_at AND NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                AND e.event_type = 'processor_notified'))
                        OR (NEW.authority_notified_at IS DISTINCT FROM OLD.authority_notified_at AND NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                AND NEW.triaged_at IS NOT NULL AND NEW.authority_notification_required IS TRUE
                                AND ((NEW.authority_notified_at <= NEW.controller_72h_due_at AND e.event_type = 'authority_notified'
                                        AND NEW.notification_delay_reason_code IS NULL AND NEW.notification_delay_evidence_sha256 IS NULL)
                                    OR (NEW.authority_notified_at > NEW.controller_72h_due_at AND e.event_type = 'authority_notified_late'
                                        AND NEW.notification_delay_reason_code IS NOT NULL
                                        AND NEW.notification_delay_evidence_sha256 ~ '^[0-9a-f]{64}$'))))
                        OR (NEW.data_subjects_notified_at IS DISTINCT FROM OLD.data_subjects_notified_at AND NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                AND e.event_type IN ('data_subjects_notified','subject_notification_duty_satisfied') AND NEW.triaged_at IS NOT NULL
                                AND NEW.data_subject_notification_required IS TRUE)) THEN
                        RAISE EXCEPTION 'immutable personal-data incident fields changed';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER personal_data_incident_guard BEFORE INSERT OR UPDATE OR DELETE ON personal_data_incidents
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_incident_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_append_only() RETURNS trigger AS $$
                BEGIN RAISE EXCEPTION 'privacy evidence is append-only'; END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_adapter_nonces_append_only BEFORE UPDATE OR DELETE ON privacy_adapter_nonces
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_append_only();
                CREATE TRIGGER privacy_host_outbox_no_delete BEFORE DELETE ON privacy_host_outbox
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_append_only();
                CREATE TRIGGER safety_events_no_direct_delete BEFORE DELETE ON safety_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_append_only();

                CREATE OR REPLACE FUNCTION clinic_restricted_subject_capture_guard() RETURNS trigger AS $$
                DECLARE scoped_subject bigint; old_scoped_subject bigint; related_scoped_subject bigint; old_related_scoped_subject bigint;
                BEGIN
                    CASE TG_TABLE_NAME
                        WHEN 'subject_visits' THEN scoped_subject := NEW.subject_id;
                        WHEN 'crf_form_instances' THEN SELECT subject_id INTO scoped_subject FROM subject_visits WHERE id = NEW.subject_visit_id;
                        WHEN 'crf_repeating_group_rows' THEN SELECT v.subject_id INTO scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = NEW.crf_form_instance_id;
                        WHEN 'eligibility_assessments' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_rtms_randomizations' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_imp_accountability' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_specimens' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_performance_results' THEN SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                        WHEN 'regulated_ivdr_result_sources' THEN SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                        WHEN 'regulated_device_unit_events' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_device_accountability' THEN scoped_subject := NEW.subject_id;
                        WHEN 'regulated_specimen_chain' THEN SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                        WHEN 'regulated_specimen_volume_events' THEN
                            SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                            SELECT subject_id INTO related_scoped_subject FROM regulated_specimens WHERE id = NEW.related_specimen_id;
                        WHEN 'regulated_lab_runs' THEN SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                        WHEN 'regulated_lab_qc_results' THEN SELECT s.subject_id INTO scoped_subject FROM regulated_lab_runs l JOIN regulated_specimens s ON s.id = l.specimen_id WHERE l.id = NEW.lab_run_id;
                        WHEN 'regulated_lab_qc_decisions' THEN SELECT s.subject_id INTO scoped_subject FROM regulated_lab_runs l JOIN regulated_specimens s ON s.id = l.specimen_id WHERE l.id = NEW.lab_run_id;
                        WHEN 'regulated_ivdr_analysis_population' THEN SELECT subject_id INTO scoped_subject FROM regulated_specimens WHERE id = NEW.specimen_id;
                        WHEN 'participant_evidence_envelopes' THEN scoped_subject := NEW.subject_id;
                        WHEN 'data_queries' THEN SELECT v.subject_id INTO scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = NEW.crf_form_instance_id;
                        WHEN 'data_review_marks' THEN SELECT v.subject_id INTO scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = NEW.crf_form_instance_id;
                        WHEN 'medical_coding_assignments' THEN
                            IF NEW.source_type = 'safety_event' THEN SELECT subject_id INTO scoped_subject FROM safety_events WHERE id = NEW.source_id;
                            ELSIF NEW.source_type = 'device_incident' THEN SELECT subject_id INTO scoped_subject FROM regulated_device_incidents WHERE id = NEW.source_id;
                            ELSIF NEW.source_type = 'protocol_deviation' THEN SELECT subject_id INTO scoped_subject FROM protocol_deviations WHERE id = NEW.source_id;
                            END IF;
                    END CASE;
                    IF TG_OP = 'UPDATE' THEN
                        CASE TG_TABLE_NAME
                            WHEN 'crf_form_instances' THEN SELECT subject_id INTO old_scoped_subject FROM subject_visits WHERE id = OLD.subject_visit_id;
                            WHEN 'crf_repeating_group_rows' THEN SELECT v.subject_id INTO old_scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = OLD.crf_form_instance_id;
                            WHEN 'eligibility_assessments' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_rtms_randomizations' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_imp_accountability' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_specimens' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_performance_results' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                            WHEN 'regulated_ivdr_result_sources' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                            WHEN 'regulated_device_unit_events' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_device_accountability' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'regulated_specimen_chain' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                            WHEN 'regulated_specimen_volume_events' THEN
                                SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                                SELECT subject_id INTO old_related_scoped_subject FROM regulated_specimens WHERE id = OLD.related_specimen_id;
                            WHEN 'regulated_lab_runs' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                            WHEN 'regulated_lab_qc_results' THEN SELECT s.subject_id INTO old_scoped_subject FROM regulated_lab_runs l JOIN regulated_specimens s ON s.id = l.specimen_id WHERE l.id = OLD.lab_run_id;
                            WHEN 'regulated_lab_qc_decisions' THEN SELECT s.subject_id INTO old_scoped_subject FROM regulated_lab_runs l JOIN regulated_specimens s ON s.id = l.specimen_id WHERE l.id = OLD.lab_run_id;
                            WHEN 'regulated_ivdr_analysis_population' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_specimens WHERE id = OLD.specimen_id;
                            WHEN 'participant_evidence_envelopes' THEN old_scoped_subject := OLD.subject_id;
                            WHEN 'data_queries' THEN SELECT v.subject_id INTO old_scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = OLD.crf_form_instance_id;
                            WHEN 'data_review_marks' THEN SELECT v.subject_id INTO old_scoped_subject FROM crf_form_instances i JOIN subject_visits v ON v.id = i.subject_visit_id WHERE i.id = OLD.crf_form_instance_id;
                            WHEN 'medical_coding_assignments' THEN
                                IF OLD.source_type = 'safety_event' THEN SELECT subject_id INTO old_scoped_subject FROM safety_events WHERE id = OLD.source_id;
                                ELSIF OLD.source_type = 'device_incident' THEN SELECT subject_id INTO old_scoped_subject FROM regulated_device_incidents WHERE id = OLD.source_id;
                                ELSIF OLD.source_type = 'protocol_deviation' THEN SELECT subject_id INTO old_scoped_subject FROM protocol_deviations WHERE id = OLD.source_id;
                                END IF;
                        END CASE;
                    END IF;
                    IF EXISTS (SELECT 1 FROM subject_processing_restrictions r
                        WHERE r.subject_id IN (scoped_subject, old_scoped_subject, related_scoped_subject, old_related_scoped_subject)
                            AND r.status = 'active') THEN
                        IF TG_TABLE_NAME = 'medical_coding_assignments'
                            AND ((TG_OP = 'INSERT' AND NEW.source_type IN ('safety_event', 'device_incident'))
                                OR (TG_OP = 'UPDATE'
                                    AND NEW.source_type IN ('safety_event', 'device_incident')
                                    AND OLD.source_type IN ('safety_event', 'device_incident'))) THEN
                            RETURN NEW;
                        END IF;
                        IF TG_TABLE_NAME = 'participant_evidence_envelopes' AND NEW.evidence_type = 'econsent' THEN
                            RETURN NEW;
                        END IF;
                        IF TG_OP = 'INSERT'
                            OR (TG_TABLE_NAME = 'crf_form_instances' AND (NEW.data IS DISTINCT FROM OLD.data OR NEW.revision IS DISTINCT FROM OLD.revision))
                            OR (TG_TABLE_NAME = 'crf_repeating_group_rows' AND (NEW.data IS DISTINCT FROM OLD.data OR NEW.revision IS DISTINCT FROM OLD.revision OR NEW.status IS DISTINCT FROM OLD.status))
                            OR TG_TABLE_NAME NOT IN ('subject_visits','crf_form_instances','crf_repeating_group_rows') THEN
                            RAISE EXCEPTION 'subject processing is restricted; new clinical capture is blocked';
                        END IF;
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER restricted_subject_visit_capture BEFORE INSERT ON subject_visits
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_crf_capture BEFORE INSERT OR UPDATE ON crf_form_instances
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_group_capture BEFORE INSERT OR UPDATE ON crf_repeating_group_rows
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_eligibility_capture BEFORE INSERT OR UPDATE ON eligibility_assessments
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_randomization_capture BEFORE INSERT OR UPDATE ON regulated_rtms_randomizations
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_imp_capture BEFORE INSERT OR UPDATE ON regulated_imp_accountability
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_specimen_capture BEFORE INSERT OR UPDATE ON regulated_specimens
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_result_capture BEFORE INSERT OR UPDATE ON regulated_performance_results
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_result_source_capture BEFORE INSERT OR UPDATE ON regulated_ivdr_result_sources
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_device_event_capture BEFORE INSERT OR UPDATE ON regulated_device_unit_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_device_accountability_capture BEFORE INSERT OR UPDATE ON regulated_device_accountability
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_specimen_chain_capture BEFORE INSERT OR UPDATE ON regulated_specimen_chain
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_specimen_volume_capture BEFORE INSERT OR UPDATE ON regulated_specimen_volume_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_lab_run_capture BEFORE INSERT OR UPDATE ON regulated_lab_runs
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_lab_qc_result_capture BEFORE INSERT OR UPDATE ON regulated_lab_qc_results
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_lab_qc_decision_capture BEFORE INSERT OR UPDATE ON regulated_lab_qc_decisions
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_analysis_population_capture BEFORE INSERT OR UPDATE ON regulated_ivdr_analysis_population
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_participant_evidence_capture BEFORE INSERT OR UPDATE ON participant_evidence_envelopes
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_query_processing BEFORE INSERT OR UPDATE ON data_queries
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_review_processing BEFORE INSERT OR UPDATE ON data_review_marks
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();
                CREATE TRIGGER restricted_subject_coding_processing BEFORE INSERT OR UPDATE ON medical_coding_assignments
                    FOR EACH ROW EXECUTE FUNCTION clinic_restricted_subject_capture_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_outbox_scope_guard() RETURNS trigger AS $$
                BEGIN
                    IF NEW.privacy_request_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM privacy_request_events e WHERE e.id = NEW.privacy_request_event_id
                            AND e.privacy_request_id = NEW.privacy_request_id AND e.event_hash = NEW.source_event_hash
                    ) THEN RAISE EXCEPTION 'privacy request outbox event scope mismatch'; END IF;
                    IF NEW.personal_data_incident_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM personal_data_incident_events e WHERE e.id = NEW.personal_data_incident_event_id
                            AND e.personal_data_incident_id = NEW.personal_data_incident_id AND e.event_hash = NEW.source_event_hash
                    ) THEN RAISE EXCEPTION 'privacy incident outbox event scope mismatch'; END IF;
                    IF TG_OP = 'UPDATE' AND (
                        NEW.privacy_request_id IS DISTINCT FROM OLD.privacy_request_id
                        OR NEW.privacy_request_event_id IS DISTINCT FROM OLD.privacy_request_event_id
                        OR NEW.personal_data_incident_id IS DISTINCT FROM OLD.personal_data_incident_id
                        OR NEW.personal_data_incident_event_id IS DISTINCT FROM OLD.personal_data_incident_event_id
                        OR NEW.source_event_hash IS DISTINCT FROM OLD.source_event_hash
                        OR NEW.idempotency_key IS DISTINCT FROM OLD.idempotency_key
                        OR NEW.payload IS DISTINCT FROM OLD.payload OR NEW.payload_sha256 IS DISTINCT FROM OLD.payload_sha256
                    ) THEN RAISE EXCEPTION 'privacy outbox source is immutable'; END IF;
                    IF TG_OP = 'INSERT' AND (NEW.status <> 'pending' OR NEW.attempts <> 0
                        OR NEW.claimed_at IS NOT NULL OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL
                        OR NEW.ack_nonce IS NOT NULL OR NEW.ack_body_sha256 IS NOT NULL OR NEW.ack_signature_sha256 IS NOT NULL
                        OR NEW.ack_receipt IS NOT NULL OR NEW.acknowledged_at IS NOT NULL OR NEW.dead_lettered_at IS NOT NULL) THEN
                        RAISE EXCEPTION 'invalid privacy outbox initial state';
                    END IF;
                    IF TG_OP = 'UPDATE' AND (
                        OLD.status IN ('acknowledged','dead_letter')
                        OR NEW.attempts < OLD.attempts OR NEW.attempts > NEW.max_attempts
                        OR (OLD.status = 'pending' AND NEW.status <> 'claimed')
                        OR (OLD.status = 'claimed' AND NEW.status NOT IN ('claimed','pending','acknowledged','dead_letter'))
                    ) THEN RAISE EXCEPTION 'invalid privacy outbox lifecycle transition'; END IF;
                    IF NEW.status = 'claimed' AND (NEW.attempts < 1 OR NEW.claimed_at IS NULL
                        OR NEW.lease_expires_at IS NULL OR NEW.claim_token_sha256 !~ '^[0-9a-f]{64}$') THEN
                        RAISE EXCEPTION 'claimed privacy outbox requires a complete lease';
                    END IF;
                    IF NEW.status = 'acknowledged' AND (NEW.ack_nonce IS NULL
                        OR NEW.ack_body_sha256 !~ '^[0-9a-f]{64}$' OR NEW.ack_signature_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.ack_receipt IS NULL OR NEW.acknowledged_at IS NULL
                        OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL
                        OR NEW.dead_lettered_at IS NOT NULL) THEN
                        RAISE EXCEPTION 'acknowledged privacy outbox requires complete signed receipt evidence';
                    END IF;
                    IF NEW.status = 'dead_letter' AND (NEW.dead_lettered_at IS NULL
                        OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL
                        OR NEW.acknowledged_at IS NOT NULL) THEN
                        RAISE EXCEPTION 'dead-letter privacy outbox state is incomplete';
                    END IF;
                    IF NEW.status NOT IN ('acknowledged') AND (NEW.ack_nonce IS NOT NULL OR NEW.ack_body_sha256 IS NOT NULL
                        OR NEW.ack_signature_sha256 IS NOT NULL OR NEW.ack_receipt IS NOT NULL OR NEW.acknowledged_at IS NOT NULL) THEN
                        RAISE EXCEPTION 'ACK evidence is exclusive to acknowledged outbox entries';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_host_outbox_scope_guard BEFORE INSERT OR UPDATE ON privacy_host_outbox
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_outbox_scope_guard();
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX privacy_one_active_subject_restriction
                ON subject_processing_restrictions (subject_id) WHERE status = 'active';

            CREATE TRIGGER privacy_policy_insert_guard BEFORE INSERT ON privacy_policy_releases
            WHEN NEW.contract_version <> 'clinic-privacy-ops.v1' OR NEW.status <> 'draft'
                OR NEW.article_6_basis NOT IN ('consent','contract','legal_obligation','vital_interests','public_task','legitimate_interests')
                OR NEW.article_9_condition NOT IN ('explicit_consent','employment_social_security','vital_interests','not_for_profit','manifestly_public','legal_claims','substantial_public_interest','health_social_care','public_health','research_statistics')
                OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.effective_at IS NOT NULL
                OR NEW.version <> COALESCE((SELECT MAX(version) + 1 FROM privacy_policy_releases WHERE study_id = NEW.study_id), 1)
                OR NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id)
                OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                    AND m.user_id = NEW.created_by AND m.study_site_id IS NULL AND m.is_active = 1
                    AND m.role IN ('sponsor_admin','data_manager') AND m.training_confirmed_at IS NOT NULL
                    AND (m.training_expires_at IS NULL OR m.training_expires_at > CURRENT_TIMESTAMP)
                    AND (m.access_review_due_at IS NULL OR m.access_review_due_at > CURRENT_TIMESTAMP)
                    AND NOT EXISTS (SELECT 1 FROM access_review_items ari JOIN access_review_campaigns arc
                        ON arc.id = ari.access_review_campaign_id WHERE ari.study_membership_id = m.id
                        AND ari.decision = 'pending' AND arc.status = 'open' AND arc.due_at < CURRENT_TIMESTAMP))
                OR json_array_length(NEW.purpose_codes) = 0 OR json_array_length(NEW.record_classes) = 0
                OR json_array_length(NEW.recipients) = 0 OR NEW.definition_sha256 NOT GLOB '[0-9a-f]*' OR length(NEW.definition_sha256) <> 64
            BEGIN SELECT RAISE(ABORT, 'invalid privacy policy scope or initial state'); END;

            CREATE TRIGGER privacy_policy_rule_insert_guard BEFORE INSERT ON privacy_policy_processing_rules
            WHEN NEW.purpose_code = '' OR length(NEW.purpose_code) > 120
                OR NEW.purpose_code GLOB '*[^a-z0-9._:-]*'
                OR NEW.article_6_basis NOT IN ('consent','contract','legal_obligation','vital_interests','public_task','legitimate_interests')
                OR NEW.article_9_condition NOT IN ('explicit_consent','employment_social_security','vital_interests','not_for_profit','manifestly_public','legal_claims','substantial_public_interest','health_social_care','public_health','research_statistics')
                OR json_array_length(NEW.record_classes) = 0
                OR json_type(NEW.recipients) <> 'array' OR json_type(NEW.transfers) <> 'array'
                OR length(NEW.rule_sha256) <> 64 OR NEW.rule_sha256 GLOB '*[^0-9a-f]*'
                OR NOT EXISTS (SELECT 1 FROM privacy_policy_releases p
                    WHERE p.id = NEW.privacy_policy_release_id AND p.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'invalid or non-atomic privacy processing rule'); END;
            CREATE TRIGGER privacy_policy_rule_update_guard BEFORE UPDATE ON privacy_policy_processing_rules
            BEGIN SELECT RAISE(ABORT, 'privacy processing rules are immutable evidence'); END;
            CREATE TRIGGER privacy_policy_rule_delete_guard BEFORE DELETE ON privacy_policy_processing_rules
            BEGIN SELECT RAISE(ABORT, 'privacy processing rules are immutable evidence'); END;

            CREATE TRIGGER privacy_policy_update_guard BEFORE UPDATE ON privacy_policy_releases
            WHEN OLD.status = 'approved' OR NEW.status <> 'approved' OR NEW.approved_by IS NULL
                OR NEW.approved_by = OLD.created_by OR NEW.approved_at IS NULL OR NEW.effective_at IS NULL
                OR NEW.uuid IS NOT OLD.uuid OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id
                OR NEW.version IS NOT OLD.version OR NEW.contract_version IS NOT OLD.contract_version
                OR NEW.purpose_codes IS NOT OLD.purpose_codes OR NEW.article_6_basis IS NOT OLD.article_6_basis
                OR NEW.article_9_condition IS NOT OLD.article_9_condition OR NEW.record_classes IS NOT OLD.record_classes
                OR NEW.recipients IS NOT OLD.recipients OR NEW.transfers IS NOT OLD.transfers
                OR NEW.definition_sha256 IS NOT OLD.definition_sha256 OR NEW.created_by IS NOT OLD.created_by
                OR NOT EXISTS (SELECT 1 FROM privacy_policy_processing_rules r WHERE r.privacy_policy_release_id = NEW.id)
                OR EXISTS (SELECT 1 FROM json_each(NEW.purpose_codes) p
                    WHERE NOT EXISTS (SELECT 1 FROM privacy_policy_processing_rules r
                        WHERE r.privacy_policy_release_id = NEW.id AND r.purpose_code = p.value))
                OR EXISTS (SELECT 1 FROM privacy_policy_processing_rules r
                    WHERE r.privacy_policy_release_id = NEW.id
                        AND NOT EXISTS (SELECT 1 FROM json_each(NEW.purpose_codes) p WHERE p.value = r.purpose_code))
                OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                    AND m.user_id = NEW.approved_by AND m.study_site_id IS NULL AND m.is_active = 1
                    AND m.role IN ('sponsor_admin','data_manager') AND m.training_confirmed_at IS NOT NULL
                    AND (m.training_expires_at IS NULL OR m.training_expires_at > CURRENT_TIMESTAMP)
                    AND (m.access_review_due_at IS NULL OR m.access_review_due_at > CURRENT_TIMESTAMP)
                    AND NOT EXISTS (SELECT 1 FROM access_review_items ari JOIN access_review_campaigns arc
                        ON arc.id = ari.access_review_campaign_id WHERE ari.study_membership_id = m.id
                        AND ari.decision = 'pending' AND arc.status = 'open' AND arc.due_at < CURRENT_TIMESTAMP))
            BEGIN SELECT RAISE(ABORT, 'invalid or non-independent privacy policy approval'); END;
            CREATE TRIGGER privacy_policy_delete_guard BEFORE DELETE ON privacy_policy_releases
            BEGIN SELECT RAISE(ABORT, 'privacy policy releases are immutable evidence'); END;

            CREATE TRIGGER privacy_request_insert_guard BEFORE INSERT ON privacy_requests
            WHEN strftime('%s', NEW.due_at) <> strftime('%s', CASE
                    WHEN CAST(strftime('%d', NEW.requested_at) AS INTEGER) > CAST(strftime('%d', date(NEW.requested_at, 'start of month', '+2 months', '-1 day')) AS INTEGER)
                        THEN date(NEW.requested_at, 'start of month', '+2 months', '-1 day') || ' ' || time(NEW.requested_at)
                    ELSE datetime(NEW.requested_at, '+1 month')
                END)
                OR NOT ((NEW.scope_type = 'subject' AND NEW.subject_id IS NOT NULL AND NEW.staff_user_id IS NULL)
                    OR (NEW.scope_type = 'staff' AND NEW.subject_id IS NULL AND NEW.staff_user_id IS NOT NULL))
                OR NEW.request_type NOT IN ('access','portability','restriction','rectification','disposition','objection')
                OR NEW.status <> 'received'
                OR length(NEW.external_request_id) NOT BETWEEN 1 AND 160 OR NEW.external_request_id GLOB '*[^A-Za-z0-9._:-]*'
                OR length(NEW.identity_assertion_sha256) <> 64 OR NEW.identity_assertion_sha256 GLOB '*[^0-9a-f]*'
                OR length(NEW.request_sha256) <> 64 OR NEW.request_sha256 GLOB '*[^0-9a-f]*'
                OR NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id)
                OR NOT EXISTS (SELECT 1 FROM privacy_policy_releases p WHERE p.id = NEW.privacy_policy_release_id
                    AND p.study_id = NEW.study_id AND p.tenant_id = NEW.tenant_id AND p.status = 'approved'
                    AND p.effective_at <= NEW.requested_at AND EXISTS (SELECT 1 FROM privacy_policy_processing_rules pr
                        WHERE pr.privacy_policy_release_id = p.id AND pr.purpose_code = NEW.purpose_code
                            AND EXISTS (SELECT 1 FROM json_each(pr.record_classes) rc WHERE rc.value = NEW.privacy_record_class)))
                OR (NEW.scope_type = 'subject' AND NOT EXISTS (SELECT 1 FROM subjects s WHERE s.id = NEW.subject_id AND s.study_id = NEW.study_id))
                OR (NEW.scope_type = 'staff' AND (NOT EXISTS (SELECT 1 FROM users u WHERE u.id = NEW.staff_user_id AND u.tenant_id = NEW.tenant_id)
                    OR NOT EXISTS (SELECT 1 FROM study_memberships m WHERE m.study_id = NEW.study_id
                        AND m.user_id = NEW.staff_user_id AND m.is_active = 1)))
                OR NEW.completed_at IS NOT NULL OR NEW.restriction_outcome IS NOT NULL OR NEW.retention_outcome IS NOT NULL
                OR NEW.resolution_code IS NOT NULL OR NEW.resolution_evidence IS NOT NULL
                OR NEW.resolution_evidence_sha256 IS NOT NULL OR NEW.artifact_disk IS NOT NULL
                OR NEW.artifact_path IS NOT NULL OR NEW.artifact_sha256 IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'invalid privacy request scope, policy or deadline'); END;
            CREATE TRIGGER privacy_request_terminal_guard BEFORE UPDATE ON privacy_requests
            WHEN OLD.status IN ('completed','rejected') OR NEW.uuid IS NOT OLD.uuid OR NEW.tenant_id IS NOT OLD.tenant_id
                OR NEW.study_id IS NOT OLD.study_id OR NEW.privacy_policy_release_id IS NOT OLD.privacy_policy_release_id
                OR NEW.external_request_id IS NOT OLD.external_request_id OR NEW.adapter_identifier IS NOT OLD.adapter_identifier
                OR NEW.scope_type IS NOT OLD.scope_type OR NEW.subject_id IS NOT OLD.subject_id OR NEW.staff_user_id IS NOT OLD.staff_user_id
                OR NEW.request_type IS NOT OLD.request_type OR NEW.purpose_code IS NOT OLD.purpose_code
                OR NEW.privacy_record_class IS NOT OLD.privacy_record_class
                OR NEW.identity_assertion_sha256 IS NOT OLD.identity_assertion_sha256 OR NEW.request_sha256 IS NOT OLD.request_sha256
                OR NEW.requested_at IS NOT OLD.requested_at
                OR (NEW.due_at IS NOT OLD.due_at AND (
                    NEW.due_at <= OLD.due_at OR strftime('%s', NEW.due_at) > strftime('%s', CASE
                        WHEN CAST(strftime('%d', NEW.requested_at) AS INTEGER) > CAST(strftime('%d', date(NEW.requested_at, 'start of month', '+4 months', '-1 day')) AS INTEGER)
                            THEN date(NEW.requested_at, 'start of month', '+4 months', '-1 day') || ' ' || time(NEW.requested_at)
                        ELSE datetime(NEW.requested_at, '+3 months')
                    END)
                    OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND e.event_type = 'due_extended' AND strftime('%s', e.occurred_at) <= strftime('%s', CASE
                            WHEN CAST(strftime('%d', NEW.requested_at) AS INTEGER) > CAST(strftime('%d', date(NEW.requested_at, 'start of month', '+2 months', '-1 day')) AS INTEGER)
                                THEN date(NEW.requested_at, 'start of month', '+2 months', '-1 day') || ' ' || time(NEW.requested_at)
                            ELSE datetime(NEW.requested_at, '+1 month')
                        END))
                    OR (SELECT COUNT(*) FROM privacy_request_events e
                        WHERE e.privacy_request_id = NEW.id AND e.event_type = 'due_extended') <> 1))
                OR (OLD.status = 'received' AND NEW.status NOT IN ('received','in_progress','restricted','completed','rejected'))
                OR (OLD.status = 'in_progress' AND NEW.status NOT IN ('in_progress','restricted','completed','rejected'))
                OR (OLD.status = 'restricted' AND NEW.status NOT IN ('restricted','in_progress','completed','rejected'))
                OR (NEW.status IS NOT OLD.status AND NOT EXISTS (
                    SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND ((NEW.status = 'restricted' AND e.event_type = 'restriction_placed')
                            OR (NEW.status = 'in_progress' AND e.event_type IN ('discovered','export_queued','restriction_released'))
                            OR (NEW.status = 'completed' AND e.event_type IN ('export_completed','rectification_decided','disposition_decided','completed'))
                            OR (NEW.status = 'rejected' AND e.event_type = 'rejected'))))
                OR (NEW.restriction_outcome IS NOT OLD.restriction_outcome AND NOT EXISTS (
                    SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND e.event_type IN ('restriction_placed','restriction_released')))
                OR (NEW.retention_outcome IS NOT OLD.retention_outcome AND NOT EXISTS (
                    SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND e.event_type = 'disposition_decided'))
                OR ((NEW.resolution_code IS NOT OLD.resolution_code OR NEW.resolution_evidence IS NOT OLD.resolution_evidence
                        OR NEW.resolution_evidence_sha256 IS NOT OLD.resolution_evidence_sha256)
                    AND NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND e.event_type IN ('export_completed','rectification_decided','disposition_decided','completed','rejected')))
                OR ((NEW.artifact_disk IS NOT OLD.artifact_disk OR NEW.artifact_path IS NOT OLD.artifact_path
                        OR NEW.artifact_sha256 IS NOT OLD.artifact_sha256)
                    AND NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                        AND e.event_type = 'export_completed'))
                OR (NEW.status IN ('completed','rejected') AND (NEW.completed_at IS NULL OR NEW.resolution_code IS NULL
                    OR NEW.resolution_evidence IS NULL OR length(NEW.resolution_evidence_sha256) <> 64
                    OR NEW.resolution_evidence_sha256 GLOB '*[^0-9a-f]*'))
                OR (NEW.status = 'completed' AND (
                    (NEW.request_type IN ('access','portability') AND (NEW.artifact_disk IS NULL OR NEW.artifact_path IS NULL
                        OR length(NEW.artifact_sha256) <> 64 OR NEW.artifact_sha256 GLOB '*[^0-9a-f]*'
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'export_completed')))
                    OR (NEW.request_type = 'rectification' AND NOT EXISTS (SELECT 1 FROM privacy_request_events e
                        WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'rectification_decided'))
                    OR (NEW.request_type = 'disposition' AND (NEW.retention_outcome IS NULL OR NOT EXISTS (
                        SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'disposition_decided')))
                    OR (NEW.request_type IN ('restriction','objection') AND (NEW.restriction_outcome IS NULL OR NOT EXISTS (
                        SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'completed')))
                ))
            BEGIN SELECT RAISE(ABORT, 'invalid privacy request mutation'); END;
            CREATE TRIGGER privacy_request_delete_guard BEFORE DELETE ON privacy_requests
            BEGIN SELECT RAISE(ABORT, 'privacy requests are append-preserved evidence'); END;

            CREATE TRIGGER clinical_export_privacy_insert_guard BEFORE INSERT ON clinical_exports
            WHEN NOT ((NEW.privacy_policy_release_id IS NULL AND NEW.privacy_request_id IS NULL AND NEW.purpose_code IS NULL
                    AND NEW.recipient_code IS NULL AND NEW.privacy_record_class IS NULL
                    AND NEW.privacy_transfer_code IS NULL AND NEW.privacy_policy_snapshot_sha256 IS NULL)
                OR (NEW.privacy_policy_release_id IS NOT NULL AND NEW.purpose_code IS NOT NULL
                    AND NEW.recipient_code IS NOT NULL AND NEW.privacy_record_class IS NOT NULL
                    AND length(NEW.privacy_policy_snapshot_sha256) = 64))
                OR (EXISTS (SELECT 1 FROM privacy_policy_releases p WHERE p.study_id = NEW.study_id
                        AND p.status = 'approved' AND p.effective_at <= NEW.requested_at)
                    AND NEW.privacy_policy_release_id IS NULL)
                OR (NEW.privacy_policy_release_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM privacy_policy_releases p
                    WHERE p.id = NEW.privacy_policy_release_id AND p.tenant_id = NEW.tenant_id AND p.study_id = NEW.study_id
                        AND p.status = 'approved' AND p.effective_at <= NEW.requested_at
                        AND p.definition_sha256 = NEW.privacy_policy_snapshot_sha256
                        AND EXISTS (SELECT 1 FROM privacy_policy_processing_rules pr
                            WHERE pr.privacy_policy_release_id = p.id AND pr.purpose_code = NEW.purpose_code
                                AND EXISTS (SELECT 1 FROM json_each(pr.record_classes) rc WHERE rc.value = NEW.privacy_record_class)
                                AND EXISTS (SELECT 1 FROM json_each(pr.recipients) rr WHERE rr.value = NEW.recipient_code)
                                AND (NEW.privacy_transfer_code IS NULL OR EXISTS (
                                    SELECT 1 FROM json_each(pr.transfers) tr WHERE tr.value = NEW.privacy_transfer_code)))))
                OR (NEW.privacy_request_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM privacy_requests r
                    WHERE r.id = NEW.privacy_request_id AND r.study_id = NEW.study_id AND r.subject_id IS NEW.subject_id
                        AND r.privacy_policy_release_id = NEW.privacy_policy_release_id AND r.purpose_code = NEW.purpose_code
                        AND r.privacy_record_class = NEW.privacy_record_class AND r.scope_type = 'subject'
                        AND r.request_type IN ('access','portability') AND NEW.export_type = 'privacy_rights_export'))
                OR ((NEW.export_type = 'privacy_rights_export') <> (NEW.privacy_request_id IS NOT NULL))
                OR (NEW.privacy_request_id IS NULL AND (
                    (NEW.subject_id IS NOT NULL AND EXISTS (SELECT 1 FROM subject_processing_restrictions r
                        WHERE r.subject_id = NEW.subject_id AND r.status = 'active'))
                    OR (NEW.subject_id IS NULL AND NEW.export_type = 'study_export' AND EXISTS (
                        SELECT 1 FROM subject_processing_restrictions r WHERE r.study_id = NEW.study_id AND r.status = 'active'))))
            BEGIN SELECT RAISE(ABORT, 'invalid clinical export privacy binding'); END;
            CREATE TRIGGER clinical_export_privacy_update_guard BEFORE UPDATE ON clinical_exports
            WHEN NEW.privacy_policy_release_id IS NOT OLD.privacy_policy_release_id
                OR NEW.privacy_request_id IS NOT OLD.privacy_request_id OR NEW.purpose_code IS NOT OLD.purpose_code
                OR NEW.recipient_code IS NOT OLD.recipient_code
                OR NEW.privacy_record_class IS NOT OLD.privacy_record_class
                OR NEW.privacy_transfer_code IS NOT OLD.privacy_transfer_code
                OR NEW.privacy_policy_snapshot_sha256 IS NOT OLD.privacy_policy_snapshot_sha256
            BEGIN SELECT RAISE(ABORT, 'clinical export privacy binding is immutable'); END;

            CREATE TRIGGER privacy_request_event_insert_guard BEFORE INSERT ON privacy_request_events
            WHEN NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.privacy_request_id
                    AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id)
                OR NEW.sequence <> COALESCE((SELECT MAX(sequence) + 1 FROM privacy_request_events WHERE privacy_request_id = NEW.privacy_request_id), 1)
                OR NEW.previous_hash IS NOT (SELECT event_hash FROM privacy_request_events WHERE privacy_request_id = NEW.privacy_request_id ORDER BY sequence DESC LIMIT 1)
                OR length(NEW.evidence_sha256) <> 64 OR NEW.evidence_sha256 GLOB '*[^0-9a-f]*'
                OR length(NEW.event_hash) <> 64 OR NEW.event_hash GLOB '*[^0-9a-f]*'
                OR (NEW.event_type IN ('export_queued','export_completed') AND NOT EXISTS (SELECT 1 FROM privacy_requests r
                    WHERE r.id = NEW.privacy_request_id AND r.request_type IN ('access','portability')))
                OR (NEW.event_type IN ('restriction_placed','restriction_released','completed') AND NOT EXISTS (
                    SELECT 1 FROM privacy_requests r WHERE r.id = NEW.privacy_request_id AND r.request_type IN ('restriction','objection')))
                OR (NEW.event_type = 'rectification_decided' AND NOT EXISTS (SELECT 1 FROM privacy_requests r
                    WHERE r.id = NEW.privacy_request_id AND r.request_type = 'rectification'))
                OR (NEW.event_type = 'disposition_decided' AND NOT EXISTS (SELECT 1 FROM privacy_requests r
                    WHERE r.id = NEW.privacy_request_id AND r.request_type = 'disposition'))
                OR (NEW.event_type = 'due_extended' AND EXISTS (SELECT 1 FROM privacy_request_events e
                    WHERE e.privacy_request_id = NEW.privacy_request_id AND e.event_type = 'due_extended'))
            BEGIN SELECT RAISE(ABORT, 'invalid privacy request event scope or hash chain'); END;
            CREATE TRIGGER privacy_request_event_update_guard BEFORE UPDATE ON privacy_request_events
            BEGIN SELECT RAISE(ABORT, 'privacy lifecycle events are append-only'); END;
            CREATE TRIGGER privacy_request_event_delete_guard BEFORE DELETE ON privacy_request_events
            BEGIN SELECT RAISE(ABORT, 'privacy lifecycle events are append-only'); END;

            CREATE TRIGGER privacy_restriction_insert_guard BEFORE INSERT ON subject_processing_restrictions
            WHEN NEW.status <> 'active' OR NEW.released_at IS NOT NULL OR NEW.released_by_request_id IS NOT NULL
                OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.placed_by_request_id
                    AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.subject_id = NEW.subject_id
                    AND r.scope_type = 'subject' AND r.request_type IN ('restriction','objection'))
                OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.placed_by_request_id
                    AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.placed_by_request_id)
                    AND e.event_type = 'restriction_placed')
            BEGIN SELECT RAISE(ABORT, 'invalid subject processing restriction scope'); END;
            CREATE TRIGGER privacy_restriction_update_guard BEFORE UPDATE ON subject_processing_restrictions
            WHEN OLD.status = 'released' OR NEW.status <> 'released' OR NEW.released_at IS NULL OR NEW.released_by_request_id IS NULL
                OR NEW.uuid IS NOT OLD.uuid OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id
                OR NEW.subject_id IS NOT OLD.subject_id OR NEW.placed_by_request_id IS NOT OLD.placed_by_request_id
                OR NEW.reason_code IS NOT OLD.reason_code OR NEW.evidence_sha256 IS NOT OLD.evidence_sha256 OR NEW.placed_at IS NOT OLD.placed_at
                OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.released_by_request_id
                    AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.subject_id = NEW.subject_id
                    AND r.scope_type = 'subject' AND r.request_type IN ('restriction','objection'))
                OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.released_by_request_id
                    AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.released_by_request_id)
                    AND e.event_type = 'restriction_released')
            BEGIN SELECT RAISE(ABORT, 'invalid processing restriction release'); END;
            CREATE TRIGGER privacy_restriction_delete_guard BEFORE DELETE ON subject_processing_restrictions
            BEGIN SELECT RAISE(ABORT, 'processing restriction evidence is immutable'); END;

            CREATE TRIGGER privacy_incident_insert_guard BEFORE INSERT ON personal_data_incidents
            WHEN NEW.detected_at > NEW.aware_at OR NEW.processor_notify_due_at < NEW.aware_at
                OR strftime('%s', NEW.controller_72h_due_at) <> strftime('%s', NEW.aware_at, '+72 hours')
                OR NEW.aware_at > datetime('now', '+5 minutes')
                OR NEW.status <> 'open'
                OR length(NEW.external_incident_id) NOT BETWEEN 1 AND 160 OR NEW.external_incident_id GLOB '*[^A-Za-z0-9._:-]*'
                OR (NEW.study_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM studies s WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id))
                OR NOT EXISTS (SELECT 1 FROM legal_holds h WHERE h.id = NEW.legal_hold_id
                    AND h.tenant_id = NEW.tenant_id AND h.study_id IS NEW.study_id AND h.status = 'active'
                    AND h.scope_type = 'personal_data_incident' AND h.scope_id = NEW.uuid)
                OR NEW.risk_to_rights IS NOT NULL OR NEW.triaged_at IS NOT NULL
                OR NEW.authority_notification_required IS NOT NULL OR NEW.data_subject_notification_required IS NOT NULL
                OR NEW.processor_notified_at IS NOT NULL OR NEW.authority_notified_at IS NOT NULL
                OR NEW.data_subjects_notified_at IS NOT NULL OR NEW.contained_at IS NOT NULL OR NEW.resolved_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'invalid personal-data incident scope or regulatory clocks'); END;
            CREATE TRIGGER privacy_incident_immutable_guard BEFORE UPDATE ON personal_data_incidents
            WHEN OLD.status IN ('resolved','false_positive') OR NEW.uuid IS NOT OLD.uuid OR NEW.tenant_id IS NOT OLD.tenant_id
                OR NEW.study_id IS NOT OLD.study_id OR NEW.legal_hold_id IS NOT OLD.legal_hold_id
                OR NEW.external_incident_id IS NOT OLD.external_incident_id OR NEW.category IS NOT OLD.category
                OR NEW.severity IS NOT OLD.severity OR NEW.affected_data_categories IS NOT OLD.affected_data_categories
                OR NEW.affected_subjects_count IS NOT OLD.affected_subjects_count OR NEW.affected_records_count IS NOT OLD.affected_records_count
                OR NEW.detected_at IS NOT OLD.detected_at OR NEW.aware_at IS NOT OLD.aware_at
                OR NEW.processor_notify_due_at IS NOT OLD.processor_notify_due_at OR NEW.controller_72h_due_at IS NOT OLD.controller_72h_due_at
                OR NEW.evidence_manifest IS NOT OLD.evidence_manifest OR NEW.evidence_sha256 IS NOT OLD.evidence_sha256
                OR (OLD.triaged_at IS NOT NULL AND (NEW.risk_to_rights IS NOT OLD.risk_to_rights
                    OR NEW.authority_notification_required IS NOT OLD.authority_notification_required
                    OR NEW.data_subject_notification_required IS NOT OLD.data_subject_notification_required
                    OR NEW.triage_decision_code IS NOT OLD.triage_decision_code
                    OR NEW.triage_evidence_sha256 IS NOT OLD.triage_evidence_sha256 OR NEW.triaged_at IS NOT OLD.triaged_at))
                OR ((NEW.triaged_at IS NULL) <> (NEW.risk_to_rights IS NULL))
                OR (NEW.triaged_at IS NOT NULL AND (NEW.authority_notification_required IS NULL
                    OR NEW.data_subject_notification_required IS NULL OR NEW.triage_decision_code IS NULL
                    OR length(NEW.triage_evidence_sha256) <> 64))
                OR (NEW.risk_to_rights = 'unlikely' AND (NEW.authority_notification_required = 1 OR NEW.data_subject_notification_required = 1))
                OR (NEW.risk_to_rights = 'likely' AND (NEW.authority_notification_required <> 1 OR NEW.data_subject_notification_required <> 0))
                OR (NEW.risk_to_rights = 'high' AND (NEW.authority_notification_required <> 1 OR NEW.data_subject_notification_required <> 1))
                OR NEW.triaged_at < NEW.aware_at OR NEW.triaged_at > datetime('now', '+5 minutes')
                OR NEW.contained_at < NEW.aware_at OR NEW.processor_notified_at < NEW.aware_at
                OR NEW.authority_notified_at < NEW.aware_at OR NEW.data_subjects_notified_at < NEW.aware_at
                OR NEW.resolved_at < NEW.aware_at
                OR NEW.contained_at > datetime('now', '+5 minutes') OR NEW.processor_notified_at > datetime('now', '+5 minutes')
                OR NEW.authority_notified_at > datetime('now', '+5 minutes') OR NEW.data_subjects_notified_at > datetime('now', '+5 minutes')
                OR NEW.resolved_at > datetime('now', '+5 minutes')
                OR (NEW.status IN ('resolved','false_positive') AND (NEW.triaged_at IS NULL OR NEW.contained_at IS NULL
                    OR NEW.processor_notified_at IS NULL
                    OR (NEW.authority_notification_required = 1 AND NEW.authority_notified_at IS NULL)
                    OR (NEW.data_subject_notification_required = 1 AND NEW.data_subjects_notified_at IS NULL)))
                OR (NEW.authority_notified_at > NEW.controller_72h_due_at
                    AND (NEW.notification_delay_reason_code IS NULL OR length(NEW.notification_delay_evidence_sha256) <> 64))
                OR (OLD.status = 'open' AND NEW.status NOT IN ('open','triage'))
                OR (OLD.status = 'triage' AND NEW.status NOT IN ('triage','contained','monitoring'))
                OR (OLD.status IN ('contained','monitoring') AND NEW.status NOT IN ('contained','monitoring','resolved','false_positive'))
                OR (NEW.status IS NOT OLD.status AND NOT EXISTS (
                    SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                        AND ((NEW.status = 'triage' AND e.event_type = 'triage')
                            OR (NEW.status = 'contained' AND e.event_type = 'contained')
                            OR (NEW.status = 'monitoring' AND e.event_type = 'monitoring')
                            OR (NEW.status IN ('resolved','false_positive') AND e.event_type = NEW.status))))
                OR (NEW.processor_notified_at IS NOT OLD.processor_notified_at AND NOT EXISTS (
                    SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                        AND e.event_type = 'processor_notified'))
                OR (NEW.authority_notified_at IS NOT OLD.authority_notified_at AND NOT EXISTS (
                    SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                        AND NEW.triaged_at IS NOT NULL AND NEW.authority_notification_required = 1
                        AND ((NEW.authority_notified_at <= NEW.controller_72h_due_at AND e.event_type = 'authority_notified'
                                AND NEW.notification_delay_reason_code IS NULL AND NEW.notification_delay_evidence_sha256 IS NULL)
                            OR (NEW.authority_notified_at > NEW.controller_72h_due_at AND e.event_type = 'authority_notified_late'
                                AND NEW.notification_delay_reason_code IS NOT NULL
                                AND length(NEW.notification_delay_evidence_sha256) = 64))))
                OR (NEW.data_subjects_notified_at IS NOT OLD.data_subjects_notified_at AND NOT EXISTS (
                    SELECT 1 FROM personal_data_incident_events e WHERE e.personal_data_incident_id = NEW.id
                        AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                        AND e.event_type IN ('data_subjects_notified','subject_notification_duty_satisfied') AND NEW.triaged_at IS NOT NULL
                        AND NEW.data_subject_notification_required = 1))
                OR NEW.status NOT IN ('open','triage','contained','monitoring','resolved','false_positive')
            BEGIN SELECT RAISE(ABORT, 'immutable personal-data incident fields changed'); END;
            CREATE TRIGGER privacy_incident_delete_guard BEFORE DELETE ON personal_data_incidents
            BEGIN SELECT RAISE(ABORT, 'personal-data incident evidence is immutable'); END;

            CREATE TRIGGER privacy_incident_event_insert_guard BEFORE INSERT ON personal_data_incident_events
            WHEN NOT EXISTS (SELECT 1 FROM personal_data_incidents i WHERE i.id = NEW.personal_data_incident_id
                    AND i.tenant_id = NEW.tenant_id AND i.study_id IS NEW.study_id)
                OR NEW.sequence <> COALESCE((SELECT MAX(sequence) + 1 FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.personal_data_incident_id), 1)
                OR NEW.previous_hash IS NOT (SELECT event_hash FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.personal_data_incident_id ORDER BY sequence DESC LIMIT 1)
                OR length(NEW.evidence_sha256) <> 64 OR NEW.evidence_sha256 GLOB '*[^0-9a-f]*'
                OR length(NEW.event_hash) <> 64 OR NEW.event_hash GLOB '*[^0-9a-f]*'
                OR NEW.occurred_at < (SELECT aware_at FROM personal_data_incidents i WHERE i.id = NEW.personal_data_incident_id)
                OR NEW.occurred_at > datetime('now', '+5 minutes')
            BEGIN SELECT RAISE(ABORT, 'invalid privacy incident event scope or hash chain'); END;
            CREATE TRIGGER privacy_incident_event_update_guard BEFORE UPDATE ON personal_data_incident_events
            BEGIN SELECT RAISE(ABORT, 'privacy lifecycle events are append-only'); END;
            CREATE TRIGGER privacy_incident_event_delete_guard BEFORE DELETE ON personal_data_incident_events
            BEGIN SELECT RAISE(ABORT, 'privacy lifecycle events are append-only'); END;

            CREATE TRIGGER privacy_adapter_nonce_update_guard BEFORE UPDATE ON privacy_adapter_nonces
            BEGIN SELECT RAISE(ABORT, 'privacy evidence is append-only'); END;
            CREATE TRIGGER privacy_adapter_nonce_delete_guard BEFORE DELETE ON privacy_adapter_nonces
            BEGIN SELECT RAISE(ABORT, 'privacy evidence is append-only'); END;
            CREATE TRIGGER privacy_host_outbox_delete_guard BEFORE DELETE ON privacy_host_outbox
            BEGIN SELECT RAISE(ABORT, 'privacy evidence is append-only'); END;
            CREATE TRIGGER privacy_host_outbox_insert_guard BEFORE INSERT ON privacy_host_outbox
            WHEN NOT (
                    (NEW.privacy_request_id IS NOT NULL AND NEW.personal_data_incident_id IS NULL
                        AND NEW.privacy_request_event_id IS NOT NULL AND NEW.personal_data_incident_event_id IS NULL
                        AND EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.id = NEW.privacy_request_event_id
                            AND e.privacy_request_id = NEW.privacy_request_id AND e.event_hash = NEW.source_event_hash))
                    OR (NEW.privacy_request_id IS NULL AND NEW.personal_data_incident_id IS NOT NULL
                        AND NEW.privacy_request_event_id IS NULL AND NEW.personal_data_incident_event_id IS NOT NULL
                        AND EXISTS (SELECT 1 FROM personal_data_incident_events e WHERE e.id = NEW.personal_data_incident_event_id
                            AND e.personal_data_incident_id = NEW.personal_data_incident_id AND e.event_hash = NEW.source_event_hash))
                ) OR length(NEW.source_event_hash) <> 64 OR NEW.source_event_hash GLOB '*[^0-9a-f]*'
                OR NEW.status <> 'pending' OR NEW.attempts <> 0 OR NEW.max_attempts NOT BETWEEN 1 AND 20
                OR NEW.claimed_at IS NOT NULL OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL
                OR NEW.ack_nonce IS NOT NULL OR NEW.ack_body_sha256 IS NOT NULL OR NEW.ack_signature_sha256 IS NOT NULL
                OR NEW.ack_receipt IS NOT NULL OR NEW.acknowledged_at IS NOT NULL OR NEW.dead_lettered_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'privacy outbox event scope mismatch'); END;
            CREATE TRIGGER privacy_host_outbox_source_update_guard BEFORE UPDATE ON privacy_host_outbox
            WHEN NEW.privacy_request_id IS NOT OLD.privacy_request_id
                OR NEW.privacy_request_event_id IS NOT OLD.privacy_request_event_id
                OR NEW.personal_data_incident_id IS NOT OLD.personal_data_incident_id
                OR NEW.personal_data_incident_event_id IS NOT OLD.personal_data_incident_event_id
                OR NEW.source_event_hash IS NOT OLD.source_event_hash OR NEW.idempotency_key IS NOT OLD.idempotency_key
                OR NEW.payload IS NOT OLD.payload OR NEW.payload_sha256 IS NOT OLD.payload_sha256
                OR OLD.status IN ('acknowledged','dead_letter')
                OR NEW.status NOT IN ('pending','claimed','acknowledged','dead_letter')
                OR NEW.max_attempts NOT BETWEEN 1 AND 20 OR NEW.attempts < OLD.attempts OR NEW.attempts > NEW.max_attempts
                OR (OLD.status = 'pending' AND NEW.status <> 'claimed')
                OR (OLD.status = 'claimed' AND NEW.status NOT IN ('claimed','pending','acknowledged','dead_letter'))
                OR (NEW.status = 'claimed' AND (NEW.attempts < 1 OR NEW.claimed_at IS NULL
                    OR NEW.lease_expires_at IS NULL OR length(NEW.claim_token_sha256) <> 64))
                OR (NEW.status = 'acknowledged' AND (NEW.ack_nonce IS NULL OR length(NEW.ack_body_sha256) <> 64
                    OR length(NEW.ack_signature_sha256) <> 64 OR NEW.ack_receipt IS NULL OR NEW.acknowledged_at IS NULL
                    OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL OR NEW.dead_lettered_at IS NOT NULL))
                OR (NEW.status = 'dead_letter' AND (NEW.dead_lettered_at IS NULL OR NEW.lease_expires_at IS NOT NULL
                    OR NEW.claim_token_sha256 IS NOT NULL OR NEW.acknowledged_at IS NOT NULL))
                OR (NEW.status <> 'acknowledged' AND (NEW.ack_nonce IS NOT NULL OR NEW.ack_body_sha256 IS NOT NULL
                    OR NEW.ack_signature_sha256 IS NOT NULL OR NEW.ack_receipt IS NOT NULL OR NEW.acknowledged_at IS NOT NULL))
            BEGIN SELECT RAISE(ABORT, 'privacy outbox source is immutable'); END;
            CREATE TRIGGER safety_events_no_direct_delete BEFORE DELETE ON safety_events
            BEGIN SELECT RAISE(ABORT, 'regulated safety evidence cannot be directly erased'); END;

            CREATE TRIGGER restricted_subject_visit_capture BEFORE INSERT ON subject_visits
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_crf_insert BEFORE INSERT ON crf_form_instances
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r
                JOIN subject_visits v ON v.subject_id = r.subject_id WHERE v.id = NEW.subject_visit_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_crf_update BEFORE UPDATE ON crf_form_instances
            WHEN (NEW.data IS NOT OLD.data OR NEW.revision IS NOT OLD.revision) AND EXISTS (
                SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                WHERE v.id IN (NEW.subject_visit_id, OLD.subject_visit_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_group_insert BEFORE INSERT ON crf_repeating_group_rows
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id = NEW.crf_form_instance_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_group_update BEFORE UPDATE ON crf_repeating_group_rows
            WHEN (NEW.data IS NOT OLD.data OR NEW.revision IS NOT OLD.revision OR NEW.status IS NOT OLD.status)
                AND EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                    JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id IN (NEW.crf_form_instance_id, OLD.crf_form_instance_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_eligibility_insert BEFORE INSERT ON eligibility_assessments
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_eligibility_update BEFORE UPDATE ON eligibility_assessments
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_randomization_insert BEFORE INSERT ON regulated_rtms_randomizations
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_randomization_update BEFORE UPDATE ON regulated_rtms_randomizations
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_imp_insert BEFORE INSERT ON regulated_imp_accountability
            WHEN NEW.subject_id IS NOT NULL AND EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_imp_update BEFORE UPDATE ON regulated_imp_accountability
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_insert BEFORE INSERT ON regulated_specimens
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_update BEFORE UPDATE ON regulated_specimens
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_result_insert BEFORE INSERT ON regulated_performance_results
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id = NEW.specimen_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_result_update BEFORE UPDATE ON regulated_performance_results
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, OLD.specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_result_source_insert BEFORE INSERT ON regulated_ivdr_result_sources
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id = NEW.specimen_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_result_source_update BEFORE UPDATE ON regulated_ivdr_result_sources
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, OLD.specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_device_event_insert BEFORE INSERT ON regulated_device_unit_events
            WHEN NEW.subject_id IS NOT NULL AND EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_device_event_update BEFORE UPDATE ON regulated_device_unit_events
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_device_accountability_insert BEFORE INSERT ON regulated_device_accountability
            WHEN NEW.subject_id IS NOT NULL AND EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_device_accountability_update BEFORE UPDATE ON regulated_device_accountability
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_chain_insert BEFORE INSERT ON regulated_specimen_chain
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id = NEW.specimen_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_chain_update BEFORE UPDATE ON regulated_specimen_chain
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, OLD.specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_volume_insert BEFORE INSERT ON regulated_specimen_volume_events
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, NEW.related_specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_specimen_volume_update BEFORE UPDATE ON regulated_specimen_volume_events
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, NEW.related_specimen_id, OLD.specimen_id, OLD.related_specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_run_insert BEFORE INSERT ON regulated_lab_runs
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id = NEW.specimen_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_run_update BEFORE UPDATE ON regulated_lab_runs
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id IN (NEW.specimen_id, OLD.specimen_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_qc_result_insert BEFORE INSERT ON regulated_lab_qc_results
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                JOIN regulated_lab_runs l ON l.specimen_id = s.id WHERE l.id = NEW.lab_run_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_qc_result_update BEFORE UPDATE ON regulated_lab_qc_results
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                JOIN regulated_lab_runs l ON l.specimen_id = s.id WHERE l.id IN (NEW.lab_run_id, OLD.lab_run_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_qc_decision_insert BEFORE INSERT ON regulated_lab_qc_decisions
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                JOIN regulated_lab_runs l ON l.specimen_id = s.id WHERE l.id = NEW.lab_run_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_lab_qc_decision_update BEFORE UPDATE ON regulated_lab_qc_decisions
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                JOIN regulated_lab_runs l ON l.specimen_id = s.id WHERE l.id IN (NEW.lab_run_id, OLD.lab_run_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_analysis_population_insert BEFORE INSERT ON regulated_ivdr_analysis_population
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN regulated_specimens s ON s.subject_id = r.subject_id
                WHERE s.id = NEW.specimen_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; new clinical capture is blocked'); END;
            CREATE TRIGGER restricted_subject_participant_epro_insert BEFORE INSERT ON participant_evidence_envelopes
            WHEN NEW.evidence_type = 'epro' AND EXISTS (SELECT 1 FROM subject_processing_restrictions r
                WHERE r.subject_id = NEW.subject_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; ePRO capture is blocked'); END;
            CREATE TRIGGER restricted_subject_participant_epro_update BEFORE UPDATE ON participant_evidence_envelopes
            WHEN NEW.evidence_type = 'epro' AND EXISTS (SELECT 1 FROM subject_processing_restrictions r
                WHERE r.subject_id IN (NEW.subject_id, OLD.subject_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; ePRO processing is blocked'); END;
            CREATE TRIGGER restricted_subject_query_insert BEFORE INSERT ON data_queries
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id = NEW.crf_form_instance_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; query processing is blocked'); END;
            CREATE TRIGGER restricted_subject_query_update BEFORE UPDATE ON data_queries
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id IN (NEW.crf_form_instance_id, OLD.crf_form_instance_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; query processing is blocked'); END;
            CREATE TRIGGER restricted_subject_review_insert BEFORE INSERT ON data_review_marks
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id = NEW.crf_form_instance_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; review processing is blocked'); END;
            CREATE TRIGGER restricted_subject_review_update BEFORE UPDATE ON data_review_marks
            WHEN EXISTS (SELECT 1 FROM subject_processing_restrictions r JOIN subject_visits v ON v.subject_id = r.subject_id
                JOIN crf_form_instances i ON i.subject_visit_id = v.id WHERE i.id IN (NEW.crf_form_instance_id, OLD.crf_form_instance_id) AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; review processing is blocked'); END;
            CREATE TRIGGER restricted_subject_coding_insert BEFORE INSERT ON medical_coding_assignments
            WHEN NEW.source_type = 'protocol_deviation' AND EXISTS (SELECT 1 FROM protocol_deviations d JOIN subject_processing_restrictions r
                    ON r.subject_id = d.subject_id WHERE d.id = NEW.source_id AND r.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; coding processing is blocked'); END;
            CREATE TRIGGER restricted_subject_coding_update BEFORE UPDATE ON medical_coding_assignments
            WHEN (NEW.source_type = 'protocol_deviation' AND EXISTS (SELECT 1 FROM protocol_deviations d JOIN subject_processing_restrictions r
                    ON r.subject_id = d.subject_id WHERE d.id = NEW.source_id AND r.status = 'active'))
                OR (OLD.source_type = 'protocol_deviation' AND EXISTS (SELECT 1 FROM protocol_deviations d JOIN subject_processing_restrictions r
                    ON r.subject_id = d.subject_id WHERE d.id = OLD.source_id AND r.status = 'active'))
            BEGIN SELECT RAISE(ABORT, 'subject processing is restricted; coding processing is blocked'); END;
            SQL);
    }

    public function down(): void
    {
        $this->removeIntegrityControls();

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS clinical_export_privacy_request_index');
            DB::statement('DROP INDEX IF EXISTS clinical_export_privacy_request_unique');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN privacy_policy_snapshot_sha256');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN privacy_transfer_code');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN privacy_record_class');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN recipient_code');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN purpose_code');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN privacy_request_id');
            DB::statement('ALTER TABLE clinical_exports DROP COLUMN privacy_policy_release_id');
        } else {
            Schema::table('clinical_exports', function (Blueprint $table): void {
                $table->dropIndex('clinical_export_privacy_request_index');
                $table->dropUnique('clinical_export_privacy_request_unique');
                $table->dropConstrainedForeignId('privacy_request_id');
                $table->dropConstrainedForeignId('privacy_policy_release_id');
                $table->dropColumn(['purpose_code', 'recipient_code', 'privacy_record_class', 'privacy_transfer_code', 'privacy_policy_snapshot_sha256']);
            });
        }

        Schema::dropIfExists('privacy_adapter_nonces');
        Schema::dropIfExists('privacy_host_outbox');
        Schema::dropIfExists('personal_data_incident_events');
        Schema::dropIfExists('personal_data_incidents');
        Schema::dropIfExists('subject_processing_restrictions');
        Schema::dropIfExists('privacy_request_events');
        Schema::dropIfExists('privacy_requests');
        Schema::dropIfExists('privacy_policy_processing_rules');
        Schema::dropIfExists('privacy_policy_releases');

    }

    private function removeIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE clinical_exports DROP CONSTRAINT IF EXISTS clinical_export_privacy_binding_check;
                DROP FUNCTION IF EXISTS clinic_privacy_policy_rule_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_policy_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_request_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_event_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_restriction_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_incident_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_append_only() CASCADE;
                DROP FUNCTION IF EXISTS clinic_restricted_subject_capture_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_clinical_export_privacy_guard() CASCADE;
                DROP FUNCTION IF EXISTS clinic_privacy_outbox_scope_guard() CASCADE;
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS privacy_policy_insert_guard;
            DROP TRIGGER IF EXISTS privacy_policy_update_guard;
            DROP TRIGGER IF EXISTS privacy_policy_delete_guard;
            DROP TRIGGER IF EXISTS privacy_policy_rule_insert_guard;
            DROP TRIGGER IF EXISTS privacy_policy_rule_update_guard;
            DROP TRIGGER IF EXISTS privacy_policy_rule_delete_guard;
            DROP TRIGGER IF EXISTS privacy_request_insert_guard;
            DROP TRIGGER IF EXISTS privacy_request_terminal_guard;
            DROP TRIGGER IF EXISTS privacy_request_delete_guard;
            DROP TRIGGER IF EXISTS privacy_request_event_insert_guard;
            DROP TRIGGER IF EXISTS privacy_request_event_update_guard;
            DROP TRIGGER IF EXISTS privacy_request_event_delete_guard;
            DROP TRIGGER IF EXISTS privacy_restriction_insert_guard;
            DROP TRIGGER IF EXISTS privacy_restriction_update_guard;
            DROP TRIGGER IF EXISTS privacy_restriction_delete_guard;
            DROP TRIGGER IF EXISTS privacy_incident_insert_guard;
            DROP TRIGGER IF EXISTS privacy_incident_immutable_guard;
            DROP TRIGGER IF EXISTS privacy_incident_delete_guard;
            DROP TRIGGER IF EXISTS privacy_incident_event_insert_guard;
            DROP TRIGGER IF EXISTS privacy_incident_event_update_guard;
            DROP TRIGGER IF EXISTS privacy_incident_event_delete_guard;
            DROP TRIGGER IF EXISTS privacy_adapter_nonce_update_guard;
            DROP TRIGGER IF EXISTS privacy_adapter_nonce_delete_guard;
            DROP TRIGGER IF EXISTS privacy_host_outbox_delete_guard;
            DROP TRIGGER IF EXISTS privacy_host_outbox_insert_guard;
            DROP TRIGGER IF EXISTS privacy_host_outbox_source_update_guard;
            DROP TRIGGER IF EXISTS safety_events_no_direct_delete;
            DROP TRIGGER IF EXISTS restricted_subject_visit_capture;
            DROP TRIGGER IF EXISTS restricted_subject_crf_insert;
            DROP TRIGGER IF EXISTS restricted_subject_crf_update;
            DROP TRIGGER IF EXISTS restricted_subject_group_insert;
            DROP TRIGGER IF EXISTS restricted_subject_group_update;
            DROP TRIGGER IF EXISTS restricted_subject_eligibility_insert;
            DROP TRIGGER IF EXISTS restricted_subject_eligibility_update;
            DROP TRIGGER IF EXISTS restricted_subject_randomization_insert;
            DROP TRIGGER IF EXISTS restricted_subject_randomization_update;
            DROP TRIGGER IF EXISTS restricted_subject_imp_insert;
            DROP TRIGGER IF EXISTS restricted_subject_imp_update;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_insert;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_update;
            DROP TRIGGER IF EXISTS restricted_subject_result_insert;
            DROP TRIGGER IF EXISTS restricted_subject_result_update;
            DROP TRIGGER IF EXISTS restricted_subject_result_source_insert;
            DROP TRIGGER IF EXISTS restricted_subject_result_source_update;
            DROP TRIGGER IF EXISTS restricted_subject_device_event_insert;
            DROP TRIGGER IF EXISTS restricted_subject_device_event_update;
            DROP TRIGGER IF EXISTS restricted_subject_device_accountability_insert;
            DROP TRIGGER IF EXISTS restricted_subject_device_accountability_update;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_chain_insert;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_chain_update;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_volume_insert;
            DROP TRIGGER IF EXISTS restricted_subject_specimen_volume_update;
            DROP TRIGGER IF EXISTS restricted_subject_lab_run_insert;
            DROP TRIGGER IF EXISTS restricted_subject_lab_run_update;
            DROP TRIGGER IF EXISTS restricted_subject_lab_qc_result_insert;
            DROP TRIGGER IF EXISTS restricted_subject_lab_qc_result_update;
            DROP TRIGGER IF EXISTS restricted_subject_lab_qc_decision_insert;
            DROP TRIGGER IF EXISTS restricted_subject_lab_qc_decision_update;
            DROP TRIGGER IF EXISTS restricted_subject_analysis_population_insert;
            DROP TRIGGER IF EXISTS restricted_subject_participant_epro_insert;
            DROP TRIGGER IF EXISTS restricted_subject_participant_epro_update;
            DROP TRIGGER IF EXISTS restricted_subject_query_insert;
            DROP TRIGGER IF EXISTS restricted_subject_query_update;
            DROP TRIGGER IF EXISTS restricted_subject_review_insert;
            DROP TRIGGER IF EXISTS restricted_subject_review_update;
            DROP TRIGGER IF EXISTS restricted_subject_coding_insert;
            DROP TRIGGER IF EXISTS restricted_subject_coding_update;
            DROP TRIGGER IF EXISTS clinical_export_privacy_insert_guard;
            DROP TRIGGER IF EXISTS clinical_export_privacy_update_guard;
            SQL);
    }
};
