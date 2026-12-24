<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regulated_safety_case_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('safety_case_id')->constrained('regulated_safety_cases')->restrictOnDelete();
            $table->foreignId('source_followup_id')->nullable()->constrained('regulated_safety_followups')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('version_type');
            $table->string('schema_version')->default('clinic-safety.v2');
            $table->text('canonical_payload');
            $table->string('payload_sha256', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['safety_case_id', 'version']);
            $table->unique(['id', 'study_id'], 'regulated_safety_version_id_study_unique');
            $table->index(['study_id', 'recorded_at']);
            $table->foreign(['safety_case_id', 'study_id'], 'regulated_safety_version_case_study_fk')
                ->references(['id', 'study_id'])->on('regulated_safety_cases')->restrictOnDelete();
            $table->foreign(['source_followup_id', 'safety_case_id'], 'regulated_safety_version_followup_case_fk')
                ->references(['id', 'safety_case_id'])->on('regulated_safety_followups')->restrictOnDelete();
        });

        Schema::create('regulated_safety_assessments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('safety_case_version_id')->constrained('regulated_safety_case_versions')->restrictOnDelete();
            $table->string('assessment_type');
            $table->boolean('serious');
            $table->json('seriousness_criteria');
            $table->string('causality');
            $table->string('expectedness');
            $table->text('rationale');
            $table->foreignId('assessed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('assessed_at');
            $table->string('payload_sha256', 64)->unique();
            $table->timestamps();
            $table->unique(['safety_case_version_id', 'assessment_type'], 'regulated_safety_assessment_type_unique');
        });

        Schema::create('regulated_safety_medical_reviews', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('safety_case_version_id')->constrained('regulated_safety_case_versions')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('decision');
            $table->text('notes');
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->string('payload_sha256', 64)->unique();
            $table->timestamps();
            $table->unique(['safety_case_version_id', 'sequence'], 'regulated_safety_medical_review_sequence_unique');
        });

        Schema::create('regulated_susar_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('safety_case_version_id')->unique()->constrained('regulated_safety_case_versions')->restrictOnDelete();
            $table->string('decision');
            $table->boolean('fatal_or_life_threatening')->default(false);
            $table->timestamp('clock_started_at');
            $table->timestamp('initial_due_at')->nullable();
            $table->timestamp('follow_up_due_at')->nullable();
            $table->string('deadline_policy_version');
            $table->text('snapshot_payload');
            $table->string('payload_sha256', 64)->unique();
            $table->foreignId('finalized_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('finalized_at');
            $table->timestamps();
            $table->index(['study_id', 'decision', 'initial_due_at'], 'regulated_susar_worklist_index');
            $table->foreign(['safety_case_version_id', 'study_id'], 'regulated_susar_version_study_fk')
                ->references(['id', 'study_id'])->on('regulated_safety_case_versions')->restrictOnDelete();
        });

        Schema::table('regulated_e2b_transmissions', function (Blueprint $table): void {
            $table->foreignId('safety_case_version_id')->nullable()->after('safety_followup_id')
                ->constrained('regulated_safety_case_versions')->restrictOnDelete();
            $table->foreignId('susar_snapshot_id')->nullable()->after('safety_case_version_id')
                ->constrained('regulated_susar_snapshots')->restrictOnDelete();
            $table->string('source_snapshot_sha256', 64)->nullable()->after('payload_sha256');
            $table->string('validation_status')->default('local_structural_only')->after('source_snapshot_sha256');
            $table->string('validator_profile')->nullable()->after('validation_status');
            $table->string('validator_version')->nullable()->after('validator_profile');
            $table->text('validation_report')->nullable()->after('validator_version');
            $table->unique(
                ['susar_snapshot_id', 'receiver_identifier', 'report_type'],
                'regulated_e2b_susar_receiver_report_unique',
            );
        });

        Schema::create('regulated_e2b_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('transmission_id')->constrained('regulated_e2b_transmissions')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->uuid('idempotency_key')->unique();
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(5);
            $table->timestamp('available_at');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->string('claim_token_sha256', 64)->nullable();
            $table->string('claimed_by_adapter')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('dead_lettered_at')->nullable();
            $table->timestamps();
            $table->unique(['transmission_id', 'sequence'], 'regulated_e2b_outbox_sequence_unique');
            $table->index(['status', 'available_at', 'lease_expires_at'], 'regulated_e2b_outbox_claim_index');
        });

        Schema::create('regulated_e2b_adapter_nonces', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('adapter_identifier');
            $table->string('nonce')->unique();
            $table->string('request_method', 16);
            $table->string('request_path', 1000);
            $table->string('request_body_sha256', 64);
            $table->timestamp('signed_at');
            $table->timestamp('consumed_at');
            $table->timestamps();
            $table->index(['adapter_identifier', 'consumed_at']);
        });

        $this->installIntegrityControls();
    }

    private function installIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE regulated_safety_case_versions
                ADD CONSTRAINT regulated_safety_version_type_check
                CHECK (version_type IN ('initial', 'follow_up', 'correction', 'nullification'));

                ALTER TABLE regulated_safety_assessments
                ADD CONSTRAINT regulated_safety_assessment_type_check
                CHECK (assessment_type IN ('investigator', 'sponsor'));

                ALTER TABLE regulated_safety_assessments
                ADD CONSTRAINT regulated_safety_assessment_values_check CHECK (
                    causality IN ('not_related', 'unlikely', 'possible', 'probable', 'definite')
                    AND expectedness IN ('expected', 'unexpected', 'unknown')
                    AND (serious IS FALSE OR jsonb_array_length(seriousness_criteria::jsonb) > 0)
                );

                ALTER TABLE regulated_safety_medical_reviews
                ADD CONSTRAINT regulated_safety_medical_review_decision_check
                CHECK (decision IN ('approved', 'rework'));

                CREATE UNIQUE INDEX regulated_safety_one_approved_medical_review
                ON regulated_safety_medical_reviews (safety_case_version_id)
                WHERE decision = 'approved';

                ALTER TABLE regulated_susar_snapshots
                ADD CONSTRAINT regulated_susar_decision_clock_check CHECK (
                    (decision = 'susar' AND initial_due_at IS NOT NULL)
                    OR (decision = 'not_susar' AND initial_due_at IS NULL AND follow_up_due_at IS NULL)
                );

                ALTER TABLE regulated_susar_snapshots
                ADD CONSTRAINT regulated_susar_followup_clock_check CHECK (
                    follow_up_due_at IS NULL OR follow_up_due_at > initial_due_at
                );

                ALTER TABLE regulated_e2b_outbox
                ADD CONSTRAINT regulated_e2b_outbox_status_check
                CHECK (status IN ('pending', 'claimed', 'delivered', 'dead_letter'));

                ALTER TABLE regulated_e2b_outbox
                ADD CONSTRAINT regulated_e2b_outbox_attempts_check
                CHECK (attempts <= max_attempts AND max_attempts BETWEEN 1 AND 20);

                CREATE OR REPLACE FUNCTION validate_profile_b_safety_insert() RETURNS trigger AS $$
                DECLARE
                    expected_sequence integer;
                BEGIN
                    CASE TG_TABLE_NAME
                    WHEN 'regulated_safety_case_versions' THEN
                        PERFORM 1 FROM regulated_safety_cases safety_case
                            WHERE safety_case.id = NEW.safety_case_id AND safety_case.study_id = NEW.study_id FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'safety version case study mismatch';
                        END IF;
                        SELECT COALESCE(MAX(version.version), 0) + 1 INTO expected_sequence
                            FROM regulated_safety_case_versions version WHERE version.safety_case_id = NEW.safety_case_id;
                        IF NEW.version <> expected_sequence OR NEW.schema_version <> 'clinic-safety.v2'
                            OR (NEW.version = 1 AND (NEW.version_type <> 'initial' OR NEW.source_followup_id IS NOT NULL))
                            OR (NEW.version > 1 AND NEW.version_type = 'initial')
                            OR (NEW.source_followup_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM regulated_safety_followups followup
                                WHERE followup.id = NEW.source_followup_id AND followup.safety_case_id = NEW.safety_case_id
                            )) THEN
                            RAISE EXCEPTION 'invalid canonical safety version insert sequence or source scope';
                        END IF;
                    WHEN 'regulated_safety_assessments' THEN
                        IF NEW.assessment_type NOT IN ('investigator','sponsor')
                            OR NEW.causality NOT IN ('not_related','unlikely','possible','probable','definite')
                            OR NEW.expectedness NOT IN ('expected','unexpected','unknown')
                            OR (NEW.serious IS TRUE AND jsonb_array_length(NEW.seriousness_criteria::jsonb) = 0)
                            OR EXISTS (
                                SELECT 1 FROM regulated_safety_assessments assessment
                                WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                                    AND assessment.assessed_by = NEW.assessed_by
                            ) THEN
                            RAISE EXCEPTION 'invalid or non-independent safety assessment insert';
                        END IF;
                    WHEN 'regulated_safety_medical_reviews' THEN
                        PERFORM 1 FROM regulated_safety_case_versions version
                            WHERE version.id = NEW.safety_case_version_id FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'safety version does not exist';
                        END IF;
                        SELECT COALESCE(MAX(review.sequence), 0) + 1 INTO expected_sequence
                            FROM regulated_safety_medical_reviews review
                            WHERE review.safety_case_version_id = NEW.safety_case_version_id;
                        IF NEW.sequence <> expected_sequence OR NEW.decision NOT IN ('approved','rework')
                            OR (SELECT COUNT(DISTINCT assessment.assessment_type)
                                FROM regulated_safety_assessments assessment
                                WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                                    AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                            OR EXISTS (
                                SELECT 1 FROM regulated_safety_assessments assessment
                                WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                                    AND assessment.assessed_by = NEW.reviewed_by
                            ) THEN
                            RAISE EXCEPTION 'invalid or non-independent safety medical review insert';
                        END IF;
                    WHEN 'regulated_susar_snapshots' THEN
                        IF NOT EXISTS (
                                SELECT 1 FROM regulated_safety_case_versions version
                                WHERE version.id = NEW.safety_case_version_id AND version.study_id = NEW.study_id
                            )
                            OR (SELECT COUNT(DISTINCT assessment.assessment_type)
                                FROM regulated_safety_assessments assessment
                                WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                                    AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_safety_medical_reviews review
                                WHERE review.safety_case_version_id = NEW.safety_case_version_id AND review.decision = 'approved'
                            )
                            OR NEW.decision IS DISTINCT FROM (
                                SELECT CASE WHEN assessment.serious IS TRUE
                                        AND assessment.causality IN ('possible','probable','definite')
                                        AND assessment.expectedness = 'unexpected'
                                    THEN 'susar' ELSE 'not_susar' END
                                FROM regulated_safety_assessments assessment
                                WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                                    AND assessment.assessment_type = 'sponsor'
                            ) THEN
                            RAISE EXCEPTION 'invalid SUSAR snapshot source state or study scope';
                        END IF;
                    WHEN 'regulated_e2b_transmissions' THEN
                        IF NEW.status <> 'draft' OR NEW.attempts <> 0 OR NEW.next_attempt_at IS NOT NULL
                            OR NEW.last_error IS NOT NULL OR NEW.ack_code IS NOT NULL OR NEW.ack_message IS NOT NULL
                            OR NEW.acknowledged_at IS NOT NULL OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NEW.queued_by IS NOT NULL OR NEW.queued_at IS NOT NULL
                            OR NEW.safety_case_version_id IS NULL OR NEW.susar_snapshot_id IS NULL
                            OR NEW.source_snapshot_sha256 IS NULL
                            OR NEW.validation_status IS DISTINCT FROM 'local_structural_only'
                            OR NEW.validator_profile IS NULL OR NEW.validator_version IS NULL OR NEW.validation_report IS NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_safety_cases safety_case
                                WHERE safety_case.id = NEW.safety_case_id AND safety_case.study_id = NEW.study_id
                            )
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_safety_case_versions version
                                WHERE version.id = NEW.safety_case_version_id AND version.study_id = NEW.study_id
                                    AND version.safety_case_id = NEW.safety_case_id
                            )
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_susar_snapshots snapshot
                                WHERE snapshot.id = NEW.susar_snapshot_id AND snapshot.study_id = NEW.study_id
                                    AND snapshot.safety_case_version_id = NEW.safety_case_version_id AND snapshot.decision = 'susar'
                                    AND snapshot.payload_sha256 = NEW.source_snapshot_sha256
                            ) THEN
                            RAISE EXCEPTION 'invalid E2B transmission insert state or safety source scope';
                        END IF;
                    WHEN 'regulated_e2b_outbox' THEN
                        PERFORM 1 FROM regulated_e2b_transmissions transmission
                            WHERE transmission.id = NEW.transmission_id AND transmission.status = 'queued'
                                AND transmission.safety_case_version_id IS NOT NULL
                                AND transmission.susar_snapshot_id IS NOT NULL
                                AND transmission.source_snapshot_sha256 IS NOT NULL FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'invalid E2B outbox insert state or sequence';
                        END IF;
                        SELECT COALESCE(MAX(outbox.sequence), 0) + 1 INTO expected_sequence
                            FROM regulated_e2b_outbox outbox WHERE outbox.transmission_id = NEW.transmission_id;
                        IF NEW.sequence <> expected_sequence OR NEW.status <> 'pending' OR NEW.attempts <> 0
                            OR NEW.claimed_at IS NOT NULL OR NEW.lease_expires_at IS NOT NULL
                            OR NEW.claim_token_sha256 IS NOT NULL OR NEW.claimed_by_adapter IS NOT NULL
                            OR NEW.last_error IS NOT NULL OR NEW.delivered_at IS NOT NULL OR NEW.dead_lettered_at IS NOT NULL THEN
                            RAISE EXCEPTION 'invalid E2B outbox insert state or sequence';
                        END IF;
                    WHEN 'regulated_blind_break_requests' THEN
                        IF NEW.status <> 'pending' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NEW.unblinded_at IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_rtms_randomizations randomization
                                WHERE randomization.id = NEW.randomization_id AND randomization.status = 'dispensed'
                            ) THEN
                            RAISE EXCEPTION 'blind break requests must be inserted pending for a blinded allocation';
                        END IF;
                    WHEN 'regulated_pv_reconciliations' THEN
                        IF NEW.status NOT IN ('open','matched') OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR EXISTS (
                                SELECT 1 FROM regulated_study_profiles profile
                                WHERE profile.study_id = NEW.study_id AND profile.status = 'active'
                                    AND profile.profile_code IN ('B','MIXED')
                            ) THEN
                            RAISE EXCEPTION 'PV reconciliation must be inserted unapproved and non-terminal';
                        END IF;
                    END CASE;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_safety_case_versions_insert_gate BEFORE INSERT ON regulated_safety_case_versions FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_safety_assessments_insert_gate BEFORE INSERT ON regulated_safety_assessments FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_safety_medical_reviews_insert_gate BEFORE INSERT ON regulated_safety_medical_reviews FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_susar_snapshots_insert_gate BEFORE INSERT ON regulated_susar_snapshots FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_e2b_transmissions_insert_gate BEFORE INSERT ON regulated_e2b_transmissions FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_e2b_outbox_insert_gate BEFORE INSERT ON regulated_e2b_outbox FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_blind_break_requests_insert_gate BEFORE INSERT ON regulated_blind_break_requests FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();
                CREATE TRIGGER regulated_pv_reconciliations_insert_gate BEFORE INSERT ON regulated_pv_reconciliations FOR EACH ROW EXECUTE FUNCTION validate_profile_b_safety_insert();

                CREATE TRIGGER regulated_safety_case_versions_append_only
                BEFORE UPDATE OR DELETE ON regulated_safety_case_versions
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_safety_assessments_append_only
                BEFORE UPDATE OR DELETE ON regulated_safety_assessments
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_safety_medical_reviews_append_only
                BEFORE UPDATE OR DELETE ON regulated_safety_medical_reviews
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_susar_snapshots_append_only
                BEFORE UPDATE OR DELETE ON regulated_susar_snapshots
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_e2b_adapter_nonces_append_only
                BEFORE UPDATE OR DELETE ON regulated_e2b_adapter_nonces
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_safety_cases_prevent_delete
                BEFORE DELETE ON regulated_safety_cases
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_e2b_transmissions_prevent_delete
                BEFORE DELETE ON regulated_e2b_transmissions
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION protect_regulated_e2b_payload()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.safety_case_version_id IS NULL OR OLD.susar_snapshot_id IS NULL
                        OR OLD.source_snapshot_sha256 IS NULL THEN
                        RAISE EXCEPTION 'legacy E2B transition is disabled; canonical SUSAR source required';
                    END IF;
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.safety_case_id <> OLD.safety_case_id
                        OR NEW.safety_followup_id IS DISTINCT FROM OLD.safety_followup_id
                        OR NEW.safety_case_version_id IS DISTINCT FROM OLD.safety_case_version_id
                        OR NEW.susar_snapshot_id IS DISTINCT FROM OLD.susar_snapshot_id
                        OR NEW.message_identifier <> OLD.message_identifier
                        OR NEW.report_type <> OLD.report_type
                        OR NEW.receiver_identifier <> OLD.receiver_identifier
                        OR NEW.payload_xml <> OLD.payload_xml
                        OR NEW.payload_sha256 <> OLD.payload_sha256
                        OR NEW.source_snapshot_sha256 IS DISTINCT FROM OLD.source_snapshot_sha256
                        OR NEW.validation_status <> OLD.validation_status
                        OR NEW.validator_profile IS DISTINCT FROM OLD.validator_profile
                        OR NEW.validator_version IS DISTINCT FROM OLD.validator_version
                        OR NEW.validation_report IS DISTINCT FROM OLD.validation_report
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                        RAISE EXCEPTION 'E2B payload evidence is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_regulated_pv_reconciliation()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'PV reconciliation evidence is append-only';
                    END IF;
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.period_from <> OLD.period_from
                        OR NEW.period_to <> OLD.period_to
                        OR NEW.external_source <> OLD.external_source
                        OR NEW.edc_case_count <> OLD.edc_case_count
                        OR NEW.external_case_count <> OLD.external_case_count
                        OR NEW.discrepancies::text <> OLD.discrepancies::text
                        OR NEW.evidence_sha256 <> OLD.evidence_sha256
                        OR NEW.performed_by IS DISTINCT FROM OLD.performed_by THEN
                        RAISE EXCEPTION 'PV reconciliation source snapshot is immutable';
                    END IF;
                    IF OLD.status <> 'matched' OR NEW.status <> 'approved'
                        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL
                        OR NEW.approved_by = OLD.performed_by
                        OR EXISTS (
                            SELECT 1 FROM regulated_study_profiles profile
                            WHERE profile.study_id = OLD.study_id AND profile.status = 'active'
                                AND profile.profile_code IN ('B','MIXED')
                        ) THEN
                        RAISE EXCEPTION 'PV reconciliation requires independent controlled approval';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_pv_reconciliations_controlled
                BEFORE UPDATE OR DELETE ON regulated_pv_reconciliations
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_pv_reconciliation();

                CREATE OR REPLACE FUNCTION protect_regulated_rtms_kit()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM kits are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id
                        OR NEW.kit_code <> OLD.kit_code OR NEW.blinded_label <> OLD.blinded_label
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.lot_number IS DISTINCT FROM OLD.lot_number
                        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at THEN
                        RAISE EXCEPTION 'RTSM kit definition is immutable';
                    END IF;
                    IF NOT (
                        (OLD.status = 'available' AND NEW.status IN ('dispensed', 'destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed')
                    ) THEN RAISE EXCEPTION 'invalid RTSM kit lifecycle transition'; END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_rtms_kits_controlled
                BEFORE UPDATE OR DELETE ON regulated_rtms_kits
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_rtms_kit();

                CREATE OR REPLACE FUNCTION protect_regulated_rtms_randomization()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM allocations are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.subject_id <> OLD.subject_id
                        OR NEW.study_site_id <> OLD.study_site_id OR NEW.kit_id <> OLD.kit_id
                        OR NEW.randomization_number <> OLD.randomization_number OR NEW.stratification <> OLD.stratification
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.allocation_method <> OLD.allocation_method
                        OR NEW.randomized_at <> OLD.randomized_at OR NEW.randomized_by IS DISTINCT FROM OLD.randomized_by
                        OR OLD.status <> 'dispensed' OR NEW.status <> 'unblinded' THEN
                        RAISE EXCEPTION 'RTSM allocation is immutable except controlled unblinding';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_rtms_randomizations_controlled
                BEFORE UPDATE OR DELETE ON regulated_rtms_randomizations
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_rtms_randomization();

                CREATE UNIQUE INDEX regulated_blind_break_one_pending
                ON regulated_blind_break_requests (randomization_id) WHERE status = 'pending';
                CREATE UNIQUE INDEX regulated_blind_break_one_approved
                ON regulated_blind_break_requests (randomization_id) WHERE status = 'approved';

                CREATE OR REPLACE FUNCTION protect_regulated_blind_break()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'blind break evidence is append-only'; END IF;
                    IF NEW.randomization_id <> OLD.randomization_id OR NEW.reason <> OLD.reason
                        OR NEW.requested_by IS DISTINCT FROM OLD.requested_by
                        OR OLD.status <> 'pending' OR NEW.status <> 'approved'
                        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.unblinded_at IS NULL
                        OR NEW.approved_by = OLD.requested_by THEN
                        RAISE EXCEPTION 'invalid planned blind break transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_blind_break_requests_controlled
                BEFORE UPDATE OR DELETE ON regulated_blind_break_requests
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_blind_break();

                CREATE OR REPLACE FUNCTION protect_regulated_e2b_outbox()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'E2B outbox evidence is append-only'; END IF;
                    IF NEW.transmission_id <> OLD.transmission_id OR NEW.sequence <> OLD.sequence
                        OR NEW.idempotency_key <> OLD.idempotency_key OR NEW.max_attempts <> OLD.max_attempts THEN
                        RAISE EXCEPTION 'E2B outbox definition is immutable';
                    END IF;
                    IF OLD.status = 'delivered' OR OLD.status = 'dead_letter' THEN
                        RAISE EXCEPTION 'terminal E2B outbox item is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_e2b_outbox_controlled
                BEFORE UPDATE OR DELETE ON regulated_e2b_outbox
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_e2b_outbox();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX regulated_safety_one_approved_medical_review ON regulated_safety_medical_reviews (safety_case_version_id) WHERE decision = 'approved'");
            DB::statement("CREATE UNIQUE INDEX regulated_blind_break_one_pending ON regulated_blind_break_requests (randomization_id) WHERE status = 'pending'");
            DB::statement("CREATE UNIQUE INDEX regulated_blind_break_one_approved ON regulated_blind_break_requests (randomization_id) WHERE status = 'approved'");

            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_safety_case_versions_insert_gate BEFORE INSERT ON regulated_safety_case_versions
                WHEN NOT EXISTS (SELECT 1 FROM regulated_safety_cases safety_case
                        WHERE safety_case.id = NEW.safety_case_id AND safety_case.study_id = NEW.study_id)
                    OR NEW.version <> COALESCE((SELECT MAX(version.version) FROM regulated_safety_case_versions version
                        WHERE version.safety_case_id = NEW.safety_case_id), 0) + 1
                    OR NEW.schema_version <> 'clinic-safety.v2'
                    OR (NEW.version = 1 AND (NEW.version_type <> 'initial' OR NEW.source_followup_id IS NOT NULL))
                    OR (NEW.version > 1 AND NEW.version_type = 'initial')
                    OR (NEW.source_followup_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM regulated_safety_followups followup
                        WHERE followup.id = NEW.source_followup_id AND followup.safety_case_id = NEW.safety_case_id))
                BEGIN SELECT RAISE(ABORT, 'invalid canonical safety version insert sequence or source scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_safety_assessments_insert_gate BEFORE INSERT ON regulated_safety_assessments
                WHEN NEW.assessment_type NOT IN ('investigator','sponsor')
                    OR NEW.causality NOT IN ('not_related','unlikely','possible','probable','definite')
                    OR NEW.expectedness NOT IN ('expected','unexpected','unknown')
                    OR json_valid(NEW.seriousness_criteria) = 0
                    OR (NEW.serious = 1 AND json_array_length(NEW.seriousness_criteria) = 0)
                    OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                        WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                            AND assessment.assessed_by = NEW.assessed_by)
                BEGIN SELECT RAISE(ABORT, 'invalid or non-independent safety assessment insert'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_safety_medical_reviews_insert_gate BEFORE INSERT ON regulated_safety_medical_reviews
                WHEN NEW.sequence <> COALESCE((SELECT MAX(review.sequence) FROM regulated_safety_medical_reviews review
                        WHERE review.safety_case_version_id = NEW.safety_case_version_id), 0) + 1
                    OR NEW.decision NOT IN ('approved','rework')
                    OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                        WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                            AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                    OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                        WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                            AND assessment.assessed_by = NEW.reviewed_by)
                BEGIN SELECT RAISE(ABORT, 'invalid or non-independent safety medical review insert'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_susar_snapshots_insert_gate BEFORE INSERT ON regulated_susar_snapshots
                WHEN NOT EXISTS (SELECT 1 FROM regulated_safety_case_versions version
                        WHERE version.id = NEW.safety_case_version_id AND version.study_id = NEW.study_id)
                    OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                        WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                            AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                    OR NOT EXISTS (SELECT 1 FROM regulated_safety_medical_reviews review
                        WHERE review.safety_case_version_id = NEW.safety_case_version_id AND review.decision = 'approved')
                    OR NEW.decision IS NOT (SELECT CASE WHEN assessment.serious = 1
                                AND assessment.causality IN ('possible','probable','definite')
                                AND assessment.expectedness = 'unexpected'
                            THEN 'susar' ELSE 'not_susar' END
                        FROM regulated_safety_assessments assessment
                        WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                            AND assessment.assessment_type = 'sponsor')
                BEGIN SELECT RAISE(ABORT, 'invalid SUSAR snapshot source state or study scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_e2b_transmissions_insert_gate BEFORE INSERT ON regulated_e2b_transmissions
                WHEN NEW.status <> 'draft' OR NEW.attempts <> 0 OR NEW.next_attempt_at IS NOT NULL OR NEW.last_error IS NOT NULL
                    OR NEW.ack_code IS NOT NULL OR NEW.ack_message IS NOT NULL OR NEW.acknowledged_at IS NOT NULL
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.queued_by IS NOT NULL OR NEW.queued_at IS NOT NULL
                    OR NEW.safety_case_version_id IS NULL OR NEW.susar_snapshot_id IS NULL OR NEW.source_snapshot_sha256 IS NULL
                    OR NEW.validation_status IS NOT 'local_structural_only'
                    OR NEW.validator_profile IS NULL OR NEW.validator_version IS NULL OR NEW.validation_report IS NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_safety_cases safety_case
                        WHERE safety_case.id = NEW.safety_case_id AND safety_case.study_id = NEW.study_id)
                    OR NOT EXISTS (SELECT 1 FROM regulated_safety_case_versions version
                        WHERE version.id = NEW.safety_case_version_id AND version.study_id = NEW.study_id
                            AND version.safety_case_id = NEW.safety_case_id)
                    OR NOT EXISTS (SELECT 1 FROM regulated_susar_snapshots snapshot
                        WHERE snapshot.id = NEW.susar_snapshot_id AND snapshot.study_id = NEW.study_id
                            AND snapshot.safety_case_version_id = NEW.safety_case_version_id AND snapshot.decision = 'susar'
                            AND snapshot.payload_sha256 = NEW.source_snapshot_sha256)
                BEGIN SELECT RAISE(ABORT, 'invalid E2B transmission insert state or safety source scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_e2b_outbox_insert_gate BEFORE INSERT ON regulated_e2b_outbox
                WHEN NEW.sequence <> COALESCE((SELECT MAX(outbox.sequence) FROM regulated_e2b_outbox outbox
                        WHERE outbox.transmission_id = NEW.transmission_id), 0) + 1
                    OR NEW.status <> 'pending' OR NEW.attempts <> 0 OR NEW.claimed_at IS NOT NULL
                    OR NEW.lease_expires_at IS NOT NULL OR NEW.claim_token_sha256 IS NOT NULL
                    OR NEW.claimed_by_adapter IS NOT NULL OR NEW.last_error IS NOT NULL
                    OR NEW.delivered_at IS NOT NULL OR NEW.dead_lettered_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_e2b_transmissions transmission
                        WHERE transmission.id = NEW.transmission_id AND transmission.status = 'queued'
                            AND transmission.safety_case_version_id IS NOT NULL
                            AND transmission.susar_snapshot_id IS NOT NULL
                            AND transmission.source_snapshot_sha256 IS NOT NULL)
                BEGIN SELECT RAISE(ABORT, 'invalid E2B outbox insert state or sequence'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_blind_break_requests_insert_gate BEFORE INSERT ON regulated_blind_break_requests
                WHEN NEW.status <> 'pending' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.unblinded_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_rtms_randomizations randomization
                        WHERE randomization.id = NEW.randomization_id AND randomization.status = 'dispensed')
                BEGIN SELECT RAISE(ABORT, 'blind break requests must be inserted pending for a blinded allocation'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliations_insert_gate BEFORE INSERT ON regulated_pv_reconciliations
                WHEN NEW.status NOT IN ('open','matched') OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR EXISTS (SELECT 1 FROM regulated_study_profiles profile
                        WHERE profile.study_id = NEW.study_id AND profile.status = 'active'
                            AND profile.profile_code IN ('B','MIXED'))
                BEGIN SELECT RAISE(ABORT, 'PV reconciliation must be inserted unapproved and non-terminal'); END
                SQL);

            foreach ([
                'regulated_safety_case_versions',
                'regulated_safety_assessments',
                'regulated_safety_medical_reviews',
                'regulated_susar_snapshots',
                'regulated_e2b_adapter_nonces',
            ] as $table) {
                DB::statement("CREATE TRIGGER {$table}_prevent_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END");
                DB::statement("CREATE TRIGGER {$table}_prevent_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END");
            }

            DB::statement("CREATE TRIGGER regulated_safety_cases_prevent_delete BEFORE DELETE ON regulated_safety_cases BEGIN SELECT RAISE(ABORT, 'safety evidence is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_safety_cases_protect_initial
                BEFORE UPDATE ON regulated_safety_cases
                WHEN NEW.study_id IS NOT OLD.study_id
                    OR NEW.safety_event_id IS NOT OLD.safety_event_id
                    OR NEW.subject_id IS NOT OLD.subject_id
                    OR NEW.case_number IS NOT OLD.case_number
                    OR NEW.sponsor_awareness_at IS NOT OLD.sponsor_awareness_at
                    OR NEW.initial_due_at IS NOT OLD.initial_due_at
                    OR NEW.deadline_policy_version IS NOT OLD.deadline_policy_version
                    OR NEW.initial_snapshot IS NOT OLD.initial_snapshot
                    OR NEW.payload_sha256 IS NOT OLD.payload_sha256
                    OR NEW.created_by IS NOT OLD.created_by
                BEGIN SELECT RAISE(ABORT, 'initial safety evidence is immutable'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_e2b_transmissions_prevent_delete BEFORE DELETE ON regulated_e2b_transmissions BEGIN SELECT RAISE(ABORT, 'E2B evidence is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_e2b_transmissions_protect_payload
                BEFORE UPDATE ON regulated_e2b_transmissions
                WHEN OLD.safety_case_version_id IS NULL OR OLD.susar_snapshot_id IS NULL OR OLD.source_snapshot_sha256 IS NULL
                    OR NEW.study_id IS NOT OLD.study_id
                    OR NEW.safety_case_id IS NOT OLD.safety_case_id
                    OR NEW.safety_followup_id IS NOT OLD.safety_followup_id
                    OR NEW.safety_case_version_id IS NOT OLD.safety_case_version_id
                    OR NEW.susar_snapshot_id IS NOT OLD.susar_snapshot_id
                    OR NEW.message_identifier IS NOT OLD.message_identifier
                    OR NEW.report_type IS NOT OLD.report_type
                    OR NEW.receiver_identifier IS NOT OLD.receiver_identifier
                    OR NEW.payload_xml IS NOT OLD.payload_xml
                    OR NEW.payload_sha256 IS NOT OLD.payload_sha256
                    OR NEW.source_snapshot_sha256 IS NOT OLD.source_snapshot_sha256
                    OR NEW.validation_status IS NOT OLD.validation_status
                    OR NEW.validator_profile IS NOT OLD.validator_profile
                    OR NEW.validator_version IS NOT OLD.validator_version
                    OR NEW.validation_report IS NOT OLD.validation_report
                    OR NEW.created_by IS NOT OLD.created_by
                BEGIN SELECT RAISE(ABORT, 'E2B payload evidence is immutable'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_pv_reconciliations_prevent_delete BEFORE DELETE ON regulated_pv_reconciliations BEGIN SELECT RAISE(ABORT, 'PV reconciliation is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliations_controlled_update
                BEFORE UPDATE ON regulated_pv_reconciliations
                WHEN OLD.status <> 'matched' OR NEW.status <> 'approved'
                    OR EXISTS (SELECT 1 FROM regulated_study_profiles profile
                        WHERE profile.study_id = OLD.study_id AND profile.status = 'active'
                            AND profile.profile_code IN ('B','MIXED'))
                    OR NEW.study_id IS NOT OLD.study_id
                    OR NEW.period_from IS NOT OLD.period_from
                    OR NEW.period_to IS NOT OLD.period_to
                    OR NEW.external_source IS NOT OLD.external_source
                    OR NEW.edc_case_count IS NOT OLD.edc_case_count
                    OR NEW.external_case_count IS NOT OLD.external_case_count
                    OR NEW.discrepancies IS NOT OLD.discrepancies
                    OR NEW.evidence_sha256 IS NOT OLD.evidence_sha256
                    OR NEW.performed_by IS NOT OLD.performed_by
                    OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL
                    OR NEW.approved_by = OLD.performed_by
                BEGIN SELECT RAISE(ABORT, 'invalid PV reconciliation transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_randomizations_prevent_delete BEFORE DELETE ON regulated_rtms_randomizations BEGIN SELECT RAISE(ABORT, 'RTSM allocation is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_randomizations_controlled_update
                BEFORE UPDATE ON regulated_rtms_randomizations
                WHEN OLD.status <> 'dispensed' OR NEW.status <> 'unblinded'
                    OR NEW.study_id IS NOT OLD.study_id OR NEW.subject_id IS NOT OLD.subject_id
                    OR NEW.study_site_id IS NOT OLD.study_site_id OR NEW.kit_id IS NOT OLD.kit_id
                    OR NEW.randomization_number IS NOT OLD.randomization_number
                    OR NEW.stratification IS NOT OLD.stratification OR NEW.treatment_arm IS NOT OLD.treatment_arm
                    OR NEW.allocation_method IS NOT OLD.allocation_method OR NEW.randomized_at IS NOT OLD.randomized_at
                    OR NEW.randomized_by IS NOT OLD.randomized_by
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM allocation transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_kits_prevent_delete BEFORE DELETE ON regulated_rtms_kits BEGIN SELECT RAISE(ABORT, 'RTSM kit is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_kits_controlled_update
                BEFORE UPDATE ON regulated_rtms_kits
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
                    OR NEW.kit_code IS NOT OLD.kit_code OR NEW.blinded_label IS NOT OLD.blinded_label
                    OR NEW.treatment_arm IS NOT OLD.treatment_arm OR NEW.lot_number IS NOT OLD.lot_number
                    OR NEW.expires_at IS NOT OLD.expires_at
                    OR NOT ((OLD.status = 'available' AND NEW.status IN ('dispensed','destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed'))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM kit transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_blind_break_requests_prevent_delete BEFORE DELETE ON regulated_blind_break_requests BEGIN SELECT RAISE(ABORT, 'blind break evidence is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_blind_break_requests_controlled_update
                BEFORE UPDATE ON regulated_blind_break_requests
                WHEN NEW.randomization_id IS NOT OLD.randomization_id OR NEW.reason IS NOT OLD.reason
                    OR NEW.requested_by IS NOT OLD.requested_by OR OLD.status <> 'pending' OR NEW.status <> 'approved'
                    OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.unblinded_at IS NULL
                    OR NEW.approved_by = OLD.requested_by
                BEGIN SELECT RAISE(ABORT, 'invalid planned blind break transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_e2b_outbox_prevent_delete BEFORE DELETE ON regulated_e2b_outbox BEGIN SELECT RAISE(ABORT, 'E2B outbox evidence is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_e2b_outbox_definition_update
                BEFORE UPDATE ON regulated_e2b_outbox
                WHEN NEW.transmission_id IS NOT OLD.transmission_id
                    OR NEW.sequence IS NOT OLD.sequence
                    OR NEW.idempotency_key IS NOT OLD.idempotency_key
                    OR NEW.max_attempts IS NOT OLD.max_attempts
                BEGIN SELECT RAISE(ABORT, 'E2B outbox definition is immutable'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_e2b_outbox_terminal_update BEFORE UPDATE ON regulated_e2b_outbox WHEN OLD.status IN ('delivered','dead_letter') BEGIN SELECT RAISE(ABORT, 'terminal E2B outbox item is immutable'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_safety_cases_prevent_delete ON regulated_safety_cases;
                DROP TRIGGER IF EXISTS regulated_e2b_transmissions_prevent_delete ON regulated_e2b_transmissions;
                DROP TRIGGER IF EXISTS regulated_pv_reconciliations_controlled ON regulated_pv_reconciliations;
                DROP TRIGGER IF EXISTS regulated_rtms_kits_controlled ON regulated_rtms_kits;
                DROP TRIGGER IF EXISTS regulated_rtms_randomizations_controlled ON regulated_rtms_randomizations;
                DROP TRIGGER IF EXISTS regulated_blind_break_requests_controlled ON regulated_blind_break_requests;
                DROP INDEX IF EXISTS regulated_blind_break_one_pending;
                DROP INDEX IF EXISTS regulated_blind_break_one_approved;
                DROP FUNCTION IF EXISTS validate_profile_b_safety_insert() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_e2b_outbox() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_blind_break() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_rtms_randomization() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_rtms_kit() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_pv_reconciliation() CASCADE;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach ([
                'regulated_safety_case_versions_insert_gate',
                'regulated_safety_assessments_insert_gate',
                'regulated_safety_medical_reviews_insert_gate',
                'regulated_susar_snapshots_insert_gate',
                'regulated_e2b_transmissions_insert_gate',
                'regulated_e2b_outbox_insert_gate',
                'regulated_blind_break_requests_insert_gate',
                'regulated_pv_reconciliations_insert_gate',
                'regulated_safety_cases_prevent_delete',
                'regulated_safety_cases_protect_initial',
                'regulated_e2b_transmissions_prevent_delete',
                'regulated_e2b_transmissions_protect_payload',
                'regulated_pv_reconciliations_prevent_delete',
                'regulated_pv_reconciliations_controlled_update',
                'regulated_rtms_randomizations_prevent_delete',
                'regulated_rtms_randomizations_controlled_update',
                'regulated_rtms_kits_prevent_delete',
                'regulated_rtms_kits_controlled_update',
                'regulated_blind_break_requests_prevent_delete',
                'regulated_blind_break_requests_controlled_update',
            ] as $trigger) {
                DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
            }

            DB::statement('DROP INDEX IF EXISTS regulated_blind_break_one_pending');
            DB::statement('DROP INDEX IF EXISTS regulated_blind_break_one_approved');
        }

        Schema::dropIfExists('regulated_e2b_adapter_nonces');
        Schema::dropIfExists('regulated_e2b_outbox');

        Schema::table('regulated_e2b_transmissions', function (Blueprint $table): void {
            $table->dropUnique('regulated_e2b_susar_receiver_report_unique');
            $table->dropConstrainedForeignId('susar_snapshot_id');
            $table->dropConstrainedForeignId('safety_case_version_id');
            $table->dropColumn([
                'source_snapshot_sha256', 'validation_status', 'validator_profile',
                'validator_version', 'validation_report',
            ]);
        });

        Schema::dropIfExists('regulated_susar_snapshots');
        Schema::dropIfExists('regulated_safety_medical_reviews');
        Schema::dropIfExists('regulated_safety_assessments');
        Schema::dropIfExists('regulated_safety_case_versions');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_regulated_e2b_payload()
                RETURNS trigger AS $$
                BEGIN
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.safety_case_id <> OLD.safety_case_id
                        OR NEW.safety_followup_id IS DISTINCT FROM OLD.safety_followup_id
                        OR NEW.message_identifier <> OLD.message_identifier
                        OR NEW.report_type <> OLD.report_type
                        OR NEW.receiver_identifier <> OLD.receiver_identifier
                        OR NEW.payload_xml <> OLD.payload_xml
                        OR NEW.payload_sha256 <> OLD.payload_sha256
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                        RAISE EXCEPTION 'E2B payload evidence is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                SQL);
        }
    }
};
