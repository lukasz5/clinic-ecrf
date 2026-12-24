<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Composite parent keys let the database prove that every Profile A
        // reference remains inside the same study. The individual primary keys
        // are not enough when clients write directly or a service regresses.
        Schema::table('consent_documents', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'consent_documents_id_study_unique');
        });
        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'crf_instances_id_study_unique');
        });
        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->unique(['id', 'study_id'], 'study_memberships_id_study_unique');
        });

        Schema::create('protocol_amendments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->unsignedInteger('from_version');
            $table->unsignedInteger('to_version');
            $table->string('title');
            $table->text('summary');
            $table->text('base_snapshot');
            $table->text('proposed_snapshot');
            $table->text('diff');
            $table->text('impact_analysis');
            $table->string('risk_level', 20);
            $table->boolean('requires_reconsent')->default(false);
            $table->unsignedSmallInteger('reconsent_due_days')->default(30);
            $table->foreignId('consent_document_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('test_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('tested_at')->nullable();
            $table->foreignId('uat_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uat_approved_at')->nullable();
            $table->foreignId('production_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('production_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'study_id'], 'protocol_amendments_id_study_unique');
            $table->unique(['study_id', 'sequence']);
            $table->unique(['study_id', 'to_version']);
            $table->index(['study_id', 'status']);
            $table->foreign(['consent_document_id', 'study_id'], 'amendment_consent_document_study_fk')
                ->references(['id', 'study_id'])->on('consent_documents')->restrictOnDelete();
        });

        Schema::table('subject_consents', function (Blueprint $table): void {
            $table->foreignId('consent_document_id')->nullable()->after('subject_id')
                ->constrained()->restrictOnDelete();
            $table->unique(
                ['id', 'subject_id', 'consent_document_id'],
                'subject_consents_id_subject_document_unique',
            );
        });

        Schema::create('reconsent_tasks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('protocol_amendment_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('consent_document_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('due_at');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_consent_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['protocol_amendment_id', 'subject_id']);
            $table->index(['subject_id', 'status', 'due_at']);
            $table->foreign(['protocol_amendment_id', 'study_id'], 'reconsent_amendment_study_fk')
                ->references(['id', 'study_id'])->on('protocol_amendments')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'reconsent_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['consent_document_id', 'study_id'], 'reconsent_document_study_fk')
                ->references(['id', 'study_id'])->on('consent_documents')->restrictOnDelete();
            $table->foreign(
                ['subject_consent_id', 'subject_id', 'consent_document_id'],
                'reconsent_decision_subject_document_fk',
            )->references(['id', 'subject_id', 'consent_document_id'])
                ->on('subject_consents')->restrictOnDelete();
        });

        Schema::create('protocol_deviations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('deviation_number', 50);
            $table->string('category', 80);
            $table->string('title');
            $table->text('description');
            $table->string('priority', 20)->default('medium');
            $table->string('status', 30)->default('open');
            $table->timestamp('detected_at');
            $table->timestamp('due_at')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('corrective_action')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'deviation_number']);
            $table->index(['study_id', 'status', 'priority']);
            $table->index(['assigned_to', 'status', 'due_at']);
            $table->foreign(['study_site_id', 'study_id'], 'deviation_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'deviation_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        Schema::create('soft_freezes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('scope_type', 20);
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('crf_form_instance_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->text('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('frozen_at');
            $table->text('release_reason')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status', 'scope_type']);
            $table->index(['subject_id', 'status']);
            $table->index(['crf_form_instance_id', 'status']);
            $table->foreign(['subject_id', 'study_id'], 'soft_freeze_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
            $table->foreign(['crf_form_instance_id', 'study_id'], 'soft_freeze_form_study_fk')
                ->references(['id', 'study_id'])->on('crf_form_instances')->restrictOnDelete();
        });

        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->timestamp('last_access_reviewed_at')->nullable()->after('training_expires_at');
            $table->timestamp('access_review_due_at')->nullable()->after('last_access_reviewed_at');
        });

        DB::table('study_memberships')->update([
            'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addYear(),
        ]);

        Schema::create('access_review_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->date('period_start');
            $table->date('period_end');
            $table->timestamp('due_at');
            $table->timestamp('next_review_due_at');
            $table->string('status', 20)->default('open');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'study_id'], 'access_review_campaigns_id_study_unique');
            $table->index(['study_id', 'status', 'due_at']);
        });

        Schema::create('access_review_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('access_review_campaign_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_membership_id')->constrained()->restrictOnDelete();
            $table->string('snapshot_role', 50);
            $table->foreignId('snapshot_study_site_id')->nullable()->constrained('study_sites')->restrictOnDelete();
            $table->boolean('snapshot_active');
            $table->timestamp('snapshot_training_expires_at')->nullable();
            $table->string('decision', 20)->default('pending');
            $table->string('approved_role', 50)->nullable();
            $table->foreignId('approved_study_site_id')->nullable()->constrained('study_sites')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['access_review_campaign_id', 'study_membership_id'], 'access_review_campaign_membership_unique');
            $table->index(['access_review_campaign_id', 'decision']);
            $table->foreign(['access_review_campaign_id', 'study_id'], 'access_review_campaign_study_fk')
                ->references(['id', 'study_id'])->on('access_review_campaigns')->restrictOnDelete();
            $table->foreign(['study_membership_id', 'study_id'], 'access_review_membership_study_fk')
                ->references(['id', 'study_id'])->on('study_memberships')->restrictOnDelete();
            $table->foreign(['snapshot_study_site_id', 'study_id'], 'access_review_snapshot_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
            $table->foreign(['approved_study_site_id', 'study_id'], 'access_review_approved_site_study_fk')
                ->references(['id', 'study_id'])->on('study_sites')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE protocol_amendments
                    ADD CONSTRAINT protocol_amendment_versions_forward CHECK (to_version > from_version),
                    ADD CONSTRAINT protocol_amendment_status_valid CHECK (status IN ('draft', 'test', 'uat', 'production')),
                    ADD CONSTRAINT protocol_amendment_reconsent_document CHECK (requires_reconsent = FALSE OR consent_document_id IS NOT NULL);

                ALTER TABLE reconsent_tasks
                    ADD CONSTRAINT reconsent_task_status_valid CHECK (status IN ('pending', 'overdue', 'completed', 'declined', 'cancelled', 'rejected')),
                    ADD CONSTRAINT reconsent_task_decision_complete CHECK (
                        (status IN ('pending', 'overdue') AND decided_at IS NULL AND subject_consent_id IS NULL) OR
                        (status IN ('completed', 'declined') AND decided_at IS NOT NULL AND subject_consent_id IS NOT NULL) OR
                        (status IN ('cancelled', 'rejected') AND decided_at IS NOT NULL)
                    );

                ALTER TABLE protocol_deviations
                    ADD CONSTRAINT protocol_deviation_priority_valid CHECK (priority IN ('low', 'medium', 'high', 'critical')),
                    ADD CONSTRAINT protocol_deviation_status_valid CHECK (status IN ('open', 'triaged', 'in_progress', 'awaiting_verification', 'resolved', 'closed'));

                ALTER TABLE soft_freezes
                    ADD CONSTRAINT soft_freeze_scope_valid CHECK (
                        (scope_type = 'study' AND subject_id IS NULL AND crf_form_instance_id IS NULL) OR
                        (scope_type = 'subject' AND subject_id IS NOT NULL AND crf_form_instance_id IS NULL) OR
                        (scope_type = 'form' AND subject_id IS NULL AND crf_form_instance_id IS NOT NULL)
                    ),
                    ADD CONSTRAINT soft_freeze_status_valid CHECK (status IN ('active', 'released')),
                    ADD CONSTRAINT soft_freeze_release_complete CHECK (
                        (status = 'active' AND release_reason IS NULL AND released_by IS NULL AND released_at IS NULL) OR
                        (status = 'released' AND release_reason IS NOT NULL AND released_by IS NOT NULL AND released_at IS NOT NULL)
                    );

                CREATE UNIQUE INDEX soft_freezes_one_active_scope
                    ON soft_freezes (
                        study_id,
                        scope_type,
                        COALESCE(subject_id, 0),
                        COALESCE(crf_form_instance_id, 0)
                    ) WHERE status = 'active';

                ALTER TABLE access_review_campaigns
                    ADD CONSTRAINT access_review_campaign_status_valid CHECK (status IN ('open', 'completed'));
                ALTER TABLE access_review_items
                    ADD CONSTRAINT access_review_item_decision_valid CHECK (decision IN ('pending', 'retain', 'modify', 'revoke'));

                CREATE OR REPLACE FUNCTION protect_production_protocol_amendment()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.status = 'production' THEN
                        RAISE EXCEPTION 'production protocol amendment is immutable';
                    END IF;
                    IF TG_OP = 'UPDATE' AND NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'draft' AND NEW.status = 'test') OR
                        (OLD.status = 'test' AND NEW.status = 'uat') OR
                        (OLD.status = 'uat' AND NEW.status = 'production')
                    ) THEN
                        RAISE EXCEPTION 'invalid protocol amendment lifecycle transition';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_terminal_reconsent_task()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.status IN ('completed', 'declined', 'cancelled', 'rejected') THEN
                        RAISE EXCEPTION 'terminal reconsent task is immutable';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'pending' AND NEW.status IN ('overdue', 'completed', 'declined', 'cancelled', 'rejected')) OR
                        (OLD.status = 'overdue' AND NEW.status IN ('completed', 'declined', 'cancelled', 'rejected'))
                    ) THEN
                        RAISE EXCEPTION 'invalid reconsent task lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_closed_protocol_deviation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.status = 'closed' THEN
                        RAISE EXCEPTION 'closed protocol deviation is immutable';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'open' AND NEW.status IN ('triaged', 'in_progress', 'closed')) OR
                        (OLD.status = 'triaged' AND NEW.status IN ('in_progress', 'closed')) OR
                        (OLD.status = 'in_progress' AND NEW.status IN ('awaiting_verification', 'resolved')) OR
                        (OLD.status = 'awaiting_verification' AND NEW.status IN ('in_progress', 'resolved')) OR
                        (OLD.status = 'resolved' AND NEW.status IN ('in_progress', 'closed'))
                    ) THEN
                        RAISE EXCEPTION 'invalid protocol deviation lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_access_review_decision()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.decision <> 'pending' THEN
                        RAISE EXCEPTION 'access review decision is immutable';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_released_soft_freeze()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.status = 'released' THEN
                        RAISE EXCEPTION 'released soft freeze is immutable';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER protocol_amendments_protect_production
                    BEFORE UPDATE OR DELETE ON protocol_amendments
                    FOR EACH ROW EXECUTE FUNCTION protect_production_protocol_amendment();
                CREATE TRIGGER reconsent_tasks_protect_terminal
                    BEFORE UPDATE OR DELETE ON reconsent_tasks
                    FOR EACH ROW EXECUTE FUNCTION protect_terminal_reconsent_task();
                CREATE TRIGGER protocol_deviations_protect_closed
                    BEFORE UPDATE OR DELETE ON protocol_deviations
                    FOR EACH ROW EXECUTE FUNCTION protect_closed_protocol_deviation();
                CREATE TRIGGER access_review_items_protect_decision
                    BEFORE UPDATE OR DELETE ON access_review_items
                    FOR EACH ROW EXECUTE FUNCTION protect_access_review_decision();
                CREATE TRIGGER soft_freezes_protect_release
                    BEFORE UPDATE OR DELETE ON soft_freezes
                    FOR EACH ROW EXECUTE FUNCTION protect_released_soft_freeze();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_production_protocol_amendment() CASCADE;
                DROP FUNCTION IF EXISTS protect_terminal_reconsent_task() CASCADE;
                DROP FUNCTION IF EXISTS protect_closed_protocol_deviation() CASCADE;
                DROP FUNCTION IF EXISTS protect_access_review_decision() CASCADE;
                DROP FUNCTION IF EXISTS protect_released_soft_freeze() CASCADE;
                SQL);
        }

        Schema::dropIfExists('access_review_items');
        Schema::dropIfExists('access_review_campaigns');
        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->dropColumn(['last_access_reviewed_at', 'access_review_due_at']);
        });
        Schema::dropIfExists('soft_freezes');
        Schema::dropIfExists('protocol_deviations');
        Schema::dropIfExists('reconsent_tasks');
        Schema::table('subject_consents', function (Blueprint $table): void {
            $table->dropUnique('subject_consents_id_subject_document_unique');
            $table->dropConstrainedForeignId('consent_document_id');
        });
        Schema::dropIfExists('protocol_amendments');
        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->dropUnique('study_memberships_id_study_unique');
        });
        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->dropUnique('crf_instances_id_study_unique');
        });
        Schema::table('consent_documents', function (Blueprint $table): void {
            $table->dropUnique('consent_documents_id_study_unique');
        });
    }
};
