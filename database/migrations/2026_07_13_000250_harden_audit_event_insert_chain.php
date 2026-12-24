<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->unsignedSmallInteger('hash_version')->default(1)->after('event_hash');
            $table->char('payload_cipher_sha256', 64)->nullable()->after('hash_version');
        });

        if (DB::getDriverName() === 'pgsql') {
            $this->installPostgresGuard();

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->installSqliteGuard();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS audit_events_chain_insert_guard ON audit_events;
                DROP FUNCTION IF EXISTS enforce_audit_event_chain_insert();
                DROP FUNCTION IF EXISTS clinic_audit_event_hash_v2(
                    text, bigint, bigint, bigint, text, text, text, text,
                    text, text, text, timestamp without time zone, text, integer
                );
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_events_chain_insert_guard');
        }

        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropColumn(['payload_cipher_sha256', 'hash_version']);
        });
    }

    private function installPostgresGuard(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION clinic_audit_event_hash_v2(
                p_uuid text,
                p_tenant_id bigint,
                p_study_id bigint,
                p_actor_id bigint,
                p_event_type text,
                p_entity_type text,
                p_entity_id text,
                p_reason text,
                p_payload_cipher_sha256 text,
                p_ip_address text,
                p_user_agent text,
                p_occurred_at timestamp without time zone,
                p_previous_hash text,
                p_hash_version integer
            ) RETURNS text AS $$
            DECLARE
                canonical_document text;
            BEGIN
                canonical_document :=
                    '{"actor_id":' || COALESCE(to_json(p_actor_id)::text, 'null') ||
                    ',"entity_id":' || COALESCE(to_json(p_entity_id)::text, 'null') ||
                    ',"entity_type":' || COALESCE(to_json(p_entity_type)::text, 'null') ||
                    ',"event_type":' || COALESCE(to_json(p_event_type)::text, 'null') ||
                    ',"hash_version":2' ||
                    ',"ip_address":' || COALESCE(to_json(p_ip_address)::text, 'null') ||
                    ',"occurred_at":' || to_json(to_char(p_occurred_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"'))::text ||
                    ',"payload_cipher_sha256":' || COALESCE(to_json(p_payload_cipher_sha256)::text, 'null') ||
                    ',"previous_hash":' || COALESCE(to_json(p_previous_hash)::text, 'null') ||
                    ',"reason":' || COALESCE(to_json(p_reason)::text, 'null') ||
                    ',"study_id":' || COALESCE(to_json(p_study_id)::text, 'null') ||
                    ',"tenant_id":' || to_json(p_tenant_id)::text ||
                    ',"user_agent":' || COALESCE(to_json(p_user_agent)::text, 'null') ||
                    ',"uuid":' || COALESCE(to_json(p_uuid)::text, 'null') ||
                    '}';

                RETURN encode(sha256(convert_to(canonical_document, 'UTF8')), 'hex');
            END;
            $$ LANGUAGE plpgsql IMMUTABLE;

            CREATE OR REPLACE FUNCTION enforce_audit_event_chain_insert()
            RETURNS trigger AS $$
            DECLARE
                expected_previous_hash text;
                expected_payload_hash text;
                expected_event_hash text;
            BEGIN
                IF NEW.hash_version IS DISTINCT FROM 2 THEN
                    RAISE EXCEPTION 'audit event hash_version must be 2';
                END IF;

                -- This row lock is the per-tenant serialization primitive. It is
                -- also acquired by AuditTrailService, and every raw INSERT must
                -- pass this trigger before observing the current chain tail.
                PERFORM id FROM tenants WHERE id = NEW.tenant_id FOR UPDATE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'audit event tenant does not exist';
                END IF;

                IF NEW.study_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM studies
                    WHERE id = NEW.study_id AND tenant_id = NEW.tenant_id
                ) THEN
                    RAISE EXCEPTION 'audit event study is outside tenant scope';
                END IF;

                IF NEW.actor_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM users
                    WHERE id = NEW.actor_id
                      AND (
                          tenant_id = NEW.tenant_id
                          OR (tenant_id IS NULL AND tenant_role = 'platform_admin')
                      )
                ) THEN
                    RAISE EXCEPTION 'audit event actor is outside tenant scope';
                END IF;

                SELECT event_hash INTO expected_previous_hash
                FROM audit_events
                WHERE tenant_id = NEW.tenant_id
                ORDER BY id DESC
                LIMIT 1;

                IF NEW.previous_hash IS DISTINCT FROM expected_previous_hash THEN
                    RAISE EXCEPTION 'audit event previous_hash is not the current tenant chain tail';
                END IF;

                expected_payload_hash := encode(
                    sha256(convert_to(COALESCE(NEW.payload, ''), 'UTF8')),
                    'hex'
                );
                IF NEW.payload_cipher_sha256 IS DISTINCT FROM expected_payload_hash THEN
                    RAISE EXCEPTION 'audit event encrypted payload hash is invalid';
                END IF;

                expected_event_hash := clinic_audit_event_hash_v2(
                    NEW.uuid::text,
                    NEW.tenant_id,
                    NEW.study_id,
                    NEW.actor_id,
                    NEW.event_type,
                    NEW.entity_type,
                    NEW.entity_id,
                    NEW.reason,
                    NEW.payload_cipher_sha256,
                    NEW.ip_address,
                    NEW.user_agent,
                    NEW.occurred_at,
                    NEW.previous_hash,
                    NEW.hash_version
                );

                IF NEW.event_hash IS DISTINCT FROM expected_event_hash THEN
                    RAISE EXCEPTION 'audit event storage hash is invalid';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER audit_events_chain_insert_guard
            BEFORE INSERT ON audit_events
            FOR EACH ROW EXECUTE FUNCTION enforce_audit_event_chain_insert();
            SQL);
    }

    private function installSqliteGuard(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_events_chain_insert_guard
            BEFORE INSERT ON audit_events
            FOR EACH ROW
            BEGIN
                SELECT CASE
                    WHEN NEW.hash_version IS NOT 2
                    THEN RAISE(ABORT, 'audit event hash_version must be 2')
                END;

                SELECT CASE
                    WHEN NOT EXISTS (SELECT 1 FROM tenants WHERE id = NEW.tenant_id)
                    THEN RAISE(ABORT, 'audit event tenant does not exist')
                END;

                SELECT CASE
                    WHEN NEW.study_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM studies
                        WHERE id = NEW.study_id AND tenant_id = NEW.tenant_id
                    )
                    THEN RAISE(ABORT, 'audit event study is outside tenant scope')
                END;

                SELECT CASE
                    WHEN NEW.actor_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM users
                        WHERE id = NEW.actor_id
                          AND (
                              tenant_id = NEW.tenant_id
                              OR (tenant_id IS NULL AND tenant_role = 'platform_admin')
                          )
                    )
                    THEN RAISE(ABORT, 'audit event actor is outside tenant scope')
                END;

                SELECT CASE
                    WHEN NEW.previous_hash IS NOT (
                        SELECT event_hash FROM audit_events
                        WHERE tenant_id = NEW.tenant_id
                        ORDER BY id DESC
                        LIMIT 1
                    )
                    THEN RAISE(ABORT, 'audit event previous_hash is not the current tenant chain tail')
                END;

                SELECT CASE
                    WHEN NEW.payload_cipher_sha256 IS NOT clinic_sha256(COALESCE(NEW.payload, ''))
                    THEN RAISE(ABORT, 'audit event encrypted payload hash is invalid')
                END;

                SELECT CASE
                    WHEN NEW.event_hash IS NOT clinic_audit_event_hash_v2(
                        NEW.uuid,
                        NEW.tenant_id,
                        NEW.study_id,
                        NEW.actor_id,
                        NEW.event_type,
                        NEW.entity_type,
                        NEW.entity_id,
                        NEW.reason,
                        NEW.payload_cipher_sha256,
                        NEW.ip_address,
                        NEW.user_agent,
                        NEW.occurred_at,
                        NEW.previous_hash,
                        NEW.hash_version
                    )
                    THEN RAISE(ABORT, 'audit event storage hash is invalid')
                END;
            END;
            SQL);
    }
};
