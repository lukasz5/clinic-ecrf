<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_build_releases', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'study_build_id_study_unique');
        });
        Schema::table('regulated_plan_endpoints', function (Blueprint $table): void {
            $table->unique(['id', 'plan_version_id', 'study_id'], 'reg_endpoint_execution_scope_unique');
        });

        Schema::create('regulated_execution_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained('study_build_releases')->restrictOnDelete();
            $table->string('plan_type', 20);
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->text('manifest');
            $table->string('manifest_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'plan_type', 'version'], 'reg_execution_release_version_unique');
            $table->unique(['id', 'study_id'], 'reg_execution_release_study_unique');
            $table->unique(['id', 'plan_version_id', 'study_id'], 'reg_execution_release_plan_unique');
            $table->index(['study_id', 'plan_type', 'status'], 'reg_execution_release_worklist_idx');
            $table->foreign(
                ['plan_version_id', 'study_id', 'plan_type'],
                'reg_execution_release_plan_fk',
            )->references(['id', 'study_id', 'plan_type'])->on('regulated_plan_versions')->restrictOnDelete();
            $table->foreign(
                ['study_build_release_id', 'study_id'],
                'reg_execution_release_build_fk',
            )->references(['id', 'study_id'])->on('study_build_releases')->restrictOnDelete();
        });

        Schema::create('regulated_device_units', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->constrained('regulated_devices')->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->string('unit_identifier', 200);
            $table->string('udi_pi', 300)->nullable();
            $table->string('serial_number', 200)->nullable();
            $table->string('lot_number', 200)->nullable();
            $table->string('batch_number', 200)->nullable();
            $table->string('role', 30)->default('investigational');
            $table->string('status', 30);
            $table->foreignId('current_subject_id')->nullable()->constrained('subjects')->restrictOnDelete();
            $table->unsignedInteger('event_sequence')->default(0);
            $table->string('ledger_hash', 64);
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('registered_at');
            $table->timestamps();
            $table->unique(['study_id', 'unit_identifier'], 'reg_device_unit_identifier_unique');
            $table->unique(['id', 'study_id', 'study_site_id'], 'reg_device_unit_scope_unique');
            $table->index(['study_id', 'status', 'study_site_id'], 'reg_device_unit_worklist_idx');
            $table->foreign(
                ['device_id', 'study_id', 'study_site_id'],
                'reg_device_unit_device_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_devices')->restrictOnDelete();
            $table->foreign(
                ['current_subject_id', 'study_id', 'study_site_id'],
                'reg_device_unit_subject_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_device_unit_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_device_unit_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('device_unit_id')->constrained('regulated_device_units')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action', 30);
            $table->text('reason')->nullable();
            $table->text('condition_notes')->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('witnessed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamps();
            $table->unique(['device_unit_id', 'sequence'], 'reg_device_unit_event_sequence_unique');
            $table->index(['study_id', 'action', 'occurred_at'], 'reg_device_unit_event_worklist_idx');
            $table->foreign(
                ['device_unit_id', 'study_id', 'study_site_id'],
                'reg_device_unit_event_unit_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_device_units')->restrictOnDelete();
            $table->foreign(
                ['subject_id', 'study_id', 'study_site_id'],
                'reg_device_unit_event_subject_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_device_unit_event_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::table('regulated_specimens', function (Blueprint $table): void {
            $table->foreignId('parent_specimen_id')->nullable()->after('study_site_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->string('container_type', 120)->nullable()->after('specimen_type');
            $table->string('additive', 120)->nullable()->after('container_type');
            $table->decimal('initial_volume', 14, 4)->nullable()->after('additive');
            $table->decimal('volume_balance', 14, 4)->nullable()->after('initial_volume');
            $table->string('volume_unit', 30)->nullable()->after('volume_balance');
            $table->unsignedInteger('volume_sequence')->default(0)->after('custody_hash');
            $table->string('volume_hash', 64)->nullable()->after('volume_sequence');
            $table->unique(['id', 'study_id', 'study_site_id', 'volume_unit'], 'reg_specimen_volume_scope_unique');
            $table->foreign(
                ['parent_specimen_id', 'study_id', 'study_site_id'],
                'reg_specimen_parent_scope_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
        });

        Schema::create('regulated_specimen_volume_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('related_specimen_id')->nullable()->constrained('regulated_specimens')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action', 30);
            $table->decimal('delta_volume', 14, 4);
            $table->decimal('balance_after', 14, 4);
            $table->string('volume_unit', 30);
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamps();
            $table->unique(['specimen_id', 'sequence'], 'reg_specimen_volume_sequence_unique');
            $table->index(['study_id', 'action', 'occurred_at'], 'reg_specimen_volume_worklist_idx');
            $table->foreign(
                ['specimen_id', 'study_id', 'study_site_id', 'volume_unit'],
                'reg_specimen_volume_specimen_fk',
            )->references(['id', 'study_id', 'study_site_id', 'volume_unit'])->on('regulated_specimens')->restrictOnDelete();
            $table->foreign(
                ['related_specimen_id', 'study_id', 'study_site_id'],
                'reg_specimen_volume_related_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
        });

        Schema::create('regulated_assays', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('plan_endpoint_id')->constrained('regulated_plan_endpoints')->restrictOnDelete();
            $table->string('assay_code', 150);
            $table->string('name', 300);
            $table->unsignedInteger('version');
            $table->string('unit', 100)->nullable();
            $table->text('reference_method')->nullable();
            $table->string('definition_sha256', 64);
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'assay_code', 'version'], 'reg_assay_version_unique');
            $table->unique(['id', 'study_id'], 'reg_assay_study_unique');
            $table->foreign(
                ['execution_release_id', 'plan_version_id', 'study_id'],
                'reg_assay_execution_release_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['plan_endpoint_id', 'plan_version_id', 'study_id'],
                'reg_assay_endpoint_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_plan_endpoints')->restrictOnDelete();
        });

        Schema::create('regulated_lab_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->foreignId('analyzer_id')->constrained('regulated_analyzers')->restrictOnDelete();
            $table->foreignId('assay_id')->constrained('regulated_assays')->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->string('run_number', 150);
            $table->string('reagent_lot', 150)->nullable();
            $table->string('calibrator_lot', 150)->nullable();
            $table->string('control_lot', 150)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 30)->default('open');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'run_number'], 'reg_lab_run_number_unique');
            $table->unique(['id', 'study_id'], 'reg_lab_run_study_unique');
            $table->unique(['id', 'study_id', 'study_site_id'], 'reg_lab_run_scope_unique');
            $table->index(['study_id', 'status', 'started_at'], 'reg_lab_run_worklist_idx');
            $table->foreign(
                ['specimen_id', 'study_id', 'study_site_id'],
                'reg_lab_run_specimen_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
            $table->foreign(
                ['analyzer_id', 'study_id'],
                'reg_lab_run_analyzer_fk',
            )->references(['id', 'study_id'])->on('regulated_analyzers')->restrictOnDelete();
            $table->foreign(
                ['assay_id', 'study_id'],
                'reg_lab_run_assay_fk',
            )->references(['id', 'study_id'])->on('regulated_assays')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_lab_run_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_lab_qc_results', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('lab_run_id')->constrained('regulated_lab_runs')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('control_name', 200);
            $table->string('control_lot', 150)->nullable();
            $table->decimal('observed_value', 18, 6);
            $table->decimal('expected_min', 18, 6);
            $table->decimal('expected_max', 18, 6);
            $table->boolean('passed');
            $table->timestamp('occurred_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lab_run_id', 'sequence'], 'reg_lab_qc_result_sequence_unique');
            $table->foreign(
                ['lab_run_id', 'study_id'],
                'reg_lab_qc_result_run_fk',
            )->references(['id', 'study_id'])->on('regulated_lab_runs')->restrictOnDelete();
        });

        Schema::create('regulated_lab_qc_decisions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('lab_run_id')->constrained('regulated_lab_runs')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('decision', 30);
            $table->text('reason');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['lab_run_id', 'version'], 'reg_lab_qc_decision_version_unique');
            $table->unique(['id', 'lab_run_id', 'study_id'], 'reg_lab_qc_decision_scope_unique');
            $table->foreign(
                ['lab_run_id', 'study_id'],
                'reg_lab_qc_decision_run_fk',
            )->references(['id', 'study_id'])->on('regulated_lab_runs')->restrictOnDelete();
        });

        Schema::table('regulated_performance_results', function (Blueprint $table): void {
            $table->foreignId('lab_run_id')->nullable()->after('study_site_id')->constrained('regulated_lab_runs')->restrictOnDelete();
            $table->foreignId('plan_endpoint_id')->nullable()->after('lab_run_id')->constrained('regulated_plan_endpoints')->restrictOnDelete();
            $table->foreignId('qc_decision_id')->nullable()->after('plan_endpoint_id')->constrained('regulated_lab_qc_decisions')->restrictOnDelete();
            $table->foreign(
                ['lab_run_id', 'study_id', 'study_site_id'],
                'reg_performance_result_run_scope_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_lab_runs')->restrictOnDelete();
        });

        DB::statement("CREATE UNIQUE INDEX reg_execution_one_draft ON regulated_execution_releases (study_id, plan_type) WHERE status = 'draft'");
        DB::statement("CREATE UNIQUE INDEX reg_execution_one_active ON regulated_execution_releases (study_id, plan_type) WHERE status = 'active'");

        if (DB::getDriverName() === 'pgsql') {
            $this->createPostgresControls();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->createSqliteControls();
        }
    }

    private function createPostgresControls(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE regulated_execution_releases
                ADD CONSTRAINT reg_execution_plan_type_check CHECK (plan_type IN ('cip', 'psp')),
                ADD CONSTRAINT reg_execution_status_check CHECK (status IN ('draft', 'active', 'superseded')),
                ADD CONSTRAINT reg_execution_approval_check CHECK (
                    (status = 'draft' AND approved_by IS NULL AND approved_at IS NULL AND superseded_by_id IS NULL AND superseded_at IS NULL)
                    OR (status = 'active' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by IS DISTINCT FROM created_by AND superseded_by_id IS NULL AND superseded_at IS NULL)
                    OR (status = 'superseded' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by IS DISTINCT FROM created_by AND superseded_by_id IS NOT NULL AND superseded_at IS NOT NULL)
                );

            ALTER TABLE regulated_device_units
                ADD CONSTRAINT reg_device_unit_role_check CHECK (role IN ('investigational', 'comparator')),
                ADD CONSTRAINT reg_device_unit_identity_check CHECK (udi_pi IS NOT NULL OR serial_number IS NOT NULL OR lot_number IS NOT NULL OR batch_number IS NOT NULL),
                ADD CONSTRAINT reg_device_unit_status_check CHECK (status IN ('received', 'assigned', 'used', 'implanted', 'explanted', 'quarantined', 'released', 'returned', 'destroyed', 'reconciled'));

            ALTER TABLE regulated_specimens
                ADD CONSTRAINT reg_specimen_volume_check CHECK (
                    (initial_volume IS NULL AND volume_balance IS NULL AND volume_unit IS NULL)
                    OR (initial_volume > 0 AND volume_balance >= 0 AND volume_unit IS NOT NULL)
                );

            ALTER TABLE regulated_lab_runs
                ADD CONSTRAINT reg_lab_run_status_check CHECK (status IN ('open', 'pending_override', 'accepted', 'rejected'));
            ALTER TABLE regulated_lab_qc_decisions
                ADD CONSTRAINT reg_lab_qc_decision_check CHECK (decision IN ('accepted', 'rejected', 'pending_override', 'override_accepted')),
                ADD CONSTRAINT reg_lab_qc_override_approval_check CHECK (
                    (decision IN ('accepted', 'rejected', 'pending_override') AND approved_by IS NULL AND approved_at IS NULL)
                    OR (decision = 'override_accepted' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by IS DISTINCT FROM decided_by)
                );

            CREATE OR REPLACE FUNCTION protect_regulated_execution_release()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'regulated execution releases are append-only';
                END IF;
                IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at']
                    IS DISTINCT FROM
                   to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at'] THEN
                    RAISE EXCEPTION 'regulated execution release definition is immutable';
                END IF;
                IF NOT (
                    (OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS DISTINCT FROM NEW.created_by)
                    OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL)
                ) THEN
                    RAISE EXCEPTION 'invalid regulated execution release lifecycle';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_execution_releases_lifecycle
            BEFORE UPDATE OR DELETE ON regulated_execution_releases
            FOR EACH ROW EXECUTE FUNCTION protect_regulated_execution_release();

            CREATE OR REPLACE FUNCTION prevent_profiles_cd_evidence_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'profiles C/D evidence is append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_device_unit_events_append_only
            BEFORE UPDATE OR DELETE ON regulated_device_unit_events
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_evidence_mutation();
            CREATE TRIGGER regulated_specimen_volume_events_append_only
            BEFORE UPDATE OR DELETE ON regulated_specimen_volume_events
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_evidence_mutation();
            CREATE TRIGGER regulated_assays_append_only
            BEFORE UPDATE OR DELETE ON regulated_assays
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_evidence_mutation();
            CREATE TRIGGER regulated_lab_qc_results_append_only
            BEFORE UPDATE OR DELETE ON regulated_lab_qc_results
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_evidence_mutation();
            CREATE TRIGGER regulated_performance_results_append_only
            BEFORE UPDATE OR DELETE ON regulated_performance_results
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_evidence_mutation();

            CREATE OR REPLACE FUNCTION require_accepted_qc_for_performance_result()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL THEN
                    RAISE EXCEPTION 'performance result requires lab run, approved endpoint and QC decision';
                END IF;
                IF NOT EXISTS (
                    SELECT 1
                    FROM regulated_lab_runs r
                    JOIN regulated_assays a ON a.id = r.assay_id
                    JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                    JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                    WHERE r.id = NEW.lab_run_id
                      AND r.study_id = NEW.study_id
                      AND r.study_site_id = NEW.study_site_id
                      AND r.specimen_id = NEW.specimen_id
                      AND r.analyzer_id = NEW.analyzer_id
                      AND r.status = 'accepted'
                      AND q.decision IN ('accepted', 'override_accepted')
                      AND a.plan_endpoint_id = NEW.plan_endpoint_id
                      AND x.status = 'active'
                ) THEN
                    RAISE EXCEPTION 'performance result requires an accepted QC run under an active execution release';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_performance_results_qc_gate
            BEFORE INSERT ON regulated_performance_results
            FOR EACH ROW EXECUTE FUNCTION require_accepted_qc_for_performance_result();
            SQL);
    }

    private function createSqliteControls(): void
    {
        foreach (['regulated_device_unit_events', 'regulated_specimen_volume_events', 'regulated_assays', 'regulated_lab_qc_results', 'regulated_performance_results'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END");
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER regulated_execution_releases_no_delete
            BEFORE DELETE ON regulated_execution_releases
            BEGIN SELECT RAISE(ABORT, 'regulated execution releases are append-only'); END;

            CREATE TRIGGER regulated_execution_releases_lifecycle
            BEFORE UPDATE ON regulated_execution_releases
            WHEN NOT (
                (OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS NOT NEW.created_by)
                OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL)
            )
            BEGIN SELECT RAISE(ABORT, 'invalid regulated execution release lifecycle'); END;

            CREATE TRIGGER regulated_performance_results_qc_gate
            BEFORE INSERT ON regulated_performance_results
            WHEN NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL
              OR NOT EXISTS (
                SELECT 1
                FROM regulated_lab_runs r
                JOIN regulated_assays a ON a.id = r.assay_id
                JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                WHERE r.id = NEW.lab_run_id
                  AND r.study_id = NEW.study_id
                  AND r.study_site_id = NEW.study_site_id
                  AND r.specimen_id = NEW.specimen_id
                  AND r.analyzer_id = NEW.analyzer_id
                  AND r.status = 'accepted'
                  AND q.decision IN ('accepted', 'override_accepted')
                  AND a.plan_endpoint_id = NEW.plan_endpoint_id
                  AND x.status = 'active'
              )
            BEGIN SELECT RAISE(ABORT, 'performance result requires an accepted QC run under an active execution release'); END;
            SQL);
    }

    public function down(): void
    {
        $isPostgres = DB::getDriverName() === 'pgsql';

        if ($isPostgres) {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS require_accepted_qc_for_performance_result() CASCADE;
                DROP FUNCTION IF EXISTS prevent_profiles_cd_evidence_mutation() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_execution_release() CASCADE;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_device_unit_events_no_update;
                DROP TRIGGER IF EXISTS regulated_device_unit_events_no_delete;
                DROP TRIGGER IF EXISTS regulated_specimen_volume_events_no_update;
                DROP TRIGGER IF EXISTS regulated_specimen_volume_events_no_delete;
                DROP TRIGGER IF EXISTS regulated_assays_no_update;
                DROP TRIGGER IF EXISTS regulated_assays_no_delete;
                DROP TRIGGER IF EXISTS regulated_lab_qc_results_no_update;
                DROP TRIGGER IF EXISTS regulated_lab_qc_results_no_delete;
                DROP TRIGGER IF EXISTS regulated_performance_results_no_update;
                DROP TRIGGER IF EXISTS regulated_performance_results_no_delete;
                DROP TRIGGER IF EXISTS regulated_execution_releases_no_delete;
                DROP TRIGGER IF EXISTS regulated_execution_releases_lifecycle;
                DROP TRIGGER IF EXISTS regulated_performance_results_qc_gate;
            SQL);
        }

        Schema::table('regulated_performance_results', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_performance_result_run_scope_fk');
            } else {
                $table->dropForeign(['lab_run_id', 'study_id', 'study_site_id']);
            }
            $table->dropConstrainedForeignId('qc_decision_id');
            $table->dropConstrainedForeignId('plan_endpoint_id');
            $table->dropConstrainedForeignId('lab_run_id');
        });
        Schema::dropIfExists('regulated_lab_qc_decisions');
        Schema::dropIfExists('regulated_lab_qc_results');
        Schema::dropIfExists('regulated_lab_runs');
        Schema::dropIfExists('regulated_assays');
        Schema::dropIfExists('regulated_specimen_volume_events');

        Schema::table('regulated_specimens', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_specimen_parent_scope_fk');
            } else {
                $table->dropForeign(['parent_specimen_id', 'study_id', 'study_site_id']);
            }
            $table->dropUnique('reg_specimen_volume_scope_unique');
            $table->dropConstrainedForeignId('parent_specimen_id');
            $table->dropColumn([
                'container_type', 'additive', 'initial_volume', 'volume_balance', 'volume_unit',
                'volume_sequence', 'volume_hash',
            ]);
        });

        Schema::dropIfExists('regulated_device_unit_events');
        Schema::dropIfExists('regulated_device_units');
        Schema::dropIfExists('regulated_execution_releases');

        Schema::table('regulated_plan_endpoints', function (Blueprint $table): void {
            $table->dropUnique('reg_endpoint_execution_scope_unique');
        });
        Schema::table('study_build_releases', function (Blueprint $table): void {
            $table->dropUnique('study_build_id_study_unique');
        });
    }
};
