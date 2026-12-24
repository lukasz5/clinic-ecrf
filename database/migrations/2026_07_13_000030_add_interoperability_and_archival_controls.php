<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_integrations', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'integration_id_study_unique');
        });

        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->unique(['id', 'study_id', 'crf_form_id'], 'instance_id_study_form_unique');
        });

        Schema::table('inbound_clinical_messages', function (Blueprint $table): void {
            $table->string('transport', 40)->default('fhir_r4')->after('external_message_id');
            $table->string('message_type', 120)->nullable()->after('fhir_resource_type');
            $table->string('declared_profile', 500)->nullable()->after('message_type');
            $table->string('validation_status', 40)->default('pending')->after('status');
            $table->text('validation_errors')->nullable()->after('validation_status');
            $table->text('normalized_payload')->nullable()->after('payload');
            $table->string('canonical_sha256', 64)->nullable()->after('payload_sha256');
            $table->index(['clinical_integration_id', 'transport', 'status'], 'inbound_transport_status_idx');
            $table->unique(['id', 'clinical_integration_id'], 'inbound_id_integration_unique');
        });

        Schema::create('clinical_mapping_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('clinical_integration_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('name');
            $table->string('source_standard', 40);
            $table->string('source_profile', 500)->nullable();
            $table->string('source_expression', 1000);
            $table->string('target_field_path', 500);
            $table->json('transform_definition')->nullable();
            $table->string('definition_sha256', 64);
            $table->string('status', 40)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('effective_from')->nullable();
            $table->timestamps();
            $table->unique(['clinical_integration_id', 'version'], 'clinical_mapping_version_unique');
            $table->unique(
                ['id', 'clinical_integration_id', 'study_id', 'crf_form_id'],
                'mapping_id_integration_study_form_unique',
            );
            $table->index(['study_id', 'status']);
            $table->foreign(['clinical_integration_id', 'study_id'], 'mapping_integration_study_fk')
                ->references(['id', 'study_id'])->on('clinical_integrations')->restrictOnDelete();
            $table->foreign(['crf_form_id', 'study_id'], 'mapping_form_study_fk')
                ->references(['id', 'study_id'])->on('crf_forms')->restrictOnDelete();
        });

        Schema::create('clinical_reconciliation_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('clinical_integration_id')->constrained()->restrictOnDelete();
            $table->foreignId('inbound_clinical_message_id')->constrained()->restrictOnDelete();
            $table->foreignId('clinical_mapping_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->string('source_record_key', 500)->nullable();
            $table->string('target_field_path', 500);
            $table->text('source_value')->nullable();
            $table->text('normalized_value')->nullable();
            $table->string('source_value_sha256', 64);
            $table->string('status', 40)->default('pending');
            $table->text('discrepancies')->nullable();
            $table->text('review_reason')->nullable();
            $table->unsignedInteger('expected_crf_revision');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['inbound_clinical_message_id', 'clinical_mapping_version_id'], 'clinical_reconciliation_source_unique');
            $table->index(['study_id', 'status', 'created_at'], 'clinical_reconciliation_worklist_idx');
            $table->foreign(
                ['inbound_clinical_message_id', 'clinical_integration_id'],
                'reconciliation_message_integration_fk',
            )->references(['id', 'clinical_integration_id'])->on('inbound_clinical_messages')->restrictOnDelete();
            $table->foreign(
                ['clinical_mapping_version_id', 'clinical_integration_id', 'study_id', 'crf_form_id'],
                'reconciliation_mapping_scope_fk',
            )->references(['id', 'clinical_integration_id', 'study_id', 'crf_form_id'])
                ->on('clinical_mapping_versions')->restrictOnDelete();
            $table->foreign(
                ['crf_form_instance_id', 'study_id', 'crf_form_id'],
                'reconciliation_instance_scope_fk',
            )->references(['id', 'study_id', 'crf_form_id'])->on('crf_form_instances')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'reconciliation_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('record_retention_policies', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('record_class', 100);
            $table->unsignedSmallInteger('retention_years');
            $table->string('disposition_action', 40)->default('review_then_destroy');
            $table->boolean('worm_required')->default(true);
            $table->string('status', 40)->default('draft');
            $table->timestamp('effective_from')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'study_id', 'record_class'], 'retention_policy_scope_unique');
        });

        Schema::create('legal_holds', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('scope_type', 100);
            $table->string('scope_id', 255)->nullable();
            $table->text('reason');
            $table->string('status', 40)->default('active');
            $table->foreignId('placed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('placed_at');
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'study_id', 'status']);
        });

        Schema::create('archive_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('clinical_export_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 40)->default('pending_verification');
            $table->string('artifact_sha256', 64);
            $table->string('manifest_sha256', 64);
            $table->unsignedBigInteger('cutoff_audit_event_id')->nullable();
            $table->string('audit_chain_hash', 64)->nullable();
            $table->string('storage_disk', 120);
            $table->string('object_key', 1000);
            $table->string('worm_provider', 120)->nullable();
            $table->string('object_version_id', 500)->nullable();
            $table->string('object_lock_mode', 40)->nullable();
            $table->timestamp('retention_until')->nullable();
            $table->boolean('legal_hold')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique('clinical_export_id');
            $table->index(['study_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_approved_mapping_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.approved_at IS NOT NULL THEN
                        RAISE EXCEPTION 'approved clinical mapping is immutable';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER approved_mapping_versions_immutable
                BEFORE UPDATE OR DELETE ON clinical_mapping_versions
                FOR EACH ROW EXECUTE FUNCTION prevent_approved_mapping_mutation();

                CREATE OR REPLACE FUNCTION prevent_approved_retention_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.approved_at IS NOT NULL THEN
                        RAISE EXCEPTION 'approved retention policy is immutable';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION prevent_decided_reconciliation_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.reviewed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'decided reconciliation item is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION prevent_released_legal_hold_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.released_at IS NOT NULL THEN
                        RAISE EXCEPTION 'released legal hold is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION prevent_verified_archive_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.verified_at IS NOT NULL THEN
                        RAISE EXCEPTION 'verified archive checkpoint is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER approved_retention_policies_immutable
                BEFORE UPDATE OR DELETE ON record_retention_policies
                FOR EACH ROW EXECUTE FUNCTION prevent_approved_retention_mutation();

                CREATE TRIGGER decided_reconciliation_items_immutable
                BEFORE UPDATE ON clinical_reconciliation_items
                FOR EACH ROW EXECUTE FUNCTION prevent_decided_reconciliation_mutation();

                CREATE TRIGGER clinical_reconciliation_items_no_delete
                BEFORE DELETE ON clinical_reconciliation_items
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER released_legal_holds_immutable
                BEFORE UPDATE ON legal_holds
                FOR EACH ROW EXECUTE FUNCTION prevent_released_legal_hold_mutation();

                CREATE TRIGGER legal_holds_append_only
                BEFORE DELETE ON legal_holds
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER verified_archive_checkpoints_immutable
                BEFORE UPDATE ON archive_checkpoints
                FOR EACH ROW EXECUTE FUNCTION prevent_verified_archive_mutation();

                CREATE TRIGGER archive_checkpoints_append_only
                BEFORE DELETE ON archive_checkpoints
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS prevent_approved_mapping_mutation() CASCADE;
                DROP FUNCTION IF EXISTS prevent_approved_retention_mutation() CASCADE;
                DROP FUNCTION IF EXISTS prevent_decided_reconciliation_mutation() CASCADE;
                DROP FUNCTION IF EXISTS prevent_released_legal_hold_mutation() CASCADE;
                DROP FUNCTION IF EXISTS prevent_verified_archive_mutation() CASCADE;
                SQL);
        }

        Schema::dropIfExists('archive_checkpoints');
        Schema::dropIfExists('legal_holds');
        Schema::dropIfExists('record_retention_policies');
        Schema::dropIfExists('clinical_reconciliation_items');
        Schema::dropIfExists('clinical_mapping_versions');

        Schema::table('inbound_clinical_messages', function (Blueprint $table): void {
            $table->dropIndex('inbound_transport_status_idx');
            $table->dropUnique('inbound_id_integration_unique');
            $table->dropColumn([
                'transport', 'message_type', 'declared_profile', 'validation_status',
                'validation_errors', 'normalized_payload', 'canonical_sha256',
            ]);
        });

        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->dropUnique('instance_id_study_form_unique');
        });

        Schema::table('clinical_integrations', function (Blueprint $table): void {
            $table->dropUnique('integration_id_study_unique');
        });
    }
};
