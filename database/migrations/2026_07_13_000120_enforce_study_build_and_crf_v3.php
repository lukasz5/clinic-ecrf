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
            $table->foreignId('protocol_amendment_id')->nullable()->after('regulated_profile_id')
                ->constrained('protocol_amendments')->restrictOnDelete();
        });

        Schema::table('studies', function (Blueprint $table): void {
            $table->foreignId('active_study_build_release_id')->nullable()->after('protocol_version')
                ->constrained('study_build_releases')->restrictOnDelete();
        });

        Schema::table('protocol_amendments', function (Blueprint $table): void {
            $table->foreignId('base_study_build_release_id')->nullable()->after('study_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->foreignId('target_study_build_release_id')->nullable()->after('base_study_build_release_id')
                ->constrained('study_build_releases')->restrictOnDelete();
        });

        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->foreignId('study_build_release_id')->nullable()->after('study_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->index(['study_id', 'study_build_release_id'], 'subject_visits_build_idx');
        });

        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->foreignId('study_build_release_id')->nullable()->after('study_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->index(['study_id', 'study_build_release_id'], 'crf_instances_build_idx');
        });

        Schema::create('study_build_activations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained()->restrictOnDelete();
            $table->foreignId('previous_study_build_release_id')->nullable()
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->foreignId('protocol_amendment_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('build_manifest_sha256', 64);
            $table->string('previous_manifest_sha256', 64)->nullable();
            $table->text('reason');
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['study_id', 'sequence'], 'study_build_activation_sequence_unique');
            $table->unique('study_build_release_id', 'study_build_activation_release_unique');
            $table->index(['study_id', 'activated_at'], 'study_build_activation_timeline_idx');
        });

        Schema::create('crf_repeating_group_rows', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('group_path', 120);
            $table->unsignedInteger('position');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 20)->default('active');
            $table->text('data');
            $table->string('data_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('last_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('tombstoned_at')->nullable();
            $table->foreignId('tombstoned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('tombstone_reason')->nullable();
            $table->timestamps();
            $table->unique(
                ['crf_form_instance_id', 'group_path', 'position'],
                'crf_repeating_group_position_unique',
            );
            $table->index(
                ['crf_form_instance_id', 'group_path', 'status', 'position'],
                'crf_repeating_group_worklist_idx',
            );
        });

        Schema::create('crf_rule_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('instance_revision');
            $table->string('trigger', 40);
            $table->string('scope', 40);
            $table->string('rule_id', 160);
            $table->string('status', 30);
            $table->string('severity', 20)->default('error');
            $table->string('engine_version', 40);
            $table->text('input_snapshot');
            $table->text('output_snapshot');
            $table->string('input_sha256', 64);
            $table->string('schema_sha256', 64);
            $table->string('output_sha256', 64);
            $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(
                ['crf_form_instance_id', 'instance_revision', 'trigger'],
                'crf_rule_execution_revision_idx',
            );
            $table->index(['study_id', 'status', 'executed_at'], 'crf_rule_execution_worklist_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_study_build_activation()
                RETURNS trigger AS $$
                DECLARE build_study bigint;
                DECLARE build_status text;
                DECLARE build_hash text;
                DECLARE previous_study bigint;
                DECLARE previous_hash text;
                DECLARE amendment_study bigint;
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        SELECT study_id, status, manifest_sha256
                        INTO build_study, build_status, build_hash
                        FROM study_build_releases WHERE id = NEW.study_build_release_id;
                        IF NOT FOUND OR build_study <> NEW.study_id OR build_status <> 'approved'
                            OR build_hash IS DISTINCT FROM NEW.build_manifest_sha256 THEN
                            RAISE EXCEPTION 'invalid study build activation scope or hash';
                        END IF;
                        IF NEW.previous_study_build_release_id IS NOT NULL THEN
                            SELECT study_id, manifest_sha256 INTO previous_study, previous_hash
                            FROM study_build_releases WHERE id = NEW.previous_study_build_release_id;
                            IF NOT FOUND OR previous_study <> NEW.study_id
                                OR previous_hash IS DISTINCT FROM NEW.previous_manifest_sha256 THEN
                                RAISE EXCEPTION 'invalid previous study build activation scope or hash';
                            END IF;
                        END IF;
                        IF NEW.protocol_amendment_id IS NOT NULL THEN
                            SELECT study_id INTO amendment_study FROM protocol_amendments
                            WHERE id = NEW.protocol_amendment_id;
                            IF NOT FOUND OR amendment_study <> NEW.study_id THEN
                                RAISE EXCEPTION 'invalid activation amendment scope';
                            END IF;
                        END IF;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'study build activation ledger is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_study_build_amendment()
                RETURNS trigger AS $$
                DECLARE amendment_study bigint;
                DECLARE amendment_version integer;
                BEGIN
                    IF NEW.protocol_amendment_id IS NULL THEN
                        RETURN NEW;
                    END IF;
                    SELECT study_id, to_version INTO amendment_study, amendment_version
                    FROM protocol_amendments WHERE id = NEW.protocol_amendment_id;
                    IF NOT FOUND OR amendment_study <> NEW.study_id
                        OR amendment_version <> NEW.protocol_version THEN
                        RAISE EXCEPTION 'study build amendment scope or protocol version mismatch';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_protocol_amendment_builds()
                RETURNS trigger AS $$
                DECLARE build_study bigint;
                DECLARE build_version integer;
                DECLARE build_status text;
                DECLARE build_amendment bigint;
                BEGIN
                    IF TG_OP = 'UPDATE' AND (
                        NEW.base_study_build_release_id IS DISTINCT FROM OLD.base_study_build_release_id
                            AND OLD.base_study_build_release_id IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'protocol amendment base build is immutable';
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.target_study_build_release_id IS NOT NULL
                        AND NEW.target_study_build_release_id IS DISTINCT FROM OLD.target_study_build_release_id THEN
                        RAISE EXCEPTION 'protocol amendment target build is immutable';
                    END IF;
                    IF NEW.base_study_build_release_id IS NOT NULL THEN
                        SELECT study_id, protocol_version, status
                        INTO build_study, build_version, build_status
                        FROM study_build_releases WHERE id = NEW.base_study_build_release_id;
                        IF NOT FOUND OR build_study <> NEW.study_id OR build_version <> NEW.from_version
                            OR build_status NOT IN ('approved', 'superseded') THEN
                            RAISE EXCEPTION 'protocol amendment base build mismatch';
                        END IF;
                    END IF;
                    IF NEW.target_study_build_release_id IS NOT NULL THEN
                        SELECT study_id, protocol_version, status, protocol_amendment_id
                        INTO build_study, build_version, build_status, build_amendment
                        FROM study_build_releases WHERE id = NEW.target_study_build_release_id;
                        IF NOT FOUND OR build_study <> NEW.study_id OR build_version <> NEW.to_version
                            OR build_status NOT IN ('draft', 'approved') OR build_amendment IS DISTINCT FROM NEW.id THEN
                            RAISE EXCEPTION 'protocol amendment target build mismatch';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_active_study_build()
                RETURNS trigger AS $$
                DECLARE build_row study_build_releases%ROWTYPE;
                BEGIN
                    IF NEW.active_study_build_release_id IS NOT DISTINCT FROM OLD.active_study_build_release_id THEN
                        RETURN NEW;
                    END IF;
                    IF NEW.active_study_build_release_id IS NULL THEN
                        RAISE EXCEPTION 'active study build cannot be cleared';
                    END IF;
                    SELECT * INTO build_row FROM study_build_releases
                    WHERE id = NEW.active_study_build_release_id AND study_id = NEW.id;
                    IF NOT FOUND OR build_row.status <> 'approved' THEN
                        RAISE EXCEPTION 'active study build must be an approved build of this study';
                    END IF;
                    IF build_row.protocol_version <> NEW.protocol_version THEN
                        RAISE EXCEPTION 'active study build protocol version mismatch';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_subject_visit_build()
                RETURNS trigger AS $$
                DECLARE active_build bigint;
                DECLARE build_status text;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id THEN
                        RAISE EXCEPTION 'visit study build binding is immutable';
                    END IF;
                    SELECT active_study_build_release_id INTO active_build FROM studies WHERE id = NEW.study_id;
                    IF active_build IS NOT NULL AND NEW.study_build_release_id IS NULL THEN
                        RAISE EXCEPTION 'visit requires a study build binding';
                    END IF;
                    IF NEW.study_build_release_id IS NULL THEN
                        RETURN NEW;
                    END IF;
                    SELECT status INTO build_status FROM study_build_releases
                    WHERE id = NEW.study_build_release_id AND study_id = NEW.study_id;
                    IF NOT FOUND OR build_status NOT IN ('approved', 'superseded') THEN
                        RAISE EXCEPTION 'visit build binding is outside the study or is not released';
                    END IF;
                    IF TG_OP = 'INSERT' AND active_build IS NOT NULL AND NEW.study_build_release_id <> active_build THEN
                        RAISE EXCEPTION 'new visit must use the active study build';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_crf_instance_build()
                RETURNS trigger AS $$
                DECLARE visit_build bigint;
                DECLARE visit_study bigint;
                DECLARE visit_template bigint;
                DECLARE visit_template_uuid uuid;
                DECLARE form_uuid uuid;
                DECLARE form_version integer;
                DECLARE form_hash text;
                DECLARE build_manifest jsonb;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id THEN
                        RAISE EXCEPTION 'CRF instance study build binding is immutable';
                    END IF;
                    SELECT study_id, study_build_release_id, visit_template_id
                    INTO visit_study, visit_build, visit_template
                    FROM subject_visits WHERE id = NEW.subject_visit_id;
                    IF visit_study <> NEW.study_id OR visit_build IS DISTINCT FROM NEW.study_build_release_id THEN
                        RAISE EXCEPTION 'CRF instance and visit build bindings must match';
                    END IF;
                    IF NEW.study_build_release_id IS NULL THEN
                        RETURN NEW;
                    END IF;
                    SELECT uuid, version, schema_sha256 INTO form_uuid, form_version, form_hash
                    FROM crf_forms WHERE id = NEW.crf_form_id AND study_id = NEW.study_id;
                    SELECT manifest::jsonb INTO build_manifest FROM study_build_releases
                    WHERE id = NEW.study_build_release_id AND study_id = NEW.study_id;
                    IF NOT FOUND OR NOT EXISTS (
                        SELECT 1 FROM jsonb_array_elements(COALESCE(build_manifest->'forms', '[]'::jsonb)) item
                        WHERE item->>'uuid' = form_uuid::text
                          AND (item->>'version')::integer = form_version
                          AND item->>'schema_sha256' = form_hash
                    ) THEN
                        RAISE EXCEPTION 'CRF form is not part of the bound study build';
                    END IF;
                    IF visit_template IS NOT NULL THEN
                        SELECT uuid INTO visit_template_uuid FROM visit_templates
                        WHERE id = visit_template AND study_id = NEW.study_id;
                        IF NOT FOUND OR NOT EXISTS (
                            SELECT 1
                            FROM jsonb_array_elements(COALESCE(build_manifest->'visits', '[]'::jsonb)) visit_item,
                                 jsonb_array_elements(COALESCE(visit_item->'forms', '[]'::jsonb)) form_item
                            WHERE visit_item->>'uuid' = visit_template_uuid::text
                              AND form_item->>'uuid' = form_uuid::text
                              AND (form_item->>'version')::integer = form_version
                        ) THEN
                            RAISE EXCEPTION 'CRF form is not assigned to the bound visit in the study build';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_crf_repeating_group_row()
                RETURNS trigger AS $$
                DECLARE instance_study bigint;
                DECLARE instance_build bigint;
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'repeating group rows cannot be deleted; use a tombstone';
                    END IF;
                    IF TG_OP = 'INSERT' THEN
                        SELECT study_id, study_build_release_id INTO instance_study, instance_build
                        FROM crf_form_instances WHERE id = NEW.crf_form_instance_id;
                        IF NOT FOUND OR instance_study <> NEW.study_id
                            OR instance_build IS DISTINCT FROM NEW.study_build_release_id THEN
                            RAISE EXCEPTION 'repeating group row scope does not match its CRF instance';
                        END IF;
                        IF NEW.status <> 'active' OR NEW.revision <> 1 OR NEW.position < 1
                            OR NEW.data_sha256 !~ '^[0-9a-f]{64}$' THEN
                            RAISE EXCEPTION 'invalid initial repeating group row state';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF OLD.status = 'tombstoned' THEN
                        RAISE EXCEPTION 'tombstoned repeating group rows are immutable';
                    END IF;
                    IF NEW.uuid <> OLD.uuid
                        OR NEW.study_id <> OLD.study_id
                        OR NEW.crf_form_instance_id <> OLD.crf_form_instance_id
                        OR NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id
                        OR NEW.group_path <> OLD.group_path
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by
                        OR NEW.created_at <> OLD.created_at THEN
                        RAISE EXCEPTION 'repeating group row identity is immutable';
                    END IF;
                    IF NEW.revision <> OLD.revision + 1 THEN
                        RAISE EXCEPTION 'repeating group row revision must increase by one';
                    END IF;
                    IF NEW.status NOT IN ('active', 'tombstoned')
                        OR (NEW.status = 'tombstoned' AND (
                            NEW.tombstoned_at IS NULL OR NEW.tombstoned_by IS NULL
                            OR NULLIF(BTRIM(NEW.tombstone_reason), '') IS NULL
                        )) THEN
                        RAISE EXCEPTION 'invalid repeating group row lifecycle';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_crf_rule_execution()
                RETURNS trigger AS $$
                DECLARE instance_study bigint;
                DECLARE instance_build bigint;
                DECLARE instance_form bigint;
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        SELECT study_id, study_build_release_id, crf_form_id
                        INTO instance_study, instance_build, instance_form
                        FROM crf_form_instances WHERE id = NEW.crf_form_instance_id;
                        IF NOT FOUND OR instance_study <> NEW.study_id
                            OR instance_build IS DISTINCT FROM NEW.study_build_release_id
                            OR instance_form <> NEW.crf_form_id
                            OR NEW.input_sha256 !~ '^[0-9a-f]{64}$'
                            OR NEW.schema_sha256 !~ '^[0-9a-f]{64}$'
                            OR NEW.output_sha256 !~ '^[0-9a-f]{64}$' THEN
                            RAISE EXCEPTION 'invalid CRF rule execution scope or hash format';
                        END IF;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'CRF rule execution evidence is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER study_build_activations_append_only
                BEFORE INSERT OR UPDATE OR DELETE ON study_build_activations
                FOR EACH ROW EXECUTE FUNCTION protect_study_build_activation();

                CREATE TRIGGER study_build_amendment_validated
                BEFORE INSERT OR UPDATE ON study_build_releases
                FOR EACH ROW EXECUTE FUNCTION validate_study_build_amendment();

                CREATE TRIGGER protocol_amendment_builds_validated
                BEFORE INSERT OR UPDATE ON protocol_amendments
                FOR EACH ROW EXECUTE FUNCTION validate_protocol_amendment_builds();

                CREATE TRIGGER studies_active_build_validated
                BEFORE UPDATE OF active_study_build_release_id ON studies
                FOR EACH ROW EXECUTE FUNCTION validate_active_study_build();

                CREATE TRIGGER subject_visits_build_validated
                BEFORE INSERT OR UPDATE ON subject_visits
                FOR EACH ROW EXECUTE FUNCTION validate_subject_visit_build();

                CREATE TRIGGER crf_form_instances_build_validated
                BEFORE INSERT OR UPDATE ON crf_form_instances
                FOR EACH ROW EXECUTE FUNCTION validate_crf_instance_build();

                CREATE TRIGGER crf_repeating_group_rows_protected
                BEFORE INSERT OR UPDATE OR DELETE ON crf_repeating_group_rows
                FOR EACH ROW EXECUTE FUNCTION protect_crf_repeating_group_row();

                CREATE TRIGGER crf_rule_executions_append_only
                BEFORE INSERT OR UPDATE OR DELETE ON crf_rule_executions
                FOR EACH ROW EXECUTE FUNCTION protect_crf_rule_execution();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_crf_rule_execution() CASCADE;
                DROP FUNCTION IF EXISTS protect_crf_repeating_group_row() CASCADE;
                DROP FUNCTION IF EXISTS validate_crf_instance_build() CASCADE;
                DROP FUNCTION IF EXISTS validate_subject_visit_build() CASCADE;
                DROP FUNCTION IF EXISTS validate_active_study_build() CASCADE;
                DROP FUNCTION IF EXISTS validate_protocol_amendment_builds() CASCADE;
                DROP FUNCTION IF EXISTS validate_study_build_amendment() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_build_activation() CASCADE;
                SQL);
        }

        Schema::dropIfExists('crf_rule_executions');
        Schema::dropIfExists('crf_repeating_group_rows');
        Schema::dropIfExists('study_build_activations');

        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->dropIndex('crf_instances_build_idx');
            $table->dropConstrainedForeignId('study_build_release_id');
        });
        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->dropIndex('subject_visits_build_idx');
            $table->dropConstrainedForeignId('study_build_release_id');
        });
        Schema::table('protocol_amendments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('target_study_build_release_id');
            $table->dropConstrainedForeignId('base_study_build_release_id');
        });
        Schema::table('studies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('active_study_build_release_id');
        });
        Schema::table('study_build_releases', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('protocol_amendment_id');
        });
    }
};
