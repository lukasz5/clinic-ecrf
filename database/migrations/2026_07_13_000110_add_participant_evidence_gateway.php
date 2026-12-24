<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('participant_evidence_envelopes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('clinical_integration_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('consent_document_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('evidence_type');
            $table->string('contract_version');
            $table->string('external_message_id');
            $table->string('nonce')->unique();
            $table->timestamp('observed_at');
            $table->timestamp('received_at');
            $table->boolean('offline_captured')->default(false);
            $table->smallInteger('timezone_offset_minutes');
            $table->text('payload');
            $table->string('payload_sha256', 64);
            $table->string('canonical_sha256', 64);
            $table->json('validation_errors')->nullable();
            $table->string('status')->default('staged');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->unique(['clinical_integration_id', 'external_message_id'], 'participant_external_message_unique');
            $table->index(['study_id', 'evidence_type', 'status', 'received_at'], 'participant_evidence_worklist_idx');
            $table->foreign(['clinical_integration_id', 'study_id'], 'participant_evidence_integration_study_fk')
                ->references(['id', 'study_id'])->on('clinical_integrations')->restrictOnDelete();
            $table->foreign(['subject_id', 'study_id', 'study_site_id'], 'participant_evidence_subject_scope_fk')
                ->references(['id', 'study_id', 'study_site_id'])->on('subjects')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_participant_evidence()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'participant evidence is append-only';
                    END IF;
                    IF to_jsonb(NEW) - ARRAY['status','reviewed_by','reviewed_at','review_reason','updated_at']
                        IS DISTINCT FROM
                       to_jsonb(OLD) - ARRAY['status','reviewed_by','reviewed_at','review_reason','updated_at'] THEN
                        RAISE EXCEPTION 'participant evidence payload is immutable';
                    END IF;
                    IF OLD.status NOT IN ('staged','quarantined') OR NEW.status NOT IN ('accepted','rejected')
                        OR NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL THEN
                        RAISE EXCEPTION 'invalid participant evidence lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER participant_evidence_protected
                BEFORE UPDATE OR DELETE ON participant_evidence_envelopes
                FOR EACH ROW EXECUTE FUNCTION protect_participant_evidence();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS protect_participant_evidence() CASCADE');
        }
        Schema::dropIfExists('participant_evidence_envelopes');
    }
};
