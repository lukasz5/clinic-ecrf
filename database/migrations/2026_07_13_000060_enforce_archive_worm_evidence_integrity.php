<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE archive_checkpoints
            ADD CONSTRAINT archive_worm_evidence_complete_check CHECK (
                (
                    status <> 'worm_evidence_recorded'
                    AND verified_at IS NULL
                    AND verified_by IS NULL
                    AND worm_provider IS NULL
                    AND object_version_id IS NULL
                    AND provider_receipt_id IS NULL
                    AND provider_receipt IS NULL
                    AND provider_signature_sha256 IS NULL
                    AND provider_verified_at IS NULL
                    AND object_lock_mode IS NULL
                )
                OR
                (
                    status = 'worm_evidence_recorded'
                    AND verified_at IS NOT NULL
                    AND verified_by IS NOT NULL
                    AND created_by IS NOT NULL
                    AND verified_by <> created_by
                    AND NULLIF(BTRIM(worm_provider), '') IS NOT NULL
                    AND NULLIF(BTRIM(object_version_id), '') IS NOT NULL
                    AND NULLIF(BTRIM(provider_receipt_id), '') IS NOT NULL
                    AND NULLIF(BTRIM(provider_receipt), '') IS NOT NULL
                    AND provider_signature_sha256 IS NOT NULL
                    AND provider_signature_sha256 ~ '^[0-9a-f]{64}$'
                    AND provider_verified_at IS NOT NULL
                    AND object_lock_mode IS NOT NULL
                    AND object_lock_mode = 'COMPLIANCE'
                    AND retention_until IS NOT NULL
                    AND retention_until >= provider_verified_at
                )
            );

            CREATE OR REPLACE FUNCTION enforce_archive_worm_evidence_integrity()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.status = 'worm_evidence_recorded'
                    OR NEW.verified_at IS NOT NULL
                    OR NEW.verified_by IS NOT NULL
                    OR NEW.worm_provider IS NOT NULL
                    OR NEW.object_version_id IS NOT NULL
                    OR NEW.provider_receipt_id IS NOT NULL
                    OR NEW.provider_receipt IS NOT NULL
                    OR NEW.provider_signature_sha256 IS NOT NULL
                    OR NEW.provider_verified_at IS NOT NULL
                    OR NEW.object_lock_mode IS NOT NULL THEN
                    IF NEW.status <> 'worm_evidence_recorded'
                        OR NEW.verified_at IS NULL
                        OR NEW.verified_by IS NULL
                        OR NEW.created_by IS NULL
                        OR NEW.verified_by = NEW.created_by
                        OR NULLIF(BTRIM(NEW.worm_provider), '') IS NULL
                        OR NULLIF(BTRIM(NEW.object_version_id), '') IS NULL
                        OR NULLIF(BTRIM(NEW.provider_receipt_id), '') IS NULL
                        OR NULLIF(BTRIM(NEW.provider_receipt), '') IS NULL
                        OR NEW.provider_signature_sha256 IS NULL
                        OR NEW.provider_signature_sha256 !~ '^[0-9a-f]{64}$'
                        OR NEW.provider_verified_at IS NULL
                        OR NEW.object_lock_mode IS NULL
                        OR NEW.object_lock_mode <> 'COMPLIANCE'
                        OR NEW.retention_until IS NULL
                        OR NEW.retention_until < NEW.provider_verified_at THEN
                        RAISE EXCEPTION 'verified archive requires complete independent provider-signed COMPLIANCE evidence';
                    END IF;

                    IF TG_OP = 'UPDATE'
                        AND OLD.retention_until IS NOT NULL
                        AND NEW.retention_until < OLD.retention_until THEN
                        RAISE EXCEPTION 'archive provider retention cannot be shorter than the approved checkpoint retention';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER archive_checkpoints_worm_evidence_complete
            BEFORE INSERT OR UPDATE ON archive_checkpoints
            FOR EACH ROW EXECUTE FUNCTION enforce_archive_worm_evidence_integrity();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS archive_checkpoints_worm_evidence_complete ON archive_checkpoints;
            DROP FUNCTION IF EXISTS enforce_archive_worm_evidence_integrity();
            ALTER TABLE archive_checkpoints DROP CONSTRAINT IF EXISTS archive_worm_evidence_complete_check;
            SQL);
    }
};
