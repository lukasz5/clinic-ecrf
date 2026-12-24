<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consent_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('consent_type', 80)->default('main_icf');
            $table->string('version', 80);
            $table->string('title');
            $table->string('document_sha256', 64);
            $table->string('status')->default('draft');
            $table->boolean('requires_reconsent')->default(false);
            $table->timestamp('effective_from')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'consent_type', 'version']);
            $table->index(['study_id', 'consent_type', 'status']);
        });

        Schema::create('visit_templates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->unsignedInteger('sequence');
            $table->integer('day_offset')->nullable();
            $table->unsignedInteger('window_before_days')->default(0);
            $table->unsignedInteger('window_after_days')->default(0);
            $table->boolean('required')->default(true);
            $table->boolean('repeating')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['study_id', 'code']);
            $table->unique(['study_id', 'sequence']);
        });

        Schema::create('visit_template_forms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('visit_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('crf_form_id')->constrained()->restrictOnDelete();
            $table->boolean('required')->default(true);
            $table->unsignedInteger('display_order')->default(1);
            $table->unique(['visit_template_id', 'crf_form_id']);
        });

        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->foreignId('visit_template_id')->nullable()->after('subject_id')
                ->constrained()->nullOnDelete();
            $table->string('visit_type')->default('scheduled')->after('name');
            $table->date('actual_date')->nullable()->after('target_date');
            $table->text('status_reason')->nullable()->after('status');
        });

        Schema::create('eligibility_assessments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->string('criteria_version', 80);
            $table->boolean('eligible');
            $table->text('responses')->nullable();
            $table->text('attestation');
            $table->foreignId('assessed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assessed_at');
            $table->timestamps();
            $table->index(['subject_id', 'assessed_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER eligibility_assessments_append_only
                BEFORE UPDATE OR DELETE ON eligibility_assessments
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();

                CREATE OR REPLACE FUNCTION prevent_approved_consent_document_mutation()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.approved_at IS NOT NULL THEN
                        IF TG_OP = 'DELETE' OR
                            NEW.study_id IS DISTINCT FROM OLD.study_id OR
                            NEW.consent_type IS DISTINCT FROM OLD.consent_type OR
                            NEW.version IS DISTINCT FROM OLD.version OR
                            NEW.title IS DISTINCT FROM OLD.title OR
                            NEW.document_sha256 IS DISTINCT FROM OLD.document_sha256 OR
                            NEW.requires_reconsent IS DISTINCT FROM OLD.requires_reconsent OR
                            NEW.effective_from IS DISTINCT FROM OLD.effective_from OR
                            NEW.approved_by IS DISTINCT FROM OLD.approved_by OR
                            NEW.approved_at IS DISTINCT FROM OLD.approved_at
                        THEN
                            RAISE EXCEPTION 'approved consent document is immutable';
                        END IF;
                        IF OLD.status = 'approved' AND NEW.status NOT IN ('approved', 'retired') THEN
                            RAISE EXCEPTION 'approved consent document can only be retired';
                        END IF;
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER approved_consent_documents_immutable
                BEFORE UPDATE OR DELETE ON consent_documents
                FOR EACH ROW EXECUTE FUNCTION prevent_approved_consent_document_mutation();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_approved_consent_document_mutation() CASCADE');
        }

        Schema::dropIfExists('eligibility_assessments');
        Schema::table('subject_visits', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('visit_template_id');
            $table->dropColumn(['visit_type', 'actual_date', 'status_reason']);
        });
        Schema::dropIfExists('visit_template_forms');
        Schema::dropIfExists('visit_templates');
        Schema::dropIfExists('consent_documents');
    }
};
