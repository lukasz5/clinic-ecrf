<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regulated_study_profiles', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'reg_profile_id_study_unique');
        });

        Schema::create('regulated_plan_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('regulated_study_profile_id')->constrained('regulated_study_profiles')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('plan_type', 20);
            $table->string('reference_code', 100);
            $table->string('title', 500);
            $table->text('definition');
            $table->string('definition_sha256', 64);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'plan_type', 'version'], 'reg_plan_version_unique');
            $table->unique(['id', 'study_id'], 'reg_plan_id_study_unique');
            $table->unique(['id', 'study_id', 'plan_type'], 'reg_plan_scope_unique');
            $table->index(['study_id', 'plan_type', 'status'], 'reg_plan_worklist_idx');
            $table->foreign(
                ['regulated_study_profile_id', 'study_id'],
                'reg_plan_profile_study_fk',
            )->references(['id', 'study_id'])->on('regulated_study_profiles')->restrictOnDelete();
            $table->foreign(
                ['superseded_by_id', 'study_id', 'plan_type'],
                'reg_plan_successor_scope_fk',
            )->references(['id', 'study_id', 'plan_type'])->on('regulated_plan_versions')->restrictOnDelete();
        });

        Schema::create('regulated_plan_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('endpoint_code', 150);
            $table->string('endpoint_role', 30);
            $table->string('endpoint_domain', 50);
            $table->string('unit', 100)->nullable();
            $table->text('definition');
            $table->string('definition_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['plan_version_id', 'endpoint_code'], 'reg_plan_endpoint_unique');
            $table->foreign(
                ['plan_version_id', 'study_id'],
                'reg_endpoint_plan_study_fk',
            )->references(['id', 'study_id'])->on('regulated_plan_versions')->restrictOnDelete();
        });

        Schema::create('regulated_plan_jurisdictions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->char('country_code', 2);
            $table->string('authority_name', 300);
            $table->string('authority_identifier', 200)->nullable();
            $table->string('regulatory_pathway', 80);
            $table->boolean('ethics_required')->default(true);
            $table->text('requirements');
            $table->string('requirements_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(
                ['plan_version_id', 'country_code', 'authority_name'],
                'reg_plan_jurisdiction_unique',
            );
            $table->unique(['id', 'plan_version_id', 'study_id'], 'reg_jurisdiction_scope_unique');
            $table->foreign(
                ['plan_version_id', 'study_id'],
                'reg_jurisdiction_plan_study_fk',
            )->references(['id', 'study_id'])->on('regulated_plan_versions')->restrictOnDelete();
        });

        Schema::create('regulated_artifacts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('artifact_type', 60);
            $table->string('original_name', 500);
            $table->string('media_type', 200);
            $table->unsignedBigInteger('content_bytes');
            $table->string('content_sha256', 64);
            $table->string('content_address', 1000);
            $table->string('storage_disk', 120);
            $table->string('storage_path', 1000);
            $table->text('manifest');
            $table->string('manifest_sha256', 64);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['plan_version_id', 'content_sha256'], 'reg_artifact_content_unique');
            $table->unique(['id', 'plan_version_id', 'study_id'], 'reg_artifact_scope_unique');
            $table->index(['study_id', 'artifact_type'], 'reg_artifact_type_idx');
            $table->foreign(
                ['plan_version_id', 'study_id'],
                'reg_artifact_plan_study_fk',
            )->references(['id', 'study_id'])->on('regulated_plan_versions')->restrictOnDelete();
        });

        Schema::create('regulated_submissions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('jurisdiction_id')->constrained('regulated_plan_jurisdictions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('submission_number', 200);
            $table->string('submission_type', 60);
            $table->string('channel', 40)->default('manual_evidence');
            $table->text('package_manifest');
            $table->string('package_sha256', 64);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->string('authority_reference', 500)->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'submission_number'], 'reg_submission_number_unique');
            $table->unique(
                ['jurisdiction_id', 'submission_type', 'sequence'],
                'reg_submission_sequence_unique',
            );
            $table->unique(['id', 'plan_version_id', 'study_id'], 'reg_submission_scope_unique');
            $table->index(['study_id', 'status', 'created_at'], 'reg_submission_worklist_idx');
            $table->foreign(
                ['plan_version_id', 'study_id'],
                'reg_submission_plan_study_fk',
            )->references(['id', 'study_id'])->on('regulated_plan_versions')->restrictOnDelete();
            $table->foreign(
                ['jurisdiction_id', 'plan_version_id', 'study_id'],
                'reg_submission_jurisdiction_fk',
            )->references(['id', 'plan_version_id', 'study_id'])
                ->on('regulated_plan_jurisdictions')->restrictOnDelete();
        });

        Schema::create('regulated_submission_artifacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('regulated_submissions')->restrictOnDelete();
            $table->foreignId('artifact_id')->constrained('regulated_artifacts')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('purpose', 120);
            $table->timestamps();
            $table->unique(['submission_id', 'artifact_id'], 'reg_submission_artifact_unique');
            $table->unique(['submission_id', 'sequence'], 'reg_submission_artifact_seq_unique');
            $table->foreign(
                ['submission_id', 'plan_version_id', 'study_id'],
                'reg_sub_art_submission_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_submissions')->restrictOnDelete();
            $table->foreign(
                ['artifact_id', 'plan_version_id', 'study_id'],
                'reg_sub_art_artifact_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_artifacts')->restrictOnDelete();
        });

        Schema::create('regulated_submission_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('submission_id')->constrained('regulated_submissions')->restrictOnDelete();
            $table->foreignId('artifact_id')->constrained('regulated_artifacts')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('receipt_type', 40);
            $table->string('authority_reference', 500);
            $table->timestamp('received_at');
            $table->text('payload');
            $table->string('payload_sha256', 64);
            $table->string('receipt_sha256', 64)->unique();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['submission_id', 'sequence'], 'reg_submission_receipt_seq_unique');
            $table->index(['study_id', 'receipt_type', 'received_at'], 'reg_receipt_worklist_idx');
            $table->foreign(
                ['submission_id', 'plan_version_id', 'study_id'],
                'reg_receipt_submission_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_submissions')->restrictOnDelete();
            $table->foreign(
                ['artifact_id', 'plan_version_id', 'study_id'],
                'reg_receipt_artifact_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_artifacts')->restrictOnDelete();
        });

        DB::statement("CREATE UNIQUE INDEX reg_plan_one_draft ON regulated_plan_versions (study_id, plan_type) WHERE status = 'draft'");
        DB::statement("CREATE UNIQUE INDEX reg_plan_one_approved ON regulated_plan_versions (study_id, plan_type) WHERE status = 'approved'");

        if (DB::getDriverName() === 'pgsql') {
            $this->createPostgresControls();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->createSqliteControls();
        }
    }

    private function createPostgresControls(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE regulated_plan_versions
                ADD CONSTRAINT reg_plan_type_check CHECK (plan_type IN ('cip', 'psp')),
                ADD CONSTRAINT reg_plan_status_check CHECK (status IN ('draft', 'approved', 'superseded')),
                ADD CONSTRAINT reg_plan_approval_check CHECK (
                    (status = 'draft' AND approved_by IS NULL AND approved_at IS NULL AND superseded_by_id IS NULL AND superseded_at IS NULL)
                    OR (status = 'approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND superseded_by_id IS NULL AND superseded_at IS NULL AND approved_by IS DISTINCT FROM created_by)
                    OR (status = 'superseded' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND superseded_by_id IS NOT NULL AND superseded_at IS NOT NULL AND approved_by IS DISTINCT FROM created_by)
                );

            ALTER TABLE regulated_plan_endpoints
                ADD CONSTRAINT reg_endpoint_role_check CHECK (endpoint_role IN ('primary', 'secondary', 'exploratory', 'safety')),
                ADD CONSTRAINT reg_endpoint_domain_check CHECK (endpoint_domain IN ('safety', 'performance', 'analytical_performance', 'clinical_performance'));

            ALTER TABLE regulated_submissions
                ADD CONSTRAINT reg_submission_channel_check CHECK (channel = 'manual_evidence'),
                ADD CONSTRAINT reg_submission_status_check CHECK (status IN ('draft', 'approved', 'submitted', 'accepted', 'rejected')),
                ADD CONSTRAINT reg_submission_lifecycle_fields CHECK (
                    (status = 'draft' AND approved_by IS NULL AND approved_at IS NULL AND submitted_by IS NULL AND submitted_at IS NULL AND authority_reference IS NULL)
                    OR (status = 'approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND submitted_by IS NULL AND submitted_at IS NULL AND authority_reference IS NULL AND approved_by IS DISTINCT FROM created_by)
                    OR (status IN ('submitted', 'accepted', 'rejected') AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND submitted_by IS NOT NULL AND submitted_at IS NOT NULL AND authority_reference IS NOT NULL AND approved_by IS DISTINCT FROM created_by)
                );

            ALTER TABLE regulated_submission_receipts
                ADD CONSTRAINT reg_receipt_type_check CHECK (receipt_type IN ('delivery_evidence', 'acceptance', 'rejection'));

            CREATE OR REPLACE FUNCTION protect_regulated_plan_version()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'regulated plan versions are append-only';
                END IF;
                IF NEW.study_id <> OLD.study_id
                    OR NEW.regulated_study_profile_id <> OLD.regulated_study_profile_id
                    OR NEW.version <> OLD.version
                    OR NEW.plan_type <> OLD.plan_type
                    OR NEW.reference_code <> OLD.reference_code
                    OR NEW.title <> OLD.title
                    OR NEW.definition <> OLD.definition
                    OR NEW.definition_sha256 <> OLD.definition_sha256
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                    RAISE EXCEPTION 'regulated plan definition is immutable';
                END IF;
                IF OLD.status = 'draft' AND (
                    NEW.status <> 'approved'
                    OR NEW.approved_by IS NULL
                    OR NEW.approved_at IS NULL
                    OR NEW.approved_by IS NOT DISTINCT FROM NEW.created_by
                    OR NEW.superseded_by_id IS NOT NULL
                    OR NEW.superseded_at IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'draft plan requires independent approval';
                END IF;
                IF OLD.status = 'approved' AND (
                    NEW.status <> 'superseded'
                    OR NEW.superseded_by_id IS NULL
                    OR NEW.superseded_at IS NULL
                    OR NEW.approved_by IS DISTINCT FROM OLD.approved_by
                    OR NEW.approved_at IS DISTINCT FROM OLD.approved_at
                ) THEN
                    RAISE EXCEPTION 'approved plan may only be superseded';
                END IF;
                IF OLD.status = 'superseded' THEN
                    RAISE EXCEPTION 'superseded plan is immutable';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_plan_versions_lifecycle
            BEFORE UPDATE OR DELETE ON regulated_plan_versions
            FOR EACH ROW EXECUTE FUNCTION protect_regulated_plan_version();

            CREATE OR REPLACE FUNCTION prevent_regulatory_evidence_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'regulated evidence is append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION require_draft_regulated_plan()
            RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM regulated_plan_versions
                    WHERE id = NEW.plan_version_id AND study_id = NEW.study_id AND status = 'draft'
                ) THEN
                    RAISE EXCEPTION 'plan structure may only be added to a draft plan';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_plan_endpoints_draft_insert
            BEFORE INSERT ON regulated_plan_endpoints
            FOR EACH ROW EXECUTE FUNCTION require_draft_regulated_plan();
            CREATE TRIGGER regulated_plan_jurisdictions_draft_insert
            BEFORE INSERT ON regulated_plan_jurisdictions
            FOR EACH ROW EXECUTE FUNCTION require_draft_regulated_plan();

            CREATE TRIGGER regulated_plan_endpoints_append_only
            BEFORE UPDATE OR DELETE ON regulated_plan_endpoints
            FOR EACH ROW EXECUTE FUNCTION prevent_regulatory_evidence_mutation();
            CREATE TRIGGER regulated_plan_jurisdictions_append_only
            BEFORE UPDATE OR DELETE ON regulated_plan_jurisdictions
            FOR EACH ROW EXECUTE FUNCTION prevent_regulatory_evidence_mutation();
            CREATE TRIGGER regulated_artifacts_append_only
            BEFORE UPDATE OR DELETE ON regulated_artifacts
            FOR EACH ROW EXECUTE FUNCTION prevent_regulatory_evidence_mutation();
            CREATE TRIGGER regulated_submission_artifacts_append_only
            BEFORE UPDATE OR DELETE ON regulated_submission_artifacts
            FOR EACH ROW EXECUTE FUNCTION prevent_regulatory_evidence_mutation();
            CREATE TRIGGER regulated_submission_receipts_append_only
            BEFORE UPDATE OR DELETE ON regulated_submission_receipts
            FOR EACH ROW EXECUTE FUNCTION prevent_regulatory_evidence_mutation();

            CREATE OR REPLACE FUNCTION protect_regulated_submission()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'regulated submissions are append-only';
                END IF;
                IF NEW.plan_version_id <> OLD.plan_version_id
                    OR NEW.jurisdiction_id <> OLD.jurisdiction_id
                    OR NEW.study_id <> OLD.study_id
                    OR NEW.sequence <> OLD.sequence
                    OR NEW.submission_number <> OLD.submission_number
                    OR NEW.submission_type <> OLD.submission_type
                    OR NEW.channel <> OLD.channel
                    OR NEW.package_manifest <> OLD.package_manifest
                    OR NEW.package_sha256 <> OLD.package_sha256
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                    RAISE EXCEPTION 'regulated submission package is immutable';
                END IF;
                IF OLD.status = 'draft' AND (
                    NEW.status <> 'approved'
                    OR NEW.approved_by IS NULL
                    OR NEW.approved_at IS NULL
                    OR NEW.approved_by IS NOT DISTINCT FROM NEW.created_by
                ) THEN
                    RAISE EXCEPTION 'submission requires independent approval';
                END IF;
                IF OLD.status = 'approved' AND (
                    NEW.status <> 'submitted'
                    OR NEW.submitted_by IS NULL
                    OR NEW.submitted_at IS NULL
                    OR NEW.authority_reference IS NULL
                ) THEN
                    RAISE EXCEPTION 'approved submission may only be recorded as manually submitted';
                END IF;
                IF OLD.status = 'submitted' AND NEW.status = 'accepted' AND NOT EXISTS (
                    SELECT 1 FROM regulated_submission_receipts
                    WHERE submission_id = OLD.id AND receipt_type = 'acceptance'
                ) THEN
                    RAISE EXCEPTION 'accepted submission requires an append-only acceptance receipt';
                END IF;
                IF OLD.status = 'submitted' AND NEW.status = 'rejected' AND NOT EXISTS (
                    SELECT 1 FROM regulated_submission_receipts
                    WHERE submission_id = OLD.id AND receipt_type = 'rejection'
                ) THEN
                    RAISE EXCEPTION 'rejected submission requires an append-only rejection receipt';
                END IF;
                IF OLD.status = 'submitted' AND NEW.status NOT IN ('accepted', 'rejected') THEN
                    RAISE EXCEPTION 'submitted submission may only be accepted or rejected by receipt';
                END IF;
                IF OLD.status IN ('accepted', 'rejected') THEN
                    RAISE EXCEPTION 'terminal submission is immutable';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_submissions_lifecycle
            BEFORE UPDATE OR DELETE ON regulated_submissions
            FOR EACH ROW EXECUTE FUNCTION protect_regulated_submission();
            SQL);
    }

    private function createSqliteControls(): void
    {
        foreach (['regulated_plan_endpoints', 'regulated_plan_jurisdictions', 'regulated_artifacts', 'regulated_submission_artifacts', 'regulated_submission_receipts'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'regulated evidence is append-only'); END");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'regulated evidence is append-only'); END");
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER regulated_plan_versions_no_delete
            BEFORE DELETE ON regulated_plan_versions
            BEGIN SELECT RAISE(ABORT, 'regulated plan versions are append-only'); END;

            CREATE TRIGGER regulated_plan_versions_immutable_definition
            BEFORE UPDATE ON regulated_plan_versions
            WHEN NEW.study_id IS NOT OLD.study_id
                OR NEW.regulated_study_profile_id IS NOT OLD.regulated_study_profile_id
                OR NEW.version IS NOT OLD.version
                OR NEW.plan_type IS NOT OLD.plan_type
                OR NEW.reference_code IS NOT OLD.reference_code
                OR NEW.title IS NOT OLD.title
                OR NEW.definition IS NOT OLD.definition
                OR NEW.definition_sha256 IS NOT OLD.definition_sha256
                OR NEW.created_by IS NOT OLD.created_by
            BEGIN SELECT RAISE(ABORT, 'regulated plan definition is immutable'); END;

            CREATE TRIGGER regulated_plan_versions_lifecycle
            BEFORE UPDATE ON regulated_plan_versions
            WHEN NOT (
                (OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS NOT NEW.created_by)
                OR (OLD.status = 'approved' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL)
            )
            BEGIN SELECT RAISE(ABORT, 'invalid regulated plan lifecycle'); END;

            CREATE TRIGGER regulated_submissions_no_delete
            BEFORE DELETE ON regulated_submissions
            BEGIN SELECT RAISE(ABORT, 'regulated submissions are append-only'); END;

            CREATE TRIGGER regulated_submissions_immutable_package
            BEFORE UPDATE ON regulated_submissions
            WHEN NEW.plan_version_id IS NOT OLD.plan_version_id
                OR NEW.jurisdiction_id IS NOT OLD.jurisdiction_id
                OR NEW.study_id IS NOT OLD.study_id
                OR NEW.sequence IS NOT OLD.sequence
                OR NEW.submission_number IS NOT OLD.submission_number
                OR NEW.submission_type IS NOT OLD.submission_type
                OR NEW.channel IS NOT OLD.channel
                OR NEW.package_manifest IS NOT OLD.package_manifest
                OR NEW.package_sha256 IS NOT OLD.package_sha256
                OR NEW.created_by IS NOT OLD.created_by
            BEGIN SELECT RAISE(ABORT, 'regulated submission package is immutable'); END;

            CREATE TRIGGER regulated_submissions_lifecycle
            BEFORE UPDATE ON regulated_submissions
            WHEN NOT (
                (OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS NOT NEW.created_by)
                OR (OLD.status = 'approved' AND NEW.status = 'submitted' AND NEW.submitted_by IS NOT NULL AND NEW.submitted_at IS NOT NULL AND NEW.authority_reference IS NOT NULL)
                OR (OLD.status = 'submitted' AND NEW.status = 'accepted' AND EXISTS (SELECT 1 FROM regulated_submission_receipts WHERE submission_id = OLD.id AND receipt_type = 'acceptance'))
                OR (OLD.status = 'submitted' AND NEW.status = 'rejected' AND EXISTS (SELECT 1 FROM regulated_submission_receipts WHERE submission_id = OLD.id AND receipt_type = 'rejection'))
            )
            BEGIN SELECT RAISE(ABORT, 'invalid regulated submission lifecycle or missing receipt'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_regulated_submission() CASCADE;
                DROP FUNCTION IF EXISTS require_draft_regulated_plan() CASCADE;
                DROP FUNCTION IF EXISTS prevent_regulatory_evidence_mutation() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_plan_version() CASCADE;
                SQL);
        }

        Schema::dropIfExists('regulated_submission_receipts');
        Schema::dropIfExists('regulated_submission_artifacts');
        Schema::dropIfExists('regulated_submissions');
        Schema::dropIfExists('regulated_artifacts');
        Schema::dropIfExists('regulated_plan_jurisdictions');
        Schema::dropIfExists('regulated_plan_endpoints');
        Schema::dropIfExists('regulated_plan_versions');

        Schema::table('regulated_study_profiles', function (Blueprint $table): void {
            $table->dropUnique('reg_profile_id_study_unique');
        });
    }
};
