<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Laravel rebuilds SQLite tables when adding constrained columns;
            // that invalidates existing immutable triggers during the temp-table
            // rename. Native ADD COLUMN preserves the existing trigger graph.
            foreach ([
                'subject_notification_disposition VARCHAR(40)',
                'subject_notification_exception_code VARCHAR(20)',
                'subject_notification_decision_sha256 VARCHAR(64)',
                'subject_notification_decided_by INTEGER REFERENCES users(id) ON DELETE RESTRICT',
                'subject_notification_decided_at DATETIME',
                'subject_notification_approval_sha256 VARCHAR(64)',
                'subject_notification_approved_by INTEGER REFERENCES users(id) ON DELETE RESTRICT',
                'subject_notification_approved_at DATETIME',
                'public_communication_sha256 VARCHAR(64)',
                'public_communication_at DATETIME',
                'subject_notification_satisfied_at DATETIME',
                'resolution_code VARCHAR(120)',
                'resolution_evidence_sha256 VARCHAR(64)',
            ] as $column) {
                DB::statement("ALTER TABLE personal_data_incidents ADD COLUMN {$column}");
            }
        } else {
            Schema::table('personal_data_incidents', function (Blueprint $table): void {
                $table->string('subject_notification_disposition', 40)->nullable();
                $table->string('subject_notification_exception_code', 20)->nullable();
                $table->string('subject_notification_decision_sha256', 64)->nullable();
                $table->foreignId('subject_notification_decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('subject_notification_decided_at', 6)->nullable();
                $table->string('subject_notification_approval_sha256', 64)->nullable();
                $table->foreignId('subject_notification_approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('subject_notification_approved_at', 6)->nullable();
                $table->string('public_communication_sha256', 64)->nullable();
                $table->timestamp('public_communication_at', 6)->nullable();
                $table->timestamp('subject_notification_satisfied_at', 6)->nullable();
                $table->string('resolution_code', 120)->nullable();
                $table->string('resolution_evidence_sha256', 64)->nullable();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE personal_data_incidents
                    ADD CONSTRAINT privacy_incident_notification_disposition_check CHECK (
                        subject_notification_disposition IS NULL OR subject_notification_disposition IN (
                            'direct','exempt_protected','exempt_risk_removed','public_communication'
                        )
                    ),
                    ADD CONSTRAINT privacy_incident_notification_exception_check CHECK (
                        (subject_notification_disposition IS NULL AND subject_notification_exception_code IS NULL)
                        OR (subject_notification_disposition = 'direct' AND subject_notification_exception_code IS NULL)
                        OR (subject_notification_disposition = 'exempt_protected' AND subject_notification_exception_code = '34_3_a')
                        OR (subject_notification_disposition = 'exempt_risk_removed' AND subject_notification_exception_code = '34_3_b')
                        OR (subject_notification_disposition = 'public_communication' AND subject_notification_exception_code = '34_3_c')
                    ),
                    ADD CONSTRAINT privacy_incident_notification_hashes_check CHECK (
                        (subject_notification_decision_sha256 IS NULL OR subject_notification_decision_sha256 ~ '^[0-9a-f]{64}$')
                        AND (subject_notification_approval_sha256 IS NULL OR subject_notification_approval_sha256 ~ '^[0-9a-f]{64}$')
                        AND (public_communication_sha256 IS NULL OR public_communication_sha256 ~ '^[0-9a-f]{64}$')
                        AND (resolution_evidence_sha256 IS NULL OR resolution_evidence_sha256 ~ '^[0-9a-f]{64}$')
                    );

                CREATE OR REPLACE FUNCTION clinic_privacy_incident_notification_disposition_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' AND (
                        NEW.subject_notification_disposition IS NOT NULL
                        OR NEW.subject_notification_exception_code IS NOT NULL
                        OR NEW.subject_notification_decision_sha256 IS NOT NULL
                        OR NEW.subject_notification_decided_by IS NOT NULL
                        OR NEW.subject_notification_decided_at IS NOT NULL
                        OR NEW.subject_notification_approval_sha256 IS NOT NULL
                        OR NEW.subject_notification_approved_by IS NOT NULL
                        OR NEW.subject_notification_approved_at IS NOT NULL
                        OR NEW.public_communication_sha256 IS NOT NULL
                        OR NEW.public_communication_at IS NOT NULL
                        OR NEW.subject_notification_satisfied_at IS NOT NULL
                        OR NEW.resolution_code IS NOT NULL
                        OR NEW.resolution_evidence_sha256 IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'incident notification disposition must start empty';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.subject_notification_approved_at IS NOT NULL AND (
                            NEW.subject_notification_disposition IS DISTINCT FROM OLD.subject_notification_disposition
                            OR NEW.subject_notification_exception_code IS DISTINCT FROM OLD.subject_notification_exception_code
                            OR NEW.subject_notification_decision_sha256 IS DISTINCT FROM OLD.subject_notification_decision_sha256
                            OR NEW.subject_notification_decided_by IS DISTINCT FROM OLD.subject_notification_decided_by
                            OR NEW.subject_notification_decided_at IS DISTINCT FROM OLD.subject_notification_decided_at
                            OR NEW.subject_notification_approval_sha256 IS DISTINCT FROM OLD.subject_notification_approval_sha256
                            OR NEW.subject_notification_approved_by IS DISTINCT FROM OLD.subject_notification_approved_by
                            OR NEW.subject_notification_approved_at IS DISTINCT FROM OLD.subject_notification_approved_at
                        ) THEN
                            RAISE EXCEPTION 'approved incident notification disposition is immutable';
                        END IF;

                        IF NEW.subject_notification_disposition IS DISTINCT FROM OLD.subject_notification_disposition
                            AND NEW.subject_notification_disposition <> 'direct'
                            AND NOT EXISTS (
                                SELECT 1 FROM personal_data_incident_events e
                                WHERE e.personal_data_incident_id = NEW.id
                                  AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                  AND e.event_type = 'subject_notification_disposition_proposed'
                            ) THEN
                            RAISE EXCEPTION 'notification disposition proposal requires a matching event';
                        END IF;

                        IF NEW.subject_notification_approved_at IS DISTINCT FROM OLD.subject_notification_approved_at
                            AND (
                                NEW.subject_notification_disposition NOT IN ('exempt_protected','exempt_risk_removed','public_communication')
                                OR NEW.subject_notification_decided_by IS NULL
                                OR NEW.subject_notification_approved_by IS NULL
                                OR NEW.subject_notification_approved_by = NEW.subject_notification_decided_by
                                OR NEW.subject_notification_approval_sha256 IS NULL
                                OR NOT EXISTS (
                                    SELECT 1 FROM personal_data_incident_events e
                                    WHERE e.personal_data_incident_id = NEW.id
                                      AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                      AND e.event_type = 'subject_notification_disposition_approved'
                                )
                            ) THEN
                            RAISE EXCEPTION 'notification disposition requires independent approval evidence';
                        END IF;

                        IF NEW.public_communication_at IS DISTINCT FROM OLD.public_communication_at
                            AND (
                                NEW.subject_notification_disposition <> 'public_communication'
                                OR NEW.subject_notification_approved_at IS NULL
                                OR NEW.public_communication_sha256 IS NULL
                                OR NOT EXISTS (
                                    SELECT 1 FROM personal_data_incident_events e
                                    WHERE e.personal_data_incident_id = NEW.id
                                      AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                      AND e.event_type = 'public_communication_recorded'
                                )
                            ) THEN
                            RAISE EXCEPTION 'public communication requires approved Article 34(3)(c) evidence';
                        END IF;

                        IF NEW.status IN ('resolved','false_positive') AND (
                            NEW.resolution_code IS NULL OR NEW.resolution_evidence_sha256 IS NULL
                        ) THEN
                            RAISE EXCEPTION 'incident resolution requires a controlled code and evidence';
                        END IF;
                        IF (NEW.resolution_code IS DISTINCT FROM OLD.resolution_code
                            OR NEW.resolution_evidence_sha256 IS DISTINCT FROM OLD.resolution_evidence_sha256)
                            AND (NEW.status NOT IN ('resolved','false_positive') OR NOT EXISTS (
                                SELECT 1 FROM personal_data_incident_events e
                                WHERE e.personal_data_incident_id = NEW.id
                                  AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                                  AND e.event_type = NEW.status
                            )) THEN
                            RAISE EXCEPTION 'incident resolution evidence requires a matching terminal event';
                        END IF;
                    END IF;

                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER privacy_incident_notification_disposition_guard
                    BEFORE INSERT OR UPDATE ON personal_data_incidents
                    FOR EACH ROW EXECUTE FUNCTION clinic_privacy_incident_notification_disposition_guard();
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER privacy_incident_notification_disposition_insert_guard
                BEFORE INSERT ON personal_data_incidents
                WHEN NEW.subject_notification_disposition IS NOT NULL
                    OR NEW.subject_notification_exception_code IS NOT NULL
                    OR NEW.subject_notification_decision_sha256 IS NOT NULL
                    OR NEW.subject_notification_decided_by IS NOT NULL
                    OR NEW.subject_notification_decided_at IS NOT NULL
                    OR NEW.subject_notification_approval_sha256 IS NOT NULL
                    OR NEW.subject_notification_approved_by IS NOT NULL
                    OR NEW.subject_notification_approved_at IS NOT NULL
                    OR NEW.public_communication_sha256 IS NOT NULL
                    OR NEW.public_communication_at IS NOT NULL
                    OR NEW.subject_notification_satisfied_at IS NOT NULL
                    OR NEW.resolution_code IS NOT NULL
                    OR NEW.resolution_evidence_sha256 IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'incident notification disposition must start empty'); END;

                CREATE TRIGGER privacy_incident_notification_disposition_update_guard
                BEFORE UPDATE ON personal_data_incidents
                WHEN NEW.subject_notification_disposition NOT IN ('direct','exempt_protected','exempt_risk_removed','public_communication')
                    OR (NEW.subject_notification_disposition = 'direct' AND NEW.subject_notification_exception_code IS NOT NULL)
                    OR (NEW.subject_notification_disposition = 'exempt_protected' AND NEW.subject_notification_exception_code <> '34_3_a')
                    OR (NEW.subject_notification_disposition = 'exempt_risk_removed' AND NEW.subject_notification_exception_code <> '34_3_b')
                    OR (NEW.subject_notification_disposition = 'public_communication' AND NEW.subject_notification_exception_code <> '34_3_c')
                    OR (NEW.subject_notification_decision_sha256 IS NOT NULL AND (length(NEW.subject_notification_decision_sha256) <> 64 OR NEW.subject_notification_decision_sha256 GLOB '*[^0-9a-f]*'))
                    OR (NEW.subject_notification_approval_sha256 IS NOT NULL AND (length(NEW.subject_notification_approval_sha256) <> 64 OR NEW.subject_notification_approval_sha256 GLOB '*[^0-9a-f]*'))
                    OR (NEW.public_communication_sha256 IS NOT NULL AND (length(NEW.public_communication_sha256) <> 64 OR NEW.public_communication_sha256 GLOB '*[^0-9a-f]*'))
                    OR (NEW.resolution_evidence_sha256 IS NOT NULL AND (length(NEW.resolution_evidence_sha256) <> 64 OR NEW.resolution_evidence_sha256 GLOB '*[^0-9a-f]*'))
                    OR (OLD.subject_notification_approved_at IS NOT NULL AND (
                        NEW.subject_notification_disposition IS NOT OLD.subject_notification_disposition
                        OR NEW.subject_notification_exception_code IS NOT OLD.subject_notification_exception_code
                        OR NEW.subject_notification_decision_sha256 IS NOT OLD.subject_notification_decision_sha256
                        OR NEW.subject_notification_decided_by IS NOT OLD.subject_notification_decided_by
                        OR NEW.subject_notification_decided_at IS NOT OLD.subject_notification_decided_at
                        OR NEW.subject_notification_approval_sha256 IS NOT OLD.subject_notification_approval_sha256
                        OR NEW.subject_notification_approved_by IS NOT OLD.subject_notification_approved_by
                        OR NEW.subject_notification_approved_at IS NOT OLD.subject_notification_approved_at
                    ))
                    OR (NEW.subject_notification_disposition IS NOT OLD.subject_notification_disposition
                        AND NEW.subject_notification_disposition <> 'direct'
                        AND NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e
                            WHERE e.personal_data_incident_id = NEW.id
                              AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                              AND e.event_type = 'subject_notification_disposition_proposed'
                        ))
                    OR (NEW.subject_notification_approved_at IS NOT OLD.subject_notification_approved_at AND (
                        NEW.subject_notification_disposition NOT IN ('exempt_protected','exempt_risk_removed','public_communication')
                        OR NEW.subject_notification_decided_by IS NULL
                        OR NEW.subject_notification_approved_by IS NULL
                        OR NEW.subject_notification_approved_by = NEW.subject_notification_decided_by
                        OR NEW.subject_notification_approval_sha256 IS NULL
                        OR NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e
                            WHERE e.personal_data_incident_id = NEW.id
                              AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                              AND e.event_type = 'subject_notification_disposition_approved'
                        )
                    ))
                    OR (NEW.public_communication_at IS NOT OLD.public_communication_at AND (
                        NEW.subject_notification_disposition <> 'public_communication'
                        OR NEW.subject_notification_approved_at IS NULL
                        OR NEW.public_communication_sha256 IS NULL
                        OR NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e
                            WHERE e.personal_data_incident_id = NEW.id
                              AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                              AND e.event_type = 'public_communication_recorded'
                        )
                    ))
                    OR (NEW.status IN ('resolved','false_positive') AND (
                        NEW.resolution_code IS NULL OR NEW.resolution_evidence_sha256 IS NULL
                    ))
                    OR ((NEW.resolution_code IS NOT OLD.resolution_code
                        OR NEW.resolution_evidence_sha256 IS NOT OLD.resolution_evidence_sha256)
                        AND (NEW.status NOT IN ('resolved','false_positive') OR NOT EXISTS (
                            SELECT 1 FROM personal_data_incident_events e
                            WHERE e.personal_data_incident_id = NEW.id
                              AND e.sequence = (SELECT MAX(sequence) FROM personal_data_incident_events WHERE personal_data_incident_id = NEW.id)
                              AND e.event_type = NEW.status
                        )))
                BEGIN SELECT RAISE(ABORT, 'invalid or unapproved incident notification disposition'); END;
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS privacy_incident_notification_disposition_guard ON personal_data_incidents;
                DROP FUNCTION IF EXISTS clinic_privacy_incident_notification_disposition_guard();
                ALTER TABLE personal_data_incidents
                    DROP CONSTRAINT IF EXISTS privacy_incident_notification_disposition_check,
                    DROP CONSTRAINT IF EXISTS privacy_incident_notification_exception_check,
                    DROP CONSTRAINT IF EXISTS privacy_incident_notification_hashes_check;
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS privacy_incident_notification_disposition_insert_guard;
                DROP TRIGGER IF EXISTS privacy_incident_notification_disposition_update_guard;
            SQL);
        }

        $columns = [
            'subject_notification_disposition', 'subject_notification_exception_code',
            'subject_notification_decision_sha256', 'subject_notification_decided_by',
            'subject_notification_decided_at', 'subject_notification_approval_sha256',
            'subject_notification_approved_by', 'subject_notification_approved_at',
            'public_communication_sha256', 'public_communication_at',
            'subject_notification_satisfied_at', 'resolution_code',
            'resolution_evidence_sha256',
        ];
        if (DB::getDriverName() === 'sqlite') {
            foreach (array_reverse($columns) as $column) {
                DB::statement("ALTER TABLE personal_data_incidents DROP COLUMN {$column}");
            }
        } else {
            Schema::table('personal_data_incidents', function (Blueprint $table) use ($columns): void {
                $table->dropForeign(['subject_notification_decided_by']);
                $table->dropForeign(['subject_notification_approved_by']);
                $table->dropColumn($columns);
            });
        }
    }
};
