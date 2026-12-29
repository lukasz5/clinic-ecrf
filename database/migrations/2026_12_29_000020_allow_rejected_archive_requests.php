<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A wrong archive request used to block the study for good: it could only be
 * approved, and one closure allowed one request. A second person may now reject
 * it with a reason. The rejected request stays as evidence and a new one can be
 * prepared.
 */
return new class extends Migration
{
    private const UPDATE_GUARD = 'study_archive_requests_update_guard';

    private const EVERY_UPDATE = 'FOR EACH ROW BEGIN';

    private const EXCEPT_REJECTION = "FOR EACH ROW WHEN NEW.status IS NOT 'rejected' BEGIN";

    public function up(): void
    {
        // Rebuilding a SQLite table would drop its integrity triggers, so its
        // columns are added directly.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE study_archive_requests ADD COLUMN rejected_by integer NULL REFERENCES users(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE study_archive_requests ADD COLUMN rejected_at datetime NULL');
            DB::statement('ALTER TABLE study_archive_requests ADD COLUMN rejection_reason text NULL');
        } else {
            Schema::table('study_archive_requests', function (Blueprint $table): void {
                $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('rejected_at')->nullable();
                $table->text('rejection_reason')->nullable();
            });
        }

        Schema::table('study_archive_requests', function (Blueprint $table): void {
            $table->dropUnique('study_archive_generation_unique');
        });
        DB::statement("CREATE UNIQUE INDEX study_archive_open_generation_unique
            ON study_archive_requests (study_id, lock_generation) WHERE status <> 'rejected'");

        if (DB::getDriverName() === 'pgsql') {
            $this->installPostgresIntegrity();
        }
        if (DB::getDriverName() === 'sqlite') {
            $this->replaceSqliteUpdateGuard(self::EVERY_UPDATE, self::EXCEPT_REJECTION);
            $this->installSqliteIntegrity();
        }
    }

    public function down(): void
    {
        if (DB::table('study_archive_requests')->where('status', 'rejected')->exists()) {
            throw new RuntimeException('Rejected archive requests are evidence and the previous schema cannot hold them.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER study_archive_requests_rejection ON study_archive_requests;
                DROP TRIGGER study_archive_requests_approval ON study_archive_requests;
                DROP TRIGGER study_archive_requests_integrity ON study_archive_requests;
                DROP FUNCTION enforce_study_archive_rejection();
                CREATE TRIGGER study_archive_requests_integrity
                    BEFORE INSERT OR UPDATE OR DELETE ON study_archive_requests
                    FOR EACH ROW EXECUTE FUNCTION enforce_study_archive_request();

                ALTER TABLE study_archive_requests
                    DROP CONSTRAINT study_archive_request_status_valid,
                    DROP CONSTRAINT study_archive_request_approval_complete;
                ALTER TABLE study_archive_requests
                    ADD CONSTRAINT study_archive_request_status_valid
                        CHECK (status IN ('pending', 'approved')),
                    ADD CONSTRAINT study_archive_request_approval_complete CHECK (
                        (
                            status = 'pending' AND approved_by IS NULL AND
                            authentication_method IS NULL AND authenticated_at IS NULL AND
                            attestation IS NULL AND approval_sha256 IS NULL AND approved_at IS NULL
                        ) OR (
                            status = 'approved' AND approved_by IS NOT NULL AND
                            authentication_method IS NOT NULL AND
                            authentication_method = 'password_reauthentication' AND
                            authenticated_at IS NOT NULL AND NULLIF(BTRIM(attestation), '') IS NOT NULL AND
                            approval_sha256 IS NOT NULL AND approved_at IS NOT NULL AND
                            approved_at >= authenticated_at AND authenticated_at >= requested_at AND
                            approved_by <> requested_by
                        )
                    );
                SQL);
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER study_archive_requests_rejection_guard;
                DROP TRIGGER study_archive_requests_rejection_fields_update_guard;
                DROP TRIGGER study_archive_requests_rejection_fields_insert_guard;
                SQL);
            $this->replaceSqliteUpdateGuard(self::EXCEPT_REJECTION, self::EVERY_UPDATE);
        }

        DB::statement('DROP INDEX study_archive_open_generation_unique');
        Schema::table('study_archive_requests', function (Blueprint $table): void {
            $table->unique(['study_id', 'lock_generation'], 'study_archive_generation_unique');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE study_archive_requests DROP COLUMN rejection_reason');
            DB::statement('ALTER TABLE study_archive_requests DROP COLUMN rejected_at');
            DB::statement('ALTER TABLE study_archive_requests DROP COLUMN rejected_by');
        } else {
            Schema::table('study_archive_requests', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('rejected_by');
                $table->dropColumn(['rejected_at', 'rejection_reason']);
            });
        }
    }

    /**
     * Approval keeps its function unchanged. A rejection has its own one,
     * because it must work also when the evidence is no longer valid.
     */
    private function installPostgresIntegrity(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE study_archive_requests
                DROP CONSTRAINT study_archive_request_status_valid,
                DROP CONSTRAINT study_archive_request_approval_complete;
            ALTER TABLE study_archive_requests
                ADD CONSTRAINT study_archive_request_status_valid
                    CHECK (status IN ('pending', 'approved', 'rejected')),
                ADD CONSTRAINT study_archive_request_approval_complete CHECK (
                    (
                        status = 'pending' AND approved_by IS NULL AND
                        authentication_method IS NULL AND authenticated_at IS NULL AND
                        attestation IS NULL AND approval_sha256 IS NULL AND approved_at IS NULL AND
                        rejected_by IS NULL AND rejected_at IS NULL AND rejection_reason IS NULL
                    ) OR (
                        status = 'approved' AND approved_by IS NOT NULL AND
                        authentication_method IS NOT NULL AND
                        authentication_method = 'password_reauthentication' AND
                        authenticated_at IS NOT NULL AND NULLIF(BTRIM(attestation), '') IS NOT NULL AND
                        approval_sha256 IS NOT NULL AND approved_at IS NOT NULL AND
                        approved_at >= authenticated_at AND authenticated_at >= requested_at AND
                        approved_by <> requested_by AND
                        rejected_by IS NULL AND rejected_at IS NULL AND rejection_reason IS NULL
                    ) OR (
                        status = 'rejected' AND rejected_by IS NOT NULL AND
                        authentication_method IS NOT NULL AND
                        authentication_method = 'password_reauthentication' AND
                        authenticated_at IS NOT NULL AND NULLIF(BTRIM(rejection_reason), '') IS NOT NULL AND
                        rejected_at IS NOT NULL AND
                        rejected_at >= authenticated_at AND authenticated_at >= requested_at AND
                        rejected_by <> requested_by AND
                        approved_by IS NULL AND attestation IS NULL AND
                        approval_sha256 IS NULL AND approved_at IS NULL
                    )
                );

            CREATE OR REPLACE FUNCTION enforce_study_archive_rejection()
            RETURNS trigger AS $$
            DECLARE decision_columns constant text[] := ARRAY[
                'status', 'rejected_by', 'rejected_at', 'rejection_reason',
                'authentication_method', 'authenticated_at', 'updated_at'
            ];
            BEGIN
                IF OLD.status <> 'pending' THEN
                    RAISE EXCEPTION 'only a pending study archive request can be rejected';
                END IF;
                IF to_jsonb(NEW) - decision_columns IS DISTINCT FROM to_jsonb(OLD) - decision_columns THEN
                    RAISE EXCEPTION 'study archive request evidence is immutable';
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM studies s
                    WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id AND s.status = 'closed'
                ) OR NEW.rejected_by IS NULL OR NOT study_archive_actor_eligible(NEW.study_id, NEW.rejected_by) THEN
                    RAISE EXCEPTION 'study archive rejection scope or lifecycle is invalid';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER study_archive_requests_integrity ON study_archive_requests;
            CREATE TRIGGER study_archive_requests_integrity
                BEFORE INSERT OR DELETE ON study_archive_requests
                FOR EACH ROW EXECUTE FUNCTION enforce_study_archive_request();
            CREATE TRIGGER study_archive_requests_approval
                BEFORE UPDATE ON study_archive_requests
                FOR EACH ROW WHEN (NEW.status IS DISTINCT FROM 'rejected')
                EXECUTE FUNCTION enforce_study_archive_request();
            CREATE TRIGGER study_archive_requests_rejection
                BEFORE UPDATE ON study_archive_requests
                FOR EACH ROW WHEN (NEW.status IS NOT DISTINCT FROM 'rejected')
                EXECUTE FUNCTION enforce_study_archive_rejection();
            SQL);
    }

    /** SQLite cannot alter a trigger, so the stored one is created again with a condition added or removed. */
    private function replaceSqliteUpdateGuard(string $from, string $to): void
    {
        $sql = (string) DB::table('sqlite_master')->where('type', 'trigger')->where('name', self::UPDATE_GUARD)->value('sql');
        if (substr_count($sql, $from) !== 1) {
            throw new RuntimeException('The archive request update guard has an unexpected definition.');
        }
        DB::unprepared('DROP TRIGGER '.self::UPDATE_GUARD);
        DB::unprepared(str_replace($from, $to, $sql));
    }

    private function installSqliteIntegrity(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER study_archive_requests_rejection_fields_insert_guard
            BEFORE INSERT ON study_archive_requests
            FOR EACH ROW WHEN NEW.rejected_by IS NOT NULL OR NEW.rejected_at IS NOT NULL OR NEW.rejection_reason IS NOT NULL BEGIN
                SELECT RAISE(ABORT, 'study archive request must start pending');
            END;

            CREATE TRIGGER study_archive_requests_rejection_fields_update_guard
            BEFORE UPDATE ON study_archive_requests
            FOR EACH ROW WHEN NEW.status IS NOT 'rejected' AND
                (NEW.rejected_by IS NOT NULL OR NEW.rejected_at IS NOT NULL OR NEW.rejection_reason IS NOT NULL) BEGIN
                SELECT RAISE(ABORT, 'rejection fields require a rejected study archive request');
            END;

            CREATE TRIGGER study_archive_requests_rejection_guard
            BEFORE UPDATE ON study_archive_requests
            FOR EACH ROW WHEN NEW.status = 'rejected' BEGIN
                SELECT CASE WHEN OLD.status <> 'pending'
                    THEN RAISE(ABORT, 'only a pending study archive request can be rejected') END;
                SELECT CASE WHEN NEW.id IS NOT OLD.id OR NEW.uuid IS NOT OLD.uuid OR
                    NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id OR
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
                    NEW.created_at IS NOT OLD.created_at OR NEW.approved_by IS NOT NULL OR
                    NEW.attestation IS NOT NULL OR NEW.approval_sha256 IS NOT NULL OR NEW.approved_at IS NOT NULL
                    THEN RAISE(ABORT, 'study archive request evidence is immutable') END;
                SELECT CASE WHEN NEW.rejected_by IS NULL OR NEW.rejected_by = NEW.requested_by OR
                    NEW.authentication_method IS NOT 'password_reauthentication' OR NEW.authenticated_at IS NULL OR
                    NEW.rejection_reason IS NULL OR length(trim(NEW.rejection_reason)) = 0 OR
                    NEW.rejected_at IS NULL OR NEW.rejected_at < NEW.authenticated_at OR
                    NEW.authenticated_at < NEW.requested_at
                    THEN RAISE(ABORT, 'study archive rejection is incomplete or not independent') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM studies s
                    JOIN users checker ON checker.id = NEW.rejected_by
                    JOIN study_memberships membership
                      ON membership.study_id = s.id AND membership.user_id = checker.id
                     AND membership.study_site_id IS NULL
                    WHERE s.id = NEW.study_id AND s.tenant_id = NEW.tenant_id AND s.status = 'closed'
                      AND checker.tenant_id = s.tenant_id AND checker.status = 'active'
                      AND membership.is_active = 1
                      AND membership.role IN ('sponsor_admin', 'data_manager')
                      AND membership.training_confirmed_at IS NOT NULL
                      AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                      AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                      AND NOT EXISTS (
                          SELECT 1 FROM access_review_items review_item
                          JOIN access_review_campaigns campaign
                            ON campaign.id = review_item.access_review_campaign_id
                          WHERE review_item.study_membership_id = membership.id
                            AND review_item.decision = 'pending' AND campaign.status = 'open'
                            AND campaign.due_at < CURRENT_TIMESTAMP
                      )
                ) THEN RAISE(ABORT, 'study archive rejection scope or lifecycle is invalid') END;
            END;
            SQL);
    }
};
