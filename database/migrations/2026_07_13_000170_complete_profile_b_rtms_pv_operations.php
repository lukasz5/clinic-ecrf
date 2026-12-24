<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regulated_rtms_designs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('regulated_profile_id')->constrained('regulated_study_profiles')->restrictOnDelete();
            $table->foreignId('study_build_release_id')->nullable()->constrained('study_build_releases')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->text('definition_payload');
            $table->string('definition_sha256', 64);
            $table->string('profile_snapshot_sha256', 64);
            $table->string('build_manifest_sha256', 64)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'version']);
            $table->unique(['id', 'study_id'], 'rtms_design_id_study_unique');
            $table->index(['study_id', 'status']);
        });

        Schema::create('regulated_rtms_schedules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('rtms_design_id')->unique()->constrained('regulated_rtms_designs')->restrictOnDelete();
            $table->string('source_name');
            $table->string('statistician_identifier');
            $table->string('signing_key_id');
            $table->string('signature_algorithm')->default('ed25519');
            $table->text('detached_signature');
            $table->string('schedule_sha256', 64)->unique();
            $table->unsignedInteger('row_count');
            $table->string('status')->default('imported');
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'study_id'], 'rtms_schedule_id_study_unique');
            $table->foreign(['rtms_design_id', 'study_id'], 'rtms_schedule_design_study_fk')
                ->references(['id', 'study_id'])->on('regulated_rtms_designs')->restrictOnDelete();
        });

        Schema::create('regulated_rtms_schedule_slots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('rtms_schedule_id')->constrained('regulated_rtms_schedules')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('stratum_code', 120);
            $table->string('allocation_code', 120);
            $table->text('treatment_arm');
            $table->string('row_sha256', 64)->unique();
            $table->string('status')->default('available');
            $table->foreignId('consumed_subject_id')->nullable()->unique()->constrained('subjects')->restrictOnDelete();
            $table->foreignId('consumed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->unique(['rtms_schedule_id', 'sequence'], 'rtms_slot_sequence_unique');
            $table->unique(['study_id', 'allocation_code'], 'rtms_slot_allocation_code_unique');
            $table->unique(['id', 'study_id'], 'rtms_slot_id_study_unique');
            $table->index(['rtms_schedule_id', 'stratum_code', 'status'], 'rtms_slot_claim_index');
            $table->foreign(['rtms_schedule_id', 'study_id'], 'rtms_slot_schedule_study_fk')
                ->references(['id', 'study_id'])->on('regulated_rtms_schedules')->restrictOnDelete();
        });

        Schema::create('regulated_imp_products', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('product_code');
            $table->string('blinded_name');
            $table->text('treatment_arm');
            $table->text('description')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'product_code']);
            $table->unique(['id', 'study_id'], 'imp_product_id_study_unique');
        });

        Schema::create('regulated_imp_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('imp_product_id')->constrained('regulated_imp_products')->restrictOnDelete();
            $table->string('batch_number');
            $table->date('expires_at');
            $table->unsignedInteger('released_quantity');
            $table->string('qp_status')->default('pending');
            $table->text('qp_release_evidence')->nullable();
            $table->string('qp_evidence_sha256', 64)->nullable()->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('qp_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('qp_decided_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'batch_number']);
            $table->unique(['id', 'study_id'], 'imp_batch_id_study_unique');
            $table->foreign(['imp_product_id', 'study_id'], 'imp_batch_product_study_fk')
                ->references(['id', 'study_id'])->on('regulated_imp_products')->restrictOnDelete();
        });

        Schema::create('regulated_imp_shipments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('imp_batch_id')->constrained('regulated_imp_batches')->restrictOnDelete();
            $table->foreignId('destination_site_id')->constrained('study_sites')->restrictOnDelete();
            $table->string('shipment_number');
            $table->string('origin_depot');
            $table->unsignedInteger('quantity');
            $table->string('status')->default('dispatched');
            $table->text('dispatch_evidence');
            $table->string('dispatch_sha256', 64)->unique();
            $table->foreignId('dispatched_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('dispatched_at');
            $table->text('receipt_evidence')->nullable();
            $table->string('receipt_sha256', 64)->nullable()->unique();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->boolean('temperature_excursion')->nullable();
            $table->text('temperature_evidence')->nullable();
            $table->string('temperature_sha256', 64)->nullable()->unique();
            $table->foreignId('quarantine_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('quarantine_decided_at')->nullable();
            $table->text('quarantine_decision_evidence')->nullable();
            $table->string('quarantine_decision_sha256', 64)->nullable()->unique();
            $table->timestamps();
            $table->unique(['study_id', 'shipment_number']);
            $table->unique(['id', 'study_id', 'destination_site_id'], 'imp_shipment_id_scope_unique');
            $table->index(['study_id', 'destination_site_id', 'status']);
            $table->foreign(['imp_batch_id', 'study_id'], 'imp_shipment_batch_study_fk')
                ->references(['id', 'study_id'])->on('regulated_imp_batches')->restrictOnDelete();
            $table->foreign(['destination_site_id', 'study_id'], 'imp_shipment_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('regulated_imp_supply_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('imp_shipment_id')->constrained('regulated_imp_shipments')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event_type');
            $table->decimal('quantity', 12, 3)->nullable();
            $table->text('evidence_payload');
            $table->string('previous_event_sha256', 64)->nullable();
            $table->string('event_sha256', 64)->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('witnessed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->unique(['imp_shipment_id', 'sequence'], 'imp_supply_event_sequence_unique');
        });

        Schema::create('regulated_imp_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained('study_sites')->restrictOnDelete();
            $table->foreignId('imp_batch_id')->nullable()->constrained('regulated_imp_batches')->restrictOnDelete();
            $table->string('reconciliation_type');
            $table->timestamp('cutoff_at');
            $table->text('counts_snapshot');
            $table->text('unresolved_items');
            $table->unsignedInteger('unresolved_count');
            $table->string('snapshot_sha256', 64)->unique();
            $table->string('status');
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'reconciliation_type', 'status']);
        });

        Schema::create('regulated_pv_reconciliation_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('source_system');
            $table->text('source_snapshot');
            $table->string('source_snapshot_sha256', 64)->unique();
            $table->string('signing_key_id');
            $table->string('signature_algorithm')->default('ed25519');
            $table->text('detached_signature');
            $table->unsignedInteger('line_count');
            $table->unsignedInteger('unresolved_count');
            $table->string('status');
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'period_to', 'status']);
        });

        Schema::create('regulated_pv_reconciliation_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('reconciliation_run_id')->constrained('regulated_pv_reconciliation_runs')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('case_number');
            $table->foreignId('safety_case_version_id')->nullable()->constrained('regulated_safety_case_versions')->restrictOnDelete();
            $table->foreignId('e2b_transmission_id')->nullable()->constrained('regulated_e2b_transmissions')->restrictOnDelete();
            $table->string('external_message_identifier')->nullable();
            $table->string('external_ack_code')->nullable();
            $table->string('local_ack_code')->nullable();
            $table->string('discrepancy_type')->nullable();
            $table->string('status');
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('due_at')->nullable();
            $table->text('source_line_snapshot');
            $table->string('source_line_sha256', 64)->unique();
            $table->string('resolution_code')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->string('resolution_evidence_sha256', 64)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['reconciliation_run_id', 'sequence'], 'pv_recon_item_sequence_unique');
            $table->index(['reconciliation_run_id', 'status', 'due_at']);
        });

        Schema::create('regulated_reporting_packages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('package_type');
            $table->date('reporting_period_from');
            $table->date('reporting_period_to');
            $table->timestamp('data_cutoff_at');
            $table->text('source_hashes');
            $table->text('counts_snapshot');
            $table->text('listing_snapshot');
            $table->string('snapshot_sha256', 64)->unique();
            $table->string('status')->default('draft');
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'package_type', 'reporting_period_from', 'reporting_period_to'], 'reporting_package_period_unique');
            $table->index(['study_id', 'package_type', 'status']);
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS regulated_blind_break_requests_insert_gate');
        }

        Schema::table('regulated_rtms_randomizations', function (Blueprint $table): void {
            $table->foreignId('rtms_design_id')->nullable()->after('kit_id')->constrained('regulated_rtms_designs')->restrictOnDelete();
            $table->foreignId('rtms_schedule_id')->nullable()->after('rtms_design_id')->constrained('regulated_rtms_schedules')->restrictOnDelete();
            $table->foreignId('rtms_schedule_slot_id')->nullable()->unique()->after('rtms_schedule_id')->constrained('regulated_rtms_schedule_slots')->restrictOnDelete();
            $table->foreignId('eligibility_assessment_id')->nullable()->after('rtms_schedule_slot_id')->constrained('eligibility_assessments')->restrictOnDelete();
            $table->string('stratum_code', 120)->nullable()->after('eligibility_assessment_id');
            $table->string('eligibility_snapshot_sha256', 64)->nullable()->after('stratum_code');
        });

        Schema::table('regulated_rtms_kits', function (Blueprint $table): void {
            $table->foreignId('imp_batch_id')->nullable()->after('study_site_id')->constrained('regulated_imp_batches')->restrictOnDelete();
            $table->foreignId('imp_shipment_id')->nullable()->after('imp_batch_id')->constrained('regulated_imp_shipments')->restrictOnDelete();
            $table->string('supply_binding_sha256', 64)->nullable()->unique()->after('imp_shipment_id');
            $table->foreign(['imp_batch_id', 'study_id'], 'rtms_kit_batch_study_fk')
                ->references(['id', 'study_id'])->on('regulated_imp_batches')->restrictOnDelete();
            $table->foreign(['imp_shipment_id', 'study_id', 'study_site_id'], 'rtms_kit_shipment_scope_fk')
                ->references(['id', 'study_id', 'destination_site_id'])->on('regulated_imp_shipments')->restrictOnDelete();
        });

        Schema::table('regulated_imp_accountability', function (Blueprint $table): void {
            $table->foreignId('witnessed_by')->nullable()->after('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('witness_evidence_sha256', 64)->nullable()->after('witnessed_by');
            $table->string('previous_event_sha256', 64)->nullable()->after('witness_evidence_sha256');
            $table->string('event_sha256', 64)->nullable()->unique()->after('previous_event_sha256');
        });

        $this->installIntegrityControls();
        if (DB::getDriverName() === 'sqlite') {
            $this->installSqliteBlindBreakInsertGate();
        }
    }

    private function installIntegrityControls(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX rtms_design_one_draft ON regulated_rtms_designs (study_id) WHERE status = 'draft';
                CREATE UNIQUE INDEX rtms_design_one_active ON regulated_rtms_designs (study_id) WHERE status = 'active';

                ALTER TABLE regulated_rtms_designs ADD CONSTRAINT rtms_design_status_check CHECK (status IN ('draft','active','superseded'));
                ALTER TABLE regulated_rtms_schedules ADD CONSTRAINT rtms_schedule_status_check CHECK (status IN ('imported','approved'));
                ALTER TABLE regulated_rtms_schedule_slots ADD CONSTRAINT rtms_slot_status_check CHECK (status IN ('available','consumed'));
                ALTER TABLE regulated_imp_batches ADD CONSTRAINT imp_batch_qp_status_check CHECK (qp_status IN ('pending','released','rejected'));
                ALTER TABLE regulated_imp_shipments ADD CONSTRAINT imp_shipment_status_check CHECK (status IN ('dispatched','received','quarantined','released','rejected'));
                ALTER TABLE regulated_imp_reconciliations ADD CONSTRAINT imp_reconciliation_status_check CHECK (status IN ('open','ready','approved'));
                ALTER TABLE regulated_pv_reconciliation_runs ADD CONSTRAINT pv_recon_run_status_check CHECK (status IN ('open','ready','approved'));
                ALTER TABLE regulated_pv_reconciliation_items ADD CONSTRAINT pv_recon_item_status_check CHECK (status IN ('matched','open','resolved'));
                ALTER TABLE regulated_reporting_packages ADD CONSTRAINT reporting_package_status_check CHECK (status IN ('draft','approved'));

                CREATE OR REPLACE FUNCTION validate_profile_b_operations_insert() RETURNS trigger AS $$
                DECLARE
                    expected_sequence integer;
                    expected_previous_hash text;
                BEGIN
                    CASE TG_TABLE_NAME
                    WHEN 'regulated_rtms_designs' THEN
                        IF NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NEW.superseded_at IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_study_profiles profile
                                WHERE profile.id = NEW.regulated_profile_id AND profile.study_id = NEW.study_id
                            )
                            OR (NEW.study_build_release_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM study_build_releases build
                                WHERE build.id = NEW.study_build_release_id AND build.study_id = NEW.study_id
                                    AND (build.regulated_profile_id IS NULL OR build.regulated_profile_id = NEW.regulated_profile_id)
                            )) THEN
                            RAISE EXCEPTION 'invalid RTSM design insert state or study scope';
                        END IF;
                    WHEN 'regulated_rtms_schedules' THEN
                        IF NEW.status <> 'imported' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_rtms_designs design
                                WHERE design.id = NEW.rtms_design_id AND design.study_id = NEW.study_id AND design.status = 'active'
                            ) THEN
                            RAISE EXCEPTION 'invalid RTSM schedule insert state or design scope';
                        END IF;
                    WHEN 'regulated_rtms_schedule_slots' THEN
                        IF NEW.status <> 'available' OR NEW.consumed_subject_id IS NOT NULL
                            OR NEW.consumed_by IS NOT NULL OR NEW.consumed_at IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_rtms_schedules schedule
                                WHERE schedule.id = NEW.rtms_schedule_id AND schedule.study_id = NEW.study_id
                            ) THEN
                            RAISE EXCEPTION 'invalid RTSM slot insert state or schedule scope';
                        END IF;
                    WHEN 'regulated_imp_products' THEN
                        IF NEW.status <> 'active' THEN
                            RAISE EXCEPTION 'IMP products must be inserted active';
                        END IF;
                    WHEN 'regulated_imp_batches' THEN
                        IF NEW.qp_status <> 'pending' OR NEW.qp_release_evidence IS NOT NULL
                            OR NEW.qp_evidence_sha256 IS NOT NULL OR NEW.qp_decided_by IS NOT NULL
                            OR NEW.qp_decided_at IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_imp_products product
                                WHERE product.id = NEW.imp_product_id AND product.study_id = NEW.study_id
                            ) THEN
                            RAISE EXCEPTION 'invalid IMP batch insert state or product scope';
                        END IF;
                    WHEN 'regulated_imp_shipments' THEN
                        IF NEW.status <> 'dispatched' OR NEW.receipt_evidence IS NOT NULL OR NEW.receipt_sha256 IS NOT NULL
                            OR NEW.received_by IS NOT NULL OR NEW.received_at IS NOT NULL OR NEW.temperature_excursion IS NOT NULL
                            OR NEW.temperature_evidence IS NOT NULL OR NEW.temperature_sha256 IS NOT NULL
                            OR NEW.quarantine_decided_by IS NOT NULL OR NEW.quarantine_decided_at IS NOT NULL
                            OR NEW.quarantine_decision_evidence IS NOT NULL OR NEW.quarantine_decision_sha256 IS NOT NULL
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_imp_batches batch
                                WHERE batch.id = NEW.imp_batch_id AND batch.study_id = NEW.study_id AND batch.qp_status = 'released'
                            )
                            OR NOT EXISTS (
                                SELECT 1 FROM study_sites site
                                WHERE site.id = NEW.destination_site_id AND site.study_id = NEW.study_id
                            ) THEN
                            RAISE EXCEPTION 'invalid IMP shipment insert state or destination scope';
                        END IF;
                    WHEN 'regulated_imp_supply_events' THEN
                        PERFORM 1 FROM regulated_imp_shipments shipment
                            WHERE shipment.id = NEW.imp_shipment_id AND shipment.study_id = NEW.study_id FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'IMP supply event shipment study mismatch';
                        END IF;
                        SELECT COALESCE(MAX(event.sequence), 0) + 1
                            INTO expected_sequence FROM regulated_imp_supply_events event
                            WHERE event.imp_shipment_id = NEW.imp_shipment_id;
                        SELECT event.event_sha256 INTO expected_previous_hash
                            FROM regulated_imp_supply_events event
                            WHERE event.imp_shipment_id = NEW.imp_shipment_id
                            ORDER BY event.sequence DESC LIMIT 1;
                        IF NEW.sequence <> expected_sequence
                            OR NEW.previous_event_sha256 IS DISTINCT FROM expected_previous_hash THEN
                            RAISE EXCEPTION 'invalid IMP supply event sequence or previous hash';
                        END IF;
                    WHEN 'regulated_imp_reconciliations' THEN
                        IF NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NOT ((NEW.status = 'open' AND NEW.unresolved_count > 0)
                                OR (NEW.status = 'ready' AND NEW.unresolved_count = 0))
                            OR (NEW.study_site_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM study_sites site
                                WHERE site.id = NEW.study_site_id AND site.study_id = NEW.study_id
                            ))
                            OR (NEW.imp_batch_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM regulated_imp_batches batch
                                WHERE batch.id = NEW.imp_batch_id AND batch.study_id = NEW.study_id
                            )) THEN
                            RAISE EXCEPTION 'invalid IMP reconciliation insert state or scope';
                        END IF;
                    WHEN 'regulated_pv_reconciliation_runs' THEN
                        IF NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                            OR NEW.unresolved_count > NEW.line_count
                            OR NOT ((NEW.status = 'open' AND NEW.unresolved_count > 0)
                                OR (NEW.status = 'ready' AND NEW.unresolved_count = 0)) THEN
                            RAISE EXCEPTION 'invalid PV reconciliation run insert state';
                        END IF;
                    WHEN 'regulated_pv_reconciliation_items' THEN
                        PERFORM 1 FROM regulated_pv_reconciliation_runs run
                            WHERE run.id = NEW.reconciliation_run_id FOR UPDATE;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'PV reconciliation run does not exist';
                        END IF;
                        SELECT COALESCE(MAX(item.sequence), 0) + 1
                            INTO expected_sequence FROM regulated_pv_reconciliation_items item
                            WHERE item.reconciliation_run_id = NEW.reconciliation_run_id;
                        IF NEW.sequence <> expected_sequence
                            OR NEW.status NOT IN ('matched', 'open')
                            OR NEW.resolution_code IS NOT NULL OR NEW.resolution_notes IS NOT NULL
                            OR NEW.resolution_evidence_sha256 IS NOT NULL OR NEW.resolved_by IS NOT NULL OR NEW.resolved_at IS NOT NULL
                            OR (NEW.status = 'matched' AND (NEW.discrepancy_type IS NOT NULL OR NEW.owner_id IS NOT NULL OR NEW.due_at IS NOT NULL))
                            OR (NEW.status = 'open' AND (NEW.discrepancy_type IS NULL OR NEW.owner_id IS NULL OR NEW.due_at IS NULL))
                            OR (NEW.safety_case_version_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM regulated_safety_case_versions version
                                JOIN regulated_pv_reconciliation_runs run ON run.id = NEW.reconciliation_run_id
                                WHERE version.id = NEW.safety_case_version_id AND version.study_id = run.study_id
                            ))
                            OR (NEW.e2b_transmission_id IS NOT NULL AND NOT EXISTS (
                                SELECT 1 FROM regulated_e2b_transmissions transmission
                                JOIN regulated_pv_reconciliation_runs run ON run.id = NEW.reconciliation_run_id
                                WHERE transmission.id = NEW.e2b_transmission_id AND transmission.study_id = run.study_id
                            )) THEN
                            RAISE EXCEPTION 'invalid PV reconciliation item insert state, sequence or study scope';
                        END IF;
                    WHEN 'regulated_reporting_packages' THEN
                        IF NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL THEN
                            RAISE EXCEPTION 'reporting packages must be inserted as unapproved drafts';
                        END IF;
                    WHEN 'regulated_rtms_kits' THEN
                        IF NEW.status <> 'available'
                            OR NOT ((NEW.imp_batch_id IS NULL AND NEW.imp_shipment_id IS NULL AND NEW.supply_binding_sha256 IS NULL)
                                OR (NEW.imp_batch_id IS NOT NULL AND NEW.imp_shipment_id IS NOT NULL AND NEW.supply_binding_sha256 IS NOT NULL)) THEN
                            RAISE EXCEPTION 'invalid RTSM kit insert state or supply binding';
                        END IF;
                    WHEN 'regulated_rtms_randomizations' THEN
                        IF NEW.status <> 'dispensed'
                            OR NOT EXISTS (
                                SELECT 1 FROM regulated_rtms_kits kit
                                WHERE kit.id = NEW.kit_id AND kit.study_id = NEW.study_id
                                    AND kit.study_site_id = NEW.study_site_id AND kit.status = 'available'
                            )
                            OR NOT (
                                (NEW.rtms_design_id IS NULL AND NEW.rtms_schedule_id IS NULL
                                    AND NEW.rtms_schedule_slot_id IS NULL AND NEW.eligibility_assessment_id IS NULL
                                    AND NEW.stratum_code IS NULL AND NEW.eligibility_snapshot_sha256 IS NULL
                                    AND NEW.allocation_method = 'fefo_dispensing_not_randomization')
                                OR
                                (NEW.rtms_design_id IS NOT NULL AND NEW.rtms_schedule_id IS NOT NULL
                                    AND NEW.rtms_schedule_slot_id IS NOT NULL AND NEW.eligibility_assessment_id IS NOT NULL
                                    AND NEW.stratum_code IS NOT NULL AND NEW.eligibility_snapshot_sha256 IS NOT NULL
                                    AND NEW.allocation_method = 'external_signed_schedule'
                                    AND EXISTS (
                                        SELECT 1 FROM regulated_rtms_schedule_slots slot
                                        JOIN regulated_rtms_schedules schedule ON schedule.id = slot.rtms_schedule_id
                                        JOIN regulated_rtms_designs design ON design.id = schedule.rtms_design_id
                                        WHERE slot.id = NEW.rtms_schedule_slot_id AND slot.study_id = NEW.study_id
                                            AND slot.status = 'available' AND slot.stratum_code = NEW.stratum_code
                                            AND slot.allocation_code = NEW.randomization_number
                                            AND schedule.id = NEW.rtms_schedule_id AND schedule.status = 'approved'
                                            AND design.id = NEW.rtms_design_id AND design.status = 'active'
                                    )
                                    AND EXISTS (
                                        SELECT 1 FROM eligibility_assessments assessment
                                        WHERE assessment.id = NEW.eligibility_assessment_id
                                            AND assessment.subject_id = NEW.subject_id AND assessment.eligible IS TRUE
                                    ))
                            ) THEN
                            RAISE EXCEPTION 'invalid RTSM allocation insert state or cross-scope reference';
                        END IF;
                    WHEN 'regulated_imp_accountability' THEN
                        PERFORM 1 FROM regulated_rtms_kits kit
                            WHERE kit.id = NEW.kit_id AND kit.study_id = NEW.study_id
                                AND kit.study_site_id IS NOT DISTINCT FROM NEW.study_site_id FOR UPDATE;
                        IF NOT FOUND OR (NEW.subject_id IS NOT NULL AND NOT EXISTS (
                            SELECT 1 FROM subjects subject
                            WHERE subject.id = NEW.subject_id AND subject.study_id = NEW.study_id
                                AND subject.study_site_id IS NOT DISTINCT FROM NEW.study_site_id
                        )) THEN
                            RAISE EXCEPTION 'IMP accountability study or site scope mismatch';
                        END IF;
                        SELECT COALESCE(MAX(entry.sequence), 0) + 1
                            INTO expected_sequence FROM regulated_imp_accountability entry WHERE entry.kit_id = NEW.kit_id;
                        SELECT entry.event_sha256 INTO expected_previous_hash
                            FROM regulated_imp_accountability entry WHERE entry.kit_id = NEW.kit_id
                            ORDER BY entry.sequence DESC LIMIT 1;
                        IF NEW.sequence <> expected_sequence OR NEW.event_sha256 IS NULL
                            OR NEW.previous_event_sha256 IS DISTINCT FROM expected_previous_hash THEN
                            RAISE EXCEPTION 'invalid IMP accountability sequence or previous hash';
                        END IF;
                    END CASE;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE TRIGGER regulated_rtms_designs_insert_gate BEFORE INSERT ON regulated_rtms_designs FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_rtms_schedules_insert_gate BEFORE INSERT ON regulated_rtms_schedules FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_rtms_schedule_slots_insert_gate BEFORE INSERT ON regulated_rtms_schedule_slots FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_products_insert_gate BEFORE INSERT ON regulated_imp_products FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_batches_insert_gate BEFORE INSERT ON regulated_imp_batches FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_shipments_insert_gate BEFORE INSERT ON regulated_imp_shipments FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_supply_events_insert_gate BEFORE INSERT ON regulated_imp_supply_events FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_reconciliations_insert_gate BEFORE INSERT ON regulated_imp_reconciliations FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_pv_reconciliation_runs_insert_gate BEFORE INSERT ON regulated_pv_reconciliation_runs FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_pv_reconciliation_items_insert_gate BEFORE INSERT ON regulated_pv_reconciliation_items FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_reporting_packages_insert_gate BEFORE INSERT ON regulated_reporting_packages FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_rtms_kits_v2_insert_gate BEFORE INSERT ON regulated_rtms_kits FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_rtms_randomizations_v2_insert_gate BEFORE INSERT ON regulated_rtms_randomizations FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();
                CREATE TRIGGER regulated_imp_accountability_v2_insert_gate BEFORE INSERT ON regulated_imp_accountability FOR EACH ROW EXECUTE FUNCTION validate_profile_b_operations_insert();

                CREATE OR REPLACE FUNCTION protect_rtms_design_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM designs are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.regulated_profile_id <> OLD.regulated_profile_id
                        OR NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id OR NEW.version <> OLD.version
                        OR NEW.definition_payload <> OLD.definition_payload OR NEW.definition_sha256 <> OLD.definition_sha256
                        OR NEW.profile_snapshot_sha256 <> OLD.profile_snapshot_sha256
                        OR NEW.build_manifest_sha256 IS DISTINCT FROM OLD.build_manifest_sha256 OR NEW.created_by <> OLD.created_by THEN
                        RAISE EXCEPTION 'RTSM design definition is immutable';
                    END IF;
                    IF OLD.status = 'draft' AND NEW.status = 'active' THEN
                        IF NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.created_by THEN
                            RAISE EXCEPTION 'RTSM design requires independent approval'; END IF;
                    ELSIF OLD.status = 'active' AND NEW.status = 'superseded' THEN
                        IF NEW.superseded_at IS NULL THEN RAISE EXCEPTION 'RTSM design supersession timestamp required'; END IF;
                    ELSE RAISE EXCEPTION 'invalid RTSM design transition'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_rtms_designs_controlled BEFORE UPDATE OR DELETE ON regulated_rtms_designs
                FOR EACH ROW EXECUTE FUNCTION protect_rtms_design_v2();

                CREATE OR REPLACE FUNCTION protect_rtms_schedule_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM schedules are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.rtms_design_id <> OLD.rtms_design_id
                        OR NEW.source_name <> OLD.source_name OR NEW.statistician_identifier <> OLD.statistician_identifier
                        OR NEW.signing_key_id <> OLD.signing_key_id OR NEW.signature_algorithm <> OLD.signature_algorithm
                        OR NEW.detached_signature <> OLD.detached_signature OR NEW.schedule_sha256 <> OLD.schedule_sha256
                        OR NEW.row_count <> OLD.row_count OR NEW.imported_by <> OLD.imported_by
                        OR OLD.status <> 'imported' OR NEW.status <> 'approved'
                        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.imported_by THEN
                        RAISE EXCEPTION 'invalid or non-independent RTSM schedule approval';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_rtms_schedules_controlled BEFORE UPDATE OR DELETE ON regulated_rtms_schedules
                FOR EACH ROW EXECUTE FUNCTION protect_rtms_schedule_v2();

                CREATE OR REPLACE FUNCTION protect_rtms_slot_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM schedule slots are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.rtms_schedule_id <> OLD.rtms_schedule_id OR NEW.sequence <> OLD.sequence
                        OR NEW.stratum_code <> OLD.stratum_code OR NEW.allocation_code <> OLD.allocation_code
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.row_sha256 <> OLD.row_sha256
                        OR OLD.status <> 'available' OR NEW.status <> 'consumed'
                        OR NEW.consumed_subject_id IS NULL OR NEW.consumed_by IS NULL OR NEW.consumed_at IS NULL
                        OR NOT EXISTS (
                            SELECT 1 FROM subjects subject
                            WHERE subject.id = NEW.consumed_subject_id AND subject.study_id = NEW.study_id
                        ) THEN
                        RAISE EXCEPTION 'invalid RTSM schedule slot consumption';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_rtms_slots_controlled BEFORE UPDATE OR DELETE ON regulated_rtms_schedule_slots
                FOR EACH ROW EXECUTE FUNCTION protect_rtms_slot_v2();

                CREATE TRIGGER regulated_imp_products_append_only BEFORE UPDATE OR DELETE ON regulated_imp_products
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                CREATE TRIGGER regulated_imp_supply_events_append_only BEFORE UPDATE OR DELETE ON regulated_imp_supply_events
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION protect_imp_batch_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'IMP batches are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.imp_product_id <> OLD.imp_product_id OR NEW.batch_number <> OLD.batch_number
                        OR NEW.expires_at <> OLD.expires_at OR NEW.released_quantity <> OLD.released_quantity OR NEW.created_by <> OLD.created_by
                        OR OLD.qp_status <> 'pending' OR NEW.qp_status NOT IN ('released','rejected')
                        OR NEW.qp_release_evidence IS NULL OR NEW.qp_evidence_sha256 IS NULL
                        OR NEW.qp_decided_by IS NULL OR NEW.qp_decided_at IS NULL OR NEW.qp_decided_by = OLD.created_by THEN
                        RAISE EXCEPTION 'invalid independent QP decision';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_imp_batches_controlled BEFORE UPDATE OR DELETE ON regulated_imp_batches
                FOR EACH ROW EXECUTE FUNCTION protect_imp_batch_v2();

                CREATE OR REPLACE FUNCTION protect_imp_shipment_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'IMP shipments are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.imp_batch_id <> OLD.imp_batch_id OR NEW.destination_site_id <> OLD.destination_site_id
                        OR NEW.shipment_number <> OLD.shipment_number OR NEW.origin_depot <> OLD.origin_depot OR NEW.quantity <> OLD.quantity
                        OR NEW.dispatch_evidence <> OLD.dispatch_evidence OR NEW.dispatch_sha256 <> OLD.dispatch_sha256
                        OR NEW.dispatched_by <> OLD.dispatched_by OR NEW.dispatched_at <> OLD.dispatched_at THEN
                        RAISE EXCEPTION 'IMP shipment definition is immutable';
                    END IF;
                    IF OLD.status = 'dispatched' AND NEW.status IN ('received','quarantined') THEN
                        IF NEW.received_by IS NULL OR NEW.received_at IS NULL OR NEW.receipt_evidence IS NULL OR NEW.receipt_sha256 IS NULL
                            OR NEW.received_by = OLD.dispatched_by OR NEW.temperature_excursion IS NULL THEN
                            RAISE EXCEPTION 'controlled independent receipt required'; END IF;
                    ELSIF OLD.status = 'quarantined' AND NEW.status IN ('released','rejected') THEN
                        IF NEW.quarantine_decided_by IS NULL OR NEW.quarantine_decided_at IS NULL
                            OR NEW.quarantine_decision_evidence IS NULL OR NEW.quarantine_decision_sha256 IS NULL
                            OR NEW.quarantine_decided_by IN (OLD.dispatched_by, OLD.received_by) THEN
                            RAISE EXCEPTION 'independent quarantine decision required'; END IF;
                    ELSE RAISE EXCEPTION 'invalid IMP shipment transition'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_imp_shipments_controlled BEFORE UPDATE OR DELETE ON regulated_imp_shipments
                FOR EACH ROW EXECUTE FUNCTION protect_imp_shipment_v2();

                CREATE OR REPLACE FUNCTION protect_imp_reconciliation_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'IMP reconciliations are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id
                        OR NEW.imp_batch_id IS DISTINCT FROM OLD.imp_batch_id OR NEW.reconciliation_type <> OLD.reconciliation_type
                        OR NEW.cutoff_at <> OLD.cutoff_at OR NEW.counts_snapshot <> OLD.counts_snapshot
                        OR NEW.unresolved_items <> OLD.unresolved_items OR NEW.unresolved_count <> OLD.unresolved_count
                        OR NEW.snapshot_sha256 <> OLD.snapshot_sha256 OR NEW.prepared_by <> OLD.prepared_by
                        OR OLD.status <> 'ready' OR NEW.status <> 'approved' OR OLD.unresolved_count <> 0
                        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.prepared_by THEN
                        RAISE EXCEPTION 'invalid IMP reconciliation approval';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_imp_reconciliations_controlled BEFORE UPDATE OR DELETE ON regulated_imp_reconciliations
                FOR EACH ROW EXECUTE FUNCTION protect_imp_reconciliation_v2();

                CREATE OR REPLACE FUNCTION protect_pv_recon_run_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'PV reconciliation runs are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.period_from <> OLD.period_from OR NEW.period_to <> OLD.period_to
                        OR NEW.source_system <> OLD.source_system OR NEW.source_snapshot <> OLD.source_snapshot
                        OR NEW.source_snapshot_sha256 <> OLD.source_snapshot_sha256 OR NEW.signing_key_id <> OLD.signing_key_id
                        OR NEW.signature_algorithm <> OLD.signature_algorithm OR NEW.detached_signature <> OLD.detached_signature
                        OR NEW.line_count <> OLD.line_count OR NEW.performed_by <> OLD.performed_by THEN
                        RAISE EXCEPTION 'PV reconciliation source snapshot is immutable';
                    END IF;
                    IF OLD.status = 'open' AND NEW.status = 'ready' THEN
                        IF NEW.unresolved_count <> 0 THEN RAISE EXCEPTION 'PV reconciliation still has unresolved items'; END IF;
                    ELSIF OLD.status = 'ready' AND NEW.status = 'approved' THEN
                        IF OLD.unresolved_count <> 0 OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.performed_by THEN
                            RAISE EXCEPTION 'independent PV reconciliation approval required'; END IF;
                    ELSE RAISE EXCEPTION 'invalid PV reconciliation run transition'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_pv_recon_runs_controlled BEFORE UPDATE OR DELETE ON regulated_pv_reconciliation_runs
                FOR EACH ROW EXECUTE FUNCTION protect_pv_recon_run_v2();

                CREATE OR REPLACE FUNCTION protect_pv_recon_item_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'PV reconciliation items are append-only'; END IF;
                    IF NEW.reconciliation_run_id <> OLD.reconciliation_run_id OR NEW.sequence <> OLD.sequence OR NEW.case_number <> OLD.case_number
                        OR NEW.safety_case_version_id IS DISTINCT FROM OLD.safety_case_version_id
                        OR NEW.e2b_transmission_id IS DISTINCT FROM OLD.e2b_transmission_id
                        OR NEW.external_message_identifier IS DISTINCT FROM OLD.external_message_identifier
                        OR NEW.external_ack_code IS DISTINCT FROM OLD.external_ack_code OR NEW.local_ack_code IS DISTINCT FROM OLD.local_ack_code
                        OR NEW.discrepancy_type IS DISTINCT FROM OLD.discrepancy_type OR NEW.owner_id IS DISTINCT FROM OLD.owner_id
                        OR NEW.due_at IS DISTINCT FROM OLD.due_at OR NEW.source_line_snapshot <> OLD.source_line_snapshot
                        OR NEW.source_line_sha256 <> OLD.source_line_sha256 OR OLD.status <> 'open' OR NEW.status <> 'resolved'
                        OR NEW.resolution_code IS NULL OR NEW.resolution_notes IS NULL OR NEW.resolution_evidence_sha256 IS NULL
                        OR NEW.resolved_by IS NULL OR NEW.resolved_at IS NULL THEN
                        RAISE EXCEPTION 'invalid PV discrepancy resolution';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_pv_recon_items_controlled BEFORE UPDATE OR DELETE ON regulated_pv_reconciliation_items
                FOR EACH ROW EXECUTE FUNCTION protect_pv_recon_item_v2();

                CREATE OR REPLACE FUNCTION protect_reporting_package_v2() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'reporting packages are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.package_type <> OLD.package_type
                        OR NEW.reporting_period_from <> OLD.reporting_period_from OR NEW.reporting_period_to <> OLD.reporting_period_to
                        OR NEW.data_cutoff_at <> OLD.data_cutoff_at OR NEW.source_hashes <> OLD.source_hashes
                        OR NEW.counts_snapshot <> OLD.counts_snapshot OR NEW.listing_snapshot <> OLD.listing_snapshot
                        OR NEW.snapshot_sha256 <> OLD.snapshot_sha256 OR NEW.prepared_by <> OLD.prepared_by
                        OR OLD.status <> 'draft' OR NEW.status <> 'approved'
                        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.prepared_by THEN
                        RAISE EXCEPTION 'invalid independent reporting package approval';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_reporting_packages_controlled BEFORE UPDATE OR DELETE ON regulated_reporting_packages
                FOR EACH ROW EXECUTE FUNCTION protect_reporting_package_v2();

                CREATE OR REPLACE FUNCTION protect_regulated_rtms_kit() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM kits are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id
                        OR NEW.imp_batch_id IS DISTINCT FROM OLD.imp_batch_id OR NEW.imp_shipment_id IS DISTINCT FROM OLD.imp_shipment_id
                        OR NEW.supply_binding_sha256 IS DISTINCT FROM OLD.supply_binding_sha256
                        OR NEW.kit_code <> OLD.kit_code OR NEW.blinded_label <> OLD.blinded_label
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.lot_number IS DISTINCT FROM OLD.lot_number
                        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at THEN
                        RAISE EXCEPTION 'RTSM kit definition is immutable';
                    END IF;
                    IF NOT ((OLD.status = 'available' AND NEW.status IN ('dispensed','destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed')) THEN
                        RAISE EXCEPTION 'invalid RTSM kit lifecycle transition'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_regulated_rtms_randomization() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM allocations are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.subject_id <> OLD.subject_id OR NEW.study_site_id <> OLD.study_site_id
                        OR NEW.kit_id <> OLD.kit_id OR NEW.rtms_design_id IS DISTINCT FROM OLD.rtms_design_id
                        OR NEW.rtms_schedule_id IS DISTINCT FROM OLD.rtms_schedule_id
                        OR NEW.rtms_schedule_slot_id IS DISTINCT FROM OLD.rtms_schedule_slot_id
                        OR NEW.eligibility_assessment_id IS DISTINCT FROM OLD.eligibility_assessment_id
                        OR NEW.stratum_code IS DISTINCT FROM OLD.stratum_code
                        OR NEW.eligibility_snapshot_sha256 IS DISTINCT FROM OLD.eligibility_snapshot_sha256
                        OR NEW.randomization_number <> OLD.randomization_number OR NEW.stratification <> OLD.stratification
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.allocation_method <> OLD.allocation_method
                        OR NEW.randomized_at <> OLD.randomized_at OR NEW.randomized_by IS DISTINCT FROM OLD.randomized_by
                        OR OLD.status <> 'dispensed' OR NEW.status <> 'unblinded' THEN
                        RAISE EXCEPTION 'RTSM allocation is immutable except controlled unblinding';
                    END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX rtms_design_one_draft ON regulated_rtms_designs (study_id) WHERE status = 'draft'");
            DB::statement("CREATE UNIQUE INDEX rtms_design_one_active ON regulated_rtms_designs (study_id) WHERE status = 'active'");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_designs_insert_gate BEFORE INSERT ON regulated_rtms_designs
                WHEN NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.superseded_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_study_profiles profile WHERE profile.id = NEW.regulated_profile_id AND profile.study_id = NEW.study_id)
                    OR (NEW.study_build_release_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM study_build_releases build WHERE build.id = NEW.study_build_release_id
                            AND build.study_id = NEW.study_id
                            AND (build.regulated_profile_id IS NULL OR build.regulated_profile_id = NEW.regulated_profile_id)
                    ))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM design insert state or study scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_schedules_insert_gate BEFORE INSERT ON regulated_rtms_schedules
                WHEN NEW.status <> 'imported' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_rtms_designs design WHERE design.id = NEW.rtms_design_id
                        AND design.study_id = NEW.study_id AND design.status = 'active')
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM schedule insert state or design scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_schedule_slots_insert_gate BEFORE INSERT ON regulated_rtms_schedule_slots
                WHEN NEW.status <> 'available' OR NEW.consumed_subject_id IS NOT NULL OR NEW.consumed_by IS NOT NULL OR NEW.consumed_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_rtms_schedules schedule WHERE schedule.id = NEW.rtms_schedule_id AND schedule.study_id = NEW.study_id)
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM slot insert state or schedule scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_products_insert_gate BEFORE INSERT ON regulated_imp_products
                WHEN NEW.status <> 'active'
                BEGIN SELECT RAISE(ABORT, 'IMP products must be inserted active'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_batches_insert_gate BEFORE INSERT ON regulated_imp_batches
                WHEN NEW.qp_status <> 'pending' OR NEW.qp_release_evidence IS NOT NULL OR NEW.qp_evidence_sha256 IS NOT NULL
                    OR NEW.qp_decided_by IS NOT NULL OR NEW.qp_decided_at IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_imp_products product WHERE product.id = NEW.imp_product_id AND product.study_id = NEW.study_id)
                BEGIN SELECT RAISE(ABORT, 'invalid IMP batch insert state or product scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_shipments_insert_gate BEFORE INSERT ON regulated_imp_shipments
                WHEN NEW.status <> 'dispatched' OR NEW.receipt_evidence IS NOT NULL OR NEW.receipt_sha256 IS NOT NULL
                    OR NEW.received_by IS NOT NULL OR NEW.received_at IS NOT NULL OR NEW.temperature_excursion IS NOT NULL
                    OR NEW.temperature_evidence IS NOT NULL OR NEW.temperature_sha256 IS NOT NULL
                    OR NEW.quarantine_decided_by IS NOT NULL OR NEW.quarantine_decided_at IS NOT NULL
                    OR NEW.quarantine_decision_evidence IS NOT NULL OR NEW.quarantine_decision_sha256 IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_imp_batches batch WHERE batch.id = NEW.imp_batch_id
                        AND batch.study_id = NEW.study_id AND batch.qp_status = 'released')
                    OR NOT EXISTS (SELECT 1 FROM study_sites site WHERE site.id = NEW.destination_site_id AND site.study_id = NEW.study_id)
                BEGIN SELECT RAISE(ABORT, 'invalid IMP shipment insert state or destination scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_supply_events_insert_gate BEFORE INSERT ON regulated_imp_supply_events
                WHEN NOT EXISTS (SELECT 1 FROM regulated_imp_shipments shipment WHERE shipment.id = NEW.imp_shipment_id AND shipment.study_id = NEW.study_id)
                    OR NEW.sequence <> COALESCE((SELECT MAX(event.sequence) FROM regulated_imp_supply_events event WHERE event.imp_shipment_id = NEW.imp_shipment_id), 0) + 1
                    OR NEW.previous_event_sha256 IS NOT (SELECT event.event_sha256 FROM regulated_imp_supply_events event
                        WHERE event.imp_shipment_id = NEW.imp_shipment_id ORDER BY event.sequence DESC LIMIT 1)
                BEGIN SELECT RAISE(ABORT, 'invalid IMP supply event sequence, previous hash or study scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_reconciliations_insert_gate BEFORE INSERT ON regulated_imp_reconciliations
                WHEN NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR NOT ((NEW.status = 'open' AND NEW.unresolved_count > 0) OR (NEW.status = 'ready' AND NEW.unresolved_count = 0))
                    OR (NEW.study_site_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM study_sites site WHERE site.id = NEW.study_site_id AND site.study_id = NEW.study_id))
                    OR (NEW.imp_batch_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM regulated_imp_batches batch WHERE batch.id = NEW.imp_batch_id AND batch.study_id = NEW.study_id))
                BEGIN SELECT RAISE(ABORT, 'invalid IMP reconciliation insert state or scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliation_runs_insert_gate BEFORE INSERT ON regulated_pv_reconciliation_runs
                WHEN NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.unresolved_count > NEW.line_count
                    OR NOT ((NEW.status = 'open' AND NEW.unresolved_count > 0) OR (NEW.status = 'ready' AND NEW.unresolved_count = 0))
                BEGIN SELECT RAISE(ABORT, 'invalid PV reconciliation run insert state'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliation_items_insert_gate BEFORE INSERT ON regulated_pv_reconciliation_items
                WHEN NEW.sequence <> COALESCE((SELECT MAX(item.sequence) FROM regulated_pv_reconciliation_items item
                        WHERE item.reconciliation_run_id = NEW.reconciliation_run_id), 0) + 1
                    OR NEW.status NOT IN ('matched','open') OR NEW.resolution_code IS NOT NULL OR NEW.resolution_notes IS NOT NULL
                    OR NEW.resolution_evidence_sha256 IS NOT NULL OR NEW.resolved_by IS NOT NULL OR NEW.resolved_at IS NOT NULL
                    OR (NEW.status = 'matched' AND (NEW.discrepancy_type IS NOT NULL OR NEW.owner_id IS NOT NULL OR NEW.due_at IS NOT NULL))
                    OR (NEW.status = 'open' AND (NEW.discrepancy_type IS NULL OR NEW.owner_id IS NULL OR NEW.due_at IS NULL))
                    OR (NEW.safety_case_version_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM regulated_safety_case_versions version JOIN regulated_pv_reconciliation_runs run
                            ON run.id = NEW.reconciliation_run_id
                        WHERE version.id = NEW.safety_case_version_id AND version.study_id = run.study_id))
                    OR (NEW.e2b_transmission_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM regulated_e2b_transmissions transmission JOIN regulated_pv_reconciliation_runs run
                            ON run.id = NEW.reconciliation_run_id
                        WHERE transmission.id = NEW.e2b_transmission_id AND transmission.study_id = run.study_id))
                BEGIN SELECT RAISE(ABORT, 'invalid PV reconciliation item insert state, sequence or study scope'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_reporting_packages_insert_gate BEFORE INSERT ON regulated_reporting_packages
                WHEN NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'reporting packages must be inserted as unapproved drafts'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_kits_v2_insert_gate BEFORE INSERT ON regulated_rtms_kits
                WHEN NEW.status <> 'available'
                    OR NOT ((NEW.imp_batch_id IS NULL AND NEW.imp_shipment_id IS NULL AND NEW.supply_binding_sha256 IS NULL)
                        OR (NEW.imp_batch_id IS NOT NULL AND NEW.imp_shipment_id IS NOT NULL AND NEW.supply_binding_sha256 IS NOT NULL))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM kit insert state or supply binding'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_randomizations_v2_insert_gate BEFORE INSERT ON regulated_rtms_randomizations
                WHEN NEW.status <> 'dispensed'
                    OR NOT EXISTS (SELECT 1 FROM regulated_rtms_kits kit WHERE kit.id = NEW.kit_id AND kit.study_id = NEW.study_id
                        AND kit.study_site_id IS NEW.study_site_id AND kit.status = 'available')
                    OR NOT (
                        (NEW.rtms_design_id IS NULL AND NEW.rtms_schedule_id IS NULL AND NEW.rtms_schedule_slot_id IS NULL
                            AND NEW.eligibility_assessment_id IS NULL AND NEW.stratum_code IS NULL
                            AND NEW.eligibility_snapshot_sha256 IS NULL AND NEW.allocation_method = 'fefo_dispensing_not_randomization')
                        OR
                        (NEW.rtms_design_id IS NOT NULL AND NEW.rtms_schedule_id IS NOT NULL AND NEW.rtms_schedule_slot_id IS NOT NULL
                            AND NEW.eligibility_assessment_id IS NOT NULL AND NEW.stratum_code IS NOT NULL
                            AND NEW.eligibility_snapshot_sha256 IS NOT NULL AND NEW.allocation_method = 'external_signed_schedule'
                            AND EXISTS (SELECT 1 FROM regulated_rtms_schedule_slots slot
                                JOIN regulated_rtms_schedules schedule ON schedule.id = slot.rtms_schedule_id
                                JOIN regulated_rtms_designs design ON design.id = schedule.rtms_design_id
                                WHERE slot.id = NEW.rtms_schedule_slot_id AND slot.study_id = NEW.study_id AND slot.status = 'available'
                                    AND slot.stratum_code = NEW.stratum_code AND slot.allocation_code = NEW.randomization_number
                                    AND schedule.id = NEW.rtms_schedule_id AND schedule.status = 'approved'
                                    AND design.id = NEW.rtms_design_id AND design.status = 'active')
                            AND EXISTS (SELECT 1 FROM eligibility_assessments assessment
                                WHERE assessment.id = NEW.eligibility_assessment_id
                                    AND assessment.subject_id = NEW.subject_id AND assessment.eligible = 1))
                    )
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM allocation insert state or cross-scope reference'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_accountability_v2_insert_gate BEFORE INSERT ON regulated_imp_accountability
                WHEN NOT EXISTS (SELECT 1 FROM regulated_rtms_kits kit WHERE kit.id = NEW.kit_id AND kit.study_id = NEW.study_id
                        AND kit.study_site_id IS NEW.study_site_id)
                    OR (NEW.subject_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM subjects subject WHERE subject.id = NEW.subject_id
                        AND subject.study_id = NEW.study_id AND subject.study_site_id IS NEW.study_site_id))
                    OR NEW.sequence <> COALESCE((SELECT MAX(entry.sequence) FROM regulated_imp_accountability entry WHERE entry.kit_id = NEW.kit_id), 0) + 1
                    OR NEW.event_sha256 IS NULL
                    OR NEW.previous_event_sha256 IS NOT (SELECT entry.event_sha256 FROM regulated_imp_accountability entry
                        WHERE entry.kit_id = NEW.kit_id ORDER BY entry.sequence DESC LIMIT 1)
                BEGIN SELECT RAISE(ABORT, 'invalid IMP accountability sequence, previous hash or scope'); END
                SQL);
            foreach (['regulated_imp_products', 'regulated_imp_supply_events'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_prevent_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'regulated evidence is append-only'); END");
                DB::statement("CREATE TRIGGER {$table}_prevent_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'regulated evidence is append-only'); END");
            }
            foreach (['regulated_rtms_designs', 'regulated_rtms_schedules', 'regulated_rtms_schedule_slots', 'regulated_imp_batches', 'regulated_imp_shipments', 'regulated_imp_reconciliations', 'regulated_pv_reconciliation_runs', 'regulated_pv_reconciliation_items', 'regulated_reporting_packages'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_prevent_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'regulated evidence is append-only'); END");
            }
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_designs_controlled_update BEFORE UPDATE ON regulated_rtms_designs
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.regulated_profile_id IS NOT OLD.regulated_profile_id
                    OR NEW.study_build_release_id IS NOT OLD.study_build_release_id OR NEW.version IS NOT OLD.version
                    OR NEW.definition_payload IS NOT OLD.definition_payload OR NEW.definition_sha256 IS NOT OLD.definition_sha256
                    OR NEW.profile_snapshot_sha256 IS NOT OLD.profile_snapshot_sha256 OR NEW.build_manifest_sha256 IS NOT OLD.build_manifest_sha256
                    OR NEW.created_by IS NOT OLD.created_by
                    OR NOT ((OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by <> OLD.created_by)
                        OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_at IS NOT NULL))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM design transition'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_schedules_controlled_update BEFORE UPDATE ON regulated_rtms_schedules
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.rtms_design_id IS NOT OLD.rtms_design_id
                    OR NEW.source_name IS NOT OLD.source_name OR NEW.statistician_identifier IS NOT OLD.statistician_identifier
                    OR NEW.signing_key_id IS NOT OLD.signing_key_id OR NEW.signature_algorithm IS NOT OLD.signature_algorithm
                    OR NEW.detached_signature IS NOT OLD.detached_signature OR NEW.schedule_sha256 IS NOT OLD.schedule_sha256
                    OR NEW.row_count IS NOT OLD.row_count OR NEW.imported_by IS NOT OLD.imported_by
                    OR OLD.status <> 'imported' OR NEW.status <> 'approved' OR NEW.approved_by IS NULL
                    OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.imported_by
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM schedule approval'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_schedule_slots_controlled_update BEFORE UPDATE ON regulated_rtms_schedule_slots
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.rtms_schedule_id IS NOT OLD.rtms_schedule_id
                    OR NEW.sequence IS NOT OLD.sequence OR NEW.stratum_code IS NOT OLD.stratum_code
                    OR NEW.allocation_code IS NOT OLD.allocation_code OR NEW.treatment_arm IS NOT OLD.treatment_arm
                    OR NEW.row_sha256 IS NOT OLD.row_sha256 OR OLD.status <> 'available' OR NEW.status <> 'consumed'
                    OR NEW.consumed_subject_id IS NULL OR NEW.consumed_by IS NULL OR NEW.consumed_at IS NULL
                    OR NOT EXISTS (SELECT 1 FROM subjects subject WHERE subject.id = NEW.consumed_subject_id AND subject.study_id = NEW.study_id)
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM slot consumption'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_batches_controlled_update BEFORE UPDATE ON regulated_imp_batches
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.imp_product_id IS NOT OLD.imp_product_id
                    OR NEW.batch_number IS NOT OLD.batch_number OR NEW.expires_at IS NOT OLD.expires_at
                    OR NEW.released_quantity IS NOT OLD.released_quantity OR NEW.created_by IS NOT OLD.created_by
                    OR OLD.qp_status <> 'pending' OR NEW.qp_status NOT IN ('released','rejected')
                    OR NEW.qp_release_evidence IS NULL OR NEW.qp_evidence_sha256 IS NULL OR NEW.qp_decided_by IS NULL
                    OR NEW.qp_decided_at IS NULL OR NEW.qp_decided_by = OLD.created_by
                BEGIN SELECT RAISE(ABORT, 'invalid QP decision'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_shipments_controlled_update BEFORE UPDATE ON regulated_imp_shipments
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.imp_batch_id IS NOT OLD.imp_batch_id
                    OR NEW.destination_site_id IS NOT OLD.destination_site_id OR NEW.shipment_number IS NOT OLD.shipment_number
                    OR NEW.origin_depot IS NOT OLD.origin_depot OR NEW.quantity IS NOT OLD.quantity
                    OR NEW.dispatch_evidence IS NOT OLD.dispatch_evidence OR NEW.dispatch_sha256 IS NOT OLD.dispatch_sha256
                    OR NEW.dispatched_by IS NOT OLD.dispatched_by OR NEW.dispatched_at IS NOT OLD.dispatched_at
                    OR NOT ((OLD.status = 'dispatched' AND NEW.status IN ('received','quarantined')
                            AND NEW.received_by IS NOT NULL AND NEW.received_at IS NOT NULL AND NEW.receipt_evidence IS NOT NULL
                            AND NEW.receipt_sha256 IS NOT NULL AND NEW.received_by <> OLD.dispatched_by AND NEW.temperature_excursion IS NOT NULL)
                        OR (OLD.status = 'quarantined' AND NEW.status IN ('released','rejected')
                            AND NEW.quarantine_decided_by IS NOT NULL AND NEW.quarantine_decided_at IS NOT NULL
                            AND NEW.quarantine_decision_evidence IS NOT NULL AND NEW.quarantine_decision_sha256 IS NOT NULL
                            AND NEW.quarantine_decided_by <> OLD.dispatched_by AND NEW.quarantine_decided_by <> OLD.received_by))
                BEGIN SELECT RAISE(ABORT, 'invalid IMP shipment transition'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_imp_reconciliations_controlled_update BEFORE UPDATE ON regulated_imp_reconciliations
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
                    OR NEW.imp_batch_id IS NOT OLD.imp_batch_id OR NEW.reconciliation_type IS NOT OLD.reconciliation_type
                    OR NEW.cutoff_at IS NOT OLD.cutoff_at OR NEW.counts_snapshot IS NOT OLD.counts_snapshot
                    OR NEW.unresolved_items IS NOT OLD.unresolved_items OR NEW.unresolved_count IS NOT OLD.unresolved_count
                    OR NEW.snapshot_sha256 IS NOT OLD.snapshot_sha256 OR NEW.prepared_by IS NOT OLD.prepared_by
                    OR OLD.status <> 'ready' OR NEW.status <> 'approved' OR OLD.unresolved_count <> 0
                    OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.prepared_by
                BEGIN SELECT RAISE(ABORT, 'invalid IMP reconciliation approval'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliation_runs_controlled_update BEFORE UPDATE ON regulated_pv_reconciliation_runs
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.period_from IS NOT OLD.period_from OR NEW.period_to IS NOT OLD.period_to
                    OR NEW.source_system IS NOT OLD.source_system OR NEW.source_snapshot IS NOT OLD.source_snapshot
                    OR NEW.source_snapshot_sha256 IS NOT OLD.source_snapshot_sha256 OR NEW.signing_key_id IS NOT OLD.signing_key_id
                    OR NEW.signature_algorithm IS NOT OLD.signature_algorithm OR NEW.detached_signature IS NOT OLD.detached_signature
                    OR NEW.line_count IS NOT OLD.line_count OR NEW.performed_by IS NOT OLD.performed_by
                    OR NOT ((OLD.status = 'open' AND NEW.status = 'ready' AND NEW.unresolved_count = 0)
                        OR (OLD.status = 'ready' AND NEW.status = 'approved' AND OLD.unresolved_count = 0
                            AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by <> OLD.performed_by))
                BEGIN SELECT RAISE(ABORT, 'invalid PV reconciliation run transition'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_pv_reconciliation_items_controlled_update BEFORE UPDATE ON regulated_pv_reconciliation_items
                WHEN NEW.reconciliation_run_id IS NOT OLD.reconciliation_run_id OR NEW.sequence IS NOT OLD.sequence
                    OR NEW.case_number IS NOT OLD.case_number OR NEW.safety_case_version_id IS NOT OLD.safety_case_version_id
                    OR NEW.e2b_transmission_id IS NOT OLD.e2b_transmission_id
                    OR NEW.external_message_identifier IS NOT OLD.external_message_identifier
                    OR NEW.external_ack_code IS NOT OLD.external_ack_code OR NEW.local_ack_code IS NOT OLD.local_ack_code
                    OR NEW.discrepancy_type IS NOT OLD.discrepancy_type OR NEW.owner_id IS NOT OLD.owner_id
                    OR NEW.due_at IS NOT OLD.due_at OR NEW.source_line_snapshot IS NOT OLD.source_line_snapshot
                    OR NEW.source_line_sha256 IS NOT OLD.source_line_sha256 OR OLD.status <> 'open' OR NEW.status <> 'resolved'
                    OR NEW.resolution_code IS NULL OR NEW.resolution_notes IS NULL OR NEW.resolution_evidence_sha256 IS NULL
                    OR NEW.resolved_by IS NULL OR NEW.resolved_at IS NULL
                BEGIN SELECT RAISE(ABORT, 'invalid PV discrepancy resolution'); END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_reporting_packages_controlled_update BEFORE UPDATE ON regulated_reporting_packages
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.package_type IS NOT OLD.package_type
                    OR NEW.reporting_period_from IS NOT OLD.reporting_period_from OR NEW.reporting_period_to IS NOT OLD.reporting_period_to
                    OR NEW.data_cutoff_at IS NOT OLD.data_cutoff_at OR NEW.source_hashes IS NOT OLD.source_hashes
                    OR NEW.counts_snapshot IS NOT OLD.counts_snapshot OR NEW.listing_snapshot IS NOT OLD.listing_snapshot
                    OR NEW.snapshot_sha256 IS NOT OLD.snapshot_sha256 OR NEW.prepared_by IS NOT OLD.prepared_by
                    OR OLD.status <> 'draft' OR NEW.status <> 'approved' OR NEW.approved_by IS NULL
                    OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.prepared_by
                BEGIN SELECT RAISE(ABORT, 'invalid reporting package approval'); END
                SQL);
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_kits_controlled_update');
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_kits_prevent_delete');
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_kits_controlled_update BEFORE UPDATE ON regulated_rtms_kits
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
                    OR NEW.imp_batch_id IS NOT OLD.imp_batch_id OR NEW.imp_shipment_id IS NOT OLD.imp_shipment_id
                    OR NEW.supply_binding_sha256 IS NOT OLD.supply_binding_sha256
                    OR NEW.kit_code IS NOT OLD.kit_code OR NEW.blinded_label IS NOT OLD.blinded_label
                    OR NEW.treatment_arm IS NOT OLD.treatment_arm OR NEW.lot_number IS NOT OLD.lot_number
                    OR NEW.expires_at IS NOT OLD.expires_at
                    OR NOT ((OLD.status = 'available' AND NEW.status IN ('dispensed','destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed'))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM kit transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_kits_prevent_delete BEFORE DELETE ON regulated_rtms_kits BEGIN SELECT RAISE(ABORT, 'RTSM kit is append-only'); END");
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_randomizations_controlled_update');
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_randomizations_prevent_delete');
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_randomizations_controlled_update BEFORE UPDATE ON regulated_rtms_randomizations
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.subject_id IS NOT OLD.subject_id
                    OR NEW.study_site_id IS NOT OLD.study_site_id OR NEW.kit_id IS NOT OLD.kit_id
                    OR NEW.rtms_design_id IS NOT OLD.rtms_design_id OR NEW.rtms_schedule_id IS NOT OLD.rtms_schedule_id
                    OR NEW.rtms_schedule_slot_id IS NOT OLD.rtms_schedule_slot_id
                    OR NEW.eligibility_assessment_id IS NOT OLD.eligibility_assessment_id
                    OR NEW.stratum_code IS NOT OLD.stratum_code OR NEW.eligibility_snapshot_sha256 IS NOT OLD.eligibility_snapshot_sha256
                    OR NEW.randomization_number IS NOT OLD.randomization_number OR NEW.stratification IS NOT OLD.stratification
                    OR NEW.treatment_arm IS NOT OLD.treatment_arm OR NEW.allocation_method IS NOT OLD.allocation_method
                    OR NEW.randomized_at IS NOT OLD.randomized_at OR NEW.randomized_by IS NOT OLD.randomized_by
                    OR OLD.status <> 'dispensed' OR NEW.status <> 'unblinded'
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM allocation transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_randomizations_prevent_delete BEFORE DELETE ON regulated_rtms_randomizations BEGIN SELECT RAISE(ABORT, 'RTSM allocation is append-only'); END");
            DB::statement("CREATE TRIGGER regulated_imp_accountability_prevent_update BEFORE UPDATE ON regulated_imp_accountability BEGIN SELECT RAISE(ABORT, 'IMP accountability is append-only'); END");
            DB::statement("CREATE TRIGGER regulated_imp_accountability_prevent_delete BEFORE DELETE ON regulated_imp_accountability BEGIN SELECT RAISE(ABORT, 'IMP accountability is append-only'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP INDEX IF EXISTS rtms_design_one_draft;
                DROP INDEX IF EXISTS rtms_design_one_active;
                DROP FUNCTION IF EXISTS validate_profile_b_operations_insert() CASCADE;
                DROP FUNCTION IF EXISTS protect_reporting_package_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_pv_recon_item_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_pv_recon_run_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_imp_reconciliation_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_imp_shipment_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_imp_batch_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_rtms_slot_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_rtms_schedule_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_rtms_design_v2() CASCADE;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach ([
                'regulated_rtms_designs_insert_gate',
                'regulated_rtms_schedules_insert_gate',
                'regulated_rtms_schedule_slots_insert_gate',
                'regulated_imp_products_insert_gate',
                'regulated_imp_batches_insert_gate',
                'regulated_imp_shipments_insert_gate',
                'regulated_imp_supply_events_insert_gate',
                'regulated_imp_reconciliations_insert_gate',
                'regulated_pv_reconciliation_runs_insert_gate',
                'regulated_pv_reconciliation_items_insert_gate',
                'regulated_reporting_packages_insert_gate',
                'regulated_rtms_kits_v2_insert_gate',
                'regulated_rtms_randomizations_v2_insert_gate',
                'regulated_imp_accountability_v2_insert_gate',
            ] as $trigger) {
                DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
            }
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_kits_controlled_update');
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_kits_prevent_delete');
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_randomizations_controlled_update');
            DB::statement('DROP TRIGGER IF EXISTS regulated_rtms_randomizations_prevent_delete');
            DB::statement('DROP TRIGGER IF EXISTS regulated_imp_accountability_prevent_update');
            DB::statement('DROP TRIGGER IF EXISTS regulated_imp_accountability_prevent_delete');
            DB::statement('DROP INDEX IF EXISTS rtms_design_one_draft');
            DB::statement('DROP INDEX IF EXISTS rtms_design_one_active');
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS regulated_blind_break_requests_insert_gate');
        }

        Schema::table('regulated_imp_accountability', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('witnessed_by');
            $table->dropUnique(['event_sha256']);
            $table->dropColumn(['witness_evidence_sha256', 'previous_event_sha256', 'event_sha256']);
        });
        Schema::table('regulated_rtms_randomizations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('eligibility_assessment_id');
            $table->dropUnique('regulated_rtms_randomizations_rtms_schedule_slot_id_unique');
            $table->dropConstrainedForeignId('rtms_schedule_slot_id');
            $table->dropConstrainedForeignId('rtms_schedule_id');
            $table->dropConstrainedForeignId('rtms_design_id');
            $table->dropColumn(['stratum_code', 'eligibility_snapshot_sha256']);
        });
        $isPostgres = DB::getDriverName() === 'pgsql';
        Schema::table('regulated_rtms_kits', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('rtms_kit_shipment_scope_fk');
                $table->dropForeign('rtms_kit_batch_study_fk');
            } else {
                $table->dropForeign(['imp_shipment_id', 'study_id', 'study_site_id']);
                $table->dropForeign(['imp_batch_id', 'study_id']);
            }
            $table->dropConstrainedForeignId('imp_shipment_id');
            $table->dropConstrainedForeignId('imp_batch_id');
            $table->dropUnique(['supply_binding_sha256']);
            $table->dropColumn('supply_binding_sha256');
        });

        Schema::dropIfExists('regulated_reporting_packages');
        Schema::dropIfExists('regulated_pv_reconciliation_items');
        Schema::dropIfExists('regulated_pv_reconciliation_runs');
        Schema::dropIfExists('regulated_imp_reconciliations');
        Schema::dropIfExists('regulated_imp_supply_events');
        Schema::dropIfExists('regulated_imp_shipments');
        Schema::dropIfExists('regulated_imp_batches');
        Schema::dropIfExists('regulated_imp_products');
        Schema::dropIfExists('regulated_rtms_schedule_slots');
        Schema::dropIfExists('regulated_rtms_schedules');
        Schema::dropIfExists('regulated_rtms_designs');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_regulated_rtms_kit() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'RTSM kits are append-only'; END IF;
                    IF NEW.study_id <> OLD.study_id OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id
                        OR NEW.kit_code <> OLD.kit_code OR NEW.blinded_label <> OLD.blinded_label
                        OR NEW.treatment_arm <> OLD.treatment_arm OR NEW.lot_number IS DISTINCT FROM OLD.lot_number
                        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at THEN RAISE EXCEPTION 'RTSM kit definition is immutable'; END IF;
                    IF NOT ((OLD.status = 'available' AND NEW.status IN ('dispensed','destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed')) THEN
                        RAISE EXCEPTION 'invalid RTSM kit lifecycle transition'; END IF;
                    RETURN NEW;
                END; $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_regulated_rtms_randomization() RETURNS trigger AS $$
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
                END; $$ LANGUAGE plpgsql;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_kits_controlled_update BEFORE UPDATE ON regulated_rtms_kits
                WHEN NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
                    OR NEW.kit_code IS NOT OLD.kit_code OR NEW.blinded_label IS NOT OLD.blinded_label
                    OR NEW.treatment_arm IS NOT OLD.treatment_arm OR NEW.lot_number IS NOT OLD.lot_number
                    OR NEW.expires_at IS NOT OLD.expires_at
                    OR NOT ((OLD.status = 'available' AND NEW.status IN ('dispensed','destroyed'))
                        OR (OLD.status = 'dispensed' AND NEW.status = 'returned')
                        OR (OLD.status = 'returned' AND NEW.status = 'destroyed'))
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM kit transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_kits_prevent_delete BEFORE DELETE ON regulated_rtms_kits BEGIN SELECT RAISE(ABORT, 'RTSM kit is append-only'); END");
            DB::statement(<<<'SQL'
                CREATE TRIGGER regulated_rtms_randomizations_controlled_update BEFORE UPDATE ON regulated_rtms_randomizations
                WHEN OLD.status <> 'dispensed' OR NEW.status <> 'unblinded'
                    OR NEW.study_id IS NOT OLD.study_id OR NEW.subject_id IS NOT OLD.subject_id
                    OR NEW.study_site_id IS NOT OLD.study_site_id OR NEW.kit_id IS NOT OLD.kit_id
                    OR NEW.randomization_number IS NOT OLD.randomization_number
                    OR NEW.stratification IS NOT OLD.stratification OR NEW.treatment_arm IS NOT OLD.treatment_arm
                    OR NEW.allocation_method IS NOT OLD.allocation_method OR NEW.randomized_at IS NOT OLD.randomized_at
                    OR NEW.randomized_by IS NOT OLD.randomized_by
                BEGIN SELECT RAISE(ABORT, 'invalid RTSM allocation transition'); END
                SQL);
            DB::statement("CREATE TRIGGER regulated_rtms_randomizations_prevent_delete BEFORE DELETE ON regulated_rtms_randomizations BEGIN SELECT RAISE(ABORT, 'RTSM allocation is append-only'); END");
            $this->installSqliteBlindBreakInsertGate();
        }
    }

    private function installSqliteBlindBreakInsertGate(): void
    {
        DB::statement(<<<'SQL'
            CREATE TRIGGER regulated_blind_break_requests_insert_gate BEFORE INSERT ON regulated_blind_break_requests
            WHEN NEW.status <> 'pending' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.unblinded_at IS NOT NULL
                OR NOT EXISTS (SELECT 1 FROM regulated_rtms_randomizations randomization
                    WHERE randomization.id = NEW.randomization_id AND randomization.status = 'dispensed')
            BEGIN SELECT RAISE(ABORT, 'blind break requests must be inserted pending for a blinded allocation'); END
            SQL);
    }
};
