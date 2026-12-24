<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('privacy_action_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('privacy_request_id')->constrained()->restrictOnDelete();
            $table->string('external_action_id', 160);
            $table->string('action', 80);
            $table->string('action_sha256', 64);
            $table->string('state', 20)->default('processing');
            $table->foreignId('result_privacy_request_event_id')->nullable()
                ->constrained('privacy_request_events')->restrictOnDelete();
            $table->string('result_request_status', 30)->nullable();
            $table->json('result_payload')->nullable();
            $table->string('result_sha256', 64)->nullable();
            $table->timestamp('completed_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['privacy_request_id', 'external_action_id'], 'privacy_action_receipt_request_external_unique');
            $table->index(['state', 'created_at'], 'privacy_action_receipt_state_index');
        });

        Schema::create('privacy_incident_action_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('personal_data_incident_id')->constrained()->restrictOnDelete();
            $table->string('external_action_id', 160);
            $table->string('action', 80);
            $table->string('action_sha256', 64);
            $table->string('state', 20)->default('processing');
            $table->foreignId('result_personal_data_incident_event_id')->nullable()
                ->constrained('personal_data_incident_events')->restrictOnDelete();
            $table->string('result_incident_status', 30)->nullable();
            $table->json('result_payload')->nullable();
            $table->string('result_sha256', 64)->nullable();
            $table->timestamp('completed_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['personal_data_incident_id', 'external_action_id'], 'privacy_incident_action_external_unique');
            $table->index(['state', 'created_at'], 'privacy_incident_action_state_index');
        });

        Schema::create('privacy_disposition_plans', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('privacy_request_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('state', 20)->default('assembling');
            $table->unsignedInteger('expected_item_count');
            $table->string('discovery_manifest_sha256', 64);
            $table->string('decision_evidence_sha256', 64);
            $table->json('snapshot')->nullable();
            $table->string('policy_snapshot_sha256', 64)->nullable();
            $table->string('snapshot_sha256', 64)->nullable();
            $table->string('verification_sha256', 64)->nullable();
            $table->timestamp('finalized_at', 6)->nullable();
            $table->timestamps();
            $table->foreign(['study_id', 'tenant_id'], 'privacy_disposition_plan_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
        });

        Schema::create('privacy_disposition_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('privacy_disposition_plan_id')->constrained()->restrictOnDelete();
            $table->string('record_class', 100);
            $table->json('discovered_groups');
            $table->unsignedBigInteger('record_count');
            $table->string('decision', 20);
            $table->string('basis_code', 120);
            $table->foreignId('record_retention_policy_id')->nullable()
                ->constrained()->restrictOnDelete();
            $table->json('policy_snapshot')->nullable();
            $table->json('legal_hold_uuids');
            $table->timestamp('expires_at', 6)->nullable();
            $table->string('evidence_sha256', 64);
            $table->string('item_sha256', 64);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['privacy_disposition_plan_id', 'record_class'], 'privacy_disposition_plan_record_class_unique');
        });

        $this->addDeliveryColumns();
        $this->installIntegrityControls();
    }

    private function addDeliveryColumns(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Avoid SQLite's table-rebuild path: 000210 has cross-table guards
            // that must remain valid throughout this additive migration.
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_ready_disk VARCHAR(120) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_ready_path VARCHAR(1000) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_ready_sha256 VARCHAR(64) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_ready_evidence_sha256 VARCHAR(64) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_recipient_code VARCHAR(120) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_ready_at DATETIME NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_failed_at DATETIME NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN artifact_failure_evidence_sha256 VARCHAR(64) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN delivered_at DATETIME NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN delivery_recipient_code VARCHAR(120) NULL');
            DB::statement('ALTER TABLE privacy_requests ADD COLUMN delivery_evidence_sha256 VARCHAR(64) NULL');

            return;
        }

        Schema::table('privacy_requests', function (Blueprint $table): void {
            $table->string('artifact_ready_disk', 120)->nullable();
            $table->string('artifact_ready_path', 1000)->nullable();
            $table->string('artifact_ready_sha256', 64)->nullable();
            $table->string('artifact_ready_evidence_sha256', 64)->nullable();
            $table->string('artifact_recipient_code', 120)->nullable();
            $table->timestamp('artifact_ready_at', 6)->nullable();
            $table->timestamp('artifact_failed_at', 6)->nullable();
            $table->string('artifact_failure_evidence_sha256', 64)->nullable();
            $table->timestamp('delivered_at', 6)->nullable();
            $table->string('delivery_recipient_code', 120)->nullable();
            $table->string('delivery_evidence_sha256', 64)->nullable();
        });
    }

    private function installIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE privacy_action_receipts ADD CONSTRAINT privacy_action_receipt_state_check
                    CHECK (state IN ('processing','completed'));
                ALTER TABLE privacy_action_receipts ADD CONSTRAINT privacy_action_receipt_external_id_check
                    CHECK (external_action_id ~ '^[A-Za-z0-9._:-]{1,160}$');
                ALTER TABLE privacy_action_receipts ADD CONSTRAINT privacy_action_receipt_action_check
                    CHECK (action ~ '^[a-z0-9_]{2,80}$');
                ALTER TABLE privacy_action_receipts ADD CONSTRAINT privacy_action_receipt_hash_check
                    CHECK (action_sha256 ~ '^[0-9a-f]{64}$' AND (result_sha256 IS NULL OR result_sha256 ~ '^[0-9a-f]{64}$'));

                ALTER TABLE privacy_incident_action_receipts ADD CONSTRAINT privacy_incident_action_state_check
                    CHECK (state IN ('processing','completed'));
                ALTER TABLE privacy_incident_action_receipts ADD CONSTRAINT privacy_incident_action_external_id_check
                    CHECK (external_action_id ~ '^[A-Za-z0-9._:-]{1,160}$');
                ALTER TABLE privacy_incident_action_receipts ADD CONSTRAINT privacy_incident_action_action_check
                    CHECK (action ~ '^[a-z0-9_]{2,80}$');
                ALTER TABLE privacy_incident_action_receipts ADD CONSTRAINT privacy_incident_action_hash_check
                    CHECK (action_sha256 ~ '^[0-9a-f]{64}$' AND (result_sha256 IS NULL OR result_sha256 ~ '^[0-9a-f]{64}$'));

                ALTER TABLE privacy_disposition_plans ADD CONSTRAINT privacy_disposition_plan_state_check
                    CHECK (state IN ('assembling','finalized') AND expected_item_count > 0);
                ALTER TABLE privacy_disposition_plans ADD CONSTRAINT privacy_disposition_plan_hash_check
                    CHECK (discovery_manifest_sha256 ~ '^[0-9a-f]{64}$'
                        AND decision_evidence_sha256 ~ '^[0-9a-f]{64}$'
                        AND (policy_snapshot_sha256 IS NULL OR policy_snapshot_sha256 ~ '^[0-9a-f]{64}$')
                        AND (snapshot_sha256 IS NULL OR snapshot_sha256 ~ '^[0-9a-f]{64}$')
                        AND (verification_sha256 IS NULL OR verification_sha256 ~ '^[0-9a-f]{64}$'));
                ALTER TABLE privacy_disposition_items ADD CONSTRAINT privacy_disposition_item_decision_check
                    CHECK (decision IN ('retain','delete','anonymize','block'));
                ALTER TABLE privacy_disposition_items ADD CONSTRAINT privacy_disposition_item_hash_check
                    CHECK (evidence_sha256 ~ '^[0-9a-f]{64}$' AND item_sha256 ~ '^[0-9a-f]{64}$');

                CREATE OR REPLACE FUNCTION clinic_privacy_action_receipt_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'privacy action receipts are append-preserved'; END IF;
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.state <> 'processing' OR NEW.result_privacy_request_event_id IS NOT NULL
                            OR NEW.result_request_status IS NOT NULL OR NEW.result_payload IS NOT NULL
                            OR NEW.result_sha256 IS NOT NULL OR NEW.completed_at IS NOT NULL THEN
                            RAISE EXCEPTION 'privacy action receipt must start processing without a result';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF OLD.state = 'completed' THEN RAISE EXCEPTION 'completed privacy action receipt is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.privacy_request_id IS DISTINCT FROM OLD.privacy_request_id
                        OR NEW.external_action_id IS DISTINCT FROM OLD.external_action_id OR NEW.action IS DISTINCT FROM OLD.action
                        OR NEW.action_sha256 IS DISTINCT FROM OLD.action_sha256 OR NEW.state <> 'completed'
                        OR NEW.result_privacy_request_event_id IS NULL OR NEW.result_request_status IS NULL
                        OR NEW.result_payload IS NULL OR NEW.result_sha256 IS NULL OR NEW.completed_at IS NULL
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e
                            WHERE e.id = NEW.result_privacy_request_event_id AND e.privacy_request_id = NEW.privacy_request_id)
                        OR NOT EXISTS (SELECT 1 FROM privacy_requests r
                            WHERE r.id = NEW.privacy_request_id AND r.status = NEW.result_request_status) THEN
                        RAISE EXCEPTION 'invalid privacy action receipt completion';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_action_receipt_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_action_receipts
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_action_receipt_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_incident_action_receipt_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'privacy incident action receipts are append-preserved'; END IF;
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.state <> 'processing' OR NEW.result_personal_data_incident_event_id IS NOT NULL
                            OR NEW.result_incident_status IS NOT NULL OR NEW.result_payload IS NOT NULL
                            OR NEW.result_sha256 IS NOT NULL OR NEW.completed_at IS NOT NULL THEN
                            RAISE EXCEPTION 'incident action receipt must start processing without a result';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF OLD.state = 'completed' THEN RAISE EXCEPTION 'completed incident action receipt is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.personal_data_incident_id IS DISTINCT FROM OLD.personal_data_incident_id
                        OR NEW.external_action_id IS DISTINCT FROM OLD.external_action_id OR NEW.action IS DISTINCT FROM OLD.action
                        OR NEW.action_sha256 IS DISTINCT FROM OLD.action_sha256 OR NEW.state <> 'completed'
                        OR NEW.result_personal_data_incident_event_id IS NULL OR NEW.result_incident_status IS NULL
                        OR NEW.result_payload IS NULL OR NEW.result_sha256 IS NULL OR NEW.completed_at IS NULL
                        OR NOT EXISTS (SELECT 1 FROM personal_data_incident_events e
                            WHERE e.id = NEW.result_personal_data_incident_event_id
                              AND e.personal_data_incident_id = NEW.personal_data_incident_id)
                        OR NOT EXISTS (SELECT 1 FROM personal_data_incidents i
                            WHERE i.id = NEW.personal_data_incident_id AND i.status = NEW.result_incident_status) THEN
                        RAISE EXCEPTION 'invalid incident action receipt completion';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_incident_action_receipt_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_incident_action_receipts
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_incident_action_receipt_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_disposition_plan_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'privacy disposition plans are append-preserved'; END IF;
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.state <> 'assembling' OR NEW.snapshot IS NOT NULL OR NEW.policy_snapshot_sha256 IS NOT NULL
                            OR NEW.snapshot_sha256 IS NOT NULL OR NEW.verification_sha256 IS NOT NULL OR NEW.finalized_at IS NOT NULL
                            OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.privacy_request_id
                                AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.request_type = 'disposition') THEN
                            RAISE EXCEPTION 'invalid assembling privacy disposition plan';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF OLD.state = 'finalized' THEN RAISE EXCEPTION 'finalized privacy disposition plan is immutable'; END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.privacy_request_id IS DISTINCT FROM OLD.privacy_request_id
                        OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.study_id IS DISTINCT FROM OLD.study_id
                        OR NEW.expected_item_count IS DISTINCT FROM OLD.expected_item_count
                        OR NEW.discovery_manifest_sha256 IS DISTINCT FROM OLD.discovery_manifest_sha256
                        OR NEW.decision_evidence_sha256 IS DISTINCT FROM OLD.decision_evidence_sha256
                        OR NEW.state <> 'finalized' OR NEW.snapshot IS NULL OR NEW.policy_snapshot_sha256 IS NULL
                        OR NEW.snapshot_sha256 IS NULL OR NEW.verification_sha256 IS NULL OR NEW.finalized_at IS NULL
                        OR (SELECT COUNT(*) FROM privacy_disposition_items i
                            WHERE i.privacy_disposition_plan_id = NEW.id) <> NEW.expected_item_count THEN
                        RAISE EXCEPTION 'invalid privacy disposition plan finalization';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_disposition_plan_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_disposition_plans
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_disposition_plan_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_disposition_item_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'privacy disposition items are append-only'; END IF;
                    IF NOT EXISTS (SELECT 1 FROM privacy_disposition_plans p
                        WHERE p.id = NEW.privacy_disposition_plan_id AND p.state = 'assembling')
                        OR jsonb_typeof(NEW.discovered_groups::jsonb) <> 'array'
                        OR jsonb_array_length(NEW.discovered_groups::jsonb) = 0
                        OR jsonb_typeof(NEW.legal_hold_uuids::jsonb) <> 'array'
                        OR (NEW.decision IN ('retain','delete','anonymize') AND NEW.record_retention_policy_id IS NULL)
                        OR (NEW.decision = 'block' AND NEW.basis_code = '') THEN
                        RAISE EXCEPTION 'invalid privacy disposition item';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_disposition_item_guard BEFORE INSERT OR UPDATE OR DELETE ON privacy_disposition_items
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_disposition_item_guard();

                CREATE OR REPLACE FUNCTION clinic_privacy_delivery_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' AND (
                        NEW.artifact_ready_disk IS NOT NULL OR NEW.artifact_ready_path IS NOT NULL
                        OR NEW.artifact_ready_sha256 IS NOT NULL OR NEW.artifact_ready_evidence_sha256 IS NOT NULL
                        OR NEW.artifact_recipient_code IS NOT NULL OR NEW.artifact_ready_at IS NOT NULL
                        OR NEW.artifact_failed_at IS NOT NULL OR NEW.artifact_failure_evidence_sha256 IS NOT NULL
                        OR NEW.delivered_at IS NOT NULL OR NEW.delivery_recipient_code IS NOT NULL
                        OR NEW.delivery_evidence_sha256 IS NOT NULL
                    ) THEN RAISE EXCEPTION 'privacy delivery state must start empty'; END IF;
                    IF TG_OP = 'UPDATE' THEN
                        IF (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_disk IS NULL)
                            OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_path IS NULL)
                            OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_sha256 IS NULL)
                            OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_evidence_sha256 IS NULL)
                            OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_recipient_code IS NULL)
                            OR (NEW.delivered_at IS NULL) <> (NEW.delivery_recipient_code IS NULL)
                            OR (NEW.delivered_at IS NULL) <> (NEW.delivery_evidence_sha256 IS NULL) THEN
                            RAISE EXCEPTION 'partial privacy delivery state is forbidden';
                        END IF;
                        IF OLD.artifact_ready_at IS NULL AND NEW.artifact_ready_at IS NOT NULL AND (
                            NEW.request_type NOT IN ('access','portability') OR NEW.status <> 'in_progress'
                            OR NEW.artifact_ready_sha256 !~ '^[0-9a-f]{64}$'
                            OR NEW.artifact_ready_evidence_sha256 !~ '^[0-9a-f]{64}$'
                            OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'artifact_ready')
                        ) THEN RAISE EXCEPTION 'artifact readiness requires a matching controlled event'; END IF;
                        IF OLD.artifact_ready_at IS NOT NULL AND (
                            NEW.artifact_ready_disk IS DISTINCT FROM OLD.artifact_ready_disk
                            OR NEW.artifact_ready_path IS DISTINCT FROM OLD.artifact_ready_path
                            OR NEW.artifact_ready_sha256 IS DISTINCT FROM OLD.artifact_ready_sha256
                            OR NEW.artifact_ready_evidence_sha256 IS DISTINCT FROM OLD.artifact_ready_evidence_sha256
                            OR NEW.artifact_recipient_code IS DISTINCT FROM OLD.artifact_recipient_code
                            OR NEW.artifact_ready_at IS DISTINCT FROM OLD.artifact_ready_at
                        ) THEN RAISE EXCEPTION 'artifact readiness evidence is immutable'; END IF;
                        IF NEW.artifact_failed_at IS DISTINCT FROM OLD.artifact_failed_at AND (
                            NEW.artifact_failure_evidence_sha256 !~ '^[0-9a-f]{64}$'
                            OR NEW.status <> 'in_progress'
                            OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'export_failed')
                        ) THEN RAISE EXCEPTION 'export failure requires a matching controlled event'; END IF;
                        IF OLD.delivered_at IS NULL AND NEW.delivered_at IS NOT NULL AND (
                            NEW.status <> 'completed' OR NEW.artifact_ready_at IS NULL
                            OR NEW.delivery_recipient_code <> NEW.artifact_recipient_code
                            OR NEW.delivery_evidence_sha256 !~ '^[0-9a-f]{64}$'
                            OR NEW.artifact_disk IS DISTINCT FROM NEW.artifact_ready_disk
                            OR NEW.artifact_path IS DISTINCT FROM NEW.artifact_ready_path
                            OR NEW.artifact_sha256 IS DISTINCT FROM NEW.artifact_ready_sha256
                            OR NEW.resolution_code <> 'access_export_delivered'
                            OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                                AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                                AND e.event_type = 'export_completed')
                        ) THEN RAISE EXCEPTION 'delivery acknowledgement is incomplete or unbound'; END IF;
                        IF OLD.delivered_at IS NOT NULL AND (
                            NEW.delivered_at IS DISTINCT FROM OLD.delivered_at
                            OR NEW.delivery_recipient_code IS DISTINCT FROM OLD.delivery_recipient_code
                            OR NEW.delivery_evidence_sha256 IS DISTINCT FROM OLD.delivery_evidence_sha256
                        ) THEN RAISE EXCEPTION 'delivery acknowledgement is immutable'; END IF;
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER privacy_delivery_guard BEFORE INSERT OR UPDATE ON privacy_requests
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_delivery_guard();
            SQL);

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER privacy_action_receipt_insert_guard BEFORE INSERT ON privacy_action_receipts
                WHEN NEW.state <> 'processing' OR NEW.result_privacy_request_event_id IS NOT NULL
                    OR NEW.result_request_status IS NOT NULL OR NEW.result_payload IS NOT NULL
                    OR NEW.result_sha256 IS NOT NULL OR NEW.completed_at IS NOT NULL
                    OR length(NEW.external_action_id) < 1 OR length(NEW.external_action_id) > 160
                    OR NEW.external_action_id GLOB '*[^A-Za-z0-9._:-]*'
                    OR length(NEW.action_sha256) <> 64
                BEGIN SELECT RAISE(ABORT, 'invalid initial privacy action receipt'); END;
                CREATE TRIGGER privacy_action_receipt_update_guard BEFORE UPDATE ON privacy_action_receipts
                WHEN OLD.state = 'completed' OR NEW.uuid IS NOT OLD.uuid
                    OR NEW.privacy_request_id IS NOT OLD.privacy_request_id
                    OR NEW.external_action_id IS NOT OLD.external_action_id OR NEW.action IS NOT OLD.action
                    OR NEW.action_sha256 IS NOT OLD.action_sha256 OR NEW.state <> 'completed'
                    OR NEW.result_privacy_request_event_id IS NULL OR NEW.result_request_status IS NULL
                    OR NEW.result_payload IS NULL OR length(NEW.result_sha256) <> 64 OR NEW.completed_at IS NULL
                    OR NOT EXISTS (SELECT 1 FROM privacy_request_events e
                        WHERE e.id = NEW.result_privacy_request_event_id AND e.privacy_request_id = NEW.privacy_request_id)
                    OR NOT EXISTS (SELECT 1 FROM privacy_requests r
                        WHERE r.id = NEW.privacy_request_id AND r.status = NEW.result_request_status)
                BEGIN SELECT RAISE(ABORT, 'invalid privacy action receipt completion'); END;
                CREATE TRIGGER privacy_action_receipt_delete_guard BEFORE DELETE ON privacy_action_receipts
                BEGIN SELECT RAISE(ABORT, 'privacy action receipts are append-preserved'); END;

                CREATE TRIGGER privacy_incident_action_receipt_insert_guard BEFORE INSERT ON privacy_incident_action_receipts
                WHEN NEW.state <> 'processing' OR NEW.result_personal_data_incident_event_id IS NOT NULL
                    OR NEW.result_incident_status IS NOT NULL OR NEW.result_payload IS NOT NULL
                    OR NEW.result_sha256 IS NOT NULL OR NEW.completed_at IS NOT NULL
                    OR length(NEW.external_action_id) < 1 OR length(NEW.external_action_id) > 160
                    OR NEW.external_action_id GLOB '*[^A-Za-z0-9._:-]*'
                    OR length(NEW.action_sha256) <> 64
                BEGIN SELECT RAISE(ABORT, 'invalid initial incident action receipt'); END;
                CREATE TRIGGER privacy_incident_action_receipt_update_guard BEFORE UPDATE ON privacy_incident_action_receipts
                WHEN OLD.state = 'completed' OR NEW.uuid IS NOT OLD.uuid
                    OR NEW.personal_data_incident_id IS NOT OLD.personal_data_incident_id
                    OR NEW.external_action_id IS NOT OLD.external_action_id OR NEW.action IS NOT OLD.action
                    OR NEW.action_sha256 IS NOT OLD.action_sha256 OR NEW.state <> 'completed'
                    OR NEW.result_personal_data_incident_event_id IS NULL OR NEW.result_incident_status IS NULL
                    OR NEW.result_payload IS NULL OR length(NEW.result_sha256) <> 64 OR NEW.completed_at IS NULL
                    OR NOT EXISTS (SELECT 1 FROM personal_data_incident_events e
                        WHERE e.id = NEW.result_personal_data_incident_event_id
                          AND e.personal_data_incident_id = NEW.personal_data_incident_id)
                    OR NOT EXISTS (SELECT 1 FROM personal_data_incidents i
                        WHERE i.id = NEW.personal_data_incident_id AND i.status = NEW.result_incident_status)
                BEGIN SELECT RAISE(ABORT, 'invalid incident action receipt completion'); END;
                CREATE TRIGGER privacy_incident_action_receipt_delete_guard BEFORE DELETE ON privacy_incident_action_receipts
                BEGIN SELECT RAISE(ABORT, 'incident action receipts are append-preserved'); END;

                CREATE TRIGGER privacy_disposition_plan_insert_guard BEFORE INSERT ON privacy_disposition_plans
                WHEN NEW.state <> 'assembling' OR NEW.expected_item_count < 1
                    OR length(NEW.discovery_manifest_sha256) <> 64 OR length(NEW.decision_evidence_sha256) <> 64
                    OR NEW.snapshot IS NOT NULL OR NEW.policy_snapshot_sha256 IS NOT NULL
                    OR NEW.snapshot_sha256 IS NOT NULL OR NEW.verification_sha256 IS NOT NULL OR NEW.finalized_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM privacy_requests r WHERE r.id = NEW.privacy_request_id
                        AND r.tenant_id = NEW.tenant_id AND r.study_id = NEW.study_id AND r.request_type = 'disposition')
                BEGIN SELECT RAISE(ABORT, 'invalid assembling privacy disposition plan'); END;
                CREATE TRIGGER privacy_disposition_plan_update_guard BEFORE UPDATE ON privacy_disposition_plans
                WHEN OLD.state = 'finalized' OR NEW.uuid IS NOT OLD.uuid
                    OR NEW.privacy_request_id IS NOT OLD.privacy_request_id
                    OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id
                    OR NEW.expected_item_count IS NOT OLD.expected_item_count
                    OR NEW.discovery_manifest_sha256 IS NOT OLD.discovery_manifest_sha256
                    OR NEW.decision_evidence_sha256 IS NOT OLD.decision_evidence_sha256
                    OR NEW.state <> 'finalized' OR NEW.snapshot IS NULL
                    OR length(NEW.policy_snapshot_sha256) <> 64 OR length(NEW.snapshot_sha256) <> 64
                    OR length(NEW.verification_sha256) <> 64 OR NEW.finalized_at IS NULL
                    OR (SELECT COUNT(*) FROM privacy_disposition_items i
                        WHERE i.privacy_disposition_plan_id = NEW.id) <> NEW.expected_item_count
                BEGIN SELECT RAISE(ABORT, 'invalid privacy disposition plan finalization'); END;
                CREATE TRIGGER privacy_disposition_plan_delete_guard BEFORE DELETE ON privacy_disposition_plans
                BEGIN SELECT RAISE(ABORT, 'privacy disposition plans are append-preserved'); END;

                CREATE TRIGGER privacy_disposition_item_insert_guard BEFORE INSERT ON privacy_disposition_items
                WHEN NEW.decision NOT IN ('retain','delete','anonymize','block')
                    OR length(NEW.evidence_sha256) <> 64 OR length(NEW.item_sha256) <> 64
                    OR json_valid(NEW.discovered_groups) = 0 OR json_array_length(NEW.discovered_groups) = 0
                    OR json_valid(NEW.legal_hold_uuids) = 0
                    OR NOT EXISTS (SELECT 1 FROM privacy_disposition_plans p
                        WHERE p.id = NEW.privacy_disposition_plan_id AND p.state = 'assembling')
                    OR (NEW.decision IN ('retain','delete','anonymize') AND NEW.record_retention_policy_id IS NULL)
                BEGIN SELECT RAISE(ABORT, 'invalid privacy disposition item'); END;
                CREATE TRIGGER privacy_disposition_item_update_guard BEFORE UPDATE ON privacy_disposition_items
                BEGIN SELECT RAISE(ABORT, 'privacy disposition items are append-only'); END;
                CREATE TRIGGER privacy_disposition_item_delete_guard BEFORE DELETE ON privacy_disposition_items
                BEGIN SELECT RAISE(ABORT, 'privacy disposition items are append-only'); END;

                CREATE TRIGGER privacy_delivery_insert_guard BEFORE INSERT ON privacy_requests
                WHEN NEW.artifact_ready_disk IS NOT NULL OR NEW.artifact_ready_path IS NOT NULL
                    OR NEW.artifact_ready_sha256 IS NOT NULL OR NEW.artifact_ready_evidence_sha256 IS NOT NULL
                    OR NEW.artifact_recipient_code IS NOT NULL OR NEW.artifact_ready_at IS NOT NULL
                    OR NEW.artifact_failed_at IS NOT NULL OR NEW.artifact_failure_evidence_sha256 IS NOT NULL
                    OR NEW.delivered_at IS NOT NULL OR NEW.delivery_recipient_code IS NOT NULL
                    OR NEW.delivery_evidence_sha256 IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'privacy delivery state must start empty'); END;
                CREATE TRIGGER privacy_delivery_update_guard BEFORE UPDATE ON privacy_requests
                WHEN (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_disk IS NULL)
                    OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_path IS NULL)
                    OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_sha256 IS NULL)
                    OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_ready_evidence_sha256 IS NULL)
                    OR (NEW.artifact_ready_at IS NULL) <> (NEW.artifact_recipient_code IS NULL)
                    OR (NEW.delivered_at IS NULL) <> (NEW.delivery_recipient_code IS NULL)
                    OR (NEW.delivered_at IS NULL) <> (NEW.delivery_evidence_sha256 IS NULL)
                    OR (OLD.artifact_ready_at IS NULL AND NEW.artifact_ready_at IS NOT NULL AND (
                        NEW.request_type NOT IN ('access','portability') OR NEW.status <> 'in_progress'
                        OR length(NEW.artifact_ready_sha256) <> 64 OR length(NEW.artifact_ready_evidence_sha256) <> 64
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'artifact_ready')
                    ))
                    OR (OLD.artifact_ready_at IS NOT NULL AND (
                        NEW.artifact_ready_disk IS NOT OLD.artifact_ready_disk
                        OR NEW.artifact_ready_path IS NOT OLD.artifact_ready_path
                        OR NEW.artifact_ready_sha256 IS NOT OLD.artifact_ready_sha256
                        OR NEW.artifact_ready_evidence_sha256 IS NOT OLD.artifact_ready_evidence_sha256
                        OR NEW.artifact_recipient_code IS NOT OLD.artifact_recipient_code
                        OR NEW.artifact_ready_at IS NOT OLD.artifact_ready_at
                    ))
                    OR (NEW.artifact_failed_at IS NOT OLD.artifact_failed_at AND (
                        length(NEW.artifact_failure_evidence_sha256) <> 64 OR NEW.status <> 'in_progress'
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'export_failed')
                    ))
                    OR (OLD.delivered_at IS NULL AND NEW.delivered_at IS NOT NULL AND (
                        NEW.status <> 'completed' OR NEW.artifact_ready_at IS NULL
                        OR NEW.delivery_recipient_code <> NEW.artifact_recipient_code
                        OR length(NEW.delivery_evidence_sha256) <> 64
                        OR NEW.artifact_disk IS NOT NEW.artifact_ready_disk
                        OR NEW.artifact_path IS NOT NEW.artifact_ready_path
                        OR NEW.artifact_sha256 IS NOT NEW.artifact_ready_sha256
                        OR NEW.resolution_code <> 'access_export_delivered'
                        OR NOT EXISTS (SELECT 1 FROM privacy_request_events e WHERE e.privacy_request_id = NEW.id
                            AND e.sequence = (SELECT MAX(sequence) FROM privacy_request_events WHERE privacy_request_id = NEW.id)
                            AND e.event_type = 'export_completed')
                    ))
                    OR (OLD.delivered_at IS NOT NULL AND (
                        NEW.delivered_at IS NOT OLD.delivered_at
                        OR NEW.delivery_recipient_code IS NOT OLD.delivery_recipient_code
                        OR NEW.delivery_evidence_sha256 IS NOT OLD.delivery_evidence_sha256
                    ))
                BEGIN SELECT RAISE(ABORT, 'invalid privacy delivery transition'); END;
            SQL);
        }
    }

    public function down(): void
    {
        $this->removeIntegrityControls();

        Schema::dropIfExists('privacy_disposition_items');
        Schema::dropIfExists('privacy_disposition_plans');
        Schema::dropIfExists('privacy_incident_action_receipts');
        Schema::dropIfExists('privacy_action_receipts');

        $columns = [
            'artifact_ready_disk', 'artifact_ready_path', 'artifact_ready_sha256',
            'artifact_ready_evidence_sha256', 'artifact_recipient_code', 'artifact_ready_at',
            'artifact_failed_at', 'artifact_failure_evidence_sha256', 'delivered_at',
            'delivery_recipient_code', 'delivery_evidence_sha256',
        ];
        if (DB::getDriverName() === 'sqlite') {
            foreach (array_reverse($columns) as $column) {
                DB::statement("ALTER TABLE privacy_requests DROP COLUMN {$column}");
            }

            return;
        }
        Schema::table('privacy_requests', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    private function removeIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS privacy_delivery_guard ON privacy_requests;
                DROP FUNCTION IF EXISTS clinic_privacy_delivery_guard();
                DROP TRIGGER IF EXISTS privacy_disposition_item_guard ON privacy_disposition_items;
                DROP FUNCTION IF EXISTS clinic_privacy_disposition_item_guard();
                DROP TRIGGER IF EXISTS privacy_disposition_plan_guard ON privacy_disposition_plans;
                DROP FUNCTION IF EXISTS clinic_privacy_disposition_plan_guard();
                DROP TRIGGER IF EXISTS privacy_incident_action_receipt_guard ON privacy_incident_action_receipts;
                DROP FUNCTION IF EXISTS clinic_privacy_incident_action_receipt_guard();
                DROP TRIGGER IF EXISTS privacy_action_receipt_guard ON privacy_action_receipts;
                DROP FUNCTION IF EXISTS clinic_privacy_action_receipt_guard();
            SQL);

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS privacy_delivery_insert_guard;
                DROP TRIGGER IF EXISTS privacy_delivery_update_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_item_insert_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_item_update_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_item_delete_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_plan_insert_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_plan_update_guard;
                DROP TRIGGER IF EXISTS privacy_disposition_plan_delete_guard;
                DROP TRIGGER IF EXISTS privacy_incident_action_receipt_insert_guard;
                DROP TRIGGER IF EXISTS privacy_incident_action_receipt_update_guard;
                DROP TRIGGER IF EXISTS privacy_incident_action_receipt_delete_guard;
                DROP TRIGGER IF EXISTS privacy_action_receipt_insert_guard;
                DROP TRIGGER IF EXISTS privacy_action_receipt_update_guard;
                DROP TRIGGER IF EXISTS privacy_action_receipt_delete_guard;
            SQL);
        }
    }
};
