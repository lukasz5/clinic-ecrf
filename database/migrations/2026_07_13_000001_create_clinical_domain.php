<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->string('platform_organization_id')->nullable()->index();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('uuid')->nullable()->unique()->after('id');
            $table->foreignId('tenant_id')->nullable()->after('uuid')->constrained()->restrictOnDelete();
            $table->string('tenant_role')->default('member')->after('password');
            $table->string('status')->default('active')->after('tenant_role');
            $table->string('platform_user_id')->nullable()->after('status')->index();
        });

        Schema::create('studies', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code');
            $table->string('protocol_number');
            $table->string('title');
            $table->string('short_title')->nullable();
            $table->string('phase')->nullable();
            $table->string('therapeutic_area')->nullable();
            $table->string('sponsor_name');
            $table->string('status')->default('draft');
            $table->string('ctis_number')->nullable();
            $table->string('eudract_number')->nullable();
            $table->unsignedInteger('protocol_version')->default(1);
            $table->date('planned_start_date')->nullable();
            $table->date('planned_end_date')->nullable();
            $table->json('settings')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'protocol_number']);
            $table->unique(['id', 'tenant_id']);
        });

        Schema::create('study_sites', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->string('name');
            $table->char('country_code', 2);
            $table->string('status')->default('startup');
            $table->string('timezone')->default('Europe/Warsaw');
            $table->foreignId('principal_investigator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('contact')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'code']);
            $table->unique(['id', 'study_id']);
        });

        Schema::create('study_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->timestamp('training_confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'user_id', 'study_site_id'], 'study_membership_scope_unique');
            $table->foreign(['study_site_id', 'study_id'], 'membership_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('subjects', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->string('subject_key');
            $table->string('screening_number')->nullable();
            $table->string('randomization_number')->nullable();
            $table->string('status')->default('screened');
            $table->text('identity_vault_reference')->nullable();
            $table->date('year_month_of_birth')->nullable();
            $table->string('sex_at_birth')->nullable();
            $table->timestamp('screened_at')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('attributes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'subject_key']);
            $table->unique(['study_id', 'screening_number']);
            $table->unique(['study_id', 'randomization_number']);
            $table->unique(['id', 'study_id']);
            $table->foreign(['study_site_id', 'study_id'], 'subject_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('subject_consents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->string('consent_type')->default('main_icf');
            $table->string('document_version');
            $table->string('document_sha256', 64);
            $table->string('status');
            $table->string('method')->default('paper');
            $table->timestamp('decision_at');
            $table->timestamp('effective_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['subject_id', 'consent_type', 'status']);
        });

        Schema::create('subject_visits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->string('code');
            $table->string('name');
            $table->unsignedInteger('sequence');
            $table->string('status')->default('planned');
            $table->date('window_opens_at')->nullable();
            $table->date('target_date')->nullable();
            $table->date('window_closes_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['subject_id', 'code']);
            $table->unique(['subject_id', 'sequence']);
            $table->unique(['id', 'study_id']);
            $table->foreign(['subject_id', 'study_id'], 'visit_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('safety_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->string('event_number');
            $table->string('type')->default('ae');
            $table->string('term');
            $table->text('narrative')->nullable();
            $table->string('severity');
            $table->boolean('serious')->default(false);
            $table->json('seriousness_criteria')->nullable();
            $table->string('causality')->nullable();
            $table->string('expectedness')->nullable();
            $table->string('outcome')->nullable();
            $table->timestamp('onset_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->string('status')->default('open');
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['subject_id', 'event_number']);
        });

        Schema::create('crf_forms', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('code');
            $table->string('name');
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->text('schema_definition');
            $table->string('schema_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'code', 'version']);
            $table->unique(['id', 'study_id']);
        });

        Schema::create('crf_form_instances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_visit_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('not_started');
            $table->string('source')->default('manual');
            $table->unsignedInteger('revision')->default(0);
            $table->text('data')->nullable();
            $table->string('data_sha256', 64)->nullable();
            $table->json('validation_errors')->nullable();
            $table->foreignId('last_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['subject_visit_id', 'crf_form_id']);
            $table->foreign(['subject_visit_id', 'study_id'], 'instance_visit_study_fk')
                ->references(['id', 'study_id'])->on('subject_visits')->restrictOnDelete();
            $table->foreign(['crf_form_id', 'study_id'], 'instance_form_study_fk')
                ->references(['id', 'study_id'])->on('crf_forms')->restrictOnDelete();
        });

        Schema::create('crf_signatures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->foreignId('signer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('meaning');
            $table->text('statement');
            $table->string('data_sha256', 64);
            $table->string('form_schema_sha256', 64);
            $table->timestamp('signed_at');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
            $table->unique(['crf_form_instance_id', 'meaning']);
        });

        Schema::create('data_queries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->string('field_path');
            $table->string('status')->default('open');
            $table->text('question');
            $table->text('response')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['crf_form_instance_id', 'field_path', 'status']);
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type');
            $table->string('entity_type');
            $table->string('entity_id');
            $table->text('reason')->nullable();
            $table->text('payload')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('occurred_at', 6);
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['tenant_id', 'id']);
            $table->index(['study_id', 'occurred_at']);
            $table->index(['entity_type', 'entity_id']);
            $table->foreign(['study_id', 'tenant_id'], 'audit_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
        });

        Schema::create('clinical_integrations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('type');
            $table->string('key_id')->unique();
            $table->text('shared_secret');
            $table->string('status')->default('active');
            $table->json('allowed_resource_types')->nullable();
            $table->json('mapping_rules')->nullable();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();
            $table->foreign(['study_id', 'tenant_id'], 'integration_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
            $table->foreign(['study_site_id', 'study_id'], 'integration_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('inbound_clinical_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('clinical_integration_id')->constrained()->restrictOnDelete();
            $table->string('nonce');
            $table->string('external_message_id')->nullable();
            $table->string('fhir_resource_type')->nullable();
            $table->string('status')->default('received');
            $table->string('payload_sha256', 64);
            $table->text('payload')->nullable();
            $table->text('processing_error')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('purge_after')->nullable();
            $table->timestamp('payload_purged_at')->nullable();
            $table->boolean('legal_hold')->default(false);
            $table->timestamps();
            $table->unique(['clinical_integration_id', 'nonce']);
            $table->unique(['clinical_integration_id', 'external_message_id']);
            $table->index(['status', 'received_at']);
        });

        Schema::create('ai_review_cases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('use_case');
            $table->string('status')->default('queued');
            $table->string('source_type');
            $table->string('source_id');
            $table->string('input_sha256', 64);
            $table->text('findings')->nullable();
            $table->string('risk_level')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'study_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE study_memberships
                DROP CONSTRAINT IF EXISTS study_membership_scope_unique;
                CREATE UNIQUE INDEX study_membership_scope_unique
                ON study_memberships (study_id, user_id, study_site_id) NULLS NOT DISTINCT;

                ALTER TABLE clinical_integrations
                ADD CONSTRAINT integration_site_requires_study
                CHECK (study_site_id IS NULL OR study_id IS NOT NULL);

                CREATE OR REPLACE FUNCTION prevent_clinical_evidence_mutation()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'clinical evidence is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER audit_events_append_only
                BEFORE UPDATE OR DELETE ON audit_events
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER crf_signatures_append_only
                BEFORE UPDATE OR DELETE ON crf_signatures
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE TRIGGER subject_consents_append_only
                BEFORE UPDATE OR DELETE ON subject_consents
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION prevent_published_crf_definition_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.published_at IS NOT NULL THEN
                        IF TG_OP = 'DELETE' THEN
                            RAISE EXCEPTION 'published CRF definition cannot be deleted';
                        END IF;

                        IF NEW.study_id IS DISTINCT FROM OLD.study_id OR
                            NEW.code IS DISTINCT FROM OLD.code OR
                            NEW.name IS DISTINCT FROM OLD.name OR
                            NEW.version IS DISTINCT FROM OLD.version OR
                            NEW.schema_definition IS DISTINCT FROM OLD.schema_definition OR
                            NEW.schema_sha256 IS DISTINCT FROM OLD.schema_sha256 OR
                            NEW.created_by IS DISTINCT FROM OLD.created_by OR
                            NEW.published_by IS DISTINCT FROM OLD.published_by OR
                            NEW.published_at IS DISTINCT FROM OLD.published_at
                        THEN
                            RAISE EXCEPTION 'published CRF definition is immutable';
                        END IF;

                        IF OLD.status = 'published' AND NEW.status NOT IN ('published', 'retired') THEN
                            RAISE EXCEPTION 'published CRF status can only transition to retired';
                        END IF;

                        IF OLD.status = 'retired' AND NEW.status IS DISTINCT FROM OLD.status THEN
                            RAISE EXCEPTION 'retired CRF status is immutable';
                        END IF;
                    END IF;

                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER published_crf_definition_immutable
                BEFORE UPDATE OR DELETE ON crf_forms
                FOR EACH ROW EXECUTE FUNCTION prevent_published_crf_definition_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_published_crf_definition_mutation() CASCADE');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_clinical_evidence_mutation() CASCADE');
        }

        Schema::dropIfExists('ai_review_cases');
        Schema::dropIfExists('inbound_clinical_messages');
        Schema::dropIfExists('clinical_integrations');
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('data_queries');
        Schema::dropIfExists('crf_signatures');
        Schema::dropIfExists('crf_form_instances');
        Schema::dropIfExists('crf_forms');
        Schema::dropIfExists('safety_events');
        Schema::dropIfExists('subject_visits');
        Schema::dropIfExists('subject_consents');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('study_memberships');
        Schema::dropIfExists('study_sites');
        Schema::dropIfExists('studies');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tenant_id');
            $table->dropColumn(['uuid', 'tenant_role', 'status', 'platform_user_id']);
        });

        Schema::dropIfExists('tenants');
    }
};
