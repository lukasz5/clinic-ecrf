<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_queries', function (Blueprint $table): void {
            $table->string('priority', 20)->default('normal')->after('status');
            $table->foreignId('assigned_to')->nullable()->after('priority')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('due_at')->nullable()->after('assigned_to');
            $table->unsignedSmallInteger('escalation_level')->default(0)->after('due_at');
            $table->foreignId('escalated_by')->nullable()->after('escalation_level')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('escalated_at')->nullable()->after('escalated_by');
            $table->foreignId('closed_by')->nullable()->after('resolved_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->after('closed_by');
            $table->unsignedInteger('reopened_count')->default(0)->after('closed_at');
            $table->foreignId('reopened_by')->nullable()->after('reopened_count')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('reopened_by');
            $table->unsignedInteger('lifecycle_version')->default(1)->after('reopened_at');
            $table->index(['status', 'priority', 'due_at'], 'data_queries_operational_worklist_index');
            $table->index(['assigned_to', 'status', 'due_at'], 'data_queries_assignee_worklist_index');
        });

        Schema::create('query_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('data_query_id')->constrained('data_queries')->restrictOnDelete();
            $table->string('event_type', 30);
            $table->string('status_before', 20)->nullable();
            $table->string('status_after', 20);
            $table->unsignedInteger('lifecycle_version');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('occurred_at', 6);
            $table->string('previous_event_hash', 64)->nullable();
            $table->string('event_hash', 64)->unique();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->unique(['data_query_id', 'lifecycle_version'], 'query_event_lifecycle_version_unique');
            $table->index(['data_query_id', 'occurred_at'], 'query_event_timeline_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE data_queries
                    ADD CONSTRAINT data_query_status_valid
                        CHECK (status IN ('open', 'answered', 'resolved', 'closed')),
                    ADD CONSTRAINT data_query_priority_valid
                        CHECK (priority IN ('low', 'normal', 'high', 'critical')),
                    ADD CONSTRAINT data_query_escalation_valid
                        CHECK (
                            (escalation_level = 0 AND escalated_by IS NULL AND escalated_at IS NULL) OR
                            (escalation_level > 0 AND escalated_by IS NOT NULL AND escalated_at IS NOT NULL)
                        ),
                    ADD CONSTRAINT data_query_closed_state_complete
                        CHECK (
                            (status = 'closed' AND closed_by IS NOT NULL AND closed_at IS NOT NULL) OR
                            (status <> 'closed' AND closed_by IS NULL AND closed_at IS NULL)
                        ),
                    ADD CONSTRAINT data_query_reopened_state_complete
                        CHECK (
                            (reopened_count = 0 AND reopened_by IS NULL AND reopened_at IS NULL) OR
                            (reopened_count > 0 AND reopened_by IS NOT NULL AND reopened_at IS NOT NULL)
                        );

                CREATE OR REPLACE FUNCTION enforce_data_query_lifecycle()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'data query evidence cannot be deleted';
                    END IF;

                    IF NEW.uuid IS DISTINCT FROM OLD.uuid OR
                       NEW.crf_form_instance_id IS DISTINCT FROM OLD.crf_form_instance_id OR
                       NEW.field_path IS DISTINCT FROM OLD.field_path OR
                       NEW.question IS DISTINCT FROM OLD.question OR
                       NEW.opened_by IS DISTINCT FROM OLD.opened_by OR
                       NEW.opened_at IS DISTINCT FROM OLD.opened_at
                    THEN
                        RAISE EXCEPTION 'data query opening evidence is immutable';
                    END IF;

                    IF NEW.lifecycle_version <> OLD.lifecycle_version + 1 THEN
                        RAISE EXCEPTION 'data query lifecycle version must increase by one';
                    END IF;

                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'open' AND NEW.status IN ('answered', 'resolved')) OR
                        (OLD.status = 'answered' AND NEW.status = 'resolved') OR
                        (OLD.status = 'resolved' AND NEW.status IN ('closed', 'open')) OR
                        (OLD.status = 'closed' AND NEW.status = 'open')
                    ) THEN
                        RAISE EXCEPTION 'invalid data query lifecycle transition';
                    END IF;

                    IF NEW.status = 'answered' AND (
                        NEW.response IS NULL OR NEW.answered_by IS NULL OR NEW.answered_at IS NULL
                    ) THEN
                        RAISE EXCEPTION 'answered query requires response evidence';
                    END IF;

                    IF NEW.status = 'resolved' AND (
                        NEW.resolved_by IS NULL OR NEW.resolved_at IS NULL
                    ) THEN
                        RAISE EXCEPTION 'resolved query requires resolution evidence';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER data_queries_enforce_lifecycle
                    BEFORE UPDATE OR DELETE ON data_queries
                    FOR EACH ROW EXECUTE FUNCTION enforce_data_query_lifecycle();

                CREATE TRIGGER query_events_append_only
                    BEFORE UPDATE OR DELETE ON query_events
                    FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS enforce_data_query_lifecycle() CASCADE');
        }

        Schema::dropIfExists('query_events');
        Schema::table('data_queries', function (Blueprint $table): void {
            $table->dropIndex('data_queries_operational_worklist_index');
            $table->dropIndex('data_queries_assignee_worklist_index');
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropConstrainedForeignId('escalated_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropColumn([
                'priority', 'due_at', 'escalation_level', 'escalated_at', 'closed_at',
                'reopened_count', 'reopened_at', 'lifecycle_version',
            ]);
        });
    }
};
