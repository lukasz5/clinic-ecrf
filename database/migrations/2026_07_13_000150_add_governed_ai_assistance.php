<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_use_case_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('scope_key');
            $table->string('use_case');
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->text('intended_purpose');
            $table->string('provider');
            $table->string('model');
            $table->string('model_version');
            $table->string('prompt_template_sha256', 64);
            $table->string('validation_dataset_sha256', 64);
            $table->json('allowed_input_classifications');
            $table->json('allowed_source_types');
            $table->json('policy_snapshot');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at')->nullable();
            $table->text('suspension_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'scope_key', 'use_case', 'version'], 'ai_release_scope_version_unique');
            $table->index(['tenant_id', 'study_id', 'use_case', 'status'], 'ai_release_lookup_index');
            $table->foreign(['study_id', 'tenant_id'], 'ai_release_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
        });

        Schema::table('ai_review_cases', function (Blueprint $table): void {
            $table->foreignId('ai_use_case_release_id')->nullable()->after('study_id')
                ->constrained('ai_use_case_releases')->restrictOnDelete();
            $table->string('input_classification')->nullable()->after('input_sha256');
            $table->text('input_manifest')->nullable()->after('input_classification');
            $table->text('dlp_summary')->nullable()->after('input_manifest');
            $table->string('prompt_sha256', 64)->nullable()->after('model');
            $table->string('output_sha256', 64)->nullable()->after('prompt_sha256');
            $table->decimal('confidence', 6, 5)->nullable()->after('output_sha256');
            $table->boolean('abstained')->default(false)->after('confidence');
            $table->string('provider_request_sha256', 64)->nullable()->after('abstained');
            $table->unsignedInteger('input_tokens')->nullable()->after('provider_request_sha256');
            $table->unsignedInteger('output_tokens')->nullable()->after('input_tokens');
            $table->unsignedInteger('latency_ms')->nullable()->after('output_tokens');
            $table->string('decision')->nullable()->after('risk_level');
            $table->text('decision_reason')->nullable()->after('decision');
            $table->string('decision_sha256', 64)->nullable()->after('decision_reason');
            $table->unsignedInteger('lifecycle_version')->default(1)->after('decision_sha256');
            $table->timestamp('requested_at')->nullable()->after('lifecycle_version');
            $table->timestamp('generated_at')->nullable()->after('requested_at');
            $table->timestamp('failed_at')->nullable()->after('generated_at');
            $table->string('error_code')->nullable()->after('failed_at');
            $table->index(['study_id', 'status', 'requested_at'], 'ai_case_worklist_index');
        });

        Schema::create('ai_review_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('ai_review_case_id')->constrained('ai_review_cases')->restrictOnDelete();
            $table->string('event_type');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('payload');
            $table->timestamp('occurred_at', 6);
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['ai_review_case_id', 'id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX ai_release_one_draft
                    ON ai_use_case_releases (tenant_id, scope_key, use_case) WHERE status = 'draft';
                CREATE UNIQUE INDEX ai_release_one_approved
                    ON ai_use_case_releases (tenant_id, scope_key, use_case) WHERE status = 'approved';

                ALTER TABLE ai_use_case_releases
                    ADD CONSTRAINT ai_release_status_check CHECK (status IN ('draft', 'approved', 'suspended', 'superseded')),
                    ADD CONSTRAINT ai_release_approval_check CHECK (
                        (status = 'draft' AND created_by IS NOT NULL
                            AND approved_by IS NULL AND approved_at IS NULL
                            AND suspended_by IS NULL AND suspended_at IS NULL AND suspension_reason IS NULL)
                        OR (status IN ('approved', 'superseded')
                            AND approved_by IS NOT NULL AND approved_at IS NOT NULL
                            AND approved_by IS DISTINCT FROM created_by
                            AND suspended_by IS NULL AND suspended_at IS NULL AND suspension_reason IS NULL)
                        OR (status = 'suspended'
                            AND approved_by IS NOT NULL AND approved_at IS NOT NULL
                            AND approved_by IS DISTINCT FROM created_by
                            AND suspended_by IS NOT NULL AND suspended_at IS NOT NULL
                            AND suspension_reason IS NOT NULL AND length(trim(suspension_reason)) > 0)
                    );

                ALTER TABLE ai_review_cases
                    ADD CONSTRAINT ai_case_status_check CHECK (status IN ('queued', 'processing', 'pending_review', 'approved', 'rejected', 'failed', 'cancelled')),
                    ADD CONSTRAINT ai_case_lifecycle_version_check CHECK (lifecycle_version >= 1),
                    ADD CONSTRAINT ai_case_decision_check CHECK (
                        (status IN ('approved', 'rejected') AND decision = status
                            AND decision_reason IS NOT NULL AND length(trim(decision_reason)) > 0
                            AND decision_sha256 IS NOT NULL AND decision_sha256 ~ '^[0-9a-f]{64}$'
                            AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)
                        OR (status NOT IN ('approved', 'rejected') AND decision IS NULL AND decision_reason IS NULL AND decision_sha256 IS NULL AND reviewed_by IS NULL AND reviewed_at IS NULL)
                    ),
                    ADD CONSTRAINT ai_case_output_check CHECK (
                        (status IN ('queued', 'processing', 'failed', 'cancelled')
                            AND output_sha256 IS NULL AND findings IS NULL AND confidence IS NULL
                            AND abstained = false AND provider_request_sha256 IS NULL
                            AND input_tokens IS NULL AND output_tokens IS NULL AND latency_ms IS NULL
                            AND generated_at IS NULL)
                        OR (status IN ('pending_review', 'approved', 'rejected')
                            AND output_sha256 IS NOT NULL AND output_sha256 ~ '^[0-9a-f]{64}$'
                            AND findings IS NOT NULL AND generated_at IS NOT NULL)
                    ),
                    ADD CONSTRAINT ai_case_failure_check CHECK (
                        (status = 'failed' AND failed_at IS NOT NULL
                            AND error_code IS NOT NULL AND length(trim(error_code)) > 0)
                        OR (status <> 'failed' AND failed_at IS NULL AND error_code IS NULL)
                    ),
                    ADD CONSTRAINT ai_case_hashes_check CHECK (
                        input_sha256 ~ '^[0-9a-f]{64}$'
                        AND prompt_sha256 ~ '^[0-9a-f]{64}$'
                        AND (provider_request_sha256 IS NULL OR provider_request_sha256 ~ '^[0-9a-f]{64}$')
                    ),
                    ADD CONSTRAINT ai_case_confidence_check CHECK (confidence IS NULL OR (confidence >= 0 AND confidence <= 1));

                CREATE OR REPLACE FUNCTION clinic_validate_ai_release_insert() RETURNS trigger AS $$
                DECLARE
                    study_uuid uuid;
                BEGIN
                    IF NEW.status <> 'draft' OR NEW.created_by IS NULL
                        OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                        OR NEW.suspended_by IS NOT NULL OR NEW.suspended_at IS NOT NULL
                        OR NEW.suspension_reason IS NOT NULL THEN
                        RAISE EXCEPTION 'AI release must be inserted as an unapproved draft';
                    END IF;
                    IF NEW.prompt_template_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.validation_dataset_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'AI release evidence hashes must be lowercase SHA-256';
                    END IF;
                    IF NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.created_by AND tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'AI release creator is outside the tenant scope';
                    END IF;
                    IF NEW.study_id IS NOT NULL THEN
                        SELECT uuid INTO study_uuid FROM studies
                            WHERE id = NEW.study_id AND tenant_id = NEW.tenant_id;
                        IF study_uuid IS NULL OR NEW.scope_key <> study_uuid::text THEN
                            RAISE EXCEPTION 'AI release study, tenant and scope key do not match';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_release_insert_gate BEFORE INSERT ON ai_use_case_releases
                    FOR EACH ROW EXECUTE FUNCTION clinic_validate_ai_release_insert();

                CREATE OR REPLACE FUNCTION clinic_protect_ai_release() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'AI use-case release evidence is append-only';
                    END IF;
                    IF OLD.status = 'draft' THEN
                        IF NEW.status NOT IN ('draft', 'approved') THEN
                            RAISE EXCEPTION 'invalid AI release lifecycle transition';
                        END IF;
                        IF NEW.status = 'draft' THEN
                            RETURN NEW;
                        END IF;
                    ELSIF OLD.status = 'approved' THEN
                        IF NEW.status NOT IN ('suspended', 'superseded') THEN
                            RAISE EXCEPTION 'approved AI release may only be suspended or superseded';
                        END IF;
                        IF NEW.approved_by IS DISTINCT FROM OLD.approved_by
                            OR NEW.approved_at IS DISTINCT FROM OLD.approved_at THEN
                            RAISE EXCEPTION 'AI release approval evidence is immutable';
                        END IF;
                    ELSE
                        RAISE EXCEPTION 'terminal AI release is immutable';
                    END IF;

                    IF NEW.status = 'approved' AND NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.approved_by AND tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'AI release approver is outside the tenant scope';
                    END IF;
                    IF NEW.status = 'suspended' AND NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.suspended_by AND tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'AI release suspension actor is outside the tenant scope';
                    END IF;

                    IF ROW(NEW.tenant_id, NEW.study_id, NEW.scope_key, NEW.use_case, NEW.version,
                           NEW.intended_purpose, NEW.provider, NEW.model, NEW.model_version,
                           NEW.prompt_template_sha256, NEW.validation_dataset_sha256,
                           NEW.allowed_input_classifications::jsonb, NEW.allowed_source_types::jsonb,
                           NEW.policy_snapshot::jsonb, NEW.created_by)
                       IS DISTINCT FROM
                       ROW(OLD.tenant_id, OLD.study_id, OLD.scope_key, OLD.use_case, OLD.version,
                           OLD.intended_purpose, OLD.provider, OLD.model, OLD.model_version,
                           OLD.prompt_template_sha256, OLD.validation_dataset_sha256,
                           OLD.allowed_input_classifications::jsonb, OLD.allowed_source_types::jsonb,
                           OLD.policy_snapshot::jsonb, OLD.created_by) THEN
                        RAISE EXCEPTION 'approved AI release definition is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_release_lifecycle BEFORE UPDATE OR DELETE ON ai_use_case_releases
                    FOR EACH ROW EXECUTE FUNCTION clinic_protect_ai_release();

                CREATE OR REPLACE FUNCTION clinic_validate_ai_case_insert() RETURNS trigger AS $$
                DECLARE
                    matched_release boolean;
                BEGIN
                    IF NEW.status <> 'queued' OR NEW.lifecycle_version <> 1
                        OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
                        OR NEW.ai_use_case_release_id IS NULL OR NEW.study_id IS NULL
                        OR NEW.input_classification IS NULL OR NEW.input_manifest IS NULL
                        OR NEW.dlp_summary IS NULL OR NEW.prompt_sha256 IS NULL
                        OR NEW.findings IS NOT NULL OR NEW.output_sha256 IS NOT NULL
                        OR NEW.generated_at IS NOT NULL OR NEW.failed_at IS NOT NULL
                        OR NEW.error_code IS NOT NULL OR NEW.decision IS NOT NULL
                        OR NEW.decision_reason IS NOT NULL OR NEW.decision_sha256 IS NOT NULL
                        OR NEW.reviewed_by IS NOT NULL OR NEW.reviewed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'AI case must be inserted as complete queued evidence';
                    END IF;
                    IF NEW.input_sha256 !~ '^[0-9a-f]{64}$' OR NEW.prompt_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'AI case evidence hashes must be lowercase SHA-256';
                    END IF;
                    IF NEW.risk_level <> 'advisory' OR NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.requested_by AND tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'AI case requester or advisory boundary is outside the tenant scope';
                    END IF;
                    SELECT EXISTS (
                        SELECT 1 FROM ai_use_case_releases release
                        WHERE release.id = NEW.ai_use_case_release_id
                          AND release.tenant_id = NEW.tenant_id
                          AND release.study_id = NEW.study_id
                          AND release.use_case = NEW.use_case
                          AND release.status = 'approved'
                          AND release.provider = NEW.provider
                          AND release.model || '@' || release.model_version = NEW.model
                          AND release.allowed_input_classifications::jsonb ? NEW.input_classification
                          AND release.allowed_source_types::jsonb ? NEW.source_type
                    ) INTO matched_release;
                    IF NOT matched_release THEN
                        RAISE EXCEPTION 'AI case is outside the approved release scope';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_case_insert_gate BEFORE INSERT ON ai_review_cases
                    FOR EACH ROW EXECUTE FUNCTION clinic_validate_ai_case_insert();

                CREATE OR REPLACE FUNCTION clinic_protect_ai_case() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'AI review case evidence is append-only';
                    END IF;
                    IF ROW(NEW.tenant_id, NEW.study_id, NEW.ai_use_case_release_id, NEW.use_case,
                           NEW.source_type, NEW.source_id, NEW.input_sha256, NEW.input_classification,
                           NEW.input_manifest, NEW.dlp_summary, NEW.provider, NEW.model, NEW.prompt_sha256,
                           NEW.risk_level, NEW.requested_by, NEW.requested_at)
                       IS DISTINCT FROM
                       ROW(OLD.tenant_id, OLD.study_id, OLD.ai_use_case_release_id, OLD.use_case,
                           OLD.source_type, OLD.source_id, OLD.input_sha256, OLD.input_classification,
                           OLD.input_manifest, OLD.dlp_summary, OLD.provider, OLD.model, OLD.prompt_sha256,
                           OLD.risk_level, OLD.requested_by, OLD.requested_at) THEN
                        RAISE EXCEPTION 'AI case input evidence is immutable';
                    END IF;
                    IF OLD.status = 'pending_review'
                        AND ROW(NEW.findings, NEW.output_sha256, NEW.confidence, NEW.abstained,
                                NEW.provider_request_sha256, NEW.input_tokens, NEW.output_tokens,
                                NEW.latency_ms, NEW.generated_at)
                            IS DISTINCT FROM
                            ROW(OLD.findings, OLD.output_sha256, OLD.confidence, OLD.abstained,
                                OLD.provider_request_sha256, OLD.input_tokens, OLD.output_tokens,
                                OLD.latency_ms, OLD.generated_at) THEN
                        RAISE EXCEPTION 'generated AI draft evidence is immutable during review';
                    END IF;
                    IF NEW.lifecycle_version <> OLD.lifecycle_version + 1 THEN
                        RAISE EXCEPTION 'AI case lifecycle version must increase by one';
                    END IF;
                    IF NOT (
                        (OLD.status = 'queued' AND NEW.status IN ('processing', 'cancelled', 'failed')) OR
                        (OLD.status = 'processing' AND NEW.status IN ('pending_review', 'failed')) OR
                        (OLD.status = 'pending_review' AND NEW.status IN ('approved', 'rejected', 'cancelled'))
                    ) THEN
                        RAISE EXCEPTION 'invalid AI case lifecycle transition';
                    END IF;
                    IF NEW.status IN ('approved', 'rejected') AND NEW.reviewed_by = OLD.requested_by THEN
                        RAISE EXCEPTION 'AI draft requires independent human review';
                    END IF;
                    IF NEW.status IN ('approved', 'rejected') AND NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.reviewed_by AND tenant_id = NEW.tenant_id
                    ) THEN
                        RAISE EXCEPTION 'AI reviewer is outside the tenant scope';
                    END IF;
                    IF NEW.status = 'failed' AND (NEW.failed_at IS NULL OR NEW.error_code IS NULL) THEN
                        RAISE EXCEPTION 'failed AI case requires timestamp and safe error code';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_case_lifecycle BEFORE UPDATE OR DELETE ON ai_review_cases
                    FOR EACH ROW EXECUTE FUNCTION clinic_protect_ai_case();

                CREATE OR REPLACE FUNCTION clinic_validate_ai_event_insert() RETURNS trigger AS $$
                DECLARE
                    case_record ai_review_cases%ROWTYPE;
                    event_count integer;
                    last_hash text;
                    expected_type text;
                BEGIN
                    SELECT * INTO case_record FROM ai_review_cases
                        WHERE id = NEW.ai_review_case_id FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'AI event case does not exist';
                    END IF;
                    SELECT count(*), (array_agg(event_hash ORDER BY id DESC))[1]
                        INTO event_count, last_hash
                        FROM ai_review_events WHERE ai_review_case_id = NEW.ai_review_case_id;
                    IF event_count <> case_record.lifecycle_version - 1 THEN
                        RAISE EXCEPTION 'AI event count does not match case lifecycle version';
                    END IF;
                    IF NEW.previous_hash IS DISTINCT FROM last_hash THEN
                        RAISE EXCEPTION 'AI event previous hash does not match the chain head';
                    END IF;
                    IF NEW.event_hash !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'AI event hash must be lowercase SHA-256';
                    END IF;
                    expected_type := CASE case_record.status
                        WHEN 'queued' THEN 'requested'
                        WHEN 'processing' THEN 'processing_started'
                        WHEN 'pending_review' THEN 'draft_generated'
                        WHEN 'approved' THEN 'human_approved'
                        WHEN 'rejected' THEN 'human_rejected'
                        WHEN 'failed' THEN 'generation_failed'
                        WHEN 'cancelled' THEN 'cancelled'
                        ELSE NULL
                    END;
                    IF NEW.event_type IS DISTINCT FROM expected_type THEN
                        RAISE EXCEPTION 'AI event type does not match case lifecycle state';
                    END IF;
                    IF case_record.status = 'queued' AND NEW.actor_id IS DISTINCT FROM case_record.requested_by THEN
                        RAISE EXCEPTION 'AI request event actor does not match requester';
                    END IF;
                    IF case_record.status IN ('approved', 'rejected')
                        AND NEW.actor_id IS DISTINCT FROM case_record.reviewed_by THEN
                        RAISE EXCEPTION 'AI review event actor does not match reviewer';
                    END IF;
                    IF case_record.status IN ('processing', 'pending_review', 'failed')
                        AND NEW.actor_id IS NOT NULL THEN
                        RAISE EXCEPTION 'system AI lifecycle events cannot impersonate a user';
                    END IF;
                    IF case_record.status = 'cancelled' AND (
                        NEW.actor_id IS NULL OR NOT EXISTS (
                            SELECT 1 FROM users WHERE id = NEW.actor_id AND tenant_id = case_record.tenant_id
                        )
                    ) THEN
                        RAISE EXCEPTION 'AI cancellation event requires an in-scope actor';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_event_insert_gate BEFORE INSERT ON ai_review_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_validate_ai_event_insert();

                CREATE OR REPLACE FUNCTION clinic_require_ai_case_event() RETURNS trigger AS $$
                DECLARE
                    event_count integer;
                    chain_head text;
                BEGIN
                    SELECT count(*), (array_agg(event_hash ORDER BY id DESC))[1]
                        INTO event_count, chain_head
                        FROM ai_review_events WHERE ai_review_case_id = NEW.id;
                    IF event_count <> NEW.lifecycle_version OR chain_head IS NULL THEN
                        RAISE EXCEPTION 'AI case lifecycle requires a complete event chain';
                    END IF;
                    RETURN NULL;
                END;
                $$ LANGUAGE plpgsql;
                CREATE CONSTRAINT TRIGGER ai_case_event_chain_complete
                    AFTER INSERT OR UPDATE ON ai_review_cases
                    DEFERRABLE INITIALLY DEFERRED
                    FOR EACH ROW EXECUTE FUNCTION clinic_require_ai_case_event();

                CREATE OR REPLACE FUNCTION clinic_ai_evidence_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'AI review evidence is append-only';
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER ai_events_no_update BEFORE UPDATE OR DELETE ON ai_review_events
                    FOR EACH ROW EXECUTE FUNCTION clinic_ai_evidence_append_only();
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX ai_release_one_draft
                    ON ai_use_case_releases (tenant_id, scope_key, use_case) WHERE status = 'draft';
                CREATE UNIQUE INDEX ai_release_one_approved
                    ON ai_use_case_releases (tenant_id, scope_key, use_case) WHERE status = 'approved';

                CREATE TRIGGER ai_release_insert_gate BEFORE INSERT ON ai_use_case_releases
                WHEN NEW.status <> 'draft' OR NEW.created_by IS NULL
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR NEW.suspended_by IS NOT NULL OR NEW.suspended_at IS NOT NULL
                    OR NEW.suspension_reason IS NOT NULL
                    OR NEW.prompt_template_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.prompt_template_sha256) <> 64
                    OR NEW.validation_dataset_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.validation_dataset_sha256) <> 64
                    OR NOT EXISTS (SELECT 1 FROM users WHERE id = NEW.created_by AND tenant_id = NEW.tenant_id)
                    OR (NEW.study_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM studies WHERE id = NEW.study_id AND tenant_id = NEW.tenant_id
                            AND uuid = NEW.scope_key
                    ))
                BEGIN SELECT RAISE(ABORT, 'AI release must be inserted as a scoped unapproved draft'); END;

                CREATE TRIGGER ai_release_lifecycle BEFORE UPDATE ON ai_use_case_releases
                WHEN NOT (
                    (OLD.status = 'draft' AND NEW.status = 'draft'
                        AND NEW.approved_by IS NULL AND NEW.approved_at IS NULL
                        AND NEW.suspended_by IS NULL AND NEW.suspended_at IS NULL AND NEW.suspension_reason IS NULL)
                    OR (OLD.status = 'draft' AND NEW.status = 'approved'
                        AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL
                        AND NEW.approved_by <> OLD.created_by
                        AND NEW.suspended_by IS NULL AND NEW.suspended_at IS NULL AND NEW.suspension_reason IS NULL
                        AND EXISTS (SELECT 1 FROM users WHERE id = NEW.approved_by AND tenant_id = NEW.tenant_id))
                    OR (OLD.status = 'approved' AND NEW.status = 'superseded'
                        AND NEW.suspended_by IS NULL AND NEW.suspended_at IS NULL AND NEW.suspension_reason IS NULL)
                    OR (OLD.status = 'approved' AND NEW.status = 'suspended'
                        AND NEW.suspended_by IS NOT NULL AND NEW.suspended_at IS NOT NULL
                        AND NEW.suspension_reason IS NOT NULL AND length(trim(NEW.suspension_reason)) > 0
                        AND EXISTS (SELECT 1 FROM users WHERE id = NEW.suspended_by AND tenant_id = NEW.tenant_id))
                )
                    OR (NEW.status <> 'draft' AND (
                        NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id
                        OR NEW.scope_key IS NOT OLD.scope_key OR NEW.use_case IS NOT OLD.use_case
                        OR NEW.version IS NOT OLD.version OR NEW.intended_purpose IS NOT OLD.intended_purpose
                        OR NEW.provider IS NOT OLD.provider OR NEW.model IS NOT OLD.model
                        OR NEW.model_version IS NOT OLD.model_version
                        OR NEW.prompt_template_sha256 IS NOT OLD.prompt_template_sha256
                        OR NEW.validation_dataset_sha256 IS NOT OLD.validation_dataset_sha256
                        OR NEW.allowed_input_classifications IS NOT OLD.allowed_input_classifications
                        OR NEW.allowed_source_types IS NOT OLD.allowed_source_types
                        OR NEW.policy_snapshot IS NOT OLD.policy_snapshot OR NEW.created_by IS NOT OLD.created_by
                    ))
                    OR (OLD.status = 'approved' AND (
                        NEW.approved_by IS NOT OLD.approved_by OR NEW.approved_at IS NOT OLD.approved_at
                    ))
                BEGIN SELECT RAISE(ABORT, 'invalid AI release lifecycle transition'); END;
                CREATE TRIGGER ai_release_no_delete BEFORE DELETE ON ai_use_case_releases
                    BEGIN SELECT RAISE(ABORT, 'AI release evidence is append-only'); END;

                CREATE TRIGGER ai_case_insert_gate BEFORE INSERT ON ai_review_cases
                WHEN NEW.status <> 'queued' OR NEW.lifecycle_version <> 1
                    OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
                    OR NEW.ai_use_case_release_id IS NULL OR NEW.study_id IS NULL
                    OR NEW.input_classification IS NULL OR NEW.input_manifest IS NULL
                    OR NEW.dlp_summary IS NULL OR NEW.prompt_sha256 IS NULL
                    OR NEW.risk_level <> 'advisory'
                    OR NOT EXISTS (SELECT 1 FROM users WHERE id = NEW.requested_by AND tenant_id = NEW.tenant_id)
                    OR NEW.input_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.input_sha256) <> 64
                    OR NEW.prompt_sha256 GLOB '*[^0-9a-f]*' OR length(NEW.prompt_sha256) <> 64
                    OR NEW.findings IS NOT NULL OR NEW.output_sha256 IS NOT NULL
                    OR NEW.confidence IS NOT NULL OR NEW.abstained <> 0
                    OR NEW.provider_request_sha256 IS NOT NULL OR NEW.input_tokens IS NOT NULL
                    OR NEW.output_tokens IS NOT NULL OR NEW.latency_ms IS NOT NULL
                    OR NEW.generated_at IS NOT NULL OR NEW.failed_at IS NOT NULL
                    OR NEW.error_code IS NOT NULL OR NEW.decision IS NOT NULL
                    OR NEW.decision_reason IS NOT NULL OR NEW.decision_sha256 IS NOT NULL
                    OR NEW.reviewed_by IS NOT NULL OR NEW.reviewed_at IS NOT NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM ai_use_case_releases release
                        WHERE release.id = NEW.ai_use_case_release_id
                          AND release.tenant_id = NEW.tenant_id AND release.study_id = NEW.study_id
                          AND release.use_case = NEW.use_case AND release.status = 'approved'
                          AND release.provider = NEW.provider
                          AND release.model || '@' || release.model_version = NEW.model
                          AND EXISTS (SELECT 1 FROM json_each(release.allowed_input_classifications)
                                      WHERE value = NEW.input_classification)
                          AND EXISTS (SELECT 1 FROM json_each(release.allowed_source_types)
                                      WHERE value = NEW.source_type)
                    )
                BEGIN SELECT RAISE(ABORT, 'AI case must be queued inside an approved release scope'); END;

                CREATE TRIGGER ai_case_lifecycle BEFORE UPDATE ON ai_review_cases
                WHEN NEW.lifecycle_version <> OLD.lifecycle_version + 1
                    OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.study_id IS NOT OLD.study_id
                    OR NEW.ai_use_case_release_id IS NOT OLD.ai_use_case_release_id
                    OR NEW.use_case IS NOT OLD.use_case OR NEW.source_type IS NOT OLD.source_type
                    OR NEW.source_id IS NOT OLD.source_id OR NEW.input_sha256 IS NOT OLD.input_sha256
                    OR NEW.input_classification IS NOT OLD.input_classification
                    OR NEW.input_manifest IS NOT OLD.input_manifest OR NEW.dlp_summary IS NOT OLD.dlp_summary
                    OR NEW.provider IS NOT OLD.provider OR NEW.model IS NOT OLD.model
                    OR NEW.prompt_sha256 IS NOT OLD.prompt_sha256 OR NEW.requested_by IS NOT OLD.requested_by
                    OR NEW.risk_level IS NOT OLD.risk_level OR NEW.requested_at IS NOT OLD.requested_at
                    OR (OLD.status = 'pending_review' AND (
                        NEW.findings IS NOT OLD.findings OR NEW.output_sha256 IS NOT OLD.output_sha256
                        OR NEW.confidence IS NOT OLD.confidence OR NEW.abstained IS NOT OLD.abstained
                        OR NEW.provider_request_sha256 IS NOT OLD.provider_request_sha256
                        OR NEW.input_tokens IS NOT OLD.input_tokens OR NEW.output_tokens IS NOT OLD.output_tokens
                        OR NEW.latency_ms IS NOT OLD.latency_ms OR NEW.generated_at IS NOT OLD.generated_at
                    ))
                    OR NOT (
                        (OLD.status = 'queued' AND NEW.status IN ('processing', 'cancelled', 'failed'))
                        OR (OLD.status = 'processing' AND NEW.status IN ('pending_review', 'failed'))
                        OR (OLD.status = 'pending_review' AND NEW.status IN ('approved', 'rejected', 'cancelled'))
                    )
                    OR (NEW.status IN ('approved', 'rejected') AND NEW.reviewed_by = OLD.requested_by)
                    OR (NEW.status IN ('approved', 'rejected') AND NOT EXISTS (
                        SELECT 1 FROM users WHERE id = NEW.reviewed_by AND tenant_id = NEW.tenant_id
                    ))
                    OR (NEW.status IN ('approved', 'rejected') AND (
                        NEW.decision IS NOT NEW.status OR NEW.decision_reason IS NULL
                        OR length(trim(NEW.decision_reason)) = 0
                        OR NEW.decision_sha256 IS NULL OR length(NEW.decision_sha256) <> 64
                        OR NEW.decision_sha256 GLOB '*[^0-9a-f]*'
                        OR NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL
                    ))
                    OR (NEW.status NOT IN ('approved', 'rejected') AND (
                        NEW.decision IS NOT NULL OR NEW.decision_reason IS NOT NULL
                        OR NEW.decision_sha256 IS NOT NULL OR NEW.reviewed_by IS NOT NULL
                        OR NEW.reviewed_at IS NOT NULL
                    ))
                    OR (NEW.status IN ('queued', 'processing', 'failed', 'cancelled') AND (
                        NEW.output_sha256 IS NOT NULL OR NEW.findings IS NOT NULL OR NEW.confidence IS NOT NULL
                        OR NEW.abstained <> 0 OR NEW.provider_request_sha256 IS NOT NULL
                        OR NEW.input_tokens IS NOT NULL OR NEW.output_tokens IS NOT NULL
                        OR NEW.latency_ms IS NOT NULL OR NEW.generated_at IS NOT NULL
                    ))
                    OR (NEW.status IN ('pending_review', 'approved', 'rejected') AND (
                        NEW.output_sha256 IS NULL OR length(NEW.output_sha256) <> 64
                        OR NEW.output_sha256 GLOB '*[^0-9a-f]*'
                        OR NEW.findings IS NULL OR NEW.generated_at IS NULL
                    ))
                    OR (NEW.status = 'failed' AND (
                        NEW.failed_at IS NULL OR NEW.error_code IS NULL OR length(trim(NEW.error_code)) = 0
                    ))
                    OR (NEW.status <> 'failed' AND (NEW.failed_at IS NOT NULL OR NEW.error_code IS NOT NULL))
                BEGIN SELECT RAISE(ABORT, 'invalid AI case lifecycle transition'); END;
                CREATE TRIGGER ai_case_no_delete BEFORE DELETE ON ai_review_cases
                    BEGIN SELECT RAISE(ABORT, 'AI case evidence is append-only'); END;

                CREATE TRIGGER ai_event_insert_gate BEFORE INSERT ON ai_review_events
                WHEN NEW.event_hash GLOB '*[^0-9a-f]*' OR length(NEW.event_hash) <> 64
                    OR (SELECT count(*) FROM ai_review_events WHERE ai_review_case_id = NEW.ai_review_case_id)
                        <> (SELECT lifecycle_version - 1 FROM ai_review_cases WHERE id = NEW.ai_review_case_id)
                    OR NEW.previous_hash IS NOT (
                        SELECT event_hash FROM ai_review_events WHERE ai_review_case_id = NEW.ai_review_case_id
                            ORDER BY id DESC LIMIT 1
                    )
                    OR NEW.event_type IS NOT (
                        SELECT CASE status WHEN 'queued' THEN 'requested'
                            WHEN 'processing' THEN 'processing_started'
                            WHEN 'pending_review' THEN 'draft_generated'
                            WHEN 'approved' THEN 'human_approved'
                            WHEN 'rejected' THEN 'human_rejected'
                            WHEN 'failed' THEN 'generation_failed'
                            WHEN 'cancelled' THEN 'cancelled' END
                        FROM ai_review_cases WHERE id = NEW.ai_review_case_id
                    )
                    OR ((SELECT status FROM ai_review_cases WHERE id = NEW.ai_review_case_id) = 'queued'
                        AND NEW.actor_id IS NOT (SELECT requested_by FROM ai_review_cases WHERE id = NEW.ai_review_case_id))
                    OR ((SELECT status FROM ai_review_cases WHERE id = NEW.ai_review_case_id) IN ('approved', 'rejected')
                        AND NEW.actor_id IS NOT (SELECT reviewed_by FROM ai_review_cases WHERE id = NEW.ai_review_case_id))
                    OR ((SELECT status FROM ai_review_cases WHERE id = NEW.ai_review_case_id) IN ('processing', 'pending_review', 'failed')
                        AND NEW.actor_id IS NOT NULL)
                    OR ((SELECT status FROM ai_review_cases WHERE id = NEW.ai_review_case_id) = 'cancelled'
                        AND (NEW.actor_id IS NULL OR NOT EXISTS (
                            SELECT 1 FROM users
                            WHERE id = NEW.actor_id AND tenant_id = (
                                SELECT tenant_id FROM ai_review_cases WHERE id = NEW.ai_review_case_id
                            )
                        )))
                BEGIN SELECT RAISE(ABORT, 'invalid AI event chain insertion'); END;

                CREATE TRIGGER ai_events_no_update BEFORE UPDATE ON ai_review_events
                    BEGIN SELECT RAISE(ABORT, 'AI review evidence is append-only'); END;
                CREATE TRIGGER ai_events_no_delete BEFORE DELETE ON ai_review_events
                    BEGIN SELECT RAISE(ABORT, 'AI review evidence is append-only'); END;
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS ai_case_event_chain_complete ON ai_review_cases;
                DROP TRIGGER IF EXISTS ai_events_no_update ON ai_review_events;
                DROP TRIGGER IF EXISTS ai_event_insert_gate ON ai_review_events;
                DROP TRIGGER IF EXISTS ai_case_lifecycle ON ai_review_cases;
                DROP TRIGGER IF EXISTS ai_case_insert_gate ON ai_review_cases;
                DROP TRIGGER IF EXISTS ai_release_lifecycle ON ai_use_case_releases;
                DROP TRIGGER IF EXISTS ai_release_insert_gate ON ai_use_case_releases;
                ALTER TABLE ai_review_cases
                    DROP CONSTRAINT IF EXISTS ai_case_status_check,
                    DROP CONSTRAINT IF EXISTS ai_case_lifecycle_version_check,
                    DROP CONSTRAINT IF EXISTS ai_case_decision_check,
                    DROP CONSTRAINT IF EXISTS ai_case_output_check,
                    DROP CONSTRAINT IF EXISTS ai_case_failure_check,
                    DROP CONSTRAINT IF EXISTS ai_case_hashes_check,
                    DROP CONSTRAINT IF EXISTS ai_case_confidence_check;
                DROP FUNCTION IF EXISTS clinic_require_ai_case_event();
                DROP FUNCTION IF EXISTS clinic_ai_evidence_append_only();
                DROP FUNCTION IF EXISTS clinic_validate_ai_event_insert();
                DROP FUNCTION IF EXISTS clinic_protect_ai_case();
                DROP FUNCTION IF EXISTS clinic_validate_ai_case_insert();
                DROP FUNCTION IF EXISTS clinic_protect_ai_release();
                DROP FUNCTION IF EXISTS clinic_validate_ai_release_insert();
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS ai_events_no_update;
                DROP TRIGGER IF EXISTS ai_events_no_delete;
                DROP TRIGGER IF EXISTS ai_event_insert_gate;
                DROP TRIGGER IF EXISTS ai_case_lifecycle;
                DROP TRIGGER IF EXISTS ai_case_no_delete;
                DROP TRIGGER IF EXISTS ai_case_insert_gate;
                DROP TRIGGER IF EXISTS ai_release_lifecycle;
                DROP TRIGGER IF EXISTS ai_release_no_delete;
                DROP TRIGGER IF EXISTS ai_release_insert_gate;
            SQL);
        }

        Schema::dropIfExists('ai_review_events');
        Schema::table('ai_review_cases', function (Blueprint $table): void {
            $table->dropForeign(['ai_use_case_release_id']);
            $table->dropIndex('ai_case_worklist_index');
            $table->dropColumn([
                'ai_use_case_release_id', 'input_classification', 'input_manifest', 'dlp_summary',
                'prompt_sha256', 'output_sha256', 'confidence', 'abstained',
                'provider_request_sha256', 'input_tokens', 'output_tokens', 'latency_ms',
                'decision', 'decision_reason', 'decision_sha256', 'lifecycle_version',
                'requested_at', 'generated_at', 'failed_at', 'error_code',
            ]);
        });
        Schema::dropIfExists('ai_use_case_releases');
    }
};
