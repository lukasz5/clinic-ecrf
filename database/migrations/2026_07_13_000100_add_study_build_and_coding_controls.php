<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_build_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('regulated_profile_id')->nullable()->constrained('regulated_study_profiles')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('protocol_version');
            $table->string('status')->default('draft');
            $table->json('manifest');
            $table->string('manifest_sha256', 64);
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'version']);
            $table->unique(['study_id', 'manifest_sha256']);
            $table->index(['study_id', 'status', 'approved_at']);
        });

        Schema::create('terminology_releases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('standard');
            $table->string('version');
            $table->string('language', 20)->default('en');
            $table->string('publisher');
            $table->string('source_uri', 1000)->nullable();
            $table->string('content_sha256', 64);
            $table->text('license_evidence_reference');
            $table->string('status')->default('draft');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'standard', 'version', 'language'], 'terminology_release_unique');
            $table->index(['study_id', 'standard', 'status']);
        });

        Schema::create('medical_coding_assignments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->string('source_field');
            $table->unsignedInteger('version');
            $table->text('source_term');
            $table->string('source_term_sha256', 64);
            $table->foreignId('terminology_release_id')->constrained('terminology_releases')->restrictOnDelete();
            $table->string('code', 200);
            $table->text('preferred_term');
            $table->json('code_metadata')->nullable();
            $table->text('rationale')->nullable();
            $table->string('status')->default('proposed');
            $table->foreignId('coded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(
                ['study_id', 'source_type', 'source_id', 'source_field', 'version'],
                'medical_coding_source_version_unique',
            );
            $table->index(['study_id', 'status', 'source_type']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_study_build_evidence()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'study build releases are append-only';
                    END IF;
                    IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at']
                        IS DISTINCT FROM
                       to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at'] THEN
                        RAISE EXCEPTION 'study build definition is immutable';
                    END IF;
                    IF NOT ((OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL)
                        OR (OLD.status = 'approved' AND NEW.status = 'superseded' AND NEW.superseded_at IS NOT NULL)) THEN
                        RAISE EXCEPTION 'invalid study build lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_terminology_evidence()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'terminology releases are append-only';
                    END IF;
                    IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','retired_at','updated_at']
                        IS DISTINCT FROM
                       to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','retired_at','updated_at'] THEN
                        RAISE EXCEPTION 'terminology release definition is immutable';
                    END IF;
                    IF NOT ((OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL)
                        OR (OLD.status = 'approved' AND NEW.status = 'retired' AND NEW.retired_at IS NOT NULL)) THEN
                        RAISE EXCEPTION 'invalid terminology lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE OR REPLACE FUNCTION protect_medical_coding_evidence()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'medical coding decisions are append-only';
                    END IF;
                    IF to_jsonb(NEW) - ARRAY['status','reviewed_by','reviewed_at','superseded_at','updated_at']
                        IS DISTINCT FROM
                       to_jsonb(OLD) - ARRAY['status','reviewed_by','reviewed_at','superseded_at','updated_at'] THEN
                        RAISE EXCEPTION 'medical coding definition is immutable';
                    END IF;
                    IF NOT ((OLD.status = 'proposed' AND NEW.status IN ('approved','rejected') AND NEW.reviewed_by IS NOT NULL AND NEW.reviewed_at IS NOT NULL)
                        OR (OLD.status = 'approved' AND NEW.status = 'superseded' AND NEW.superseded_at IS NOT NULL)) THEN
                        RAISE EXCEPTION 'invalid medical coding lifecycle transition';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER study_build_releases_protected
                BEFORE UPDATE OR DELETE ON study_build_releases
                FOR EACH ROW EXECUTE FUNCTION protect_study_build_evidence();

                CREATE TRIGGER terminology_releases_protected
                BEFORE UPDATE OR DELETE ON terminology_releases
                FOR EACH ROW EXECUTE FUNCTION protect_terminology_evidence();

                CREATE TRIGGER medical_coding_assignments_protected
                BEFORE UPDATE OR DELETE ON medical_coding_assignments
                FOR EACH ROW EXECUTE FUNCTION protect_medical_coding_evidence();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION IF EXISTS protect_study_build_evidence() CASCADE;
                DROP FUNCTION IF EXISTS protect_terminology_evidence() CASCADE;
                DROP FUNCTION IF EXISTS protect_medical_coding_evidence() CASCADE;
                SQL);
        }
        Schema::dropIfExists('medical_coding_assignments');
        Schema::dropIfExists('terminology_releases');
        Schema::dropIfExists('study_build_releases');
    }
};
