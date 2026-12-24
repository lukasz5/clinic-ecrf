<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table): void {
            $table->unique(['id', 'study_id', 'study_site_id'], 'subjects_id_study_site_unique');
        });
        Schema::table('safety_events', function (Blueprint $table): void {
            $table->unique(['id', 'subject_id'], 'safety_events_id_subject_unique');
        });

        Schema::create('regulated_study_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('profile_code')->default('A');
            $table->json('features');
            $table->string('status')->default('draft');
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'version']);
            $table->index(['study_id', 'status']);
        });

        Schema::create('regulated_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope');
            $table->string('status')->default('pending');
            $table->boolean('is_active')->default(false);
            $table->text('training_evidence_reference');
            $table->timestamp('training_confirmed_at')->nullable();
            $table->foreignId('training_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'user_id', 'study_site_id', 'scope'], 'regulated_grant_scope_unique');
            $table->index(['study_id', 'scope', 'status', 'is_active']);
            $table->foreign(['study_site_id', 'study_id'], 'regulated_grant_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('regulated_safety_cases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('safety_event_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->string('case_number');
            $table->string('classification');
            $table->string('causality');
            $table->string('expectedness');
            $table->string('outcome');
            $table->json('seriousness_criteria')->nullable();
            $table->timestamp('sponsor_awareness_at');
            $table->timestamp('initial_due_at');
            $table->string('deadline_policy_version');
            $table->timestamp('initial_finalized_at')->nullable();
            $table->timestamp('next_follow_up_due_at')->nullable();
            $table->timestamp('last_follow_up_at')->nullable();
            $table->string('status')->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->text('initial_snapshot');
            $table->string('payload_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'case_number']);
            $table->unique(['id', 'study_id'], 'regulated_safety_id_study_unique');
            $table->index(['study_id', 'status', 'initial_due_at']);
            $table->foreign(['subject_id', 'study_id'], 'regulated_safety_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['safety_event_id', 'subject_id'], 'regulated_safety_event_subject_fk')
                ->references(['id', 'subject_id'])->on('safety_events')->restrictOnDelete();
        });

        Schema::create('regulated_safety_followups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('safety_case_id')->constrained('regulated_safety_cases')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->timestamp('information_received_at');
            $table->text('narrative');
            $table->string('causality');
            $table->string('expectedness');
            $table->string('outcome');
            $table->json('source_references')->nullable();
            $table->timestamp('due_at');
            $table->string('deadline_policy_version');
            $table->timestamp('finalized_at')->nullable();
            $table->string('payload_sha256', 64);
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['safety_case_id', 'sequence']);
            $table->unique(['id', 'safety_case_id'], 'regulated_followup_id_case_unique');
        });

        Schema::create('regulated_pv_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('external_source');
            $table->unsignedInteger('edc_case_count');
            $table->unsignedInteger('external_case_count');
            $table->json('discrepancies');
            $table->string('status')->default('open');
            $table->string('evidence_sha256', 64);
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status', 'period_to']);
        });

        Schema::create('regulated_e2b_transmissions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('safety_case_id')->constrained('regulated_safety_cases')->restrictOnDelete();
            $table->foreignId('safety_followup_id')->nullable()->constrained('regulated_safety_followups')->restrictOnDelete();
            $table->string('message_identifier')->unique();
            $table->string('report_type');
            $table->string('receiver_identifier');
            $table->text('payload_xml');
            $table->string('payload_sha256', 64);
            $table->string('status')->default('draft');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->string('ack_code')->nullable();
            $table->text('ack_message')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('queued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('queued_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status', 'next_attempt_at']);
            $table->foreign(['safety_case_id', 'study_id'], 'regulated_e2b_case_study_fk')
                ->references(['id', 'study_id'])->on('regulated_safety_cases')->restrictOnDelete();
            $table->foreign(['safety_followup_id', 'safety_case_id'], 'regulated_e2b_followup_case_fk')
                ->references(['id', 'safety_case_id'])->on('regulated_safety_followups')->restrictOnDelete();
        });

        Schema::create('regulated_e2b_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('transmission_id')->constrained('regulated_e2b_transmissions')->restrictOnDelete();
            $table->string('receipt_type');
            $table->unsignedInteger('sequence');
            $table->string('adapter_identifier');
            $table->string('nonce')->unique();
            $table->timestamp('signed_at');
            $table->string('request_body_sha256', 64);
            $table->string('signature_sha256', 64);
            $table->text('receipt_payload');
            $table->string('receipt_sha256', 64)->unique();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['transmission_id', 'receipt_type', 'sequence'], 'regulated_e2b_receipt_sequence_unique');
        });

        Schema::create('regulated_rtms_kits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kit_code');
            $table->string('blinded_label');
            $table->text('treatment_arm');
            $table->string('lot_number')->nullable();
            $table->date('expires_at')->nullable();
            $table->string('status')->default('available');
            $table->timestamps();
            $table->unique(['study_id', 'kit_code']);
            $table->unique(['id', 'study_id', 'study_site_id'], 'regulated_kit_id_study_site_unique');
            $table->index(['study_id', 'study_site_id', 'status']);
            $table->foreign(['study_site_id', 'study_id'], 'regulated_kit_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('regulated_rtms_randomizations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('kit_id')->constrained('regulated_rtms_kits')->restrictOnDelete();
            $table->string('randomization_number');
            $table->text('stratification');
            $table->text('treatment_arm');
            $table->string('allocation_method')->default('fefo_dispensing_not_randomization');
            $table->string('status')->default('assigned');
            $table->timestamp('randomized_at');
            $table->foreignId('randomized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'randomization_number']);
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'regulated_allocation_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['kit_id', 'study_id', 'study_site_id'], 'regulated_allocation_kit_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('regulated_rtms_kits')->restrictOnDelete();
        });

        Schema::create('regulated_blind_break_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('randomization_id')->constrained('regulated_rtms_randomizations')->restrictOnDelete();
            $table->text('reason');
            $table->string('status')->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('unblinded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('regulated_imp_accountability', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('kit_id')->constrained('regulated_rtms_kits')->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action');
            $table->decimal('quantity', 12, 3);
            $table->decimal('balance_after', 12, 3);
            $table->text('reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['kit_id', 'sequence']);
            $table->index(['study_id', 'kit_id', 'recorded_at']);
            $table->foreign(['kit_id', 'study_id', 'study_site_id'], 'regulated_imp_kit_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('regulated_rtms_kits')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'regulated_imp_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('regulated_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->string('device_identifier');
            $table->string('udi_di')->nullable();
            $table->string('name');
            $table->string('model')->nullable();
            $table->string('version')->nullable();
            $table->string('manufacturer');
            $table->string('risk_class')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'device_identifier']);
            $table->unique(['id', 'study_id', 'study_site_id'], 'regulated_device_id_study_site_unique');
            $table->foreign(['study_site_id', 'study_id'], 'regulated_device_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('regulated_device_incidents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->constrained('regulated_devices')->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->string('incident_number');
            $table->string('type');
            $table->text('description');
            $table->string('severity');
            $table->boolean('serious')->default(false);
            $table->string('causality')->nullable();
            $table->string('reportability')->default('pending_assessment');
            $table->timestamp('occurred_at');
            $table->timestamp('awareness_at');
            $table->timestamp('vigilance_due_at')->nullable();
            $table->string('deadline_policy_version');
            $table->timestamp('reported_at')->nullable();
            $table->string('status')->default('open');
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'incident_number']);
            $table->index(['study_id', 'status', 'vigilance_due_at']);
            $table->foreign(['device_id', 'study_id', 'study_site_id'], 'regulated_incident_device_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('regulated_devices')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'regulated_incident_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('regulated_device_accountability', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->constrained('regulated_devices')->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('unit_identifier');
            $table->unsignedInteger('sequence');
            $table->string('action');
            $table->text('condition_notes')->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['device_id', 'unit_identifier', 'sequence'], 'regulated_device_unit_sequence_unique');
            $table->index(['study_id', 'device_id', 'unit_identifier']);
            $table->foreign(['device_id', 'study_id', 'study_site_id'], 'regulated_accountability_device_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('regulated_devices')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'regulated_accountability_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('regulated_analyzers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('analyzer_identifier');
            $table->string('manufacturer');
            $table->string('model');
            $table->string('software_version')->nullable();
            $table->timestamp('last_calibrated_at')->nullable();
            $table->string('calibration_evidence_sha256', 64)->nullable();
            $table->string('status')->default('qualified');
            $table->timestamps();
            $table->unique(['study_id', 'analyzer_identifier']);
            $table->unique(['id', 'study_id'], 'regulated_analyzer_id_study_unique');
            $table->foreign(['study_site_id', 'study_id'], 'regulated_analyzer_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('regulated_specimens', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->string('accession_number');
            $table->string('specimen_type');
            $table->timestamp('collected_at');
            $table->string('status')->default('collected');
            $table->string('custody_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'accession_number']);
            $table->unique(['id', 'study_id', 'study_site_id'], 'regulated_specimen_id_study_site_unique');
            $table->index(['study_id', 'subject_id', 'status']);
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'regulated_specimen_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('regulated_specimen_chain', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->string('event_type');
            $table->string('from_location')->nullable();
            $table->string('to_location');
            $table->string('custodian');
            $table->decimal('temperature_c', 6, 2)->nullable();
            $table->timestamp('occurred_at');
            $table->text('notes')->nullable();
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['specimen_id', 'occurred_at']);
        });

        Schema::create('regulated_performance_results', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->foreignId('analyzer_id')->constrained('regulated_analyzers')->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->string('endpoint_code');
            $table->unsignedSmallInteger('replicate')->default(1);
            $table->string('assay_name');
            $table->text('result_value')->nullable();
            $table->string('unit')->nullable();
            $table->string('interpretation')->nullable();
            $table->string('validity');
            $table->string('invalid_reason')->nullable();
            $table->string('source_message_identifier')->nullable();
            $table->string('source_payload_sha256', 64);
            $table->timestamp('measured_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['specimen_id', 'endpoint_code', 'replicate'], 'regulated_result_endpoint_replicate_unique');
            $table->index(['study_id', 'validity', 'measured_at']);
            $table->foreign(['specimen_id', 'study_id', 'study_site_id'], 'regulated_result_specimen_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
            $table->foreign(['analyzer_id', 'study_id'], 'regulated_result_analyzer_study_fk')
                ->references(['id', 'study_id'])->on('regulated_analyzers')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX regulated_grant_global_unique
                ON regulated_access_grants (study_id, user_id, scope)
                WHERE study_site_id IS NULL;

                CREATE UNIQUE INDEX regulated_profile_one_active
                ON regulated_study_profiles (study_id)
                WHERE status = 'active';

                CREATE UNIQUE INDEX regulated_profile_one_draft
                ON regulated_study_profiles (study_id)
                WHERE status = 'draft';

                ALTER TABLE regulated_imp_accountability
                ADD CONSTRAINT regulated_imp_action_quantity_check CHECK (
                    balance_after >= 0 AND balance_after <= 1
                    AND (
                        (action IN ('received', 'returned') AND quantity > 0)
                        OR (action IN ('dispensed', 'destroyed') AND quantity < 0)
                        OR (action = 'reconciled' AND quantity = 0)
                        OR (action = 'correction' AND quantity <> 0)
                    )
                );

                ALTER TABLE regulated_device_accountability
                ADD CONSTRAINT regulated_device_action_subject_check CHECK (
                    action IN ('received', 'assigned', 'used', 'explanted', 'quarantined', 'released', 'returned', 'destroyed')
                    AND (action <> 'received' OR subject_id IS NULL)
                    AND (action NOT IN ('assigned', 'used', 'explanted') OR subject_id IS NOT NULL)
                );

                ALTER TABLE regulated_e2b_receipts
                ADD CONSTRAINT regulated_e2b_receipt_type_check
                CHECK (receipt_type IN ('transport_result', 'acknowledgement'));

                CREATE OR REPLACE FUNCTION protect_regulated_access_grant_lifecycle()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.status = 'pending' AND (
                            NEW.is_active IS TRUE
                            OR NEW.requested_by IS NULL
                            OR NEW.requested_at IS NULL
                            OR NEW.approved_by IS NOT NULL
                            OR NEW.approved_at IS NOT NULL
                            OR NEW.training_confirmed_by IS NOT NULL
                            OR NEW.training_confirmed_at IS NOT NULL
                        ) THEN
                            RAISE EXCEPTION 'pending regulated grant cannot be active or pre-approved';
                        END IF;
                        IF NEW.status = 'active' AND (
                            NEW.is_active IS NOT TRUE
                            OR NEW.requested_by IS NULL
                            OR NEW.requested_at IS NULL
                            OR NEW.approved_by IS NULL
                            OR NEW.approved_at IS NULL
                            OR NEW.training_confirmed_by IS NULL
                            OR NEW.training_confirmed_at IS NULL
                            OR NEW.training_confirmed_by <> NEW.approved_by
                            OR NEW.approved_by = NEW.requested_by
                            OR NEW.approved_by = NEW.user_id
                        ) THEN
                            RAISE EXCEPTION 'active regulated grant requires independent approval';
                        END IF;
                        IF NEW.status NOT IN ('pending', 'active') THEN
                            RAISE EXCEPTION 'unsupported regulated grant status';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'regulated access grants are append-only';
                    END IF;
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.user_id <> OLD.user_id
                        OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id
                        OR NEW.scope <> OLD.scope
                        OR NEW.training_evidence_reference <> OLD.training_evidence_reference
                        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
                        OR NEW.requested_by IS DISTINCT FROM OLD.requested_by
                        OR NEW.requested_at <> OLD.requested_at THEN
                        RAISE EXCEPTION 'regulated access grant request is immutable';
                    END IF;
                    IF OLD.status <> 'pending'
                        OR NEW.status <> 'active'
                        OR NEW.is_active IS NOT TRUE
                        OR NEW.approved_by IS NULL
                        OR NEW.approved_at IS NULL
                        OR NEW.training_confirmed_by IS NULL
                        OR NEW.training_confirmed_at IS NULL
                        OR NEW.training_confirmed_by <> NEW.approved_by
                        OR NEW.approved_by = NEW.requested_by
                        OR NEW.approved_by = NEW.user_id THEN
                        RAISE EXCEPTION 'regulated access grant requires independent controlled activation';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_access_grants_controlled_lifecycle
                BEFORE INSERT OR UPDATE OR DELETE ON regulated_access_grants
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_access_grant_lifecycle();

                CREATE OR REPLACE FUNCTION protect_regulated_profile_lifecycle()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'regulated study profiles are append-only';
                    END IF;
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.version <> OLD.version
                        OR NEW.profile_code <> OLD.profile_code
                        OR NEW.features::text <> OLD.features::text
                        OR NEW.configured_by IS DISTINCT FROM OLD.configured_by THEN
                        RAISE EXCEPTION 'regulated profile definition is immutable';
                    END IF;
                    IF OLD.status = 'draft' AND (
                        NEW.status <> 'active'
                        OR NEW.activated_by IS NULL
                        OR NEW.activated_at IS NULL
                        OR NEW.superseded_at IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'draft regulated profile may only transition to independently activated';
                    END IF;
                    IF OLD.status = 'active' AND (
                        NEW.status <> 'superseded'
                        OR NEW.superseded_at IS NULL
                        OR NEW.activated_by IS DISTINCT FROM OLD.activated_by
                        OR NEW.activated_at IS DISTINCT FROM OLD.activated_at
                    ) THEN
                        RAISE EXCEPTION 'active regulated profile may only transition to superseded';
                    END IF;
                    IF OLD.status = 'superseded' THEN
                        RAISE EXCEPTION 'superseded regulated profile is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_study_profiles_controlled_lifecycle
                BEFORE UPDATE OR DELETE ON regulated_study_profiles
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_profile_lifecycle();

                CREATE TRIGGER regulated_safety_followups_append_only
                BEFORE UPDATE OR DELETE ON regulated_safety_followups
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION protect_regulated_safety_initial()
                RETURNS trigger AS $$
                BEGIN
                    IF NEW.study_id <> OLD.study_id
                        OR NEW.safety_event_id <> OLD.safety_event_id
                        OR NEW.subject_id <> OLD.subject_id
                        OR NEW.case_number <> OLD.case_number
                        OR NEW.sponsor_awareness_at <> OLD.sponsor_awareness_at
                        OR NEW.initial_due_at <> OLD.initial_due_at
                        OR NEW.deadline_policy_version <> OLD.deadline_policy_version
                        OR NEW.initial_snapshot <> OLD.initial_snapshot
                        OR NEW.payload_sha256 <> OLD.payload_sha256
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                        RAISE EXCEPTION 'initial safety case evidence is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_safety_initial_immutable
                BEFORE UPDATE ON regulated_safety_cases
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_safety_initial();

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

                CREATE TRIGGER regulated_e2b_payload_immutable
                BEFORE UPDATE ON regulated_e2b_transmissions
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_e2b_payload();

                CREATE TRIGGER regulated_e2b_receipts_append_only
                BEFORE UPDATE OR DELETE ON regulated_e2b_receipts
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_imp_accountability_append_only
                BEFORE UPDATE OR DELETE ON regulated_imp_accountability
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_device_accountability_append_only
                BEFORE UPDATE OR DELETE ON regulated_device_accountability
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER regulated_specimen_chain_append_only
                BEFORE UPDATE OR DELETE ON regulated_specimen_chain
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX regulated_grant_global_unique ON regulated_access_grants (study_id, user_id, scope) WHERE study_site_id IS NULL');
            DB::statement("CREATE UNIQUE INDEX regulated_profile_one_active ON regulated_study_profiles (study_id) WHERE status = 'active'");
            DB::statement("CREATE UNIQUE INDEX regulated_profile_one_draft ON regulated_study_profiles (study_id) WHERE status = 'draft'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_regulated_e2b_payload() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_safety_initial() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_access_grant_lifecycle() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_profile_lifecycle() CASCADE;
                SQL);
        }

        $tables = [
            'regulated_performance_results', 'regulated_specimen_chain', 'regulated_specimens',
            'regulated_analyzers', 'regulated_device_accountability', 'regulated_device_incidents',
            'regulated_devices', 'regulated_imp_accountability', 'regulated_blind_break_requests',
            'regulated_rtms_randomizations', 'regulated_rtms_kits', 'regulated_e2b_receipts', 'regulated_e2b_transmissions',
            'regulated_pv_reconciliations', 'regulated_safety_followups', 'regulated_safety_cases',
            'regulated_access_grants', 'regulated_study_profiles',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('safety_events', function (Blueprint $table): void {
            $table->dropUnique('safety_events_id_subject_unique');
        });
        Schema::table('subjects', function (Blueprint $table): void {
            $table->dropUnique('subjects_id_study_site_unique');
        });
    }
};
