<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table): void {
            $table->string('status_before_suspension')->nullable()->after('status');
            $table->unsignedInteger('lock_generation')->default(0)->after('released_by');
            $table->timestamp('suspended_at')->nullable()->after('lock_generation');
            $table->foreignId('suspended_by')->nullable()->after('suspended_at')->constrained('users')->nullOnDelete();
            $table->timestamp('database_locked_at')->nullable()->after('suspended_by');
            $table->foreignId('database_locked_by')->nullable()->after('database_locked_at')->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->after('database_locked_by');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('study_unlock_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('lock_generation');
            $table->string('status')->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('request_reason');
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_study_unlock_request_evidence_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.status <> 'pending' OR
                       NEW.study_id IS DISTINCT FROM OLD.study_id OR
                       NEW.lock_generation IS DISTINCT FROM OLD.lock_generation OR
                       NEW.requested_by IS DISTINCT FROM OLD.requested_by OR
                       NEW.request_reason IS DISTINCT FROM OLD.request_reason OR
                       NEW.requested_at IS DISTINCT FROM OLD.requested_at
                    THEN
                        RAISE EXCEPTION 'study unlock request evidence is immutable';
                    END IF;
                    IF NEW.status NOT IN ('approved', 'rejected') THEN
                        RAISE EXCEPTION 'pending study unlock request may only be approved or rejected';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER study_unlock_request_evidence_immutable
                BEFORE UPDATE ON study_unlock_requests
                FOR EACH ROW EXECUTE FUNCTION prevent_study_unlock_request_evidence_mutation();

                CREATE TRIGGER study_unlock_requests_no_delete
                BEFORE DELETE ON study_unlock_requests
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_study_unlock_request_evidence_mutation() CASCADE');
        }

        Schema::dropIfExists('study_unlock_requests');
        Schema::table('studies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('suspended_by');
            $table->dropConstrainedForeignId('database_locked_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn([
                'status_before_suspension', 'lock_generation', 'suspended_at',
                'database_locked_at', 'closed_at',
            ]);
        });
    }
};
