<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_archive_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_closeout_snapshot_id')
                ->constrained('study_closeout_snapshots')->restrictOnDelete();
            $table->foreignId('record_retention_policy_id')
                ->constrained('record_retention_policies')->restrictOnDelete();
            $table->foreignId('clinical_export_id')
                ->constrained('clinical_exports')->restrictOnDelete();
            $table->foreignId('archive_checkpoint_id')
                ->constrained('archive_checkpoints')->restrictOnDelete();
            $table->unsignedInteger('lock_generation');
            $table->string('status', 20)->default('pending');
            $table->string('closeout_manifest_sha256', 64);
            $table->string('closeout_approval_sha256', 64);
            $table->string('export_artifact_sha256', 64);
            $table->string('export_manifest_sha256', 64);
            $table->string('provider_signature_sha256', 64);
            $table->json('evidence_manifest');
            $table->string('request_sha256', 64);
            $table->text('reason');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('authentication_method', 40)->nullable();
            $table->timestamp('authenticated_at')->nullable();
            $table->text('attestation')->nullable();
            $table->string('approval_sha256', 64)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'lock_generation'], 'study_archive_generation_unique');
            $table->index(['tenant_id', 'status', 'requested_at'], 'study_archive_worklist_idx');
        });

        // Laravel rebuilds SQLite tables for constrained ALTER operations. That
        // temporarily removes `studies` and invalidates the already installed
        // integrity triggers which reference it, so use SQLite's additive ALTER
        // support directly. Production PostgreSQL keeps real foreign keys.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE studies ADD COLUMN archived_at datetime NULL');
            DB::statement('ALTER TABLE studies ADD COLUMN archived_by integer NULL REFERENCES users(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE studies ADD COLUMN study_archive_request_id integer NULL REFERENCES study_archive_requests(id) ON DELETE RESTRICT');
        } else {
            Schema::table('studies', function (Blueprint $table): void {
                $table->timestamp('archived_at')->nullable()->after('closed_by');
                $table->foreignId('archived_by')->nullable()->after('archived_at')
                    ->constrained('users')->restrictOnDelete();
                $table->foreignId('study_archive_request_id')->nullable()->after('archived_by')
                    ->constrained('study_archive_requests')->restrictOnDelete();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->installPostgresIntegrity();
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->installSqliteIntegrity();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS enforce_study_archived_transition() CASCADE;
                DROP FUNCTION IF EXISTS enforce_study_archive_request() CASCADE;
                DROP FUNCTION IF EXISTS study_archive_actor_eligible(bigint, bigint) CASCADE;
                SQL);
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS studies_archive_transition_guard;
                DROP TRIGGER IF EXISTS study_archive_requests_no_delete;
                DROP TRIGGER IF EXISTS study_archive_requests_update_guard;
                DROP TRIGGER IF EXISTS study_archive_requests_insert_guard;
                SQL);
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE studies DROP COLUMN study_archive_request_id');
            DB::statement('ALTER TABLE studies DROP COLUMN archived_by');
            DB::statement('ALTER TABLE studies DROP COLUMN archived_at');
        } else {
            Schema::table('studies', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('study_archive_request_id');
                $table->dropConstrainedForeignId('archived_by');
                $table->dropColumn('archived_at');
            });
        }
        Schema::dropIfExists('study_archive_requests');
    }

    private function installPostgresIntegrity(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE study_archive_requests
                ADD CONSTRAINT study_archive_request_status_valid
                    CHECK (status IN ('pending', 'approved')),
                ADD CONSTRAINT study_archive_request_hashes_valid CHECK (
                    closeout_manifest_sha256 ~ '^[0-9a-f]{64}$' AND
                    closeout_approval_sha256 ~ '^[0-9a-f]{64}$' AND
                    export_artifact_sha256 ~ '^[0-9a-f]{64}$' AND
                    export_manifest_sha256 ~ '^[0-9a-f]{64}$' AND
                    provider_signature_sha256 ~ '^[0-9a-f]{64}$' AND
                    request_sha256 ~ '^[0-9a-f]{64}$' AND
                    (approval_sha256 IS NULL OR approval_sha256 ~ '^[0-9a-f]{64}$')
                ),
                ADD CONSTRAINT study_archive_request_approval_complete CHECK (
                    (
                        status = 'pending' AND approved_by IS NULL AND
                        authentication_method IS NULL AND authenticated_at IS NULL AND
                        attestation IS NULL AND approval_sha256 IS NULL AND approved_at IS NULL
                    ) OR (
                        status = 'approved' AND approved_by IS NOT NULL AND
                        NULLIF(BTRIM(authentication_method), '') IS NOT NULL AND
                        authenticated_at IS NOT NULL AND NULLIF(BTRIM(attestation), '') IS NOT NULL AND
                        authentication_method = 'password_reauthentication' AND
                        approval_sha256 IS NOT NULL AND approved_at IS NOT NULL AND
                        approved_at >= authenticated_at AND authenticated_at >= requested_at AND
                        approved_by <> requested_by
                    )
                );

            CREATE OR REPLACE FUNCTION study_archive_actor_eligible(
                requested_study_id bigint,
                requested_user_id bigint
            ) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1
                    FROM studies s
                    JOIN users u ON u.id = requested_user_id
                        AND u.tenant_id = s.tenant_id AND u.status = 'active'
                    JOIN study_memberships sm ON sm.study_id = s.id
                        AND sm.user_id = u.id AND sm.study_site_id IS NULL
                    WHERE s.id = requested_study_id
                      AND sm.is_active = TRUE
                      AND sm.role IN ('sponsor_admin', 'data_manager')
                      AND sm.training_confirmed_at IS NOT NULL
                      AND (sm.training_expires_at IS NULL OR sm.training_expires_at > CURRENT_TIMESTAMP)
                      AND (sm.access_review_due_at IS NULL OR sm.access_review_due_at > CURRENT_TIMESTAMP)
                      AND NOT EXISTS (
                          SELECT 1
                          FROM access_review_items ari
                          JOIN access_review_campaigns arc
                            ON arc.id = ari.access_review_campaign_id
                          WHERE ari.study_membership_id = sm.id
                            AND ari.decision = 'pending'
                            AND arc.status = 'open'
                            AND arc.due_at < CURRENT_TIMESTAMP
                      )
                );
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION enforce_study_archive_request()
            RETURNS trigger AS $$
            DECLARE study_row studies%ROWTYPE;
            DECLARE snapshot_row study_closeout_snapshots%ROWTYPE;
            DECLARE closeout_approval_row study_closeout_approvals%ROWTYPE;
            DECLARE policy_row record_retention_policies%ROWTYPE;
            DECLARE export_row clinical_exports%ROWTYPE;
            DECLARE checkpoint_row archive_checkpoints%ROWTYPE;
            DECLARE requester_tenant bigint;
            DECLARE approver_tenant bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'study archive requests are immutable evidence';
                END IF;

                IF TG_OP = 'INSERT' AND (
                    NEW.status <> 'pending' OR NEW.approved_by IS NOT NULL OR
                    NEW.authentication_method IS NOT NULL OR NEW.authenticated_at IS NOT NULL OR
                    NEW.attestation IS NOT NULL OR NEW.approval_sha256 IS NOT NULL OR NEW.approved_at IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'study archive request must start pending';
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status <> 'pending' OR NEW.status <> 'approved' THEN
                        RAISE EXCEPTION 'study archive request only permits pending to approved';
                    END IF;
                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR
                        NEW.study_id IS DISTINCT FROM OLD.study_id OR
                        NEW.study_closeout_snapshot_id IS DISTINCT FROM OLD.study_closeout_snapshot_id OR
                        NEW.record_retention_policy_id IS DISTINCT FROM OLD.record_retention_policy_id OR
                        NEW.clinical_export_id IS DISTINCT FROM OLD.clinical_export_id OR
                        NEW.archive_checkpoint_id IS DISTINCT FROM OLD.archive_checkpoint_id OR
                        NEW.lock_generation IS DISTINCT FROM OLD.lock_generation OR
                        NEW.closeout_manifest_sha256 IS DISTINCT FROM OLD.closeout_manifest_sha256 OR
                        NEW.closeout_approval_sha256 IS DISTINCT FROM OLD.closeout_approval_sha256 OR
                        NEW.export_artifact_sha256 IS DISTINCT FROM OLD.export_artifact_sha256 OR
                        NEW.export_manifest_sha256 IS DISTINCT FROM OLD.export_manifest_sha256 OR
                        NEW.provider_signature_sha256 IS DISTINCT FROM OLD.provider_signature_sha256 OR
                        NEW.evidence_manifest::jsonb IS DISTINCT FROM OLD.evidence_manifest::jsonb OR
                        NEW.request_sha256 IS DISTINCT FROM OLD.request_sha256 OR
                        NEW.reason IS DISTINCT FROM OLD.reason OR
                        NEW.requested_by IS DISTINCT FROM OLD.requested_by OR
                        NEW.requested_at IS DISTINCT FROM OLD.requested_at OR
                        NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                        RAISE EXCEPTION 'study archive request evidence is immutable';
                    END IF;
                END IF;

                SELECT * INTO study_row FROM studies WHERE id = NEW.study_id;
                SELECT * INTO snapshot_row FROM study_closeout_snapshots
                    WHERE id = NEW.study_closeout_snapshot_id;
                SELECT * INTO closeout_approval_row FROM study_closeout_approvals
                    WHERE study_closeout_snapshot_id = NEW.study_closeout_snapshot_id;
                SELECT * INTO policy_row FROM record_retention_policies
                    WHERE id = NEW.record_retention_policy_id;
                SELECT * INTO export_row FROM clinical_exports WHERE id = NEW.clinical_export_id;
                SELECT * INTO checkpoint_row FROM archive_checkpoints WHERE id = NEW.archive_checkpoint_id;
                SELECT tenant_id INTO requester_tenant FROM users WHERE id = NEW.requested_by;
                IF NEW.approved_by IS NOT NULL THEN
                    SELECT tenant_id INTO approver_tenant FROM users WHERE id = NEW.approved_by;
                END IF;

                IF study_row.id IS NULL OR study_row.status <> 'closed' OR
                    study_row.tenant_id <> NEW.tenant_id OR study_row.lock_generation <> NEW.lock_generation OR
                    snapshot_row.id IS NULL OR snapshot_row.study_id <> NEW.study_id OR
                    snapshot_row.lock_generation <> NEW.lock_generation OR
                    snapshot_row.manifest_sha256 <> NEW.closeout_manifest_sha256 OR
                    closeout_approval_row.id IS NULL OR closeout_approval_row.study_id <> NEW.study_id OR
                    closeout_approval_row.approval_sha256 <> NEW.closeout_approval_sha256 OR
                    closeout_approval_row.snapshot_sha256 <> snapshot_row.snapshot_sha256 OR
                    closeout_approval_row.manifest_sha256 <> snapshot_row.manifest_sha256 OR
                    policy_row.id IS NULL OR policy_row.tenant_id <> NEW.tenant_id OR
                    policy_row.study_id <> NEW.study_id OR policy_row.record_class <> 'clinical_data_archive' OR
                    policy_row.status <> 'approved' OR policy_row.approved_at IS NULL OR
                    policy_row.effective_from IS NULL OR policy_row.effective_from > CURRENT_TIMESTAMP OR
                    NOT policy_row.worm_required OR
                    export_row.id IS NULL OR export_row.tenant_id <> NEW.tenant_id OR
                    export_row.study_id <> NEW.study_id OR export_row.subject_id IS NOT NULL OR
                    export_row.export_type <> 'study_export' OR export_row.status <> 'completed' OR
                    export_row.completed_at IS NULL OR export_row.completed_at < study_row.closed_at OR
                    export_row.cutoff_audit_event_id IS NULL OR
                    NOT EXISTS (
                        SELECT 1 FROM audit_events ae
                        WHERE ae.study_id = NEW.study_id AND ae.event_type = 'study.closed'
                          AND ae.entity_type = 'App\Models\Study' AND ae.entity_id = NEW.study_id::text
                          AND ae.id <= export_row.cutoff_audit_event_id
                    ) OR export_row.artifact_sha256 <> NEW.export_artifact_sha256 OR
                    checkpoint_row.id IS NULL OR checkpoint_row.tenant_id <> NEW.tenant_id OR
                    checkpoint_row.study_id <> NEW.study_id OR checkpoint_row.clinical_export_id <> NEW.clinical_export_id OR
                    checkpoint_row.status <> 'worm_evidence_recorded' OR checkpoint_row.verified_at IS NULL OR
                    checkpoint_row.provider_verified_at IS NULL OR checkpoint_row.object_lock_mode <> 'COMPLIANCE' OR
                    checkpoint_row.retention_until IS NULL OR checkpoint_row.retention_until <= CURRENT_TIMESTAMP OR
                    checkpoint_row.created_by IS NULL OR checkpoint_row.verified_by IS NULL OR
                    checkpoint_row.created_by = checkpoint_row.verified_by OR
                    checkpoint_row.artifact_sha256 <> NEW.export_artifact_sha256 OR
                    checkpoint_row.manifest_sha256 <> NEW.export_manifest_sha256 OR
                    checkpoint_row.provider_signature_sha256 <> NEW.provider_signature_sha256 OR
                    requester_tenant IS DISTINCT FROM NEW.tenant_id OR
                    NOT study_archive_actor_eligible(NEW.study_id, NEW.requested_by) OR
                    (NEW.approved_by IS NOT NULL AND (
                        approver_tenant IS DISTINCT FROM NEW.tenant_id OR
                        NOT study_archive_actor_eligible(NEW.study_id, NEW.approved_by)
                    )) THEN
                    RAISE EXCEPTION 'study archive request evidence scope or lifecycle is invalid';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER study_archive_requests_integrity
                BEFORE INSERT OR UPDATE OR DELETE ON study_archive_requests
                FOR EACH ROW EXECUTE FUNCTION enforce_study_archive_request();

            CREATE OR REPLACE FUNCTION enforce_study_archived_transition()
            RETURNS trigger AS $$
            DECLARE archive_row study_archive_requests%ROWTYPE;
            BEGIN
                IF OLD.status = 'archived' AND (
                    NEW.status IS DISTINCT FROM OLD.status OR
                    NEW.archived_at IS DISTINCT FROM OLD.archived_at OR
                    NEW.archived_by IS DISTINCT FROM OLD.archived_by OR
                    NEW.study_archive_request_id IS DISTINCT FROM OLD.study_archive_request_id
                ) THEN
                    RAISE EXCEPTION 'archived study lifecycle evidence is immutable';
                END IF;

                IF NEW.status = 'archived' AND OLD.status <> 'archived' THEN
                    SELECT * INTO archive_row FROM study_archive_requests
                        WHERE id = NEW.study_archive_request_id;
                    IF OLD.status <> 'closed' OR archive_row.id IS NULL OR archive_row.status <> 'approved' OR
                        archive_row.study_id <> NEW.id OR archive_row.tenant_id <> NEW.tenant_id OR
                        archive_row.lock_generation <> NEW.lock_generation OR NEW.archived_at IS NULL OR
                        NEW.archived_by IS NULL OR archive_row.approved_by <> NEW.archived_by OR
                        archive_row.approved_at <> NEW.archived_at OR
                        NOT study_archive_actor_eligible(NEW.id, archive_row.requested_by) OR
                        NOT study_archive_actor_eligible(NEW.id, archive_row.approved_by) OR
                        NOT EXISTS (
                            SELECT 1
                            FROM study_closeout_snapshots cs
                            JOIN study_closeout_approvals ca
                              ON ca.study_closeout_snapshot_id = cs.id
                            JOIN record_retention_policies rp
                              ON rp.id = archive_row.record_retention_policy_id
                            JOIN clinical_exports ce ON ce.id = archive_row.clinical_export_id
                            JOIN archive_checkpoints ac ON ac.id = archive_row.archive_checkpoint_id
                            WHERE cs.id = archive_row.study_closeout_snapshot_id
                              AND cs.study_id = NEW.id AND cs.lock_generation = NEW.lock_generation
                              AND cs.manifest_sha256 = archive_row.closeout_manifest_sha256
                              AND ca.study_id = NEW.id
                              AND ca.approval_sha256 = archive_row.closeout_approval_sha256
                              AND ca.snapshot_sha256 = cs.snapshot_sha256
                              AND ca.manifest_sha256 = cs.manifest_sha256
                              AND rp.tenant_id = NEW.tenant_id AND rp.study_id = NEW.id
                              AND rp.record_class = 'clinical_data_archive'
                              AND rp.status = 'approved' AND rp.approved_at IS NOT NULL
                              AND rp.effective_from IS NOT NULL AND rp.effective_from <= CURRENT_TIMESTAMP
                              AND rp.worm_required
                              AND ce.tenant_id = NEW.tenant_id AND ce.study_id = NEW.id
                              AND ce.subject_id IS NULL AND ce.export_type = 'study_export'
                              AND ce.status = 'completed' AND ce.completed_at >= NEW.closed_at
                              AND ce.cutoff_audit_event_id IS NOT NULL
                              AND ce.artifact_sha256 = archive_row.export_artifact_sha256
                              AND EXISTS (
                                  SELECT 1 FROM audit_events ae
                                  WHERE ae.study_id = NEW.id AND ae.event_type = 'study.closed'
                                    AND ae.entity_type = 'App\Models\Study' AND ae.entity_id = NEW.id::text
                                    AND ae.id <= ce.cutoff_audit_event_id
                              )
                              AND ac.tenant_id = NEW.tenant_id AND ac.study_id = NEW.id
                              AND ac.clinical_export_id = ce.id
                              AND ac.status = 'worm_evidence_recorded'
                              AND ac.verified_at IS NOT NULL AND ac.provider_verified_at IS NOT NULL
                              AND ac.object_lock_mode = 'COMPLIANCE'
                              AND ac.retention_until > CURRENT_TIMESTAMP
                              AND ac.created_by IS NOT NULL AND ac.verified_by IS NOT NULL
                              AND ac.created_by <> ac.verified_by
                              AND ac.artifact_sha256 = archive_row.export_artifact_sha256
                              AND ac.manifest_sha256 = archive_row.export_manifest_sha256
                              AND ac.provider_signature_sha256 = archive_row.provider_signature_sha256
                        ) THEN
                        RAISE EXCEPTION 'closed study requires an approved current archive request';
                    END IF;
                ELSIF NEW.status <> 'archived' AND (
                    NEW.archived_at IS NOT NULL OR NEW.archived_by IS NOT NULL OR
                    NEW.study_archive_request_id IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'archive lifecycle fields require archived status';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER studies_archive_transition_guard
                BEFORE UPDATE OF status, archived_at, archived_by, study_archive_request_id ON studies
                FOR EACH ROW EXECUTE FUNCTION enforce_study_archived_transition();
            SQL);
    }

    private function installSqliteIntegrity(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER study_archive_requests_insert_guard
            BEFORE INSERT ON study_archive_requests
            FOR EACH ROW BEGIN
                SELECT CASE WHEN NEW.status <> 'pending' OR NEW.approved_by IS NOT NULL OR
                    NEW.authentication_method IS NOT NULL OR NEW.authenticated_at IS NOT NULL OR
                    NEW.attestation IS NOT NULL OR NEW.approval_sha256 IS NOT NULL OR NEW.approved_at IS NOT NULL
                    THEN RAISE(ABORT, 'study archive request must start pending') END;
                SELECT CASE WHEN NEW.request_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.request_sha256) <> 64 OR
                    NEW.closeout_manifest_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.closeout_manifest_sha256) <> 64 OR
                    NEW.closeout_approval_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.closeout_approval_sha256) <> 64 OR
                    NEW.export_artifact_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.export_artifact_sha256) <> 64 OR
                    NEW.export_manifest_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.export_manifest_sha256) <> 64 OR
                    NEW.provider_signature_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.provider_signature_sha256) <> 64
                    THEN RAISE(ABORT, 'study archive request hashes are invalid') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM studies s
                    JOIN study_closeout_snapshots cs ON cs.id = NEW.study_closeout_snapshot_id
                    JOIN study_closeout_approvals ca ON ca.study_closeout_snapshot_id = cs.id
                    JOIN record_retention_policies rp ON rp.id = NEW.record_retention_policy_id
                    JOIN clinical_exports ce ON ce.id = NEW.clinical_export_id
                    JOIN archive_checkpoints ac ON ac.id = NEW.archive_checkpoint_id
                    JOIN users maker ON maker.id = NEW.requested_by
                    JOIN study_memberships maker_membership
                      ON maker_membership.study_id = s.id AND maker_membership.user_id = maker.id
                     AND maker_membership.study_site_id IS NULL
                    WHERE s.id = NEW.study_id AND s.status = 'closed' AND s.tenant_id = NEW.tenant_id
                      AND s.lock_generation = NEW.lock_generation
                      AND cs.study_id = s.id AND cs.lock_generation = s.lock_generation
                      AND cs.manifest_sha256 = NEW.closeout_manifest_sha256
                      AND ca.study_id = s.id AND ca.approval_sha256 = NEW.closeout_approval_sha256
                      AND ca.snapshot_sha256 = cs.snapshot_sha256 AND ca.manifest_sha256 = cs.manifest_sha256
                      AND rp.tenant_id = s.tenant_id AND rp.study_id = s.id
                      AND rp.record_class = 'clinical_data_archive' AND rp.status = 'approved'
                      AND rp.approved_at IS NOT NULL AND rp.effective_from IS NOT NULL
                      AND rp.effective_from <= CURRENT_TIMESTAMP AND rp.worm_required = 1
                      AND ce.tenant_id = s.tenant_id AND ce.study_id = s.id AND ce.subject_id IS NULL
                      AND ce.export_type = 'study_export' AND ce.status = 'completed' AND ce.completed_at IS NOT NULL
                      AND ce.completed_at >= s.closed_at AND ce.cutoff_audit_event_id IS NOT NULL
                      AND EXISTS (
                          SELECT 1 FROM audit_events close_audit
                          WHERE close_audit.study_id = s.id AND close_audit.event_type = 'study.closed'
                            AND close_audit.entity_type = 'App\Models\Study'
                            AND close_audit.entity_id = CAST(s.id AS TEXT)
                            AND close_audit.id <= ce.cutoff_audit_event_id
                      )
                      AND ce.artifact_sha256 = NEW.export_artifact_sha256
                      AND ac.tenant_id = s.tenant_id AND ac.study_id = s.id AND ac.clinical_export_id = ce.id
                      AND ac.status = 'worm_evidence_recorded' AND ac.verified_at IS NOT NULL
                      AND ac.provider_verified_at IS NOT NULL AND ac.object_lock_mode = 'COMPLIANCE'
                      AND ac.retention_until IS NOT NULL AND ac.retention_until > CURRENT_TIMESTAMP
                      AND ac.created_by IS NOT NULL AND ac.verified_by IS NOT NULL
                      AND ac.created_by <> ac.verified_by
                      AND ac.artifact_sha256 = NEW.export_artifact_sha256
                      AND ac.manifest_sha256 = NEW.export_manifest_sha256
                      AND ac.provider_signature_sha256 = NEW.provider_signature_sha256
                      AND maker.tenant_id = s.tenant_id AND maker.status = 'active'
                      AND maker_membership.is_active = 1
                      AND maker_membership.role IN ('sponsor_admin', 'data_manager')
                      AND maker_membership.training_confirmed_at IS NOT NULL
                      AND (maker_membership.training_expires_at IS NULL
                           OR maker_membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (maker_membership.access_review_due_at IS NULL
                           OR maker_membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = maker_membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                ) THEN RAISE(ABORT, 'study archive request evidence scope or lifecycle is invalid') END;
            END;

            CREATE TRIGGER study_archive_requests_update_guard
            BEFORE UPDATE ON study_archive_requests
            FOR EACH ROW BEGIN
                SELECT CASE WHEN OLD.status <> 'pending' OR NEW.status <> 'approved'
                    THEN RAISE(ABORT, 'study archive request only permits pending to approved') END;
                SELECT CASE WHEN NEW.uuid IS NOT OLD.uuid OR NEW.tenant_id IS NOT OLD.tenant_id OR
                    NEW.study_id IS NOT OLD.study_id OR
                    NEW.study_closeout_snapshot_id IS NOT OLD.study_closeout_snapshot_id OR
                    NEW.record_retention_policy_id IS NOT OLD.record_retention_policy_id OR
                    NEW.clinical_export_id IS NOT OLD.clinical_export_id OR
                    NEW.archive_checkpoint_id IS NOT OLD.archive_checkpoint_id OR
                    NEW.lock_generation IS NOT OLD.lock_generation OR
                    NEW.closeout_manifest_sha256 IS NOT OLD.closeout_manifest_sha256 OR
                    NEW.closeout_approval_sha256 IS NOT OLD.closeout_approval_sha256 OR
                    NEW.export_artifact_sha256 IS NOT OLD.export_artifact_sha256 OR
                    NEW.export_manifest_sha256 IS NOT OLD.export_manifest_sha256 OR
                    NEW.provider_signature_sha256 IS NOT OLD.provider_signature_sha256 OR
                    NEW.evidence_manifest IS NOT OLD.evidence_manifest OR
                    NEW.request_sha256 IS NOT OLD.request_sha256 OR NEW.reason IS NOT OLD.reason OR
                    NEW.requested_by IS NOT OLD.requested_by OR NEW.requested_at IS NOT OLD.requested_at OR
                    NEW.created_at IS NOT OLD.created_at
                    THEN RAISE(ABORT, 'study archive request evidence is immutable') END;
                SELECT CASE WHEN NEW.approved_by IS NULL OR NEW.approved_by = NEW.requested_by OR
                    NEW.authentication_method IS NOT 'password_reauthentication' OR
                    NEW.authenticated_at IS NULL OR NEW.attestation IS NULL OR length(trim(NEW.attestation)) = 0 OR
                    NEW.approval_sha256 IS NULL OR NEW.approval_sha256 GLOB '*[^0-9a-f]*' OR
                    length(NEW.approval_sha256) <> 64 OR NEW.approved_at IS NULL OR
                    NEW.approved_at < NEW.authenticated_at OR NEW.authenticated_at < NEW.requested_at
                    THEN RAISE(ABORT, 'study archive approval is incomplete or not independent') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM studies s
                    JOIN study_closeout_snapshots cs ON cs.id = NEW.study_closeout_snapshot_id
                    JOIN study_closeout_approvals ca ON ca.study_closeout_snapshot_id = cs.id
                    JOIN record_retention_policies rp ON rp.id = NEW.record_retention_policy_id
                    JOIN clinical_exports ce ON ce.id = NEW.clinical_export_id
                    JOIN archive_checkpoints ac ON ac.id = NEW.archive_checkpoint_id
                    JOIN users maker ON maker.id = NEW.requested_by
                    JOIN study_memberships maker_membership
                      ON maker_membership.study_id = s.id AND maker_membership.user_id = maker.id
                     AND maker_membership.study_site_id IS NULL
                    JOIN users checker ON checker.id = NEW.approved_by
                    JOIN study_memberships checker_membership
                      ON checker_membership.study_id = s.id AND checker_membership.user_id = checker.id
                     AND checker_membership.study_site_id IS NULL
                    WHERE s.id = NEW.study_id AND s.status = 'closed'
                      AND s.tenant_id = NEW.tenant_id AND s.lock_generation = NEW.lock_generation
                      AND cs.study_id = s.id AND cs.lock_generation = s.lock_generation
                      AND cs.manifest_sha256 = NEW.closeout_manifest_sha256
                      AND ca.study_id = s.id AND ca.approval_sha256 = NEW.closeout_approval_sha256
                      AND ca.snapshot_sha256 = cs.snapshot_sha256 AND ca.manifest_sha256 = cs.manifest_sha256
                      AND rp.tenant_id = s.tenant_id AND rp.study_id = s.id
                      AND rp.record_class = 'clinical_data_archive' AND rp.status = 'approved'
                      AND rp.approved_at IS NOT NULL AND rp.effective_from IS NOT NULL
                      AND rp.effective_from <= CURRENT_TIMESTAMP AND rp.worm_required = 1
                      AND ce.tenant_id = s.tenant_id AND ce.study_id = s.id AND ce.subject_id IS NULL
                      AND ce.export_type = 'study_export' AND ce.status = 'completed'
                      AND ce.completed_at IS NOT NULL AND ce.completed_at >= s.closed_at
                      AND ce.cutoff_audit_event_id IS NOT NULL
                      AND ce.artifact_sha256 = NEW.export_artifact_sha256
                      AND EXISTS (
                          SELECT 1 FROM audit_events close_audit
                          WHERE close_audit.study_id = s.id AND close_audit.event_type = 'study.closed'
                            AND close_audit.entity_type = 'App\Models\Study'
                            AND close_audit.entity_id = CAST(s.id AS TEXT)
                            AND close_audit.id <= ce.cutoff_audit_event_id
                      )
                      AND ac.tenant_id = s.tenant_id AND ac.study_id = s.id
                      AND ac.clinical_export_id = ce.id AND ac.status = 'worm_evidence_recorded'
                      AND ac.verified_at IS NOT NULL AND ac.provider_verified_at IS NOT NULL
                      AND ac.object_lock_mode = 'COMPLIANCE' AND ac.retention_until IS NOT NULL
                      AND ac.retention_until > CURRENT_TIMESTAMP
                      AND ac.created_by IS NOT NULL AND ac.verified_by IS NOT NULL
                      AND ac.created_by <> ac.verified_by
                      AND ac.artifact_sha256 = NEW.export_artifact_sha256
                      AND ac.manifest_sha256 = NEW.export_manifest_sha256
                      AND ac.provider_signature_sha256 = NEW.provider_signature_sha256
                      AND maker.tenant_id = s.tenant_id AND maker.status = 'active'
                      AND checker.tenant_id = s.tenant_id AND checker.status = 'active'
                      AND maker_membership.is_active = 1
                      AND maker_membership.role IN ('sponsor_admin', 'data_manager')
                      AND maker_membership.training_confirmed_at IS NOT NULL
                      AND (maker_membership.training_expires_at IS NULL
                           OR maker_membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (maker_membership.access_review_due_at IS NULL
                           OR maker_membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND checker_membership.is_active = 1
                      AND checker_membership.role IN ('sponsor_admin', 'data_manager')
                      AND checker_membership.training_confirmed_at IS NOT NULL
                      AND (checker_membership.training_expires_at IS NULL
                           OR checker_membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (checker_membership.access_review_due_at IS NULL
                           OR checker_membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = maker_membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = checker_membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                ) THEN RAISE(ABORT, 'study archive approval scope or lifecycle is invalid') END;
            END;

            CREATE TRIGGER study_archive_requests_no_delete
            BEFORE DELETE ON study_archive_requests
            FOR EACH ROW BEGIN
                SELECT RAISE(ABORT, 'study archive requests are immutable evidence');
            END;

            CREATE TRIGGER studies_archive_transition_guard
            BEFORE UPDATE OF status, archived_at, archived_by, study_archive_request_id ON studies
            FOR EACH ROW BEGIN
                SELECT CASE WHEN OLD.status = 'archived' AND (
                    NEW.status IS NOT OLD.status OR NEW.archived_at IS NOT OLD.archived_at OR
                    NEW.archived_by IS NOT OLD.archived_by OR
                    NEW.study_archive_request_id IS NOT OLD.study_archive_request_id
                ) THEN RAISE(ABORT, 'archived study lifecycle evidence is immutable') END;
                SELECT CASE WHEN NEW.status = 'archived' AND OLD.status <> 'archived' AND NOT EXISTS (
                    SELECT 1 FROM study_archive_requests ar
                    JOIN study_closeout_snapshots cs ON cs.id = ar.study_closeout_snapshot_id
                    JOIN study_closeout_approvals ca ON ca.study_closeout_snapshot_id = cs.id
                    JOIN record_retention_policies rp ON rp.id = ar.record_retention_policy_id
                    JOIN clinical_exports ce ON ce.id = ar.clinical_export_id
                    JOIN archive_checkpoints ac ON ac.id = ar.archive_checkpoint_id
                    JOIN users maker ON maker.id = ar.requested_by
                    JOIN study_memberships maker_membership
                      ON maker_membership.study_id = NEW.id AND maker_membership.user_id = maker.id
                     AND maker_membership.study_site_id IS NULL
                    JOIN users checker ON checker.id = ar.approved_by
                    JOIN study_memberships checker_membership
                      ON checker_membership.study_id = NEW.id AND checker_membership.user_id = checker.id
                     AND checker_membership.study_site_id IS NULL
                    WHERE ar.id = NEW.study_archive_request_id AND ar.status = 'approved'
                      AND OLD.status = 'closed' AND ar.study_id = NEW.id AND ar.tenant_id = NEW.tenant_id
                      AND ar.lock_generation = NEW.lock_generation AND NEW.archived_at IS NOT NULL
                      AND NEW.archived_by IS NOT NULL AND ar.approved_by = NEW.archived_by
                      AND ar.approved_at = NEW.archived_at
                      AND cs.study_id = NEW.id AND cs.lock_generation = NEW.lock_generation
                      AND cs.manifest_sha256 = ar.closeout_manifest_sha256
                      AND ca.study_id = NEW.id AND ca.approval_sha256 = ar.closeout_approval_sha256
                      AND ca.snapshot_sha256 = cs.snapshot_sha256 AND ca.manifest_sha256 = cs.manifest_sha256
                      AND rp.tenant_id = NEW.tenant_id AND rp.study_id = NEW.id
                      AND rp.record_class = 'clinical_data_archive' AND rp.status = 'approved'
                      AND rp.approved_at IS NOT NULL AND rp.effective_from IS NOT NULL
                      AND rp.effective_from <= CURRENT_TIMESTAMP AND rp.worm_required = 1
                      AND ce.tenant_id = NEW.tenant_id AND ce.study_id = NEW.id AND ce.subject_id IS NULL
                      AND ce.export_type = 'study_export' AND ce.status = 'completed'
                      AND ce.completed_at IS NOT NULL AND ce.completed_at >= NEW.closed_at
                      AND ce.cutoff_audit_event_id IS NOT NULL
                      AND ce.artifact_sha256 = ar.export_artifact_sha256
                      AND EXISTS (
                          SELECT 1 FROM audit_events close_audit
                          WHERE close_audit.study_id = NEW.id AND close_audit.event_type = 'study.closed'
                            AND close_audit.entity_type = 'App\Models\Study'
                            AND close_audit.entity_id = CAST(NEW.id AS TEXT)
                            AND close_audit.id <= ce.cutoff_audit_event_id
                      )
                      AND ac.tenant_id = NEW.tenant_id AND ac.study_id = NEW.id
                      AND ac.clinical_export_id = ce.id AND ac.status = 'worm_evidence_recorded'
                      AND ac.verified_at IS NOT NULL AND ac.provider_verified_at IS NOT NULL
                      AND ac.object_lock_mode = 'COMPLIANCE' AND ac.retention_until IS NOT NULL
                      AND ac.retention_until > CURRENT_TIMESTAMP
                      AND ac.created_by IS NOT NULL AND ac.verified_by IS NOT NULL
                      AND ac.created_by <> ac.verified_by
                      AND ac.artifact_sha256 = ar.export_artifact_sha256
                      AND ac.manifest_sha256 = ar.export_manifest_sha256
                      AND ac.provider_signature_sha256 = ar.provider_signature_sha256
                      AND maker.tenant_id = NEW.tenant_id AND maker.status = 'active'
                      AND checker.tenant_id = NEW.tenant_id AND checker.status = 'active'
                      AND maker_membership.is_active = 1
                      AND maker_membership.role IN ('sponsor_admin', 'data_manager')
                      AND maker_membership.training_confirmed_at IS NOT NULL
                      AND (maker_membership.training_expires_at IS NULL
                           OR maker_membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (maker_membership.access_review_due_at IS NULL
                           OR maker_membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND checker_membership.is_active = 1
                      AND checker_membership.role IN ('sponsor_admin', 'data_manager')
                      AND checker_membership.training_confirmed_at IS NOT NULL
                      AND (checker_membership.training_expires_at IS NULL
                           OR checker_membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (checker_membership.access_review_due_at IS NULL
                           OR checker_membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = maker_membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = checker_membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                ) THEN RAISE(ABORT, 'closed study requires an approved current archive request') END;
                SELECT CASE WHEN NEW.status <> 'archived' AND (
                    NEW.archived_at IS NOT NULL OR NEW.archived_by IS NOT NULL OR
                    NEW.study_archive_request_id IS NOT NULL
                ) THEN RAISE(ABORT, 'archive lifecycle fields require archived status') END;
            END;
            SQL);
    }
};
