<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitoring_plan_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained('study_build_releases')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->text('strategy');
            $table->text('metric_definitions');
            $table->string('plan_sha256', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'version'], 'monitoring_plan_version_unique');
            $table->unique(['id', 'study_id'], 'monitoring_plan_id_study_unique');
            $table->index(['study_id', 'status', 'version'], 'monitoring_plan_worklist_idx');
            $table->foreign(
                ['study_build_release_id', 'study_id'],
                'monitoring_plan_build_scope_fk',
            )->references(['id', 'study_id'])->on('study_build_releases')->restrictOnDelete();
        });

        Schema::create('monitoring_risk_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('monitoring_plan_release_id')->constrained('monitoring_plan_releases')->restrictOnDelete();
            $table->foreignId('study_build_release_id')->constrained('study_build_releases')->restrictOnDelete();
            $table->string('scope_key', 80);
            $table->timestamp('cutoff_at');
            $table->text('source_counts');
            $table->text('source_high_water');
            $table->text('metrics');
            $table->text('breaches');
            $table->decimal('risk_score', 8, 3)->default(0);
            $table->string('risk_level', 20);
            $table->string('snapshot_sha256', 64)->unique();
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('generated_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(
                ['monitoring_plan_release_id', 'scope_key', 'cutoff_at'],
                'monitoring_snapshot_scope_cutoff_unique',
            );
            $table->unique(['id', 'study_id'], 'monitoring_snapshot_id_study_unique');
            $table->index(['study_id', 'risk_level', 'cutoff_at'], 'monitoring_snapshot_worklist_idx');
            $table->foreign(
                ['monitoring_plan_release_id', 'study_id'],
                'monitoring_snapshot_plan_scope_fk',
            )->references(['id', 'study_id'])->on('monitoring_plan_releases')->restrictOnDelete();
            $table->foreign(
                ['study_build_release_id', 'study_id'],
                'monitoring_snapshot_build_scope_fk',
            )->references(['id', 'study_id'])->on('study_build_releases')->restrictOnDelete();
            $table->foreign(
                ['study_site_id', 'study_id'],
                'monitoring_snapshot_site_scope_fk',
            )->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        Schema::create('monitoring_findings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('monitoring_plan_release_id')->constrained('monitoring_plan_releases')->restrictOnDelete();
            $table->foreignId('risk_snapshot_id')->nullable()->constrained('monitoring_risk_snapshots')->restrictOnDelete();
            $table->string('finding_number', 80);
            $table->string('category', 40);
            $table->string('severity', 20);
            $table->string('status', 30)->default('open');
            $table->string('title', 300);
            $table->text('description');
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('due_at')->nullable();
            $table->unsignedInteger('lifecycle_version')->default(1);
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->foreignId('responded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('last_event_hash', 64);
            $table->timestamps();
            $table->unique(['study_id', 'finding_number'], 'monitoring_finding_number_unique');
            $table->unique(['id', 'study_id'], 'monitoring_finding_id_study_unique');
            $table->index(['study_id', 'status', 'severity', 'due_at'], 'monitoring_finding_worklist_idx');
            $table->foreign(
                ['monitoring_plan_release_id', 'study_id'],
                'monitoring_finding_plan_scope_fk',
            )->references(['id', 'study_id'])->on('monitoring_plan_releases')->restrictOnDelete();
            $table->foreign(
                ['study_site_id', 'study_id'],
                'monitoring_finding_site_scope_fk',
            )->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
            $table->foreign(
                ['risk_snapshot_id', 'study_id'],
                'monitoring_finding_snapshot_scope_fk',
            )->references(['id', 'study_id'])->on('monitoring_risk_snapshots')->restrictOnDelete();
        });

        Schema::create('monitoring_finding_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('monitoring_finding_id')->constrained('monitoring_findings')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action', 30);
            $table->string('status_before', 30)->nullable();
            $table->string('status_after', 30);
            $table->unsignedInteger('lifecycle_version');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->text('payload');
            $table->timestamp('occurred_at');
            $table->string('previous_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['monitoring_finding_id', 'sequence'], 'monitoring_finding_event_sequence_unique');
        });

        Schema::create('monitoring_capa_actions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('monitoring_finding_id')->constrained('monitoring_findings')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action_type', 30);
            $table->text('description');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('due_at');
            $table->string('status', 20)->default('planned');
            $table->unsignedInteger('lifecycle_version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->string('completion_evidence_sha256', 64)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('effectiveness_confirmed')->nullable();
            $table->text('verification_reason')->nullable();
            $table->timestamps();
            $table->unique(['monitoring_finding_id', 'sequence'], 'monitoring_capa_sequence_unique');
            $table->index(['status', 'due_at'], 'monitoring_capa_worklist_idx');
        });

        DB::statement("CREATE UNIQUE INDEX monitoring_plan_one_draft ON monitoring_plan_releases (study_id) WHERE status = 'draft'");
        DB::statement("CREATE UNIQUE INDEX monitoring_plan_one_approved ON monitoring_plan_releases (study_id) WHERE status = 'approved'");

        if (DB::getDriverName() === 'pgsql') {
            $this->createPostgresControls();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->createSqliteControls();
        }
    }

    private function createPostgresControls(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE monitoring_plan_releases
                ADD CONSTRAINT monitoring_plan_status_check CHECK (status IN ('draft', 'approved', 'superseded')),
                ADD CONSTRAINT monitoring_plan_approval_check CHECK (
                    (status = 'draft' AND approved_by IS NULL AND approved_at IS NULL)
                    OR (status IN ('approved', 'superseded') AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by <> created_by)
                );

            ALTER TABLE monitoring_risk_snapshots
                ADD CONSTRAINT monitoring_snapshot_risk_check CHECK (
                    risk_score >= 0 AND risk_level IN ('low', 'medium', 'high', 'critical')
                );

            ALTER TABLE monitoring_findings
                ADD CONSTRAINT monitoring_finding_category_check CHECK (
                    category IN ('data_quality', 'consent', 'safety', 'protocol', 'site_process', 'device', 'laboratory', 'security', 'other')
                ),
                ADD CONSTRAINT monitoring_finding_severity_check CHECK (severity IN ('low', 'medium', 'high', 'critical')),
                ADD CONSTRAINT monitoring_finding_status_check CHECK (status IN ('open', 'response_submitted', 'verified', 'closed'));

            ALTER TABLE monitoring_capa_actions
                ADD CONSTRAINT monitoring_capa_type_check CHECK (action_type IN ('correction', 'corrective', 'preventive')),
                ADD CONSTRAINT monitoring_capa_status_check CHECK (status IN ('planned', 'in_progress', 'completed', 'verified', 'rejected')),
                ADD CONSTRAINT monitoring_capa_evidence_check CHECK (
                    (status IN ('planned', 'in_progress')
                        AND completed_by IS NULL AND completed_at IS NULL AND completion_evidence_sha256 IS NULL
                        AND verified_by IS NULL AND verified_at IS NULL
                        AND effectiveness_confirmed IS NULL AND verification_reason IS NULL)
                    OR (status = 'completed'
                        AND completed_by IS NOT NULL AND completed_at IS NOT NULL AND completion_evidence_sha256 IS NOT NULL
                        AND verified_by IS NULL AND verified_at IS NULL
                        AND effectiveness_confirmed IS NULL AND verification_reason IS NULL)
                    OR (status = 'verified'
                        AND completed_by IS NOT NULL AND completed_at IS NOT NULL AND completion_evidence_sha256 IS NOT NULL
                        AND verified_by IS NOT NULL AND verified_at IS NOT NULL AND verified_by <> completed_by
                        AND effectiveness_confirmed IS TRUE AND verification_reason IS NOT NULL)
                    OR (status = 'rejected'
                        AND completed_by IS NOT NULL AND completed_at IS NOT NULL AND completion_evidence_sha256 IS NOT NULL
                        AND verified_by IS NOT NULL AND verified_at IS NOT NULL AND verified_by <> completed_by
                        AND effectiveness_confirmed IS FALSE AND verification_reason IS NOT NULL)
                );

            CREATE OR REPLACE FUNCTION clinic_monitoring_user_has_study_scope(
                candidate_user bigint,
                target_study bigint,
                target_site bigint
            ) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN users actor ON actor.id = candidate_user
                    WHERE study.id = target_study
                      AND actor.tenant_id = study.tenant_id
                      AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1
                              FROM study_memberships membership
                              WHERE membership.study_id = target_study
                                AND membership.user_id = candidate_user
                                AND membership.is_active = TRUE
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (
                                    (target_site IS NULL AND membership.study_site_id IS NULL)
                                    OR (target_site IS NOT NULL AND (
                                        membership.study_site_id IS NULL OR membership.study_site_id = target_site
                                    ))
                                )
                          )
                      )
                );
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION clinic_protect_monitoring_plan() RETURNS trigger AS $$
            DECLARE active_build bigint;
            DECLARE build_status text;
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'monitoring plans cannot be deleted'; END IF;
                IF ROW(NEW.study_id, NEW.study_build_release_id, NEW.version, NEW.strategy,
                       NEW.metric_definitions, NEW.plan_sha256, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM
                   ROW(OLD.study_id, OLD.study_build_release_id, OLD.version, OLD.strategy,
                       OLD.metric_definitions, OLD.plan_sha256, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'monitoring plan definition is immutable';
                END IF;
                IF NOT ((OLD.status = 'draft' AND NEW.status = 'approved')
                    OR (OLD.status = 'approved' AND NEW.status = 'superseded')) THEN
                    RAISE EXCEPTION 'invalid monitoring plan lifecycle transition';
                END IF;
                IF OLD.status = 'draft' AND NEW.status = 'approved' THEN
                    SELECT study.active_study_build_release_id, build.status
                    INTO active_build, build_status
                    FROM studies study
                    JOIN study_build_releases build
                      ON build.id = NEW.study_build_release_id AND build.study_id = NEW.study_id
                    WHERE study.id = NEW.study_id;
                    IF NOT FOUND OR active_build IS DISTINCT FROM NEW.study_build_release_id
                        OR build_status <> 'approved' THEN
                        RAISE EXCEPTION 'monitoring plan approval requires the active approved study build';
                    END IF;
                    IF NEW.plan_sha256 !~ '^[0-9a-f]{64}$' THEN
                        RAISE EXCEPTION 'monitoring plan requires a lowercase SHA-256 digest';
                    END IF;
                    IF NOT clinic_monitoring_user_has_study_scope(NEW.approved_by, NEW.study_id, NULL) THEN
                        RAISE EXCEPTION 'monitoring plan approver is outside the active study scope';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_validate_monitoring_plan_insert() RETURNS trigger AS $$
            DECLARE active_build bigint;
            DECLARE build_status text;
            BEGIN
                IF NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL THEN
                    RAISE EXCEPTION 'monitoring plan must be inserted as an unapproved draft';
                END IF;
                IF NEW.plan_sha256 !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'monitoring plan requires a lowercase SHA-256 digest';
                END IF;
                SELECT active_study_build_release_id INTO active_build FROM studies WHERE id = NEW.study_id;
                SELECT status INTO build_status FROM study_build_releases
                    WHERE id = NEW.study_build_release_id AND study_id = NEW.study_id;
                IF active_build IS DISTINCT FROM NEW.study_build_release_id OR build_status <> 'approved' THEN
                    RAISE EXCEPTION 'monitoring plan requires the active approved study build';
                END IF;
                IF NOT clinic_monitoring_user_has_study_scope(NEW.created_by, NEW.study_id, NULL) THEN
                    RAISE EXCEPTION 'monitoring plan creator is outside the active study scope';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_validate_monitoring_finding_insert() RETURNS trigger AS $$
            DECLARE plan_status text;
            DECLARE plan_build bigint;
            DECLARE active_build bigint;
            DECLARE snapshot_plan bigint;
            DECLARE snapshot_site bigint;
            BEGIN
                IF NEW.status <> 'open' OR NEW.lifecycle_version <> 1
                    OR NEW.responded_by IS NOT NULL OR NEW.responded_at IS NOT NULL
                    OR NEW.verified_by IS NOT NULL OR NEW.verified_at IS NOT NULL
                    OR NEW.closed_by IS NOT NULL OR NEW.closed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'monitoring finding must be inserted in the initial open lifecycle state';
                END IF;
                IF NEW.last_event_hash !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'monitoring finding requires a lowercase SHA-256 event hash';
                END IF;

                SELECT plan.status, plan.study_build_release_id, study.active_study_build_release_id
                INTO plan_status, plan_build, active_build
                FROM monitoring_plan_releases plan
                JOIN studies study ON study.id = plan.study_id
                WHERE plan.id = NEW.monitoring_plan_release_id AND plan.study_id = NEW.study_id;
                IF NOT FOUND OR plan_status <> 'approved' OR plan_build IS DISTINCT FROM active_build THEN
                    RAISE EXCEPTION 'monitoring finding requires the approved plan for the active study build';
                END IF;
                IF NOT clinic_monitoring_user_has_study_scope(NEW.opened_by, NEW.study_id, NEW.study_site_id)
                    OR (NEW.owner_id IS NOT NULL
                        AND NOT clinic_monitoring_user_has_study_scope(NEW.owner_id, NEW.study_id, NEW.study_site_id)) THEN
                    RAISE EXCEPTION 'monitoring finding actor or owner is outside the active study scope';
                END IF;

                IF NEW.risk_snapshot_id IS NOT NULL THEN
                    SELECT monitoring_plan_release_id, study_site_id INTO snapshot_plan, snapshot_site
                    FROM monitoring_risk_snapshots
                    WHERE id = NEW.risk_snapshot_id AND study_id = NEW.study_id;
                    IF NOT FOUND OR snapshot_plan IS DISTINCT FROM NEW.monitoring_plan_release_id
                        OR snapshot_site IS DISTINCT FROM NEW.study_site_id THEN
                        RAISE EXCEPTION 'monitoring finding snapshot must match the active plan and site scope';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_require_monitoring_current_event() RETURNS trigger AS $$
            DECLARE current_status text;
            DECLARE current_version integer;
            DECLARE current_hash text;
            DECLARE event_count integer;
            DECLARE current_event record;
            BEGIN
                SELECT status, lifecycle_version, last_event_hash
                INTO current_status, current_version, current_hash
                FROM monitoring_findings
                WHERE id = NEW.id;

                SELECT COUNT(*) INTO event_count
                FROM monitoring_finding_events
                WHERE monitoring_finding_id = NEW.id;
                SELECT sequence, status_after, lifecycle_version, event_hash
                INTO current_event
                FROM monitoring_finding_events
                WHERE monitoring_finding_id = NEW.id AND sequence = current_version;

                IF current_version IS NULL OR event_count <> current_version OR NOT FOUND
                    OR current_event.sequence <> current_version
                    OR current_event.lifecycle_version <> current_version
                    OR current_event.status_after IS DISTINCT FROM current_status
                    OR current_event.event_hash IS DISTINCT FROM current_hash THEN
                    RAISE EXCEPTION 'monitoring finding lifecycle requires a complete matching event chain';
                END IF;
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_require_monitoring_first_event() RETURNS trigger AS $$
            DECLARE first_event record;
            BEGIN
                SELECT action, status_before, status_after, lifecycle_version, actor_id,
                       occurred_at, previous_hash, event_hash
                INTO first_event
                FROM monitoring_finding_events
                WHERE monitoring_finding_id = NEW.id AND sequence = 1;

                IF NOT FOUND OR first_event.action <> 'opened'
                    OR first_event.status_before IS NOT NULL OR first_event.status_after <> 'open'
                    OR first_event.lifecycle_version <> 1 OR first_event.actor_id <> NEW.opened_by
                    OR first_event.occurred_at IS DISTINCT FROM NEW.opened_at
                    OR first_event.previous_hash IS NOT NULL
                    OR first_event.event_hash IS DISTINCT FROM NEW.last_event_hash THEN
                    RAISE EXCEPTION 'monitoring finding requires a matching immutable first event';
                END IF;
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_validate_monitoring_snapshot_insert() RETURNS trigger AS $$
            DECLARE plan_status text;
            DECLARE plan_build bigint;
            DECLARE active_build bigint;
            DECLARE site_uuid uuid;
            BEGIN
                SELECT status, study_build_release_id INTO plan_status, plan_build
                    FROM monitoring_plan_releases
                    WHERE id = NEW.monitoring_plan_release_id AND study_id = NEW.study_id;
                SELECT active_study_build_release_id INTO active_build FROM studies WHERE id = NEW.study_id;
                IF plan_status <> 'approved' OR plan_build IS DISTINCT FROM NEW.study_build_release_id
                    OR active_build IS DISTINCT FROM NEW.study_build_release_id THEN
                    RAISE EXCEPTION 'monitoring snapshot requires an approved plan for the active build';
                END IF;
                IF NEW.study_site_id IS NULL THEN
                    IF NEW.scope_key <> 'study' THEN RAISE EXCEPTION 'invalid study monitoring scope key'; END IF;
                ELSE
                    SELECT uuid INTO site_uuid FROM study_sites
                        WHERE id = NEW.study_site_id AND study_id = NEW.study_id;
                    IF NOT FOUND OR NEW.scope_key <> 'site:' || site_uuid::text THEN
                        RAISE EXCEPTION 'invalid site monitoring scope key';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_monitoring_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'monitoring evidence is append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_protect_monitoring_finding() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'monitoring findings cannot be deleted'; END IF;
                IF ROW(NEW.study_id, NEW.study_site_id, NEW.monitoring_plan_release_id, NEW.risk_snapshot_id,
                       NEW.finding_number, NEW.category, NEW.severity, NEW.title, NEW.description,
                       NEW.owner_id, NEW.due_at, NEW.opened_by, NEW.opened_at, NEW.created_at)
                   IS DISTINCT FROM
                   ROW(OLD.study_id, OLD.study_site_id, OLD.monitoring_plan_release_id, OLD.risk_snapshot_id,
                       OLD.finding_number, OLD.category, OLD.severity, OLD.title, OLD.description,
                       OLD.owner_id, OLD.due_at, OLD.opened_by, OLD.opened_at, OLD.created_at) THEN
                    RAISE EXCEPTION 'monitoring finding source evidence is immutable';
                END IF;
                IF NEW.lifecycle_version <> OLD.lifecycle_version + 1 THEN
                    RAISE EXCEPTION 'monitoring finding lifecycle version must increase by one';
                END IF;
                IF NEW.last_event_hash !~ '^[0-9a-f]{64}$'
                    OR NEW.last_event_hash = OLD.last_event_hash THEN
                    RAISE EXCEPTION 'monitoring finding lifecycle requires a new lowercase SHA-256 event hash';
                END IF;
                IF NOT (
                    (OLD.status = 'open' AND NEW.status = 'response_submitted'
                        AND NEW.responded_by IS NOT NULL AND NEW.responded_at IS NOT NULL
                        AND NEW.verified_by IS NULL AND NEW.verified_at IS NULL
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'response_submitted' AND NEW.status = 'verified'
                        AND NEW.responded_by IS NOT DISTINCT FROM OLD.responded_by
                        AND NEW.responded_at IS NOT DISTINCT FROM OLD.responded_at
                        AND NEW.verified_by IS NOT NULL AND NEW.verified_at IS NOT NULL
                        AND NEW.verified_by <> NEW.responded_by
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'response_submitted' AND NEW.status = 'open'
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'verified' AND NEW.status = 'closed'
                        AND NEW.responded_by IS NOT DISTINCT FROM OLD.responded_by
                        AND NEW.responded_at IS NOT DISTINCT FROM OLD.responded_at
                        AND NEW.verified_by IS NOT DISTINCT FROM OLD.verified_by
                        AND NEW.verified_at IS NOT DISTINCT FROM OLD.verified_at
                        AND NEW.closed_by IS NOT NULL AND NEW.closed_at IS NOT NULL)
                ) THEN RAISE EXCEPTION 'invalid monitoring finding lifecycle transition'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_validate_monitoring_event_insert() RETURNS trigger AS $$
            DECLARE expected_sequence integer;
            DECLARE expected_previous text;
            DECLARE expected_before text;
            DECLARE current_hash text;
            DECLARE current_status text;
            DECLARE current_version integer;
            BEGIN
                SELECT COALESCE(MAX(sequence), 0) + 1,
                       (SELECT event_hash FROM monitoring_finding_events
                        WHERE monitoring_finding_id = NEW.monitoring_finding_id
                        ORDER BY sequence DESC LIMIT 1),
                       (SELECT status_after FROM monitoring_finding_events
                        WHERE monitoring_finding_id = NEW.monitoring_finding_id
                        ORDER BY sequence DESC LIMIT 1)
                INTO expected_sequence, expected_previous, expected_before
                FROM monitoring_finding_events
                WHERE monitoring_finding_id = NEW.monitoring_finding_id;
                SELECT last_event_hash, status, lifecycle_version
                INTO current_hash, current_status, current_version FROM monitoring_findings
                    WHERE id = NEW.monitoring_finding_id;
                IF NEW.sequence <> expected_sequence
                    OR NEW.lifecycle_version <> NEW.sequence
                    OR NEW.previous_hash IS DISTINCT FROM expected_previous
                    OR NEW.status_before IS DISTINCT FROM expected_before
                    OR NEW.status_after IS DISTINCT FROM current_status
                    OR NEW.lifecycle_version IS DISTINCT FROM current_version
                    OR NEW.event_hash IS DISTINCT FROM current_hash
                    OR NEW.event_hash !~ '^[0-9a-f]{64}$'
                    OR (NEW.previous_hash IS NOT NULL AND NEW.previous_hash !~ '^[0-9a-f]{64}$') THEN
                    RAISE EXCEPTION 'invalid monitoring finding event chain';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_validate_monitoring_capa_insert() RETURNS trigger AS $$
            DECLARE finding_status text;
            DECLARE finding_study bigint;
            DECLARE finding_site bigint;
            BEGIN
                IF NEW.status <> 'planned' OR NEW.lifecycle_version <> 1
                    OR NEW.completed_by IS NOT NULL OR NEW.completed_at IS NOT NULL
                    OR NEW.completion_evidence_sha256 IS NOT NULL
                    OR NEW.verified_by IS NOT NULL OR NEW.verified_at IS NOT NULL
                    OR NEW.effectiveness_confirmed IS NOT NULL OR NEW.verification_reason IS NOT NULL THEN
                    RAISE EXCEPTION 'monitoring CAPA must be inserted in the initial planned state';
                END IF;
                SELECT status, study_id, study_site_id INTO finding_status, finding_study, finding_site
                FROM monitoring_findings WHERE id = NEW.monitoring_finding_id;
                IF NOT FOUND OR finding_status = 'closed' THEN
                    RAISE EXCEPTION 'monitoring CAPA requires an open finding';
                END IF;
                IF NOT clinic_monitoring_user_has_study_scope(NEW.owner_id, finding_study, finding_site)
                    OR NOT clinic_monitoring_user_has_study_scope(NEW.created_by, finding_study, finding_site) THEN
                    RAISE EXCEPTION 'monitoring CAPA owner or creator is outside the finding scope';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION clinic_protect_monitoring_capa() RETURNS trigger AS $$
            DECLARE finding_status text;
            DECLARE finding_study bigint;
            DECLARE finding_site bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'monitoring CAPA cannot be deleted'; END IF;
                IF ROW(NEW.monitoring_finding_id, NEW.sequence, NEW.action_type, NEW.description,
                       NEW.owner_id, NEW.due_at, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM
                   ROW(OLD.monitoring_finding_id, OLD.sequence, OLD.action_type, OLD.description,
                       OLD.owner_id, OLD.due_at, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'monitoring CAPA definition is immutable';
                END IF;
                IF NEW.lifecycle_version <> OLD.lifecycle_version + 1 THEN
                    RAISE EXCEPTION 'monitoring CAPA lifecycle version must increase by one';
                END IF;
                IF NOT (
                    (OLD.status = 'planned' AND NEW.status IN ('in_progress', 'completed'))
                    OR (OLD.status = 'in_progress' AND NEW.status = 'completed')
                    OR (OLD.status = 'completed' AND NEW.status IN ('verified', 'rejected'))
                    OR (OLD.status = 'rejected' AND NEW.status = 'in_progress')
                ) THEN RAISE EXCEPTION 'invalid monitoring CAPA lifecycle transition'; END IF;
                IF OLD.status = 'completed' AND ROW(
                    NEW.completed_by, NEW.completed_at, NEW.completion_evidence_sha256
                ) IS DISTINCT FROM ROW(
                    OLD.completed_by, OLD.completed_at, OLD.completion_evidence_sha256
                ) THEN RAISE EXCEPTION 'completed CAPA evidence is immutable'; END IF;
                SELECT status, study_id, study_site_id INTO finding_status, finding_study, finding_site
                FROM monitoring_findings WHERE id = NEW.monitoring_finding_id;
                IF NOT FOUND OR finding_status = 'closed' THEN
                    RAISE EXCEPTION 'monitoring CAPA lifecycle requires an open finding';
                END IF;
                IF NEW.completed_by IS NOT NULL
                    AND NOT clinic_monitoring_user_has_study_scope(NEW.completed_by, finding_study, finding_site) THEN
                    RAISE EXCEPTION 'monitoring CAPA completer is outside the finding scope';
                END IF;
                IF NEW.verified_by IS NOT NULL
                    AND NOT clinic_monitoring_user_has_study_scope(NEW.verified_by, finding_study, finding_site) THEN
                    RAISE EXCEPTION 'monitoring CAPA verifier is outside the finding scope';
                END IF;
                IF NEW.completion_evidence_sha256 IS NOT NULL
                    AND NEW.completion_evidence_sha256 !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'monitoring CAPA evidence requires a lowercase SHA-256 digest';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER monitoring_plan_insert_validated BEFORE INSERT ON monitoring_plan_releases
                FOR EACH ROW EXECUTE FUNCTION clinic_validate_monitoring_plan_insert();
            CREATE TRIGGER monitoring_plan_lifecycle BEFORE UPDATE OR DELETE ON monitoring_plan_releases
                FOR EACH ROW EXECUTE FUNCTION clinic_protect_monitoring_plan();
            CREATE TRIGGER monitoring_snapshot_insert_validated BEFORE INSERT ON monitoring_risk_snapshots
                FOR EACH ROW EXECUTE FUNCTION clinic_validate_monitoring_snapshot_insert();
            CREATE TRIGGER monitoring_snapshots_append_only BEFORE UPDATE OR DELETE ON monitoring_risk_snapshots
                FOR EACH ROW EXECUTE FUNCTION clinic_monitoring_append_only();
            CREATE TRIGGER monitoring_finding_event_insert_validated BEFORE INSERT ON monitoring_finding_events
                FOR EACH ROW EXECUTE FUNCTION clinic_validate_monitoring_event_insert();
            CREATE TRIGGER monitoring_finding_events_append_only BEFORE UPDATE OR DELETE ON monitoring_finding_events
                FOR EACH ROW EXECUTE FUNCTION clinic_monitoring_append_only();
            CREATE TRIGGER monitoring_finding_insert_validated BEFORE INSERT ON monitoring_findings
                FOR EACH ROW EXECUTE FUNCTION clinic_validate_monitoring_finding_insert();
            CREATE CONSTRAINT TRIGGER monitoring_finding_first_event_required
                AFTER INSERT ON monitoring_findings DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION clinic_require_monitoring_first_event();
            CREATE CONSTRAINT TRIGGER monitoring_finding_event_chain_required
                AFTER UPDATE ON monitoring_findings DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION clinic_require_monitoring_current_event();
            CREATE TRIGGER monitoring_findings_lifecycle BEFORE UPDATE OR DELETE ON monitoring_findings
                FOR EACH ROW EXECUTE FUNCTION clinic_protect_monitoring_finding();
            CREATE TRIGGER monitoring_capa_insert_validated BEFORE INSERT ON monitoring_capa_actions
                FOR EACH ROW EXECUTE FUNCTION clinic_validate_monitoring_capa_insert();
            CREATE TRIGGER monitoring_capa_lifecycle BEFORE UPDATE OR DELETE ON monitoring_capa_actions
                FOR EACH ROW EXECUTE FUNCTION clinic_protect_monitoring_capa();
        SQL);
    }

    private function createSqliteControls(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER monitoring_plan_insert_validated
            BEFORE INSERT ON monitoring_plan_releases
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.status <> 'draft'
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    THEN RAISE(ABORT, 'monitoring plan must be inserted as an unapproved draft') END;
                SELECT CASE WHEN length(NEW.plan_sha256) <> 64
                    OR NEW.plan_sha256 <> lower(NEW.plan_sha256)
                    OR lower(NEW.plan_sha256) GLOB '*[^0-9a-f]*'
                    THEN RAISE(ABORT, 'monitoring plan requires a lowercase SHA-256 digest') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN study_build_releases build
                      ON build.id = NEW.study_build_release_id
                     AND build.study_id = NEW.study_id
                    WHERE study.id = NEW.study_id
                      AND study.active_study_build_release_id = NEW.study_build_release_id
                      AND build.status = 'approved'
                ) THEN RAISE(ABORT, 'monitoring plan requires the active approved study build') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN users actor ON actor.id = NEW.created_by
                    WHERE study.id = NEW.study_id
                      AND actor.tenant_id = study.tenant_id
                      AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = NEW.study_id
                                AND membership.user_id = NEW.created_by
                                AND membership.study_site_id IS NULL
                                AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring plan creator is outside the active study scope') END;
            END;

            CREATE TRIGGER monitoring_plan_lifecycle_update
            BEFORE UPDATE ON monitoring_plan_releases
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.study_id IS NOT OLD.study_id
                    OR NEW.study_build_release_id IS NOT OLD.study_build_release_id
                    OR NEW.version IS NOT OLD.version OR NEW.strategy IS NOT OLD.strategy
                    OR NEW.metric_definitions IS NOT OLD.metric_definitions
                    OR NEW.plan_sha256 IS NOT OLD.plan_sha256
                    OR NEW.created_by IS NOT OLD.created_by OR NEW.created_at IS NOT OLD.created_at
                    THEN RAISE(ABORT, 'monitoring plan definition is immutable') END;
                SELECT CASE WHEN NOT (
                    (OLD.status = 'draft' AND NEW.status = 'approved')
                    OR (OLD.status = 'approved' AND NEW.status = 'superseded')
                ) THEN RAISE(ABORT, 'invalid monitoring plan lifecycle transition') END;
                SELECT CASE WHEN OLD.status = 'draft' AND NEW.status = 'approved'
                    AND (NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = NEW.created_by)
                    THEN RAISE(ABORT, 'monitoring plan requires independent approval evidence') END;
                SELECT CASE WHEN OLD.status = 'draft' AND NEW.status = 'approved' AND NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN study_build_releases build
                      ON build.id = NEW.study_build_release_id AND build.study_id = NEW.study_id
                    WHERE study.id = NEW.study_id
                      AND study.active_study_build_release_id = NEW.study_build_release_id
                      AND build.status = 'approved'
                ) THEN RAISE(ABORT, 'monitoring plan approval requires the active approved study build') END;
                SELECT CASE WHEN OLD.status = 'draft' AND NEW.status = 'approved' AND NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN users actor ON actor.id = NEW.approved_by
                    WHERE study.id = NEW.study_id
                      AND actor.tenant_id = study.tenant_id
                      AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = NEW.study_id
                                AND membership.user_id = NEW.approved_by
                                AND membership.study_site_id IS NULL
                                AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring plan approver is outside the active study scope') END;
            END;

            CREATE TRIGGER monitoring_plan_delete_blocked
            BEFORE DELETE ON monitoring_plan_releases
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'monitoring plans cannot be deleted');
            END;

            CREATE TRIGGER monitoring_finding_insert_validated
            BEFORE INSERT ON monitoring_findings
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.status <> 'open' OR NEW.lifecycle_version <> 1
                    OR NEW.responded_by IS NOT NULL OR NEW.responded_at IS NOT NULL
                    OR NEW.verified_by IS NOT NULL OR NEW.verified_at IS NOT NULL
                    OR NEW.closed_by IS NOT NULL OR NEW.closed_at IS NOT NULL
                    THEN RAISE(ABORT, 'monitoring finding must be inserted in the initial open lifecycle state') END;
                SELECT CASE WHEN length(NEW.last_event_hash) <> 64
                    OR NEW.last_event_hash <> lower(NEW.last_event_hash)
                    OR lower(NEW.last_event_hash) GLOB '*[^0-9a-f]*'
                    THEN RAISE(ABORT, 'monitoring finding requires a lowercase SHA-256 event hash') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM monitoring_plan_releases plan
                    JOIN studies study ON study.id = plan.study_id
                    WHERE plan.id = NEW.monitoring_plan_release_id
                      AND plan.study_id = NEW.study_id
                      AND plan.status = 'approved'
                      AND plan.study_build_release_id = study.active_study_build_release_id
                ) THEN RAISE(ABORT, 'monitoring finding requires the approved plan for the active study build') END;
                SELECT CASE WHEN NEW.risk_snapshot_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1
                    FROM monitoring_risk_snapshots snapshot
                    WHERE snapshot.id = NEW.risk_snapshot_id
                      AND snapshot.study_id = NEW.study_id
                      AND snapshot.monitoring_plan_release_id = NEW.monitoring_plan_release_id
                      AND (
                          snapshot.study_site_id = NEW.study_site_id
                          OR (snapshot.study_site_id IS NULL AND NEW.study_site_id IS NULL)
                      )
                ) THEN RAISE(ABORT, 'monitoring finding snapshot must match the active plan and site scope') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN users actor ON actor.id = NEW.opened_by
                    WHERE study.id = NEW.study_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = NEW.study_id
                                AND membership.user_id = NEW.opened_by
                                AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = NEW.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring finding actor is outside the active study scope') END;
                SELECT CASE WHEN NEW.owner_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1
                    FROM studies study
                    JOIN users actor ON actor.id = NEW.owner_id
                    WHERE study.id = NEW.study_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = NEW.study_id
                                AND membership.user_id = NEW.owner_id
                                AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = NEW.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring finding owner is outside the active study scope') END;
            END;

            CREATE TRIGGER monitoring_finding_event_insert_validated
            BEFORE INSERT ON monitoring_finding_events
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.sequence <> COALESCE((
                    SELECT MAX(sequence) + 1 FROM monitoring_finding_events
                    WHERE monitoring_finding_id = NEW.monitoring_finding_id
                ), 1) THEN RAISE(ABORT, 'invalid monitoring finding event sequence') END;
                SELECT CASE WHEN NEW.previous_hash IS NOT (
                    SELECT event_hash FROM monitoring_finding_events
                    WHERE monitoring_finding_id = NEW.monitoring_finding_id
                    ORDER BY sequence DESC LIMIT 1
                ) THEN RAISE(ABORT, 'invalid monitoring finding previous event hash') END;
                SELECT CASE WHEN length(NEW.event_hash) <> 64
                    OR NEW.event_hash <> lower(NEW.event_hash)
                    OR lower(NEW.event_hash) GLOB '*[^0-9a-f]*'
                    OR (NEW.previous_hash IS NOT NULL AND (
                        length(NEW.previous_hash) <> 64
                        OR NEW.previous_hash <> lower(NEW.previous_hash)
                        OR lower(NEW.previous_hash) GLOB '*[^0-9a-f]*'
                    )) THEN RAISE(ABORT, 'invalid monitoring finding event digest') END;
                SELECT CASE WHEN NEW.sequence = 1 AND NOT EXISTS (
                    SELECT 1 FROM monitoring_findings finding
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND finding.status = 'open' AND finding.lifecycle_version = 1
                      AND finding.opened_by = NEW.actor_id
                      AND finding.opened_at = NEW.occurred_at
                      AND finding.last_event_hash = NEW.event_hash
                      AND NEW.action = 'opened' AND NEW.status_before IS NULL
                      AND NEW.status_after = 'open' AND NEW.lifecycle_version = 1
                      AND NEW.previous_hash IS NULL
                ) THEN RAISE(ABORT, 'monitoring finding requires a matching first event') END;
                SELECT CASE WHEN NEW.sequence > 1 AND NOT EXISTS (
                    SELECT 1 FROM monitoring_findings finding
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND finding.lifecycle_version = NEW.sequence - 1
                      AND finding.status = NEW.status_before
                      AND finding.last_event_hash = NEW.previous_hash
                      AND NEW.lifecycle_version = NEW.sequence
                ) THEN RAISE(ABORT, 'monitoring finding event does not extend the current lifecycle') END;
            END;

            CREATE TRIGGER monitoring_finding_lifecycle_update
            BEFORE UPDATE ON monitoring_findings
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.study_id IS NOT OLD.study_id
                    OR NEW.study_site_id IS NOT OLD.study_site_id
                    OR NEW.monitoring_plan_release_id IS NOT OLD.monitoring_plan_release_id
                    OR NEW.risk_snapshot_id IS NOT OLD.risk_snapshot_id
                    OR NEW.finding_number IS NOT OLD.finding_number
                    OR NEW.category IS NOT OLD.category OR NEW.severity IS NOT OLD.severity
                    OR NEW.title IS NOT OLD.title OR NEW.description IS NOT OLD.description
                    OR NEW.owner_id IS NOT OLD.owner_id OR NEW.due_at IS NOT OLD.due_at
                    OR NEW.opened_by IS NOT OLD.opened_by OR NEW.opened_at IS NOT OLD.opened_at
                    OR NEW.created_at IS NOT OLD.created_at
                    THEN RAISE(ABORT, 'monitoring finding source evidence is immutable') END;
                SELECT CASE WHEN NEW.lifecycle_version <> OLD.lifecycle_version + 1
                    THEN RAISE(ABORT, 'monitoring finding lifecycle version must increase by one') END;
                SELECT CASE WHEN length(NEW.last_event_hash) <> 64
                    OR NEW.last_event_hash <> lower(NEW.last_event_hash)
                    OR lower(NEW.last_event_hash) GLOB '*[^0-9a-f]*'
                    OR NEW.last_event_hash = OLD.last_event_hash
                    THEN RAISE(ABORT, 'monitoring finding lifecycle requires a new event hash') END;
                SELECT CASE WHEN NOT (
                    (OLD.status = 'open' AND NEW.status = 'response_submitted'
                        AND NEW.responded_by IS NOT NULL AND NEW.responded_at IS NOT NULL
                        AND NEW.verified_by IS NULL AND NEW.verified_at IS NULL
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'response_submitted' AND NEW.status = 'verified'
                        AND NEW.responded_by IS OLD.responded_by AND NEW.responded_at IS OLD.responded_at
                        AND NEW.verified_by IS NOT NULL AND NEW.verified_at IS NOT NULL
                        AND NEW.verified_by <> NEW.responded_by
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'response_submitted' AND NEW.status = 'open'
                        AND NEW.closed_by IS NULL AND NEW.closed_at IS NULL)
                    OR (OLD.status = 'verified' AND NEW.status = 'closed'
                        AND NEW.responded_by IS OLD.responded_by AND NEW.responded_at IS OLD.responded_at
                        AND NEW.verified_by IS OLD.verified_by AND NEW.verified_at IS OLD.verified_at
                        AND NEW.closed_by IS NOT NULL AND NEW.closed_at IS NOT NULL)
                ) THEN RAISE(ABORT, 'invalid monitoring finding lifecycle transition') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM monitoring_finding_events event
                    WHERE event.monitoring_finding_id = NEW.id
                      AND event.sequence = NEW.lifecycle_version
                      AND event.lifecycle_version = NEW.lifecycle_version
                      AND event.status_before = OLD.status AND event.status_after = NEW.status
                      AND event.previous_hash = OLD.last_event_hash
                      AND event.event_hash = NEW.last_event_hash
                      AND (
                          (OLD.status = 'open' AND NEW.status = 'response_submitted'
                              AND event.action = 'response_submitted' AND event.actor_id = NEW.responded_by)
                          OR (OLD.status = 'response_submitted' AND NEW.status = 'verified'
                              AND event.action = 'verified' AND event.actor_id = NEW.verified_by)
                          OR (OLD.status = 'response_submitted' AND NEW.status = 'open'
                              AND event.action = 'reopened')
                          OR (OLD.status = 'verified' AND NEW.status = 'closed'
                              AND event.action = 'closed' AND event.actor_id = NEW.closed_by)
                      )
                ) THEN RAISE(ABORT, 'monitoring finding lifecycle requires a matching event') END;
            END;

            CREATE TRIGGER monitoring_finding_delete_blocked
            BEFORE DELETE ON monitoring_findings
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'monitoring findings cannot be deleted');
            END;

            CREATE TRIGGER monitoring_finding_events_update_blocked
            BEFORE UPDATE ON monitoring_finding_events
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'monitoring evidence is append-only');
            END;

            CREATE TRIGGER monitoring_finding_events_delete_blocked
            BEFORE DELETE ON monitoring_finding_events
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'monitoring evidence is append-only');
            END;

            CREATE TRIGGER monitoring_capa_insert_validated
            BEFORE INSERT ON monitoring_capa_actions
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.status <> 'planned' OR NEW.lifecycle_version <> 1
                    OR NEW.completed_by IS NOT NULL OR NEW.completed_at IS NOT NULL
                    OR NEW.completion_evidence_sha256 IS NOT NULL
                    OR NEW.verified_by IS NOT NULL OR NEW.verified_at IS NOT NULL
                    OR NEW.effectiveness_confirmed IS NOT NULL OR NEW.verification_reason IS NOT NULL
                    THEN RAISE(ABORT, 'monitoring CAPA must be inserted in the initial planned state') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM monitoring_findings finding
                    WHERE finding.id = NEW.monitoring_finding_id AND finding.status <> 'closed'
                ) THEN RAISE(ABORT, 'monitoring CAPA requires an open finding') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM monitoring_findings finding
                    JOIN studies study ON study.id = finding.study_id
                    JOIN users actor ON actor.id = NEW.owner_id
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = finding.study_id
                                AND membership.user_id = NEW.owner_id AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = finding.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring CAPA owner is outside the finding scope') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1
                    FROM monitoring_findings finding
                    JOIN studies study ON study.id = finding.study_id
                    JOIN users actor ON actor.id = NEW.created_by
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = finding.study_id
                                AND membership.user_id = NEW.created_by AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = finding.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring CAPA creator is outside the finding scope') END;
            END;

            CREATE TRIGGER monitoring_capa_lifecycle_update
            BEFORE UPDATE ON monitoring_capa_actions
            FOR EACH ROW
            BEGIN
                SELECT CASE WHEN NEW.monitoring_finding_id IS NOT OLD.monitoring_finding_id
                    OR NEW.sequence IS NOT OLD.sequence OR NEW.action_type IS NOT OLD.action_type
                    OR NEW.description IS NOT OLD.description OR NEW.owner_id IS NOT OLD.owner_id
                    OR NEW.due_at IS NOT OLD.due_at OR NEW.created_by IS NOT OLD.created_by
                    OR NEW.created_at IS NOT OLD.created_at
                    THEN RAISE(ABORT, 'monitoring CAPA definition is immutable') END;
                SELECT CASE WHEN NEW.lifecycle_version <> OLD.lifecycle_version + 1
                    THEN RAISE(ABORT, 'monitoring CAPA lifecycle version must increase by one') END;
                SELECT CASE WHEN NOT (
                    (OLD.status = 'planned' AND NEW.status IN ('in_progress', 'completed'))
                    OR (OLD.status = 'in_progress' AND NEW.status = 'completed')
                    OR (OLD.status = 'completed' AND NEW.status IN ('verified', 'rejected'))
                    OR (OLD.status = 'rejected' AND NEW.status = 'in_progress')
                ) THEN RAISE(ABORT, 'invalid monitoring CAPA lifecycle transition') END;
                SELECT CASE WHEN NOT (
                    (NEW.status IN ('planned', 'in_progress')
                        AND NEW.completed_by IS NULL AND NEW.completed_at IS NULL
                        AND NEW.completion_evidence_sha256 IS NULL
                        AND NEW.verified_by IS NULL AND NEW.verified_at IS NULL
                        AND NEW.effectiveness_confirmed IS NULL AND NEW.verification_reason IS NULL)
                    OR (NEW.status = 'completed'
                        AND NEW.completed_by IS NOT NULL AND NEW.completed_at IS NOT NULL
                        AND NEW.completion_evidence_sha256 IS NOT NULL
                        AND NEW.verified_by IS NULL AND NEW.verified_at IS NULL
                        AND NEW.effectiveness_confirmed IS NULL AND NEW.verification_reason IS NULL)
                    OR (NEW.status = 'verified'
                        AND NEW.completed_by IS NOT NULL AND NEW.completed_at IS NOT NULL
                        AND NEW.completion_evidence_sha256 IS NOT NULL
                        AND NEW.verified_by IS NOT NULL AND NEW.verified_at IS NOT NULL
                        AND NEW.verified_by <> NEW.completed_by
                        AND NEW.effectiveness_confirmed = 1 AND NEW.verification_reason IS NOT NULL)
                    OR (NEW.status = 'rejected'
                        AND NEW.completed_by IS NOT NULL AND NEW.completed_at IS NOT NULL
                        AND NEW.completion_evidence_sha256 IS NOT NULL
                        AND NEW.verified_by IS NOT NULL AND NEW.verified_at IS NOT NULL
                        AND NEW.verified_by <> NEW.completed_by
                        AND NEW.effectiveness_confirmed = 0 AND NEW.verification_reason IS NOT NULL)
                ) THEN RAISE(ABORT, 'monitoring CAPA lifecycle evidence is inconsistent') END;
                SELECT CASE WHEN NEW.completion_evidence_sha256 IS NOT NULL AND (
                    length(NEW.completion_evidence_sha256) <> 64
                    OR NEW.completion_evidence_sha256 <> lower(NEW.completion_evidence_sha256)
                    OR lower(NEW.completion_evidence_sha256) GLOB '*[^0-9a-f]*'
                ) THEN RAISE(ABORT, 'monitoring CAPA evidence requires a lowercase SHA-256 digest') END;
                SELECT CASE WHEN OLD.status = 'completed' AND (
                    NEW.completed_by IS NOT OLD.completed_by OR NEW.completed_at IS NOT OLD.completed_at
                    OR NEW.completion_evidence_sha256 IS NOT OLD.completion_evidence_sha256
                ) THEN RAISE(ABORT, 'completed CAPA evidence is immutable') END;
                SELECT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM monitoring_findings finding
                    WHERE finding.id = NEW.monitoring_finding_id AND finding.status <> 'closed'
                ) THEN RAISE(ABORT, 'monitoring CAPA lifecycle requires an open finding') END;
                SELECT CASE WHEN NEW.completed_by IS NOT NULL AND NOT EXISTS (
                    SELECT 1
                    FROM monitoring_findings finding
                    JOIN studies study ON study.id = finding.study_id
                    JOIN users actor ON actor.id = NEW.completed_by
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = finding.study_id
                                AND membership.user_id = NEW.completed_by AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = finding.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring CAPA completer is outside the finding scope') END;
                SELECT CASE WHEN NEW.verified_by IS NOT NULL AND NOT EXISTS (
                    SELECT 1
                    FROM monitoring_findings finding
                    JOIN studies study ON study.id = finding.study_id
                    JOIN users actor ON actor.id = NEW.verified_by
                    WHERE finding.id = NEW.monitoring_finding_id
                      AND actor.tenant_id = study.tenant_id AND actor.status = 'active'
                      AND (
                          actor.tenant_role IN ('platform_admin', 'tenant_admin')
                          OR EXISTS (
                              SELECT 1 FROM study_memberships membership
                              WHERE membership.study_id = finding.study_id
                                AND membership.user_id = NEW.verified_by AND membership.is_active = 1
                                AND membership.training_confirmed_at IS NOT NULL
                                AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
                                AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = finding.study_site_id)
                          )
                      )
                ) THEN RAISE(ABORT, 'monitoring CAPA verifier is outside the finding scope') END;
            END;

            CREATE TRIGGER monitoring_capa_delete_blocked
            BEFORE DELETE ON monitoring_capa_actions
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'monitoring CAPA cannot be deleted');
            END;
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS clinic_require_monitoring_current_event() CASCADE;
                DROP FUNCTION IF EXISTS clinic_require_monitoring_first_event() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_monitoring_finding_insert() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_monitoring_capa_insert() CASCADE;
                DROP FUNCTION IF EXISTS clinic_protect_monitoring_capa() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_monitoring_event_insert() CASCADE;
                DROP FUNCTION IF EXISTS clinic_protect_monitoring_finding() CASCADE;
                DROP FUNCTION IF EXISTS clinic_monitoring_append_only() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_monitoring_snapshot_insert() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_monitoring_plan_insert() CASCADE;
                DROP FUNCTION IF EXISTS clinic_protect_monitoring_plan() CASCADE;
                DROP FUNCTION IF EXISTS clinic_monitoring_user_has_study_scope(bigint, bigint, bigint) CASCADE;
            SQL);
        }

        Schema::dropIfExists('monitoring_capa_actions');
        Schema::dropIfExists('monitoring_finding_events');
        Schema::dropIfExists('monitoring_findings');
        Schema::dropIfExists('monitoring_risk_snapshots');
        Schema::dropIfExists('monitoring_plan_releases');
    }
};
