<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->unsignedInteger('signature_generation')->default(1)->after('revision');
        });

        Schema::table('crf_signatures', function (Blueprint $table): void {
            $table->unsignedInteger('generation')->default(1)->after('crf_form_instance_id');
            $table->dropUnique('crf_signatures_crf_form_instance_id_meaning_unique');
            $table->unique(
                ['crf_form_instance_id', 'generation', 'meaning'],
                'crf_signatures_instance_generation_meaning_unique',
            );
        });

        Schema::create('data_review_marks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->string('review_type', 8);
            $table->string('field_path')->nullable();
            $table->string('scope_key', 160);
            $table->unsignedInteger('revision');
            $table->string('data_sha256', 64);
            $table->string('status')->default('active');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at');
            $table->text('notes')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->unsignedInteger('invalidated_by_revision')->nullable();
            $table->text('invalidation_reason')->nullable();
            $table->timestamps();
            $table->unique(
                ['crf_form_instance_id', 'review_type', 'scope_key', 'revision'],
                'data_review_snapshot_unique',
            );
            $table->index(['crf_form_instance_id', 'status', 'review_type'], 'data_review_worklist_index');
        });

        Schema::create('crf_unlock_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('crf_form_instance_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('generation');
            $table->string('status')->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('request_reason');
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedInteger('new_generation')->nullable();
            $table->timestamps();
            $table->index(['crf_form_instance_id', 'status'], 'unlock_request_worklist_index');
        });

        Schema::create('crf_signature_invalidations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('crf_signature_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('crf_unlock_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('invalidated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('invalidated_at');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('clinical_exports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('export_type');
            $table->string('status')->default('queued');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('cutoff_audit_event_id')->nullable();
            $table->string('artifact_disk')->nullable();
            $table->string('artifact_path')->nullable();
            $table->string('artifact_sha256', 64)->nullable();
            $table->unsignedBigInteger('artifact_bytes')->nullable();
            $table->text('manifest')->nullable();
            $table->json('record_counts')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status', 'requested_at'], 'clinical_export_worklist_index');
            $table->index(['subject_id', 'export_type'], 'clinical_export_subject_index');
            $table->foreign(['study_id', 'tenant_id'], 'clinical_export_study_tenant_fk')
                ->references(['id', 'tenant_id'])->on('studies')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id'], 'clinical_export_subject_study_fk')
                ->references(['id', 'study_id'])->on('subjects')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER crf_signature_invalidations_append_only
                BEFORE UPDATE OR DELETE ON crf_signature_invalidations
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crf_signatures', 'generation')
            && DB::table('crf_signatures')->where('generation', '>', 1)->exists()) {
            throw new RuntimeException('Cannot roll back signature generations after a controlled unlock.');
        }

        Schema::dropIfExists('clinical_exports');
        Schema::dropIfExists('crf_signature_invalidations');
        Schema::dropIfExists('crf_unlock_requests');
        Schema::dropIfExists('data_review_marks');

        Schema::table('crf_signatures', function (Blueprint $table): void {
            $table->dropUnique('crf_signatures_instance_generation_meaning_unique');
            $table->dropColumn('generation');
            $table->unique(['crf_form_instance_id', 'meaning']);
        });

        Schema::table('crf_form_instances', function (Blueprint $table): void {
            $table->dropColumn('signature_generation');
        });
    }
};
