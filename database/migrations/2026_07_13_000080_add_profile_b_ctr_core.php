<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regulated_rtms_randomizations', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'regulated_randomization_id_study_unique');
        });

        Schema::create('regulated_emergency_unblind_disclosures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('randomization_id')->unique()->constrained('regulated_rtms_randomizations')->restrictOnDelete();
            $table->foreignId('disclosed_to')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->boolean('emergency_attested');
            $table->string('reauthentication_method');
            $table->boolean('mfa_verified')->default(false);
            $table->timestamp('reauthenticated_at');
            $table->timestamp('disclosed_at');
            $table->string('payload_sha256', 64)->unique();
            $table->timestamps();
            $table->foreign(['randomization_id', 'study_id'], 'emergency_unblind_randomization_study_fk')
                ->references(['id', 'study_id'])->on('regulated_rtms_randomizations')->restrictOnDelete();
            $table->index(['study_id', 'disclosed_at']);
        });

        Schema::create('regulated_emergency_unblind_reviews', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('disclosure_id')->unique()->constrained('regulated_emergency_unblind_disclosures')->restrictOnDelete();
            $table->string('decision');
            $table->text('notes');
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->string('payload_sha256', 64)->unique();
            $table->timestamps();
        });

        Schema::create('regulated_ctis_notifications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('reference_number');
            $table->string('notification_type');
            $table->text('summary');
            $table->timestamp('clock_started_at');
            $table->timestamp('deadline_at');
            $table->string('deadline_policy_version');
            $table->text('deadline_policy_snapshot');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->string('status')->default('open');
            $table->text('package_payload')->nullable();
            $table->string('package_sha256', 64)->nullable();
            $table->foreignId('package_prepared_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('package_prepared_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'reference_number'], 'regulated_ctis_reference_unique');
            $table->unique(['id', 'study_id'], 'regulated_ctis_id_study_unique');
            $table->index(['study_id', 'status', 'deadline_at'], 'regulated_ctis_worklist_index');
        });

        Schema::create('regulated_ctis_clock_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('notification_id')->constrained('regulated_ctis_notifications')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event_type');
            $table->string('escalation_level')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->string('payload_sha256', 64)->unique();
            $table->timestamps();
            $table->unique(['notification_id', 'sequence'], 'regulated_ctis_clock_sequence_unique');
            $table->index(['notification_id', 'event_type', 'occurred_at'], 'regulated_ctis_clock_event_index');
        });

        Schema::create('regulated_ctis_submission_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('notification_id')->unique()->constrained('regulated_ctis_notifications')->restrictOnDelete();
            $table->string('submission_channel')->default('ctis_manual');
            $table->text('external_reference');
            $table->timestamp('submitted_at');
            $table->text('receipt_payload');
            $table->string('receipt_sha256', 64)->unique();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE regulated_emergency_unblind_disclosures
                ADD CONSTRAINT emergency_unblind_attestation_check CHECK (
                    emergency_attested IS TRUE
                    AND reauthentication_method IN ('password', 'password+mfa')
                    AND ((reauthentication_method = 'password+mfa' AND mfa_verified IS TRUE)
                        OR (reauthentication_method = 'password' AND mfa_verified IS FALSE))
                );

                ALTER TABLE regulated_emergency_unblind_reviews
                ADD CONSTRAINT emergency_unblind_review_decision_check
                CHECK (decision IN ('accepted', 'follow_up_required'));

                ALTER TABLE regulated_ctis_notifications
                ADD CONSTRAINT regulated_ctis_type_check
                CHECK (notification_type IN ('serious_breach', 'urgent_safety_measure', 'unexpected_event', 'asr', 'dsur'));

                ALTER TABLE regulated_ctis_notifications
                ADD CONSTRAINT regulated_ctis_status_check
                CHECK (status IN ('open', 'prepared', 'approved', 'accepted'));

                ALTER TABLE regulated_ctis_notifications
                ADD CONSTRAINT regulated_ctis_deadline_check CHECK (deadline_at > clock_started_at);

                ALTER TABLE regulated_ctis_clock_events
                ADD CONSTRAINT regulated_ctis_clock_type_check
                CHECK (
                    (event_type = 'owner_acknowledged' AND escalation_level IS NULL)
                    OR (event_type = 'escalated' AND escalation_level IN ('warning', 'urgent', 'critical'))
                );

                ALTER TABLE regulated_ctis_submission_receipts
                ADD CONSTRAINT regulated_ctis_manual_channel_check CHECK (submission_channel = 'ctis_manual');

                CREATE TRIGGER emergency_unblind_disclosures_append_only
                BEFORE UPDATE OR DELETE ON regulated_emergency_unblind_disclosures
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER emergency_unblind_reviews_append_only
                BEFORE UPDATE OR DELETE ON regulated_emergency_unblind_reviews
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_ctis_clock_events_append_only
                BEFORE UPDATE OR DELETE ON regulated_ctis_clock_events
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_ctis_submission_receipts_append_only
                BEFORE UPDATE OR DELETE ON regulated_ctis_submission_receipts
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION protect_regulated_ctis_notification()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'CTIS companion notifications are append-only';
                    END IF;
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.reference_number <> OLD.reference_number
                        OR NEW.notification_type <> OLD.notification_type
                        OR NEW.summary <> OLD.summary
                        OR NEW.clock_started_at <> OLD.clock_started_at
                        OR NEW.deadline_at <> OLD.deadline_at
                        OR NEW.deadline_policy_version <> OLD.deadline_policy_version
                        OR NEW.deadline_policy_snapshot <> OLD.deadline_policy_snapshot
                        OR NEW.owner_id <> OLD.owner_id
                        OR NEW.created_by <> OLD.created_by THEN
                        RAISE EXCEPTION 'CTIS companion definition and policy snapshot are immutable';
                    END IF;
                    IF OLD.status = 'open' THEN
                        IF NEW.status <> 'prepared'
                            OR NEW.package_payload IS NULL
                            OR NEW.package_sha256 IS NULL
                            OR NEW.package_prepared_by IS NULL
                            OR NEW.package_prepared_at IS NULL
                            OR NEW.approved_by IS NOT NULL
                            OR NEW.approved_at IS NOT NULL
                            OR NEW.accepted_at IS NOT NULL THEN
                            RAISE EXCEPTION 'open CTIS companion may only transition to prepared';
                        END IF;
                    ELSIF OLD.status = 'prepared' THEN
                        IF NEW.status <> 'approved'
                            OR NEW.package_payload <> OLD.package_payload
                            OR NEW.package_sha256 <> OLD.package_sha256
                            OR NEW.package_prepared_by <> OLD.package_prepared_by
                            OR NEW.package_prepared_at <> OLD.package_prepared_at
                            OR NEW.approved_by IS NULL
                            OR NEW.approved_at IS NULL
                            OR NEW.approved_by = OLD.package_prepared_by
                            OR NEW.accepted_at IS NOT NULL THEN
                            RAISE EXCEPTION 'prepared CTIS companion requires independent approval';
                        END IF;
                    ELSIF OLD.status = 'approved' THEN
                        IF NEW.status <> 'accepted'
                            OR NEW.package_payload <> OLD.package_payload
                            OR NEW.package_sha256 <> OLD.package_sha256
                            OR NEW.package_prepared_by <> OLD.package_prepared_by
                            OR NEW.package_prepared_at <> OLD.package_prepared_at
                            OR NEW.approved_by <> OLD.approved_by
                            OR NEW.approved_at <> OLD.approved_at
                            OR NEW.accepted_at IS NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_ctis_submission_receipts receipt
                                WHERE receipt.notification_id = OLD.id
                                  AND receipt.submission_channel = 'ctis_manual'
                            ) THEN
                            RAISE EXCEPTION 'accepted CTIS companion requires an immutable manual submission receipt';
                        END IF;
                    ELSE
                        RAISE EXCEPTION 'accepted CTIS companion is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_ctis_notifications_controlled_lifecycle
                BEFORE UPDATE OR DELETE ON regulated_ctis_notifications
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_ctis_notification();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach ([
                'regulated_emergency_unblind_disclosures',
                'regulated_emergency_unblind_reviews',
                'regulated_ctis_clock_events',
                'regulated_ctis_submission_receipts',
            ] as $table) {
                DB::statement("CREATE TRIGGER {$table}_prevent_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END");
                DB::statement("CREATE TRIGGER {$table}_prevent_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS protect_regulated_ctis_notification() CASCADE');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach ([
                'regulated_emergency_unblind_disclosures',
                'regulated_emergency_unblind_reviews',
                'regulated_ctis_clock_events',
                'regulated_ctis_submission_receipts',
            ] as $table) {
                DB::statement("DROP TRIGGER IF EXISTS {$table}_prevent_update");
                DB::statement("DROP TRIGGER IF EXISTS {$table}_prevent_delete");
            }
        }

        Schema::dropIfExists('regulated_ctis_submission_receipts');
        Schema::dropIfExists('regulated_ctis_clock_events');
        Schema::dropIfExists('regulated_ctis_notifications');
        Schema::dropIfExists('regulated_emergency_unblind_reviews');
        Schema::dropIfExists('regulated_emergency_unblind_disclosures');

        Schema::table('regulated_rtms_randomizations', function (Blueprint $table): void {
            $table->dropUnique('regulated_randomization_id_study_unique');
        });
    }
};
