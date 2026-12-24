<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->unsignedInteger('occurrence_number')->default(1)->after('visit_type');
            $table->string('schedule_source', 30)->default('protocol')->after('occurrence_number');
            $table->string('materialization_key', 64)->nullable()->after('schedule_source');
            $table->string('schedule_definition_sha256', 64)->nullable()->after('materialization_key');
            $table->unique('materialization_key', 'subject_visits_materialization_key_unique');
            $table->index(
                ['study_id', 'study_build_release_id', 'visit_type', 'status', 'target_date'],
                'subject_visits_occurrence_worklist_idx',
            );
        });

        Schema::create('crf_form_expectations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_visit_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_instance_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('expectation_key', 64)->unique();
            $table->boolean('required')->default(true);
            $table->string('status', 30)->default('expected');
            $table->date('window_opens_at')->nullable();
            $table->date('target_date')->nullable();
            $table->date('window_closes_at')->nullable();
            $table->string('reason_code', 80)->nullable();
            $table->text('reason_text')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->string('definition_sha256', 64);
            $table->timestamps();
            $table->unique(
                ['subject_visit_id', 'crf_form_id', 'study_build_release_id'],
                'crf_expectation_visit_form_build_unique',
            );
            $table->index(
                ['study_id', 'status', 'required', 'fulfilled_at', 'target_date'],
                'crf_expectation_worklist_idx',
            );
            $table->index(['subject_id', 'status', 'target_date'], 'crf_expectation_subject_idx');
        });

        Schema::create('crf_form_expectation_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_expectation_id')->constrained()->restrictOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('reason_code', 80);
            $table->text('reason_text')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->string('evidence_sha256', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->index(
                ['crf_form_expectation_id', 'occurred_at'],
                'crf_expectation_event_timeline_idx',
            );
        });

        Schema::table('consent_documents', function (Blueprint $table): void {
            $table->foreignId('study_site_id')->nullable()->after('study_id')
                ->constrained('study_sites')->restrictOnDelete();
            $table->char('country_code', 2)->nullable()->after('study_site_id');
            $table->string('language_code', 12)->default('pl')->after('country_code');
            $table->timestamp('effective_to')->nullable()->after('effective_from');
            $table->foreignId('supersedes_consent_document_id')->nullable()->after('effective_to')
                ->constrained('consent_documents')->restrictOnDelete();
            $table->index(
                ['study_id', 'consent_type', 'country_code', 'study_site_id', 'language_code', 'status'],
                'consent_documents_effective_scope_idx',
            );
        });

        Schema::create('study_build_consent_requirements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained()->restrictOnDelete();
            $table->foreignId('consent_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained('study_sites')->restrictOnDelete();
            $table->char('country_code', 2)->nullable();
            $table->string('language_code', 12);
            $table->string('consent_type', 80);
            $table->boolean('required')->default(true);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->string('document_version', 80);
            $table->string('document_sha256', 64);
            $table->string('scope_key', 64);
            $table->string('definition_sha256', 64);
            $table->foreignId('materialized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('materialized_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(
                ['study_build_release_id', 'scope_key'],
                'study_build_consent_scope_unique',
            );
            $table->index(
                ['study_id', 'study_build_release_id', 'consent_type', 'language_code'],
                'study_build_consent_lookup_idx',
            );
        });

        Schema::table('subject_consents', function (Blueprint $table): void {
            $table->foreignId('study_build_release_id')->nullable()->after('subject_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->foreignId('study_build_consent_requirement_id')->nullable()->after('study_build_release_id')
                ->constrained('study_build_consent_requirements')->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->after('consent_document_id')
                ->constrained('study_sites')->restrictOnDelete();
            $table->char('country_code', 2)->nullable()->after('study_site_id');
            $table->string('language_code', 12)->default('pl')->after('country_code');
            $table->foreignId('supersedes_subject_consent_id')->nullable()->after('withdrawn_at')
                ->constrained('subject_consents')->restrictOnDelete();
            $table->string('authentication_method', 40)->default('documented_observation')->after('method');
            $table->timestamp('authenticated_at')->nullable()->after('authentication_method');
            $table->text('decision_evidence')->nullable()->after('notes');
            $table->string('decision_evidence_sha256', 64)->nullable()->after('decision_evidence');
            $table->index(
                ['subject_id', 'study_build_release_id', 'consent_type', 'language_code', 'status'],
                'subject_consents_active_build_idx',
            );
        });

        Schema::table('crf_signatures', function (Blueprint $table): void {
            $table->unsignedSmallInteger('signature_version')->default(1)->after('uuid');
            $table->foreignId('study_id')->nullable()->after('crf_form_instance_id')
                ->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->nullable()->after('study_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->after('study_build_release_id')
                ->constrained('study_sites')->restrictOnDelete();
            $table->uuid('signer_uuid_snapshot')->nullable()->after('signer_id');
            $table->string('signer_name_snapshot')->nullable()->after('signer_uuid_snapshot');
            $table->string('signer_role_snapshot', 50)->nullable()->after('signer_name_snapshot');
            $table->uuid('signer_site_uuid_snapshot')->nullable()->after('signer_role_snapshot');
            $table->string('attestation_code', 80)->nullable()->after('statement');
            $table->string('authentication_method', 40)->nullable()->after('attestation_code');
            $table->timestamp('authenticated_at')->nullable()->after('authentication_method');
            $table->string('signed_record_sha256', 64)->nullable()->after('form_schema_sha256');
            $table->string('study_build_manifest_sha256', 64)->nullable()->after('signed_record_sha256');
            $table->text('reason')->nullable()->after('study_build_manifest_sha256');
            $table->string('signature_sha256', 64)->nullable()->after('reason');
            $table->index(
                ['study_id', 'study_build_release_id', 'generation', 'meaning'],
                'crf_signatures_v2_scope_idx',
            );
        });

        Schema::create('study_closeout_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('lock_generation');
            $table->text('snapshot');
            $table->string('snapshot_sha256', 64);
            $table->text('reconstruction_package');
            $table->string('reconstruction_sha256', 64);
            $table->text('manifest');
            $table->string('manifest_sha256', 64);
            $table->text('reason');
            $table->foreignId('made_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('made_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['study_id', 'lock_generation'], 'study_closeout_generation_unique');
            $table->index(['study_id', 'made_at'], 'study_closeout_snapshot_timeline_idx');
        });

        Schema::create('study_closeout_approvals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_closeout_snapshot_id')->unique()
                ->constrained('study_closeout_snapshots')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->string('authentication_method', 40);
            $table->timestamp('authenticated_at');
            $table->text('attestation');
            $table->string('snapshot_sha256', 64);
            $table->string('manifest_sha256', 64);
            $table->string('approval_sha256', 64);
            $table->timestamp('approved_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['study_id', 'approved_at'], 'study_closeout_approval_timeline_idx');
        });

        Schema::create('clinical_reconstruction_imports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source_contract', 80);
            $table->string('status', 20);
            $table->text('package');
            $table->string('package_sha256', 64);
            $table->string('manifest_sha256', 64);
            $table->json('verification_result');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'study_id', 'status'], 'reconstruction_import_worklist_idx');
        });

        Schema::create('legacy_study_build_binding_plans', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('generated');
            $table->text('plan');
            $table->string('plan_sha256', 64)->unique();
            $table->unsignedInteger('binding_count');
            $table->unsignedInteger('issue_count');
            $table->timestamp('generated_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('result_sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'generated_at'], 'legacy_binding_plan_worklist_idx');
        });

        Schema::create('legacy_study_build_binding_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('legacy_study_build_binding_plan_id')
                ->constrained('legacy_study_build_binding_plans')->restrictOnDelete();
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id');
            $table->foreignId('target_study_build_release_id')
                ->constrained('study_build_releases')->restrictOnDelete();
            $table->string('item_sha256', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(
                ['legacy_study_build_binding_plan_id', 'entity_type', 'entity_id'],
                'legacy_binding_plan_entity_unique',
            );
            $table->index(
                ['entity_type', 'entity_id', 'target_study_build_release_id'],
                'legacy_binding_plan_authorization_idx',
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE crf_form_expectations
                    ADD CONSTRAINT crf_expectation_status_valid CHECK (status IN ('expected', 'not_due', 'due', 'overdue', 'missed', 'not_applicable')),
                    ADD CONSTRAINT crf_expectation_hash_valid CHECK (definition_sha256 ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT crf_expectation_window_valid CHECK (
                        (window_opens_at IS NULL OR target_date IS NULL OR window_opens_at <= target_date) AND
                        (target_date IS NULL OR window_closes_at IS NULL OR target_date <= window_closes_at)
                    ),
                    ADD CONSTRAINT crf_expectation_reason_valid CHECK (
                        status NOT IN ('missed', 'not_applicable') OR
                        (NULLIF(BTRIM(reason_code), '') IS NOT NULL AND NULLIF(BTRIM(reason_text), '') IS NOT NULL)
                    );

                ALTER TABLE study_build_consent_requirements
                    ADD CONSTRAINT study_build_consent_hashes_valid CHECK (
                        document_sha256 ~ '^[0-9a-f]{64}$' AND definition_sha256 ~ '^[0-9a-f]{64}$'
                    ),
                    ADD CONSTRAINT study_build_consent_effectivity_valid CHECK (effective_to IS NULL OR effective_to > effective_from);

                ALTER TABLE study_closeout_snapshots
                    ADD CONSTRAINT study_closeout_hashes_valid CHECK (
                        snapshot_sha256 ~ '^[0-9a-f]{64}$' AND
                        reconstruction_sha256 ~ '^[0-9a-f]{64}$' AND
                        manifest_sha256 ~ '^[0-9a-f]{64}$'
                    );

                ALTER TABLE study_closeout_approvals
                    ADD CONSTRAINT study_closeout_approval_hashes_valid CHECK (
                        snapshot_sha256 ~ '^[0-9a-f]{64}$' AND
                        manifest_sha256 ~ '^[0-9a-f]{64}$' AND
                        approval_sha256 ~ '^[0-9a-f]{64}$'
                    ),
                    ADD CONSTRAINT study_closeout_approval_evidence_valid CHECK (
                        authentication_method = 'password_reauthentication' AND
                        NULLIF(BTRIM(attestation), '') IS NOT NULL AND
                        approved_at >= authenticated_at
                    );

                ALTER TABLE clinical_reconstruction_imports
                    ADD CONSTRAINT reconstruction_import_status_valid CHECK (status IN ('verified', 'rejected')),
                    ADD CONSTRAINT reconstruction_import_hashes_valid CHECK (
                        package_sha256 ~ '^[0-9a-f]{64}$' AND manifest_sha256 ~ '^[0-9a-f]{64}$'
                    );

                ALTER TABLE legacy_study_build_binding_plans
                    ADD CONSTRAINT legacy_binding_plan_status_valid CHECK (status IN ('generated', 'approved', 'applied', 'rejected')),
                    ADD CONSTRAINT legacy_binding_plan_hash_valid CHECK (plan_sha256 ~ '^[0-9a-f]{64}$');

                CREATE UNIQUE INDEX consent_documents_one_current_scope
                    ON consent_documents (
                        study_id,
                        consent_type,
                        COALESCE(study_site_id, 0),
                        COALESCE(country_code, '*'),
                        language_code
                    ) WHERE status = 'approved' AND effective_to IS NULL;

                CREATE OR REPLACE FUNCTION prevent_approved_consent_document_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.approved_at IS NOT NULL THEN
                        IF TG_OP = 'DELETE' OR
                            NEW.study_id IS DISTINCT FROM OLD.study_id OR
                            NEW.study_site_id IS DISTINCT FROM OLD.study_site_id OR
                            NEW.country_code IS DISTINCT FROM OLD.country_code OR
                            NEW.language_code IS DISTINCT FROM OLD.language_code OR
                            NEW.consent_type IS DISTINCT FROM OLD.consent_type OR
                            NEW.version IS DISTINCT FROM OLD.version OR
                            NEW.title IS DISTINCT FROM OLD.title OR
                            NEW.document_sha256 IS DISTINCT FROM OLD.document_sha256 OR
                            NEW.requires_reconsent IS DISTINCT FROM OLD.requires_reconsent OR
                            NEW.effective_from IS DISTINCT FROM OLD.effective_from OR
                            NEW.supersedes_consent_document_id IS DISTINCT FROM OLD.supersedes_consent_document_id OR
                            NEW.approved_by IS DISTINCT FROM OLD.approved_by OR
                            NEW.approved_at IS DISTINCT FROM OLD.approved_at
                        THEN
                            RAISE EXCEPTION 'approved consent document is immutable';
                        END IF;
                        IF OLD.status = 'approved' AND NOT (
                            (NEW.status = 'approved' AND NEW.effective_to IS NOT DISTINCT FROM OLD.effective_to) OR
                            (NEW.status = 'retired' AND OLD.effective_to IS NULL AND NEW.effective_to IS NOT NULL)
                        ) THEN
                            RAISE EXCEPTION 'approved consent document can only be retired with an effective_to boundary';
                        END IF;
                        IF OLD.status = 'retired' AND (
                            NEW.status IS DISTINCT FROM OLD.status OR NEW.effective_to IS DISTINCT FROM OLD.effective_to
                        ) THEN
                            RAISE EXCEPTION 'retired consent document is immutable';
                        END IF;
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_crf_form_expectation()
                RETURNS trigger AS $$
                DECLARE visit_row subject_visits%ROWTYPE;
                DECLARE instance_row crf_form_instances%ROWTYPE;
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'CRF form expectations cannot be deleted';
                    END IF;
                    SELECT * INTO visit_row FROM subject_visits WHERE id = NEW.subject_visit_id;
                    IF NOT FOUND OR visit_row.study_id <> NEW.study_id OR visit_row.subject_id <> NEW.subject_id
                        OR visit_row.study_build_release_id IS DISTINCT FROM NEW.study_build_release_id THEN
                        RAISE EXCEPTION 'CRF expectation visit/build scope mismatch';
                    END IF;
                    IF TG_OP = 'UPDATE' AND (
                        NEW.uuid <> OLD.uuid OR NEW.study_id <> OLD.study_id OR NEW.subject_id <> OLD.subject_id OR
                        NEW.subject_visit_id <> OLD.subject_visit_id OR NEW.study_build_release_id <> OLD.study_build_release_id OR
                        NEW.crf_form_id <> OLD.crf_form_id OR NEW.expectation_key <> OLD.expectation_key OR
                        NEW.required <> OLD.required OR NEW.definition_sha256 <> OLD.definition_sha256 OR
                        NEW.created_at <> OLD.created_at
                    ) THEN
                        RAISE EXCEPTION 'CRF expectation identity and definition are immutable';
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.status IN ('missed', 'not_applicable')
                        AND NEW.status IS DISTINCT FROM OLD.status THEN
                        RAISE EXCEPTION 'terminal CRF expectation status is immutable';
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.fulfilled_at IS NOT NULL
                        AND (NEW.status IS DISTINCT FROM OLD.status OR NEW.fulfilled_at IS DISTINCT FROM OLD.fulfilled_at) THEN
                        RAISE EXCEPTION 'fulfilled CRF expectation is immutable';
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.crf_form_instance_id IS NOT NULL
                        AND NEW.crf_form_instance_id IS DISTINCT FROM OLD.crf_form_instance_id THEN
                        RAISE EXCEPTION 'CRF expectation instance binding is immutable';
                    END IF;
                    IF NEW.crf_form_instance_id IS NOT NULL THEN
                        SELECT * INTO instance_row FROM crf_form_instances WHERE id = NEW.crf_form_instance_id;
                        IF NOT FOUND OR instance_row.study_id <> NEW.study_id
                            OR instance_row.subject_visit_id <> NEW.subject_visit_id
                            OR instance_row.study_build_release_id <> NEW.study_build_release_id
                            OR instance_row.crf_form_id <> NEW.crf_form_id THEN
                            RAISE EXCEPTION 'CRF expectation instance scope mismatch';
                        END IF;
                        IF NEW.fulfilled_at IS NOT NULL AND instance_row.status NOT IN ('completed', 'signed', 'locked') THEN
                            RAISE EXCEPTION 'CRF expectation can only be fulfilled by a completed record';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_crf_form_expectation_event()
                RETURNS trigger AS $$
                DECLARE expectation_study bigint;
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'CRF expectation events are append-only';
                    END IF;
                    SELECT study_id INTO expectation_study FROM crf_form_expectations
                    WHERE id = NEW.crf_form_expectation_id;
                    IF NOT FOUND OR expectation_study <> NEW.study_id OR NEW.evidence_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'CRF expectation event scope or hash is invalid';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_study_build_consent_requirement()
                RETURNS trigger AS $$
                DECLARE build_study bigint;
                DECLARE build_manifest jsonb;
                DECLARE document_row consent_documents%ROWTYPE;
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'study build consent requirements are append-only';
                    END IF;
                    SELECT study_id, manifest::jsonb INTO build_study, build_manifest
                    FROM study_build_releases WHERE id = NEW.study_build_release_id;
                    SELECT * INTO document_row FROM consent_documents WHERE id = NEW.consent_document_id;
                    IF build_study IS DISTINCT FROM NEW.study_id OR NOT FOUND OR document_row.study_id <> NEW.study_id
                        OR document_row.consent_type <> NEW.consent_type
                        OR document_row.version <> NEW.document_version
                        OR document_row.document_sha256 <> NEW.document_sha256
                        OR NOT EXISTS (
                            SELECT 1 FROM jsonb_array_elements(COALESCE(build_manifest->'consent_documents', '[]'::jsonb)) item
                            WHERE item->>'uuid' = document_row.uuid::text
                              AND item->>'document_sha256' = document_row.document_sha256
                        ) THEN
                        RAISE EXCEPTION 'study build consent requirement scope is invalid';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_subject_consent_v2()
                RETURNS trigger AS $$
                DECLARE subject_row subjects%ROWTYPE;
                DECLARE requirement_row study_build_consent_requirements%ROWTYPE;
                BEGIN
                    IF NEW.study_build_consent_requirement_id IS NULL THEN
                        RETURN NEW;
                    END IF;
                    SELECT * INTO subject_row FROM subjects WHERE id = NEW.subject_id;
                    SELECT * INTO requirement_row FROM study_build_consent_requirements
                    WHERE id = NEW.study_build_consent_requirement_id;
                    IF NOT FOUND OR requirement_row.study_id <> subject_row.study_id
                        OR requirement_row.study_build_release_id <> NEW.study_build_release_id
                        OR requirement_row.consent_document_id <> NEW.consent_document_id
                        OR (requirement_row.study_site_id IS NOT NULL AND requirement_row.study_site_id <> NEW.study_site_id)
                        OR requirement_row.consent_type <> NEW.consent_type
                        OR requirement_row.language_code <> NEW.language_code
                        OR (requirement_row.country_code IS NOT NULL AND requirement_row.country_code <> NEW.country_code)
                        OR requirement_row.document_version <> NEW.document_version
                        OR requirement_row.document_sha256 <> NEW.document_sha256
                        OR NEW.decision_evidence_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'subject consent v2 scope or evidence is invalid';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_crf_signature_v2()
                RETURNS trigger AS $$
                DECLARE instance_row crf_form_instances%ROWTYPE;
                DECLARE subject_site bigint;
                BEGIN
                    IF NEW.signature_version < 2 THEN
                        RETURN NEW;
                    END IF;
                    SELECT * INTO instance_row FROM crf_form_instances WHERE id = NEW.crf_form_instance_id;
                    SELECT s.study_site_id INTO subject_site
                    FROM subject_visits v JOIN subjects s ON s.id = v.subject_id
                    WHERE v.id = instance_row.subject_visit_id;
                    IF NOT FOUND OR instance_row.study_id <> NEW.study_id
                        OR instance_row.study_build_release_id <> NEW.study_build_release_id
                        OR subject_site <> NEW.study_site_id
                        OR NEW.signer_uuid_snapshot IS NULL
                        OR NULLIF(BTRIM(NEW.signer_name_snapshot), '') IS NULL
                        OR NULLIF(BTRIM(NEW.signer_role_snapshot), '') IS NULL
                        OR NULLIF(BTRIM(NEW.attestation_code), '') IS NULL
                        OR NULLIF(BTRIM(NEW.authentication_method), '') IS NULL
                        OR NEW.authenticated_at IS NULL
                        OR NEW.signed_record_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.study_build_manifest_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.signature_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'electronic signature v2 scope or evidence is invalid';
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM crf_signatures prior
                        WHERE prior.crf_form_instance_id = NEW.crf_form_instance_id
                          AND prior.generation = NEW.generation
                          AND prior.signer_id = NEW.signer_id
                          AND prior.meaning <> NEW.meaning
                    ) THEN
                        RAISE EXCEPTION 'signature maker-checker segregation violation';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_study_closeout_snapshot()
                RETURNS trigger AS $$
                DECLARE study_row studies%ROWTYPE;
                DECLARE build_row study_build_releases%ROWTYPE;
                DECLARE manifest_doc jsonb;
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'study closeout snapshots are immutable';
                    END IF;
                    SELECT * INTO study_row FROM studies WHERE id = NEW.study_id FOR UPDATE;
                    SELECT * INTO build_row FROM study_build_releases WHERE id = NEW.study_build_release_id;
                    manifest_doc := NEW.manifest::jsonb;
                    IF study_row.id IS NULL OR build_row.id IS NULL
                        OR study_row.active_study_build_release_id IS DISTINCT FROM NEW.study_build_release_id
                        OR build_row.study_id IS DISTINCT FROM NEW.study_id OR build_row.status <> 'approved'
                        OR build_row.protocol_version <> study_row.protocol_version
                        OR NEW.lock_generation <> study_row.lock_generation + 1
                        OR NEW.snapshot_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.reconstruction_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.manifest_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.snapshot !~ '^eyJpdiI6' OR NEW.reconstruction_package !~ '^eyJpdiI6'
                        OR NULLIF(BTRIM(NEW.reason), '') IS NULL OR NEW.made_at IS NULL
                        OR manifest_doc->>'contract' <> 'clinic-closeout-manifest.v1'
                        OR manifest_doc->>'study_uuid' IS DISTINCT FROM study_row.uuid::text
                        OR manifest_doc->>'study_build_uuid' IS DISTINCT FROM build_row.uuid::text
                        OR manifest_doc->>'study_build_manifest_sha256' IS DISTINCT FROM build_row.manifest_sha256
                        OR (manifest_doc->>'lock_generation')::integer <> NEW.lock_generation
                        OR manifest_doc->>'gate_snapshot_sha256' IS DISTINCT FROM NEW.snapshot_sha256
                        OR manifest_doc->>'reconstruction_package_sha256' IS DISTINCT FROM NEW.reconstruction_sha256
                        OR manifest_doc->>'reconstruction_manifest_sha256' IS NULL
                        OR manifest_doc->>'reconstruction_manifest_sha256' !~ '^[0-9a-f]{64}$'
                        OR NOT EXISTS (
                            SELECT 1 FROM users actor
                            JOIN study_memberships membership
                              ON membership.user_id = actor.id AND membership.study_id = NEW.study_id
                            WHERE actor.id = NEW.made_by AND actor.tenant_id = study_row.tenant_id
                              AND actor.status = 'active' AND membership.study_site_id IS NULL
                              AND membership.is_active = true
                              AND membership.role IN ('sponsor_admin', 'data_manager')
                              AND membership.training_confirmed_at IS NOT NULL
                              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                        ) THEN
                        RAISE EXCEPTION 'closeout snapshot scope, manifest or maker evidence is invalid';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_study_closeout_approval()
                RETURNS trigger AS $$
                DECLARE snapshot_row study_closeout_snapshots%ROWTYPE;
                DECLARE study_row studies%ROWTYPE;
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'study closeout approvals are append-only';
                    END IF;
                    SELECT * INTO snapshot_row FROM study_closeout_snapshots
                    WHERE id = NEW.study_closeout_snapshot_id FOR UPDATE;
                    SELECT * INTO study_row FROM studies WHERE id = NEW.study_id;
                    IF snapshot_row.id IS NULL OR study_row.id IS NULL OR snapshot_row.study_id <> NEW.study_id
                        OR snapshot_row.made_by = NEW.approved_by
                        OR snapshot_row.snapshot_sha256 <> NEW.snapshot_sha256
                        OR snapshot_row.manifest_sha256 <> NEW.manifest_sha256
                        OR NEW.snapshot_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.manifest_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.approval_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.authentication_method <> 'password_reauthentication'
                        OR NEW.authenticated_at IS NULL OR NEW.approved_at IS NULL
                        OR NEW.approved_at < NEW.authenticated_at OR NEW.authenticated_at < snapshot_row.made_at
                        OR NULLIF(BTRIM(NEW.attestation), '') IS NULL
                        OR NOT EXISTS (
                            SELECT 1 FROM users actor
                            JOIN study_memberships membership
                              ON membership.user_id = actor.id AND membership.study_id = NEW.study_id
                            WHERE actor.id = NEW.approved_by AND actor.tenant_id = study_row.tenant_id
                              AND actor.status = 'active' AND membership.study_site_id IS NULL
                              AND membership.is_active = true
                              AND membership.role IN ('sponsor_admin', 'data_manager')
                              AND membership.training_confirmed_at IS NOT NULL
                              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                        ) THEN
                        RAISE EXCEPTION 'invalid closeout approval or maker-checker segregation';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_reconstruction_import()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'reconstruction imports are immutable staging evidence';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_legacy_binding_plan()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'legacy binding plans cannot be deleted';
                    END IF;
                    IF TG_OP = 'UPDATE' THEN
                        IF NEW.plan <> OLD.plan OR NEW.plan_sha256 <> OLD.plan_sha256
                            OR NEW.binding_count <> OLD.binding_count OR NEW.issue_count <> OLD.issue_count
                            OR NEW.study_id IS DISTINCT FROM OLD.study_id OR NEW.generated_at <> OLD.generated_at THEN
                            RAISE EXCEPTION 'legacy binding plan payload is immutable';
                        END IF;
                        IF NOT (
                            (OLD.status = 'generated' AND NEW.status IN ('approved', 'rejected')) OR
                            (OLD.status = 'approved' AND NEW.status = 'applied') OR
                            NEW.status = OLD.status
                        ) THEN
                            RAISE EXCEPTION 'invalid legacy binding plan transition';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION authorize_legacy_binding(
                    requested_entity_type text,
                    requested_entity_id bigint,
                    requested_build_id bigint
                ) RETURNS boolean AS $$
                DECLARE requested_plan_hash text;
                BEGIN
                    requested_plan_hash := current_setting('clinic.legacy_binding_plan_sha256', true);
                    IF requested_plan_hash IS NULL OR requested_plan_hash = '' THEN
                        RETURN FALSE;
                    END IF;
                    RETURN EXISTS (
                        SELECT 1
                        FROM legacy_study_build_binding_plans plan
                        JOIN legacy_study_build_binding_plan_items item
                          ON item.legacy_study_build_binding_plan_id = plan.id
                        WHERE plan.plan_sha256 = requested_plan_hash
                          AND plan.status = 'approved'
                          AND item.entity_type = requested_entity_type
                          AND item.entity_id = requested_entity_id
                          AND item.target_study_build_release_id = requested_build_id
                    );
                END;
                $$ LANGUAGE plpgsql STABLE;

                CREATE OR REPLACE FUNCTION protect_legacy_binding_plan_item()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP <> 'INSERT' THEN
                        RAISE EXCEPTION 'legacy binding plan items are append-only';
                    END IF;
                    IF NEW.entity_type NOT IN ('subject_visit', 'crf_form_instance')
                        OR NEW.item_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'invalid legacy binding plan item';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION validate_subject_visit_build()
                RETURNS trigger AS $$
                DECLARE active_build bigint;
                DECLARE build_status text;
                DECLARE authorized_backfill boolean := FALSE;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id THEN
                        authorized_backfill := OLD.study_build_release_id IS NULL
                            AND NEW.study_build_release_id IS NOT NULL
                            AND authorize_legacy_binding('subject_visit', NEW.id, NEW.study_build_release_id);
                        IF NOT authorized_backfill THEN
                            RAISE EXCEPTION 'visit study build binding is immutable';
                        END IF;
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
                DECLARE authorized_backfill boolean := FALSE;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.study_build_release_id IS DISTINCT FROM OLD.study_build_release_id THEN
                        authorized_backfill := OLD.study_build_release_id IS NULL
                            AND NEW.study_build_release_id IS NOT NULL
                            AND authorize_legacy_binding('crf_form_instance', NEW.id, NEW.study_build_release_id);
                        IF NOT authorized_backfill THEN
                            RAISE EXCEPTION 'CRF instance study build binding is immutable';
                        END IF;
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

                CREATE TRIGGER crf_form_expectations_protected
                    BEFORE INSERT OR UPDATE OR DELETE ON crf_form_expectations
                    FOR EACH ROW EXECUTE FUNCTION protect_crf_form_expectation();
                CREATE TRIGGER crf_form_expectation_events_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON crf_form_expectation_events
                    FOR EACH ROW EXECUTE FUNCTION protect_crf_form_expectation_event();
                CREATE TRIGGER study_build_consent_requirements_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON study_build_consent_requirements
                    FOR EACH ROW EXECUTE FUNCTION protect_study_build_consent_requirement();
                CREATE TRIGGER subject_consents_v2_validated
                    BEFORE INSERT ON subject_consents
                    FOR EACH ROW EXECUTE FUNCTION validate_subject_consent_v2();
                CREATE TRIGGER crf_signatures_v2_validated
                    BEFORE INSERT ON crf_signatures
                    FOR EACH ROW EXECUTE FUNCTION validate_crf_signature_v2();
                CREATE TRIGGER study_closeout_snapshots_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON study_closeout_snapshots
                    FOR EACH ROW EXECUTE FUNCTION protect_study_closeout_snapshot();
                CREATE TRIGGER study_closeout_approvals_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON study_closeout_approvals
                    FOR EACH ROW EXECUTE FUNCTION protect_study_closeout_approval();
                CREATE TRIGGER clinical_reconstruction_imports_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON clinical_reconstruction_imports
                    FOR EACH ROW EXECUTE FUNCTION protect_reconstruction_import();
                CREATE TRIGGER legacy_binding_plans_protected
                    BEFORE UPDATE OR DELETE ON legacy_study_build_binding_plans
                    FOR EACH ROW EXECUTE FUNCTION protect_legacy_binding_plan();
                CREATE TRIGGER legacy_binding_plan_items_append_only
                    BEFORE INSERT OR UPDATE OR DELETE ON legacy_study_build_binding_plan_items
                    FOR EACH ROW EXECUTE FUNCTION protect_legacy_binding_plan_item();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER study_closeout_snapshot_insert_gate
                BEFORE INSERT ON study_closeout_snapshots
                WHEN NOT EXISTS (
                    SELECT 1 FROM studies study
                    JOIN study_build_releases build ON build.id = NEW.study_build_release_id
                    WHERE study.id = NEW.study_id
                      AND study.active_study_build_release_id = build.id
                      AND build.study_id = study.id AND build.status = 'approved'
                      AND build.protocol_version = study.protocol_version
                      AND NEW.lock_generation = study.lock_generation + 1
                )
                    OR NEW.snapshot_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.snapshot_sha256) <> 64
                    OR NEW.reconstruction_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.reconstruction_sha256) <> 64
                    OR NEW.manifest_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.manifest_sha256) <> 64
                    OR NEW.snapshot NOT LIKE 'eyJpdiI6%' OR NEW.reconstruction_package NOT LIKE 'eyJpdiI6%'
                    OR NEW.reason IS NULL OR length(trim(NEW.reason)) = 0 OR NEW.made_at IS NULL
                    OR json_valid(NEW.manifest) = 0
                    OR json_extract(NEW.manifest, '$.contract') IS NOT 'clinic-closeout-manifest.v1'
                    OR json_extract(NEW.manifest, '$.study_uuid') IS NOT (
                        SELECT uuid FROM studies WHERE id = NEW.study_id
                    )
                    OR json_extract(NEW.manifest, '$.study_build_uuid') IS NOT (
                        SELECT uuid FROM study_build_releases WHERE id = NEW.study_build_release_id
                    )
                    OR json_extract(NEW.manifest, '$.study_build_manifest_sha256') IS NOT (
                        SELECT manifest_sha256 FROM study_build_releases WHERE id = NEW.study_build_release_id
                    )
                    OR json_extract(NEW.manifest, '$.lock_generation') IS NOT NEW.lock_generation
                    OR json_extract(NEW.manifest, '$.gate_snapshot_sha256') IS NOT NEW.snapshot_sha256
                    OR json_extract(NEW.manifest, '$.reconstruction_package_sha256') IS NOT NEW.reconstruction_sha256
                    OR json_extract(NEW.manifest, '$.reconstruction_manifest_sha256') IS NULL
                    OR json_extract(NEW.manifest, '$.reconstruction_manifest_sha256') GLOB '*[^0-9a-f]*'
                    OR length(json_extract(NEW.manifest, '$.reconstruction_manifest_sha256')) <> 64
                    OR NOT EXISTS (
                        SELECT 1 FROM users actor
                        JOIN studies study ON study.tenant_id = actor.tenant_id AND study.id = NEW.study_id
                        JOIN study_memberships membership
                          ON membership.user_id = actor.id AND membership.study_id = study.id
                        WHERE actor.id = NEW.made_by AND actor.status = 'active'
                          AND membership.study_site_id IS NULL AND membership.is_active = 1
                          AND membership.role IN ('sponsor_admin', 'data_manager')
                          AND membership.training_confirmed_at IS NOT NULL
                          AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                          AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'closeout snapshot scope, manifest or maker evidence is invalid');
                END;
                CREATE TRIGGER study_closeout_snapshots_no_update
                    BEFORE UPDATE ON study_closeout_snapshots
                    BEGIN SELECT RAISE(ABORT, 'study closeout snapshots are immutable'); END;
                CREATE TRIGGER study_closeout_snapshots_no_delete
                    BEFORE DELETE ON study_closeout_snapshots
                    BEGIN SELECT RAISE(ABORT, 'study closeout snapshots are immutable'); END;

                CREATE TRIGGER study_closeout_approval_insert_gate
                BEFORE INSERT ON study_closeout_approvals
                WHEN NOT EXISTS (
                    SELECT 1 FROM study_closeout_snapshots snapshot
                    WHERE snapshot.id = NEW.study_closeout_snapshot_id
                      AND snapshot.study_id = NEW.study_id
                      AND snapshot.made_by <> NEW.approved_by
                      AND snapshot.snapshot_sha256 = NEW.snapshot_sha256
                      AND snapshot.manifest_sha256 = NEW.manifest_sha256
                      AND NEW.authenticated_at >= snapshot.made_at
                )
                    OR NEW.snapshot_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.snapshot_sha256) <> 64
                    OR NEW.manifest_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.manifest_sha256) <> 64
                    OR NEW.approval_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.approval_sha256) <> 64
                    OR NEW.authentication_method IS NOT 'password_reauthentication'
                    OR NEW.authenticated_at IS NULL OR NEW.approved_at IS NULL
                    OR NEW.approved_at < NEW.authenticated_at
                    OR NEW.attestation IS NULL OR length(trim(NEW.attestation)) = 0
                    OR NOT EXISTS (
                        SELECT 1 FROM users actor
                        JOIN studies study ON study.tenant_id = actor.tenant_id AND study.id = NEW.study_id
                        JOIN study_memberships membership
                          ON membership.user_id = actor.id AND membership.study_id = study.id
                        WHERE actor.id = NEW.approved_by AND actor.status = 'active'
                          AND membership.study_site_id IS NULL AND membership.is_active = 1
                          AND membership.role IN ('sponsor_admin', 'data_manager')
                          AND membership.training_confirmed_at IS NOT NULL
                          AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                          AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'invalid closeout approval or maker-checker segregation');
                END;
                CREATE TRIGGER study_closeout_approvals_no_update
                    BEFORE UPDATE ON study_closeout_approvals
                    BEGIN SELECT RAISE(ABORT, 'study closeout approvals are append-only'); END;
                CREATE TRIGGER study_closeout_approvals_no_delete
                    BEFORE DELETE ON study_closeout_approvals
                    BEGIN SELECT RAISE(ABORT, 'study closeout approvals are append-only'); END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_legacy_binding_plan() CASCADE;
                DROP FUNCTION IF EXISTS protect_legacy_binding_plan_item() CASCADE;
                DROP FUNCTION IF EXISTS authorize_legacy_binding(text, bigint, bigint) CASCADE;
                DROP FUNCTION IF EXISTS protect_reconstruction_import() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_closeout_approval() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_closeout_snapshot() CASCADE;
                DROP FUNCTION IF EXISTS validate_crf_signature_v2() CASCADE;
                DROP FUNCTION IF EXISTS validate_subject_consent_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_build_consent_requirement() CASCADE;
                DROP FUNCTION IF EXISTS protect_crf_form_expectation_event() CASCADE;
                DROP FUNCTION IF EXISTS protect_crf_form_expectation() CASCADE;
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS study_closeout_approvals_no_delete;
                DROP TRIGGER IF EXISTS study_closeout_approvals_no_update;
                DROP TRIGGER IF EXISTS study_closeout_approval_insert_gate;
                DROP TRIGGER IF EXISTS study_closeout_snapshots_no_delete;
                DROP TRIGGER IF EXISTS study_closeout_snapshots_no_update;
                DROP TRIGGER IF EXISTS study_closeout_snapshot_insert_gate;
                SQL);
        }

        Schema::dropIfExists('legacy_study_build_binding_plan_items');
        Schema::dropIfExists('legacy_study_build_binding_plans');
        Schema::dropIfExists('clinical_reconstruction_imports');
        Schema::dropIfExists('study_closeout_approvals');
        Schema::dropIfExists('study_closeout_snapshots');

        Schema::table('crf_signatures', function (Blueprint $table): void {
            $table->dropIndex('crf_signatures_v2_scope_idx');
            $table->dropConstrainedForeignId('study_site_id');
            $table->dropConstrainedForeignId('study_build_release_id');
            $table->dropConstrainedForeignId('study_id');
            $table->dropColumn([
                'signature_version', 'signer_uuid_snapshot', 'signer_name_snapshot',
                'signer_role_snapshot', 'signer_site_uuid_snapshot', 'attestation_code',
                'authentication_method', 'authenticated_at', 'signed_record_sha256',
                'study_build_manifest_sha256', 'reason', 'signature_sha256',
            ]);
        });

        Schema::table('subject_consents', function (Blueprint $table): void {
            $table->dropIndex('subject_consents_active_build_idx');
            $table->dropConstrainedForeignId('supersedes_subject_consent_id');
            $table->dropConstrainedForeignId('study_site_id');
            $table->dropConstrainedForeignId('study_build_consent_requirement_id');
            $table->dropConstrainedForeignId('study_build_release_id');
            $table->dropColumn([
                'country_code', 'language_code', 'authentication_method', 'authenticated_at',
                'decision_evidence', 'decision_evidence_sha256',
            ]);
        });

        Schema::dropIfExists('study_build_consent_requirements');

        Schema::table('consent_documents', function (Blueprint $table): void {
            $table->dropIndex('consent_documents_effective_scope_idx');
            $table->dropConstrainedForeignId('supersedes_consent_document_id');
            $table->dropConstrainedForeignId('study_site_id');
            $table->dropColumn(['country_code', 'language_code', 'effective_to']);
        });

        Schema::dropIfExists('crf_form_expectation_events');
        Schema::dropIfExists('crf_form_expectations');

        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->dropIndex('subject_visits_occurrence_worklist_idx');
            $table->dropUnique('subject_visits_materialization_key_unique');
            $table->dropColumn([
                'occurrence_number', 'schedule_source', 'materialization_key', 'schedule_definition_sha256',
            ]);
        });
    }
};
