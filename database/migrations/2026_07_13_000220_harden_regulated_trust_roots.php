<?php

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        $sqliteScopeTriggers = [];
        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_access_grants_controlled_lifecycle ON regulated_access_grants;
                DROP TRIGGER IF EXISTS regulated_study_profiles_controlled_lifecycle ON regulated_study_profiles;
                DROP TRIGGER IF EXISTS study_build_releases_protected ON study_build_releases;
                DROP FUNCTION IF EXISTS protect_regulated_access_grant_lifecycle() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_profile_lifecycle() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_build_evidence() CASCADE;
                SQL);
        } elseif ($driver === 'sqlite') {
            $sqliteScopeTriggers = $this->suspendSqliteScopeTriggers();
            DB::statement('DROP VIEW IF EXISTS clinic_profiles_cd_current_regulated_scopes');
        }

        Schema::table('study_build_releases', function (Blueprint $table): void {
            $table->text('manifest_canonical')->nullable()->after('manifest');
        });
        DB::table('study_build_releases')->orderBy('id')->each(function (object $release): void {
            $manifest = is_string($release->manifest)
                ? json_decode($release->manifest, true, 512, JSON_THROW_ON_ERROR)
                : (array) $release->manifest;
            DB::table('study_build_releases')->where('id', $release->id)->update([
                'manifest_canonical' => CanonicalJson::encode($manifest),
            ]);
        });

        Schema::table('regulated_access_grants', function (Blueprint $table): void {
            $table->dropUnique('regulated_grant_scope_unique');
        });
        DB::statement('DROP INDEX IF EXISTS regulated_grant_global_unique');

        Schema::table('regulated_access_grants', function (Blueprint $table): void {
            $table->foreignId('previous_grant_id')->nullable()->after('id')
                ->constrained('regulated_access_grants')->restrictOnDelete();
            $table->string('approval_evidence_sha256', 64)->nullable()->after('approved_at');
            $table->foreignId('revoked_by')->nullable()->after('approval_evidence_sha256')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable()->after('revoked_by');
            $table->text('revocation_reason')->nullable()->after('revoked_at');
            $table->string('revocation_evidence_sha256', 64)->nullable()->after('revocation_reason');
            $table->timestamp('expired_at')->nullable()->after('revocation_evidence_sha256');
            $table->foreignId('superseded_by_grant_id')->nullable()->after('expired_at')
                ->constrained('regulated_access_grants')->restrictOnDelete();
            $table->timestamp('superseded_at')->nullable()->after('superseded_by_grant_id');
            $table->index('previous_grant_id', 'regulated_grant_previous_index');
        });

        Schema::create('regulated_access_grant_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('regulated_access_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('event_type');
            $table->foreignId('related_grant_id')->nullable()->constrained('regulated_access_grants')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reauthenticated_at')->nullable();
            $table->text('reason');
            $table->text('evidence_reference');
            $table->string('evidence_sha256', 64);
            $table->timestamp('occurred_at');
            $table->text('payload');
            $table->string('previous_event_sha256', 64)->nullable();
            $table->string('payload_sha256', 64);
            $table->timestamps();
            $table->unique(['regulated_access_grant_id', 'sequence'], 'regulated_grant_event_sequence_unique');
            $table->unique('payload_sha256', 'regulated_grant_event_hash_unique');
            $table->index(['study_id', 'event_type', 'occurred_at'], 'regulated_grant_event_study_index');
        });

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX regulated_grant_one_active_scope
            ON regulated_access_grants (study_id, user_id, COALESCE(study_site_id, 0), scope)
            WHERE status = 'active' AND is_active = true
            SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX regulated_grant_one_pending_scope
            ON regulated_access_grants (study_id, user_id, COALESCE(study_site_id, 0), scope)
            WHERE status = 'pending'
            SQL);

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE VIEW clinic_profiles_cd_current_regulated_scopes AS
                SELECT membership.user_id, membership.study_id,
                       membership.study_site_id AS membership_site_id,
                       access_grant.study_site_id AS grant_site_id, access_grant.scope
                FROM clinic_profiles_cd_current_memberships membership
                JOIN regulated_access_grants access_grant
                  ON access_grant.study_id = membership.study_id AND access_grant.user_id = membership.user_id
                WHERE access_grant.status = 'active' AND access_grant.is_active = TRUE
                  AND access_grant.training_confirmed_at IS NOT NULL
                  AND access_grant.training_confirmed_by IS NOT NULL
                  AND access_grant.approved_by IS NOT NULL AND access_grant.approved_at IS NOT NULL
                  AND (access_grant.expires_at IS NULL OR access_grant.expires_at > CURRENT_TIMESTAMP)
                SQL);
            $this->restoreSqliteTriggers($sqliteScopeTriggers);
        }

        if ($driver === 'pgsql') {
            $this->installPostgresControls();
        } elseif ($driver === 'sqlite') {
            $this->installSqliteControls();
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        $sqliteScopeTriggers = [];
        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_access_grant_events_validate ON regulated_access_grant_events;
                DROP TRIGGER IF EXISTS regulated_access_grant_events_apply ON regulated_access_grant_events;
                DROP TRIGGER IF EXISTS regulated_access_grant_events_append_only ON regulated_access_grant_events;
                DROP TRIGGER IF EXISTS regulated_access_grants_controlled_lifecycle ON regulated_access_grants;
                DROP TRIGGER IF EXISTS regulated_study_profiles_controlled_lifecycle ON regulated_study_profiles;
                DROP TRIGGER IF EXISTS study_build_releases_protected ON study_build_releases;
                DROP FUNCTION IF EXISTS clinic_apply_regulated_grant_event() CASCADE;
                DROP FUNCTION IF EXISTS clinic_validate_regulated_grant_event() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_access_grant_lifecycle_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_profile_lifecycle_v2() CASCADE;
                DROP FUNCTION IF EXISTS protect_study_build_evidence_v2() CASCADE;
                DROP FUNCTION IF EXISTS clinic_regulated_grant_assignment_valid(bigint, bigint, bigint, text) CASCADE;
                DROP FUNCTION IF EXISTS clinic_regulated_profile_features_valid(text, json) CASCADE;
                DROP FUNCTION IF EXISTS clinic_regulated_actor_can_manage(bigint, bigint) CASCADE;
                SQL);
        } elseif ($driver === 'sqlite') {
            foreach ($this->sqliteTriggerNames() as $trigger) {
                DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
            }
            DB::statement('DROP VIEW IF EXISTS clinic_regulated_current_scope_assignments');
            DB::statement('DROP VIEW IF EXISTS clinic_regulated_trust_managers');
            $sqliteScopeTriggers = $this->suspendSqliteScopeTriggers();
            DB::statement('DROP VIEW IF EXISTS clinic_profiles_cd_current_regulated_scopes');
        }

        DB::statement('DROP INDEX IF EXISTS regulated_grant_one_active_scope');
        DB::statement('DROP INDEX IF EXISTS regulated_grant_one_pending_scope');
        Schema::dropIfExists('regulated_access_grant_events');

        Schema::table('regulated_access_grants', function (Blueprint $table): void {
            $table->dropForeign(['previous_grant_id']);
            $table->dropForeign(['revoked_by']);
            $table->dropForeign(['superseded_by_grant_id']);
            $table->dropIndex('regulated_grant_previous_index');
            $table->dropColumn([
                'previous_grant_id', 'approval_evidence_sha256', 'revoked_by', 'revoked_at',
                'revocation_reason', 'revocation_evidence_sha256', 'expired_at',
                'superseded_by_grant_id', 'superseded_at',
            ]);
            $table->unique(['study_id', 'user_id', 'study_site_id', 'scope'], 'regulated_grant_scope_unique');
        });
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX regulated_grant_global_unique
            ON regulated_access_grants (study_id, user_id, scope)
            WHERE study_site_id IS NULL
            SQL);
        Schema::table('study_build_releases', function (Blueprint $table): void {
            $table->dropColumn('manifest_canonical');
        });

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE VIEW clinic_profiles_cd_current_regulated_scopes AS
                SELECT membership.user_id, membership.study_id,
                       membership.study_site_id AS membership_site_id,
                       access_grant.study_site_id AS grant_site_id, access_grant.scope
                FROM clinic_profiles_cd_current_memberships membership
                JOIN regulated_access_grants access_grant
                  ON access_grant.study_id = membership.study_id AND access_grant.user_id = membership.user_id
                WHERE access_grant.status = 'active' AND access_grant.is_active = TRUE
                  AND access_grant.training_confirmed_at IS NOT NULL
                  AND access_grant.training_confirmed_by IS NOT NULL
                  AND access_grant.approved_by IS NOT NULL AND access_grant.approved_at IS NOT NULL
                  AND (access_grant.expires_at IS NULL OR access_grant.expires_at > CURRENT_TIMESTAMP)
                SQL);
            $this->restoreSqliteTriggers($sqliteScopeTriggers);
        }

        if ($driver === 'pgsql') {
            $this->restorePostgresControls();
        }
    }

    /** @return list<string> */
    private function sqliteTriggerNames(): array
    {
        return [
            'regulated_profile_v2_insert', 'regulated_profile_v2_update', 'regulated_profile_v2_delete',
            'study_build_v2_insert', 'study_build_v2_update', 'study_build_v2_delete',
            'regulated_grant_v2_insert', 'regulated_grant_v2_update', 'regulated_grant_v2_delete',
            'regulated_grant_event_v2_insert', 'regulated_grant_event_v2_apply',
            'regulated_grant_event_v2_update', 'regulated_grant_event_v2_delete',
        ];
    }

    private function installPostgresControls(): void
    {
        DB::unprepared($this->postgresControlsSql());
    }

    /** @return list<string> */
    private function suspendSqliteScopeTriggers(): array
    {
        $triggers = collect(DB::select(<<<'SQL'
            SELECT name, sql FROM sqlite_master
            WHERE type = 'trigger' AND sql LIKE '%clinic_profiles_cd_current_regulated_scopes%'
            ORDER BY name
            SQL));
        foreach ($triggers as $trigger) {
            $name = str_replace('"', '""', (string) $trigger->name);
            DB::statement("DROP TRIGGER IF EXISTS \"{$name}\"");
        }

        return $triggers->pluck('sql')->filter()->values()->all();
    }

    /** @param list<string> $definitions */
    private function restoreSqliteTriggers(array $definitions): void
    {
        foreach ($definitions as $definition) {
            DB::unprepared($definition);
        }
    }

    private function installSqliteControls(): void
    {
        DB::unprepared($this->sqliteControlsSql());
    }

    private function restorePostgresControls(): void
    {
        DB::unprepared($this->legacyPostgresControlsSql());
    }

    private function postgresControlsSql(): string
    {
        return <<<'SQL'
CREATE OR REPLACE FUNCTION clinic_regulated_actor_can_manage(candidate_user bigint, target_study bigint)
RETURNS boolean AS $$
BEGIN
    RETURN candidate_user IS NOT NULL AND EXISTS (
        SELECT 1
        FROM users actor
        JOIN studies study ON study.id = target_study AND study.tenant_id = actor.tenant_id
        JOIN study_memberships membership ON membership.study_id = study.id
            AND membership.user_id = actor.id AND membership.study_site_id IS NULL
        WHERE actor.id = candidate_user AND actor.status = 'active'
          AND membership.is_active IS TRUE
          AND membership.role IN ('sponsor_admin', 'data_manager')
          AND membership.training_confirmed_at IS NOT NULL
          AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
          AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
          AND NOT EXISTS (
              SELECT 1 FROM access_review_items review_item
              JOIN access_review_campaigns campaign ON campaign.id = review_item.access_review_campaign_id
              WHERE review_item.study_membership_id = membership.id
                AND review_item.decision = 'pending' AND campaign.status = 'open'
                AND campaign.due_at < CURRENT_TIMESTAMP
          )
    );
END;
$$ LANGUAGE plpgsql STABLE;

CREATE OR REPLACE FUNCTION clinic_regulated_profile_features_valid(candidate_code text, candidate_features json)
RETURNS boolean AS $$
DECLARE document jsonb;
BEGIN
    document := candidate_features::jsonb;
    RETURN candidate_code IN ('A','B','C','D','MIXED')
      AND jsonb_typeof(document) = 'object'
      AND document ?& ARRAY['ctr_pv','e2b_r3','rtms','imp_accountability','mdr','ivdr']
      AND (SELECT COUNT(*) FROM jsonb_object_keys(document)) = 6
      AND NOT EXISTS (
          SELECT 1 FROM jsonb_each(document) feature
          WHERE jsonb_typeof(feature.value) <> 'boolean'
      )
      AND (document->'e2b_r3' <> 'true'::jsonb OR document->'ctr_pv' = 'true'::jsonb)
      AND (document->'rtms' <> 'true'::jsonb OR document->'ctr_pv' = 'true'::jsonb)
      AND (document->'imp_accountability' <> 'true'::jsonb OR document->'ctr_pv' = 'true'::jsonb)
      AND CASE candidate_code
          WHEN 'A' THEN NOT EXISTS (SELECT 1 FROM jsonb_each(document) feature WHERE feature.value = 'true'::jsonb)
          WHEN 'B' THEN document->'ctr_pv' = 'true'::jsonb
              AND document->'mdr' = 'false'::jsonb AND document->'ivdr' = 'false'::jsonb
          WHEN 'C' THEN document->'mdr' = 'true'::jsonb
              AND document->'ctr_pv' = 'false'::jsonb AND document->'e2b_r3' = 'false'::jsonb
              AND document->'rtms' = 'false'::jsonb AND document->'imp_accountability' = 'false'::jsonb
              AND document->'ivdr' = 'false'::jsonb
          WHEN 'D' THEN document->'ivdr' = 'true'::jsonb
              AND document->'ctr_pv' = 'false'::jsonb AND document->'e2b_r3' = 'false'::jsonb
              AND document->'rtms' = 'false'::jsonb AND document->'imp_accountability' = 'false'::jsonb
              AND document->'mdr' = 'false'::jsonb
          ELSE TRUE
      END;
END;
$$ LANGUAGE plpgsql IMMUTABLE;

CREATE OR REPLACE FUNCTION protect_regulated_profile_lifecycle_v2()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'regulated study profiles are append-only';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'draft' OR NEW.configured_by IS NULL
            OR NEW.activated_by IS NOT NULL OR NEW.activated_at IS NOT NULL OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.configured_by, NEW.study_id)
            OR NOT clinic_regulated_profile_features_valid(NEW.profile_code, NEW.features)
            OR NEW.version <> COALESCE((SELECT MAX(profile.version) + 1 FROM regulated_study_profiles profile WHERE profile.study_id = NEW.study_id), 1) THEN
            RAISE EXCEPTION 'regulated profile must start as a valid attributed sequential draft';
        END IF;
        RETURN NEW;
    END IF;
    IF NEW.study_id <> OLD.study_id OR NEW.version <> OLD.version OR NEW.profile_code <> OLD.profile_code
        OR NEW.features::jsonb IS DISTINCT FROM OLD.features::jsonb
        OR NEW.configured_by IS DISTINCT FROM OLD.configured_by THEN
        RAISE EXCEPTION 'regulated profile definition is immutable';
    END IF;
    IF OLD.status = 'draft' THEN
        IF NEW.status <> 'active' OR NEW.activated_by IS NULL OR NEW.activated_at IS NULL
            OR NEW.activated_by = NEW.configured_by OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.activated_by, NEW.study_id) THEN
            RAISE EXCEPTION 'regulated profile activation requires an independent current manager';
        END IF;
    ELSIF OLD.status = 'active' THEN
        IF NEW.status <> 'superseded' OR NEW.superseded_at IS NULL
            OR NEW.activated_by IS DISTINCT FROM OLD.activated_by OR NEW.activated_at IS DISTINCT FROM OLD.activated_at
            OR NOT EXISTS (
                SELECT 1 FROM regulated_study_profiles successor
                WHERE successor.study_id = OLD.study_id AND successor.status = 'draft' AND successor.version > OLD.version
            ) THEN
            RAISE EXCEPTION 'active regulated profile requires a newer draft before supersession';
        END IF;
    ELSE
        RAISE EXCEPTION 'superseded regulated profile is immutable';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER regulated_study_profiles_controlled_lifecycle
BEFORE INSERT OR UPDATE OR DELETE ON regulated_study_profiles
FOR EACH ROW EXECUTE FUNCTION protect_regulated_profile_lifecycle_v2();

CREATE OR REPLACE FUNCTION protect_study_build_evidence_v2()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'study build releases are append-only';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'draft' OR NEW.generated_by IS NULL OR NEW.approved_by IS NOT NULL
            OR NEW.approved_at IS NOT NULL OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.generated_by, NEW.study_id)
            OR NEW.manifest_canonical IS NULL OR NEW.manifest_canonical::jsonb IS DISTINCT FROM NEW.manifest::jsonb
            OR encode(digest(NEW.manifest_canonical, 'sha256'), 'hex') <> NEW.manifest_sha256
            OR NEW.version <> COALESCE((SELECT MAX(build.version) + 1 FROM study_build_releases build WHERE build.study_id = NEW.study_id), 1)
            OR (NEW.regulated_profile_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM regulated_study_profiles profile
                WHERE profile.id = NEW.regulated_profile_id AND profile.study_id = NEW.study_id AND profile.status = 'active'
            )) THEN
            RAISE EXCEPTION 'study build must start as an intact attributed sequential draft';
        END IF;
        RETURN NEW;
    END IF;
    IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at']
        IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at'] THEN
        RAISE EXCEPTION 'study build definition is immutable';
    END IF;
    IF OLD.status = 'draft' THEN
        IF NEW.status <> 'approved' OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL
            OR NEW.approved_by = NEW.generated_by OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.approved_by, NEW.study_id)
            OR NEW.manifest_canonical::jsonb IS DISTINCT FROM NEW.manifest::jsonb
            OR encode(digest(NEW.manifest_canonical, 'sha256'), 'hex') <> NEW.manifest_sha256 THEN
            RAISE EXCEPTION 'study build requires independent approval of intact lifecycle hashes';
        END IF;
    ELSIF OLD.status = 'approved' THEN
        IF NEW.status <> 'superseded' OR NEW.superseded_at IS NULL
            OR NEW.approved_by IS DISTINCT FROM OLD.approved_by OR NEW.approved_at IS DISTINCT FROM OLD.approved_at THEN
            RAISE EXCEPTION 'approved study build may only transition to superseded';
        END IF;
    ELSE
        RAISE EXCEPTION 'superseded study build is immutable';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER study_build_releases_protected
BEFORE INSERT OR UPDATE OR DELETE ON study_build_releases
FOR EACH ROW EXECUTE FUNCTION protect_study_build_evidence_v2();

CREATE OR REPLACE FUNCTION clinic_regulated_grant_assignment_valid(
    candidate_user bigint, target_study bigint, target_site bigint, target_scope text
) RETURNS boolean AS $$
DECLARE required_feature text;
BEGIN
    required_feature := CASE target_scope
        WHEN 'pv.case' THEN 'ctr_pv' WHEN 'pv.transmit' THEN 'e2b_r3'
        WHEN 'rtms.blinded' THEN 'rtms' WHEN 'rtms.unblinded' THEN 'rtms'
        WHEN 'imp.supply' THEN 'imp_accountability'
        WHEN 'mdr.vigilance' THEN 'mdr' WHEN 'ivdr.laboratory' THEN 'ivdr'
        ELSE NULL
    END;
    RETURN required_feature IS NOT NULL
      AND EXISTS (
          SELECT 1 FROM users target JOIN studies study ON study.id = target_study AND study.tenant_id = target.tenant_id
          WHERE target.id = candidate_user AND target.status = 'active'
      )
      AND (target_site IS NULL OR EXISTS (SELECT 1 FROM study_sites site WHERE site.id = target_site AND site.study_id = target_study))
      AND NOT (target_scope IN ('pv.transmit','rtms.unblinded') AND target_site IS NOT NULL)
      AND EXISTS (
          SELECT 1 FROM regulated_study_profiles profile
          WHERE profile.study_id = target_study AND profile.status = 'active'
            AND profile.activated_by IS NOT NULL AND profile.activated_by <> profile.configured_by
            AND profile.activated_at IS NOT NULL
            AND profile.features::jsonb->required_feature = 'true'::jsonb
      )
      AND EXISTS (
          SELECT 1 FROM study_memberships membership
          WHERE membership.study_id = target_study AND membership.user_id = candidate_user
            AND membership.is_active IS TRUE AND membership.training_confirmed_at IS NOT NULL
            AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
            AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
            AND ((target_site IS NULL AND membership.study_site_id IS NULL)
                OR (target_site IS NOT NULL AND (membership.study_site_id IS NULL OR membership.study_site_id = target_site)))
            AND CASE target_scope
                WHEN 'pv.case' THEN membership.role IN ('safety_officer','investigator','study_coordinator')
                WHEN 'pv.transmit' THEN membership.role = 'safety_officer'
                WHEN 'rtms.blinded' THEN membership.role IN ('investigator','study_coordinator')
                WHEN 'rtms.unblinded' THEN membership.role IN ('safety_officer','sponsor_admin')
                WHEN 'imp.supply' THEN membership.role IN ('safety_officer','sponsor_admin','study_coordinator','investigator')
                WHEN 'mdr.vigilance' THEN membership.role IN ('safety_officer','investigator')
                WHEN 'ivdr.laboratory' THEN membership.role IN ('safety_officer','investigator','study_coordinator','data_manager')
                ELSE FALSE
            END
            AND NOT EXISTS (
                SELECT 1 FROM access_review_items review_item
                JOIN access_review_campaigns campaign ON campaign.id = review_item.access_review_campaign_id
                WHERE review_item.study_membership_id = membership.id AND review_item.decision = 'pending'
                  AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP
            )
      );
END;
$$ LANGUAGE plpgsql STABLE;

CREATE OR REPLACE FUNCTION protect_regulated_access_grant_lifecycle_v2()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'regulated access grants are append-only';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'pending' OR NEW.is_active IS TRUE OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
            OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.training_confirmed_by IS NOT NULL
            OR NEW.training_confirmed_at IS NOT NULL OR NEW.granted_by IS NOT NULL
            OR NEW.approval_evidence_sha256 IS NOT NULL OR NEW.revoked_by IS NOT NULL OR NEW.revoked_at IS NOT NULL
            OR NEW.revocation_reason IS NOT NULL OR NEW.revocation_evidence_sha256 IS NOT NULL OR NEW.expired_at IS NOT NULL
            OR NEW.superseded_by_grant_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.requested_by, NEW.study_id)
            OR NOT clinic_regulated_grant_assignment_valid(NEW.user_id, NEW.study_id, NEW.study_site_id, NEW.scope)
            OR (NEW.expires_at IS NOT NULL AND NEW.expires_at <= CURRENT_TIMESTAMP)
            OR (NEW.previous_grant_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM regulated_access_grants previous
                WHERE previous.id = NEW.previous_grant_id AND previous.study_id = NEW.study_id
                  AND previous.user_id = NEW.user_id AND previous.study_site_id IS NOT DISTINCT FROM NEW.study_site_id
                  AND previous.scope = NEW.scope AND previous.status IN ('active','expired')
            )) THEN
            RAISE EXCEPTION 'regulated grant must start as a valid attributed pending request';
        END IF;
        RETURN NEW;
    END IF;
    IF NEW.study_id <> OLD.study_id OR NEW.user_id <> OLD.user_id
        OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id OR NEW.scope <> OLD.scope
        OR NEW.training_evidence_reference <> OLD.training_evidence_reference
        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at OR NEW.requested_by IS DISTINCT FROM OLD.requested_by
        OR NEW.requested_at <> OLD.requested_at OR NEW.previous_grant_id IS DISTINCT FROM OLD.previous_grant_id THEN
        RAISE EXCEPTION 'regulated access grant request is immutable';
    END IF;
    IF OLD.status = 'pending' AND NEW.status = 'active' THEN
        IF NEW.is_active IS NOT TRUE OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL
            OR NEW.training_confirmed_by IS DISTINCT FROM NEW.approved_by OR NEW.training_confirmed_at IS NULL
            OR NEW.granted_by IS DISTINCT FROM NEW.approved_by OR NEW.approved_by IN (NEW.requested_by, NEW.user_id)
            OR NEW.approval_evidence_sha256 IS NULL OR NEW.revoked_by IS NOT NULL OR NEW.expired_at IS NOT NULL
            OR NEW.superseded_by_grant_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.approved_by, NEW.study_id)
            OR NOT clinic_regulated_grant_assignment_valid(NEW.user_id, NEW.study_id, NEW.study_site_id, NEW.scope)
            OR (NEW.expires_at IS NOT NULL AND NEW.expires_at <= NEW.approved_at)
            OR (NEW.previous_grant_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM regulated_access_grants previous
                WHERE previous.id = NEW.previous_grant_id AND previous.status IN ('expired','superseded')
            ))
            OR NOT EXISTS (
                SELECT 1 FROM regulated_access_grant_events event
                WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'approved'
                  AND event.actor_id = NEW.approved_by AND event.reauthenticated_at IS NOT NULL
                  AND event.occurred_at = NEW.approved_at AND event.evidence_sha256 = NEW.approval_evidence_sha256
            ) THEN RAISE EXCEPTION 'regulated grant activation requires a matching independent event'; END IF;
    ELSIF OLD.status = 'active' AND NEW.status = 'revoked' THEN
        IF NEW.is_active IS TRUE OR NEW.revoked_by IS NULL OR NEW.revoked_at IS NULL OR NEW.revoked_by = NEW.user_id
            OR NEW.revocation_reason IS NULL OR NEW.revocation_evidence_sha256 IS NULL
            OR NOT clinic_regulated_actor_can_manage(NEW.revoked_by, NEW.study_id)
            OR NOT EXISTS (
                SELECT 1 FROM regulated_access_grant_events event
                WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'revoked'
                  AND event.actor_id = NEW.revoked_by AND event.reauthenticated_at IS NOT NULL
                  AND event.occurred_at = NEW.revoked_at AND event.evidence_sha256 = NEW.revocation_evidence_sha256
            ) THEN RAISE EXCEPTION 'grant revocation requires a matching reauthenticated event'; END IF;
    ELSIF OLD.status = 'active' AND NEW.status = 'expired' THEN
        IF NEW.is_active IS TRUE OR NEW.expired_at IS NULL OR NEW.expires_at IS NULL OR NEW.expires_at > NEW.expired_at
            OR NOT EXISTS (
                SELECT 1 FROM regulated_access_grant_events event
                WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'expired'
                  AND event.actor_id IS NULL AND event.occurred_at = NEW.expired_at
            ) THEN RAISE EXCEPTION 'grant expiry requires a matching immutable event'; END IF;
    ELSIF OLD.status = 'active' AND NEW.status = 'superseded' THEN
        IF NEW.is_active IS TRUE OR NEW.superseded_by_grant_id IS NULL OR NEW.superseded_at IS NULL
            OR NOT EXISTS (
                SELECT 1 FROM regulated_access_grants successor
                WHERE successor.id = NEW.superseded_by_grant_id AND successor.previous_grant_id = NEW.id
                  AND successor.status = 'pending' AND successor.study_id = NEW.study_id
            ) OR NOT EXISTS (
                SELECT 1 FROM regulated_access_grant_events event
                WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'superseded'
                  AND event.related_grant_id = NEW.superseded_by_grant_id AND event.occurred_at = NEW.superseded_at
                  AND event.actor_id IS NOT NULL AND event.reauthenticated_at IS NOT NULL
            ) THEN RAISE EXCEPTION 'grant supersession requires a matching renewal event'; END IF;
    ELSE
        RAISE EXCEPTION 'invalid regulated grant lifecycle transition';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER regulated_access_grants_controlled_lifecycle
BEFORE INSERT OR UPDATE OR DELETE ON regulated_access_grants
FOR EACH ROW EXECUTE FUNCTION protect_regulated_access_grant_lifecycle_v2();

CREATE OR REPLACE FUNCTION clinic_validate_regulated_grant_event()
RETURNS trigger AS $$
DECLARE previous_event regulated_access_grant_events%ROWTYPE;
DECLARE grant_record regulated_access_grants%ROWTYPE;
DECLARE document jsonb;
BEGIN
    SELECT * INTO grant_record FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id;
    SELECT * INTO previous_event FROM regulated_access_grant_events
        WHERE regulated_access_grant_id = NEW.regulated_access_grant_id ORDER BY sequence DESC LIMIT 1;
    document := NEW.payload::jsonb;
    IF grant_record.id IS NULL OR grant_record.study_id <> NEW.study_id
        OR NEW.sequence <> COALESCE(previous_event.sequence + 1, 1)
        OR NEW.previous_event_sha256 IS DISTINCT FROM previous_event.payload_sha256
        OR NEW.event_type NOT IN ('requested','renewal_requested','approved','revoked','expired','superseded')
        OR NEW.reason IS NULL OR btrim(NEW.reason) = '' OR NEW.evidence_reference IS NULL OR btrim(NEW.evidence_reference) = ''
        OR NEW.evidence_sha256 !~ '^[0-9a-f]{64}$' OR NEW.payload_sha256 !~ '^[0-9a-f]{64}$'
        OR encode(digest(NEW.payload, 'sha256'), 'hex') <> NEW.payload_sha256
        OR document->>'contract' <> 'clinic-regulated-access-grant-event.v1'
        OR (document->>'grant_id')::bigint <> NEW.regulated_access_grant_id
        OR (document->>'study_id')::bigint <> NEW.study_id OR (document->>'sequence')::integer <> NEW.sequence
        OR document->>'event_type' <> NEW.event_type OR document->>'evidence_sha256' <> NEW.evidence_sha256
        OR NULLIF(document->>'related_grant_id', '')::bigint IS DISTINCT FROM NEW.related_grant_id
        OR NULLIF(document->>'actor_id', '')::bigint IS DISTINCT FROM NEW.actor_id
        OR COALESCE((document->>'reauthenticated')::boolean, FALSE) <> (NEW.reauthenticated_at IS NOT NULL)
        OR (document->>'reason_sha256') <> encode(digest(NEW.reason, 'sha256'), 'hex') THEN
        RAISE EXCEPTION 'invalid regulated grant event chain or payload';
    END IF;
    IF NEW.event_type = 'requested' AND (NEW.sequence <> 1 OR grant_record.previous_grant_id IS NOT NULL
        OR NEW.actor_id IS NULL OR NEW.reauthenticated_at IS NOT NULL
        OR NOT clinic_regulated_actor_can_manage(NEW.actor_id, NEW.study_id)) THEN
        RAISE EXCEPTION 'invalid initial grant request event';
    ELSIF NEW.event_type = 'renewal_requested' AND (NEW.sequence <> 1 OR grant_record.previous_grant_id IS NULL
        OR NEW.related_grant_id IS DISTINCT FROM grant_record.previous_grant_id OR NEW.actor_id IS NULL
        OR NEW.reauthenticated_at IS NULL OR NOT clinic_regulated_actor_can_manage(NEW.actor_id, NEW.study_id)) THEN
        RAISE EXCEPTION 'invalid renewal request event';
    ELSIF NEW.event_type = 'approved' AND (grant_record.status <> 'pending' OR COALESCE(previous_event.event_type, '') NOT IN ('requested','renewal_requested')
        OR NEW.actor_id IS NULL OR NEW.actor_id IN (grant_record.requested_by, grant_record.user_id)
        OR NEW.reauthenticated_at IS NULL OR NOT clinic_regulated_actor_can_manage(NEW.actor_id, NEW.study_id)) THEN
        RAISE EXCEPTION 'invalid independent approval event';
    ELSIF NEW.event_type = 'revoked' AND (grant_record.status <> 'active' OR NEW.actor_id IS NULL
        OR NEW.actor_id = grant_record.user_id OR NEW.reauthenticated_at IS NULL
        OR NOT clinic_regulated_actor_can_manage(NEW.actor_id, NEW.study_id)) THEN
        RAISE EXCEPTION 'invalid revocation event';
    ELSIF NEW.event_type = 'expired' AND (grant_record.status <> 'active' OR NEW.actor_id IS NOT NULL
        OR NEW.reauthenticated_at IS NOT NULL OR grant_record.expires_at IS NULL OR grant_record.expires_at > NEW.occurred_at) THEN
        RAISE EXCEPTION 'invalid expiry event';
    ELSIF NEW.event_type = 'superseded' AND (grant_record.status <> 'active' OR NEW.actor_id IS NULL
        OR NEW.reauthenticated_at IS NULL OR NOT clinic_regulated_actor_can_manage(NEW.actor_id, NEW.study_id)
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grants successor WHERE successor.id = NEW.related_grant_id
            AND successor.previous_grant_id = grant_record.id AND successor.status = 'pending')) THEN
        RAISE EXCEPTION 'invalid supersession event';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION clinic_apply_regulated_grant_event()
RETURNS trigger AS $$
BEGIN
    IF NEW.event_type = 'approved' THEN
        UPDATE regulated_access_grants SET status = 'active', is_active = TRUE,
            training_confirmed_at = NEW.occurred_at, training_confirmed_by = NEW.actor_id,
            approved_by = NEW.actor_id, approved_at = NEW.occurred_at, granted_by = NEW.actor_id,
            approval_evidence_sha256 = NEW.evidence_sha256, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id;
    ELSIF NEW.event_type = 'revoked' THEN
        UPDATE regulated_access_grants SET status = 'revoked', is_active = FALSE,
            revoked_by = NEW.actor_id, revoked_at = NEW.occurred_at, revocation_reason = NEW.reason,
            revocation_evidence_sha256 = NEW.evidence_sha256, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id;
    ELSIF NEW.event_type = 'expired' THEN
        UPDATE regulated_access_grants SET status = 'expired', is_active = FALSE,
            expired_at = NEW.occurred_at, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id;
    ELSIF NEW.event_type = 'superseded' THEN
        UPDATE regulated_access_grants SET status = 'superseded', is_active = FALSE,
            superseded_by_grant_id = NEW.related_grant_id, superseded_at = NEW.occurred_at,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER regulated_access_grant_events_validate
BEFORE INSERT ON regulated_access_grant_events FOR EACH ROW EXECUTE FUNCTION clinic_validate_regulated_grant_event();
CREATE TRIGGER regulated_access_grant_events_apply
AFTER INSERT ON regulated_access_grant_events FOR EACH ROW EXECUTE FUNCTION clinic_apply_regulated_grant_event();
CREATE TRIGGER regulated_access_grant_events_append_only
BEFORE UPDATE OR DELETE ON regulated_access_grant_events FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
SQL;
    }

    private function sqliteControlsSql(): string
    {
        return <<<'SQL'
CREATE VIEW clinic_regulated_trust_managers AS
SELECT DISTINCT membership.study_id, actor.id AS user_id
FROM users actor
JOIN studies study ON study.tenant_id = actor.tenant_id
JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
WHERE actor.status = 'active' AND membership.study_site_id IS NULL AND membership.is_active = 1
  AND membership.role IN ('sponsor_admin','data_manager') AND membership.training_confirmed_at IS NOT NULL
  AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
  AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
  AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
      ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
      AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP);

CREATE VIEW clinic_regulated_current_scope_assignments AS
SELECT DISTINCT membership.study_id, membership.user_id, membership.study_site_id, scope_map.scope
FROM study_memberships membership
JOIN users target ON target.id = membership.user_id
JOIN studies study ON study.id = membership.study_id AND study.tenant_id = target.tenant_id
JOIN regulated_study_profiles profile ON profile.study_id = membership.study_id AND profile.status = 'active'
JOIN (
    SELECT 'pv.case' scope, 'ctr_pv' feature UNION ALL SELECT 'pv.transmit','e2b_r3'
    UNION ALL SELECT 'rtms.blinded','rtms' UNION ALL SELECT 'rtms.unblinded','rtms'
    UNION ALL SELECT 'imp.supply','imp_accountability' UNION ALL SELECT 'mdr.vigilance','mdr'
    UNION ALL SELECT 'ivdr.laboratory','ivdr'
) scope_map ON json_extract(profile.features, '$.' || scope_map.feature) = 1
WHERE target.status = 'active' AND membership.is_active = 1 AND membership.training_confirmed_at IS NOT NULL
  AND profile.activated_by IS NOT NULL AND profile.activated_by <> profile.configured_by AND profile.activated_at IS NOT NULL
  AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
  AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
  AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
      ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
      AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
  AND CASE scope_map.scope
      WHEN 'pv.case' THEN membership.role IN ('safety_officer','investigator','study_coordinator')
      WHEN 'pv.transmit' THEN membership.role = 'safety_officer' AND membership.study_site_id IS NULL
      WHEN 'rtms.blinded' THEN membership.role IN ('investigator','study_coordinator')
      WHEN 'rtms.unblinded' THEN membership.role IN ('safety_officer','sponsor_admin') AND membership.study_site_id IS NULL
      WHEN 'imp.supply' THEN membership.role IN ('safety_officer','sponsor_admin','study_coordinator','investigator')
      WHEN 'mdr.vigilance' THEN membership.role IN ('safety_officer','investigator')
      WHEN 'ivdr.laboratory' THEN membership.role IN ('safety_officer','investigator','study_coordinator','data_manager')
      ELSE 0 END;

CREATE TRIGGER regulated_profile_v2_insert
BEFORE INSERT ON regulated_study_profiles
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.status <> 'draft' OR NEW.configured_by IS NULL
        OR NEW.activated_by IS NOT NULL OR NEW.activated_at IS NOT NULL OR NEW.superseded_at IS NOT NULL
        OR NEW.version <> COALESCE((SELECT MAX(version) + 1 FROM regulated_study_profiles WHERE study_id = NEW.study_id), 1)
        OR NOT EXISTS (
            SELECT 1 FROM users actor JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = actor.tenant_id
            JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
            WHERE actor.id = NEW.configured_by AND actor.status = 'active' AND membership.study_site_id IS NULL
              AND membership.is_active = 1 AND membership.role IN ('sponsor_admin','data_manager')
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (SELECT 1 FROM access_review_items item
                  JOIN access_review_campaigns campaign ON campaign.id = item.access_review_campaign_id
                  WHERE item.study_membership_id = membership.id AND item.decision = 'pending'
                    AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        )
        OR NEW.profile_code NOT IN ('A','B','C','D','MIXED') OR json_valid(NEW.features) <> 1
        OR json_type(NEW.features) <> 'object'
        OR (SELECT COUNT(*) FROM json_each(NEW.features)) <> 6
        OR EXISTS (SELECT 1 FROM json_each(NEW.features) feature
            WHERE feature.key NOT IN ('ctr_pv','e2b_r3','rtms','imp_accountability','mdr','ivdr')
               OR feature.type NOT IN ('true','false'))
        OR EXISTS (SELECT 1 FROM (SELECT 'ctr_pv' key UNION ALL SELECT 'e2b_r3' UNION ALL SELECT 'rtms'
            UNION ALL SELECT 'imp_accountability' UNION ALL SELECT 'mdr' UNION ALL SELECT 'ivdr') required
            WHERE json_type(NEW.features, '$.' || required.key) IS NULL)
        OR (json_extract(NEW.features,'$.e2b_r3') = 1 AND json_extract(NEW.features,'$.ctr_pv') <> 1)
        OR (json_extract(NEW.features,'$.rtms') = 1 AND json_extract(NEW.features,'$.ctr_pv') <> 1)
        OR (json_extract(NEW.features,'$.imp_accountability') = 1 AND json_extract(NEW.features,'$.ctr_pv') <> 1)
        OR (NEW.profile_code = 'A' AND EXISTS (SELECT 1 FROM json_each(NEW.features) WHERE value = 1))
        OR (NEW.profile_code = 'B' AND (json_extract(NEW.features,'$.ctr_pv') <> 1
            OR json_extract(NEW.features,'$.mdr') <> 0 OR json_extract(NEW.features,'$.ivdr') <> 0))
        OR (NEW.profile_code = 'C' AND (json_extract(NEW.features,'$.mdr') <> 1
            OR json_extract(NEW.features,'$.ctr_pv') <> 0 OR json_extract(NEW.features,'$.e2b_r3') <> 0
            OR json_extract(NEW.features,'$.rtms') <> 0 OR json_extract(NEW.features,'$.imp_accountability') <> 0
            OR json_extract(NEW.features,'$.ivdr') <> 0))
        OR (NEW.profile_code = 'D' AND (json_extract(NEW.features,'$.ivdr') <> 1
            OR json_extract(NEW.features,'$.ctr_pv') <> 0 OR json_extract(NEW.features,'$.e2b_r3') <> 0
            OR json_extract(NEW.features,'$.rtms') <> 0 OR json_extract(NEW.features,'$.imp_accountability') <> 0
            OR json_extract(NEW.features,'$.mdr') <> 0))
        THEN RAISE(ABORT, 'regulated profile must start as a valid attributed sequential draft') END;
END;

CREATE TRIGGER regulated_profile_v2_update
BEFORE UPDATE ON regulated_study_profiles
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.study_id <> OLD.study_id OR NEW.version <> OLD.version
        OR NEW.profile_code <> OLD.profile_code OR json(NEW.features) <> json(OLD.features)
        OR NEW.configured_by IS NOT OLD.configured_by
        THEN RAISE(ABORT, 'regulated profile definition is immutable') END;
    SELECT CASE WHEN OLD.status = 'draft' AND (NEW.status <> 'active' OR NEW.activated_by IS NULL
        OR NEW.activated_at IS NULL OR NEW.activated_by = NEW.configured_by OR NEW.superseded_at IS NOT NULL
        OR NOT EXISTS (
            SELECT 1 FROM users actor JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = actor.tenant_id
            JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
            WHERE actor.id = NEW.activated_by AND actor.status = 'active' AND membership.study_site_id IS NULL
              AND membership.is_active = 1 AND membership.role IN ('sponsor_admin','data_manager')
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (SELECT 1 FROM access_review_items item
                  JOIN access_review_campaigns campaign ON campaign.id = item.access_review_campaign_id
                  WHERE item.study_membership_id = membership.id AND item.decision = 'pending'
                    AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        )) THEN RAISE(ABORT, 'regulated profile activation requires an independent current manager') END;
    SELECT CASE WHEN OLD.status = 'active' AND (NEW.status <> 'superseded' OR NEW.superseded_at IS NULL
        OR NEW.activated_by IS NOT OLD.activated_by OR NEW.activated_at IS NOT OLD.activated_at
        OR NOT EXISTS (SELECT 1 FROM regulated_study_profiles successor WHERE successor.study_id = OLD.study_id
            AND successor.status = 'draft' AND successor.version > OLD.version))
        THEN RAISE(ABORT, 'active regulated profile requires a newer draft before supersession') END;
    SELECT CASE WHEN OLD.status = 'superseded'
        THEN RAISE(ABORT, 'superseded regulated profile is immutable') END;
END;
CREATE TRIGGER regulated_profile_v2_delete BEFORE DELETE ON regulated_study_profiles
BEGIN SELECT RAISE(ABORT, 'regulated study profiles are append-only'); END;

CREATE TRIGGER study_build_v2_insert
BEFORE INSERT ON study_build_releases
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.status <> 'draft' OR NEW.generated_by IS NULL OR NEW.approved_by IS NOT NULL
        OR NEW.approved_at IS NOT NULL OR NEW.superseded_at IS NOT NULL
        OR NEW.version <> COALESCE((SELECT MAX(version) + 1 FROM study_build_releases WHERE study_id = NEW.study_id), 1)
        OR NEW.manifest_canonical IS NULL OR json_valid(NEW.manifest) <> 1 OR json_valid(NEW.manifest_canonical) <> 1
        OR clinic_sha256(NEW.manifest_canonical) <> NEW.manifest_sha256
        OR EXISTS (SELECT 1 FROM json_tree(NEW.manifest) source LEFT JOIN json_tree(NEW.manifest_canonical) canonical
            ON canonical.fullkey = source.fullkey WHERE canonical.fullkey IS NULL OR canonical.type <> source.type
            OR COALESCE(CAST(canonical.atom AS TEXT),'') <> COALESCE(CAST(source.atom AS TEXT),''))
        OR EXISTS (SELECT 1 FROM json_tree(NEW.manifest_canonical) canonical LEFT JOIN json_tree(NEW.manifest) source
            ON source.fullkey = canonical.fullkey WHERE source.fullkey IS NULL)
        OR NOT EXISTS (
            SELECT 1 FROM users actor JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = actor.tenant_id
            JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
            WHERE actor.id = NEW.generated_by AND actor.status = 'active' AND membership.study_site_id IS NULL
              AND membership.is_active = 1 AND membership.role IN ('sponsor_admin','data_manager')
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
                  ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
                  AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        ) OR (NEW.regulated_profile_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM regulated_study_profiles profile
            WHERE profile.id = NEW.regulated_profile_id AND profile.study_id = NEW.study_id AND profile.status = 'active'))
        THEN RAISE(ABORT, 'study build must start as an intact attributed sequential draft') END;
END;

CREATE TRIGGER study_build_v2_update
BEFORE UPDATE ON study_build_releases
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.uuid <> OLD.uuid OR NEW.study_id <> OLD.study_id
        OR NEW.regulated_profile_id IS NOT OLD.regulated_profile_id
        OR NEW.protocol_amendment_id IS NOT OLD.protocol_amendment_id OR NEW.version <> OLD.version
        OR NEW.protocol_version <> OLD.protocol_version OR json(NEW.manifest) <> json(OLD.manifest)
        OR NEW.manifest_canonical <> OLD.manifest_canonical OR NEW.manifest_sha256 <> OLD.manifest_sha256
        OR NEW.generated_by IS NOT OLD.generated_by
        THEN RAISE(ABORT, 'study build definition is immutable') END;
    SELECT CASE WHEN OLD.status = 'draft' AND (NEW.status <> 'approved' OR NEW.approved_by IS NULL
        OR NEW.approved_at IS NULL OR NEW.approved_by = NEW.generated_by OR NEW.superseded_at IS NOT NULL
        OR clinic_sha256(NEW.manifest_canonical) <> NEW.manifest_sha256
        OR NOT EXISTS (
            SELECT 1 FROM users actor JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = actor.tenant_id
            JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
            WHERE actor.id = NEW.approved_by AND actor.status = 'active' AND membership.study_site_id IS NULL
              AND membership.is_active = 1 AND membership.role IN ('sponsor_admin','data_manager')
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
                  ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
                  AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        )) THEN RAISE(ABORT, 'study build requires independent approval of intact lifecycle hashes') END;
    SELECT CASE WHEN OLD.status = 'approved' AND (NEW.status <> 'superseded' OR NEW.superseded_at IS NULL
        OR NEW.approved_by IS NOT OLD.approved_by OR NEW.approved_at IS NOT OLD.approved_at)
        THEN RAISE(ABORT, 'approved study build may only transition to superseded') END;
    SELECT CASE WHEN OLD.status = 'superseded'
        THEN RAISE(ABORT, 'superseded study build is immutable') END;
END;
CREATE TRIGGER study_build_v2_delete BEFORE DELETE ON study_build_releases
BEGIN SELECT RAISE(ABORT, 'study build releases are append-only'); END;

CREATE TRIGGER regulated_grant_v2_insert
BEFORE INSERT ON regulated_access_grants
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.status <> 'pending' OR NEW.is_active <> 0 OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
        OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.training_confirmed_by IS NOT NULL
        OR NEW.training_confirmed_at IS NOT NULL OR NEW.granted_by IS NOT NULL OR NEW.approval_evidence_sha256 IS NOT NULL
        OR NEW.revoked_by IS NOT NULL OR NEW.revoked_at IS NOT NULL OR NEW.revocation_reason IS NOT NULL
        OR NEW.revocation_evidence_sha256 IS NOT NULL OR NEW.expired_at IS NOT NULL
        OR NEW.superseded_by_grant_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
        OR NEW.scope NOT IN ('pv.case','pv.transmit','rtms.blinded','rtms.unblinded','imp.supply','mdr.vigilance','ivdr.laboratory')
        OR (NEW.expires_at IS NOT NULL AND NEW.expires_at <= CURRENT_TIMESTAMP)
        OR NOT EXISTS (
            SELECT 1 FROM users actor JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = actor.tenant_id
            JOIN study_memberships membership ON membership.study_id = study.id AND membership.user_id = actor.id
            WHERE actor.id = NEW.requested_by AND actor.status = 'active' AND membership.study_site_id IS NULL
              AND membership.is_active = 1 AND membership.role IN ('sponsor_admin','data_manager')
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
                  ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
                  AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        ) OR NOT EXISTS (
            SELECT 1 FROM users target JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = target.tenant_id
            WHERE target.id = NEW.user_id AND target.status = 'active'
        ) OR (NEW.study_site_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM study_sites site
            WHERE site.id = NEW.study_site_id AND site.study_id = NEW.study_id))
        OR (NEW.scope IN ('pv.transmit','rtms.unblinded') AND NEW.study_site_id IS NOT NULL)
        OR NOT EXISTS (
            SELECT 1 FROM regulated_study_profiles profile WHERE profile.study_id = NEW.study_id AND profile.status = 'active'
              AND profile.activated_by IS NOT NULL AND profile.activated_by <> profile.configured_by AND profile.activated_at IS NOT NULL
              AND json_extract(profile.features, '$.' || CASE NEW.scope
                  WHEN 'pv.case' THEN 'ctr_pv' WHEN 'pv.transmit' THEN 'e2b_r3'
                  WHEN 'rtms.blinded' THEN 'rtms' WHEN 'rtms.unblinded' THEN 'rtms'
                  WHEN 'imp.supply' THEN 'imp_accountability' WHEN 'mdr.vigilance' THEN 'mdr'
                  WHEN 'ivdr.laboratory' THEN 'ivdr' END) = 1
        ) OR NOT EXISTS (
            SELECT 1 FROM study_memberships membership WHERE membership.study_id = NEW.study_id
              AND membership.user_id = NEW.user_id AND membership.is_active = 1 AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND ((NEW.study_site_id IS NULL AND membership.study_site_id IS NULL)
                  OR (NEW.study_site_id IS NOT NULL AND (membership.study_site_id IS NULL OR membership.study_site_id = NEW.study_site_id)))
              AND CASE NEW.scope
                  WHEN 'pv.case' THEN membership.role IN ('safety_officer','investigator','study_coordinator')
                  WHEN 'pv.transmit' THEN membership.role = 'safety_officer'
                  WHEN 'rtms.blinded' THEN membership.role IN ('investigator','study_coordinator')
                  WHEN 'rtms.unblinded' THEN membership.role IN ('safety_officer','sponsor_admin')
                  WHEN 'imp.supply' THEN membership.role IN ('safety_officer','sponsor_admin','study_coordinator','investigator')
                  WHEN 'mdr.vigilance' THEN membership.role IN ('safety_officer','investigator')
                  WHEN 'ivdr.laboratory' THEN membership.role IN ('safety_officer','investigator','study_coordinator','data_manager')
                  ELSE 0 END
              AND NOT EXISTS (SELECT 1 FROM access_review_items item JOIN access_review_campaigns campaign
                  ON campaign.id = item.access_review_campaign_id WHERE item.study_membership_id = membership.id
                  AND item.decision = 'pending' AND campaign.status = 'open' AND campaign.due_at < CURRENT_TIMESTAMP)
        ) OR (NEW.previous_grant_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM regulated_access_grants previous WHERE previous.id = NEW.previous_grant_id
              AND previous.study_id = NEW.study_id AND previous.user_id = NEW.user_id
              AND previous.study_site_id IS NEW.study_site_id AND previous.scope = NEW.scope
              AND previous.status IN ('active','expired')
        )) THEN RAISE(ABORT, 'regulated grant must start as a valid attributed pending request') END;
END;

CREATE TRIGGER regulated_grant_v2_update
BEFORE UPDATE ON regulated_access_grants
FOR EACH ROW BEGIN
    SELECT CASE WHEN NEW.study_id <> OLD.study_id OR NEW.user_id <> OLD.user_id
        OR NEW.study_site_id IS NOT OLD.study_site_id OR NEW.scope <> OLD.scope
        OR NEW.training_evidence_reference <> OLD.training_evidence_reference
        OR NEW.expires_at IS NOT OLD.expires_at OR NEW.requested_by IS NOT OLD.requested_by
        OR NEW.requested_at <> OLD.requested_at OR NEW.previous_grant_id IS NOT OLD.previous_grant_id
        THEN RAISE(ABORT, 'regulated access grant request is immutable') END;
    SELECT CASE WHEN OLD.status = 'pending' AND NEW.status = 'active' AND (
        NEW.is_active <> 1 OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL
        OR NEW.training_confirmed_by IS NOT NEW.approved_by OR NEW.training_confirmed_at IS NULL
        OR NEW.granted_by IS NOT NEW.approved_by OR NEW.approved_by IN (NEW.requested_by,NEW.user_id)
        OR NEW.approval_evidence_sha256 IS NULL OR NEW.revoked_by IS NOT NULL OR NEW.expired_at IS NOT NULL
        OR NEW.superseded_by_grant_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
        OR (NEW.expires_at IS NOT NULL AND NEW.expires_at <= NEW.approved_at)
        OR (NEW.previous_grant_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM regulated_access_grants previous
            WHERE previous.id = NEW.previous_grant_id AND previous.status IN ('expired','superseded')))
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grant_events event
            WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'approved'
              AND event.actor_id = NEW.approved_by AND event.reauthenticated_at IS NOT NULL
              AND event.occurred_at = NEW.approved_at AND event.evidence_sha256 = NEW.approval_evidence_sha256)
        ) THEN RAISE(ABORT, 'regulated grant activation requires a matching independent event') END;
    SELECT CASE WHEN OLD.status = 'active' AND NEW.status = 'revoked' AND (
        NEW.is_active <> 0 OR NEW.revoked_by IS NULL OR NEW.revoked_at IS NULL OR NEW.revoked_by = NEW.user_id
        OR NEW.revocation_reason IS NULL OR NEW.revocation_evidence_sha256 IS NULL
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grant_events event
            WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'revoked'
              AND event.actor_id = NEW.revoked_by AND event.reauthenticated_at IS NOT NULL
              AND event.occurred_at = NEW.revoked_at AND event.evidence_sha256 = NEW.revocation_evidence_sha256)
        ) THEN RAISE(ABORT, 'grant revocation requires a matching reauthenticated event') END;
    SELECT CASE WHEN OLD.status = 'active' AND NEW.status = 'expired' AND (
        NEW.is_active <> 0 OR NEW.expired_at IS NULL OR NEW.expires_at IS NULL OR NEW.expires_at > NEW.expired_at
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grant_events event
            WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'expired'
              AND event.actor_id IS NULL AND event.occurred_at = NEW.expired_at)
        ) THEN RAISE(ABORT, 'grant expiry requires a matching immutable event') END;
    SELECT CASE WHEN OLD.status = 'active' AND NEW.status = 'superseded' AND (
        NEW.is_active <> 0 OR NEW.superseded_by_grant_id IS NULL OR NEW.superseded_at IS NULL
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grants successor WHERE successor.id = NEW.superseded_by_grant_id
            AND successor.previous_grant_id = NEW.id AND successor.status = 'pending' AND successor.study_id = NEW.study_id)
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grant_events event
            WHERE event.regulated_access_grant_id = NEW.id AND event.event_type = 'superseded'
              AND event.related_grant_id = NEW.superseded_by_grant_id AND event.occurred_at = NEW.superseded_at
              AND event.actor_id IS NOT NULL AND event.reauthenticated_at IS NOT NULL)
        ) THEN RAISE(ABORT, 'grant supersession requires a matching renewal event') END;
    SELECT CASE WHEN NOT ((OLD.status = 'pending' AND NEW.status = 'active')
        OR (OLD.status = 'active' AND NEW.status IN ('revoked','expired','superseded')))
        THEN RAISE(ABORT, 'invalid regulated grant lifecycle transition') END;
END;
CREATE TRIGGER regulated_grant_v2_delete BEFORE DELETE ON regulated_access_grants
BEGIN SELECT RAISE(ABORT, 'regulated access grants are append-only'); END;

CREATE TRIGGER regulated_grant_event_v2_insert
BEFORE INSERT ON regulated_access_grant_events
FOR EACH ROW BEGIN
    SELECT CASE WHEN NOT EXISTS (SELECT 1 FROM regulated_access_grants grant_record
            WHERE grant_record.id = NEW.regulated_access_grant_id AND grant_record.study_id = NEW.study_id)
        OR NEW.sequence <> COALESCE((SELECT MAX(sequence) + 1 FROM regulated_access_grant_events
            WHERE regulated_access_grant_id = NEW.regulated_access_grant_id), 1)
        OR NEW.previous_event_sha256 IS NOT (SELECT payload_sha256 FROM regulated_access_grant_events
            WHERE regulated_access_grant_id = NEW.regulated_access_grant_id ORDER BY sequence DESC LIMIT 1)
        OR NEW.event_type NOT IN ('requested','renewal_requested','approved','revoked','expired','superseded')
        OR trim(NEW.reason) = '' OR trim(NEW.evidence_reference) = ''
        OR length(NEW.evidence_sha256) <> 64 OR NEW.evidence_sha256 GLOB '*[^0-9a-f]*'
        OR length(NEW.payload_sha256) <> 64 OR NEW.payload_sha256 GLOB '*[^0-9a-f]*'
        OR clinic_sha256(NEW.payload) <> NEW.payload_sha256 OR json_valid(NEW.payload) <> 1
        OR json_extract(NEW.payload,'$.contract') <> 'clinic-regulated-access-grant-event.v1'
        OR json_extract(NEW.payload,'$.grant_id') <> NEW.regulated_access_grant_id
        OR json_extract(NEW.payload,'$.study_id') <> NEW.study_id OR json_extract(NEW.payload,'$.sequence') <> NEW.sequence
        OR json_extract(NEW.payload,'$.event_type') <> NEW.event_type
        OR json_extract(NEW.payload,'$.evidence_sha256') <> NEW.evidence_sha256
        OR json_extract(NEW.payload,'$.related_grant_id') IS NOT NEW.related_grant_id
        OR json_extract(NEW.payload,'$.actor_id') IS NOT NEW.actor_id
        OR json_extract(NEW.payload,'$.reauthenticated') <> CASE WHEN NEW.reauthenticated_at IS NULL THEN 0 ELSE 1 END
        OR json_extract(NEW.payload,'$.reason_sha256') <> clinic_sha256(NEW.reason)
        THEN RAISE(ABORT, 'invalid regulated grant event chain or payload') END;
    SELECT CASE WHEN NEW.event_type = 'requested' AND (NEW.sequence <> 1 OR NEW.actor_id IS NULL
        OR NEW.reauthenticated_at IS NOT NULL OR (SELECT previous_grant_id FROM regulated_access_grants
            WHERE id = NEW.regulated_access_grant_id) IS NOT NULL
        OR NOT EXISTS (SELECT 1 FROM clinic_regulated_trust_managers manager
            WHERE manager.study_id = NEW.study_id AND manager.user_id = NEW.actor_id))
        THEN RAISE(ABORT, 'invalid initial grant request event') END;
    SELECT CASE WHEN NEW.event_type = 'renewal_requested' AND (NEW.sequence <> 1 OR NEW.actor_id IS NULL
        OR NEW.reauthenticated_at IS NULL OR NEW.related_grant_id IS NOT (SELECT previous_grant_id
            FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id)
        OR NOT EXISTS (SELECT 1 FROM clinic_regulated_trust_managers manager
            WHERE manager.study_id = NEW.study_id AND manager.user_id = NEW.actor_id))
        THEN RAISE(ABORT, 'invalid renewal request event') END;
    SELECT CASE WHEN NEW.event_type = 'approved' AND (
        (SELECT status FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) <> 'pending'
        OR COALESCE((SELECT event_type FROM regulated_access_grant_events WHERE regulated_access_grant_id = NEW.regulated_access_grant_id
            ORDER BY sequence DESC LIMIT 1), '') NOT IN ('requested','renewal_requested')
        OR NEW.actor_id IS NULL OR NEW.reauthenticated_at IS NULL
        OR NEW.actor_id IN ((SELECT requested_by FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id),
            (SELECT user_id FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id))
        OR NOT EXISTS (SELECT 1 FROM clinic_regulated_trust_managers manager
            WHERE manager.study_id = NEW.study_id AND manager.user_id = NEW.actor_id)
        OR NOT EXISTS (SELECT 1 FROM regulated_access_grants grant_record
            JOIN clinic_regulated_current_scope_assignments assignment
              ON assignment.study_id = grant_record.study_id AND assignment.user_id = grant_record.user_id
             AND assignment.scope = grant_record.scope
            WHERE grant_record.id = NEW.regulated_access_grant_id
              AND ((grant_record.study_site_id IS NULL AND assignment.study_site_id IS NULL)
                OR (grant_record.study_site_id IS NOT NULL
                    AND (assignment.study_site_id IS NULL OR assignment.study_site_id = grant_record.study_site_id))))
        OR ((SELECT expires_at FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) IS NOT NULL
            AND (SELECT expires_at FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) <= NEW.occurred_at))
        THEN RAISE(ABORT, 'invalid independent approval event') END;
    SELECT CASE WHEN NEW.event_type = 'revoked' AND (
        (SELECT status FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) <> 'active'
        OR NEW.actor_id IS NULL OR NEW.reauthenticated_at IS NULL
        OR NEW.actor_id = (SELECT user_id FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id)
        OR NOT EXISTS (SELECT 1 FROM clinic_regulated_trust_managers manager
            WHERE manager.study_id = NEW.study_id AND manager.user_id = NEW.actor_id))
        THEN RAISE(ABORT, 'invalid revocation event') END;
    SELECT CASE WHEN NEW.event_type = 'expired' AND (
        (SELECT status FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) <> 'active'
        OR NEW.actor_id IS NOT NULL OR NEW.reauthenticated_at IS NOT NULL
        OR (SELECT expires_at FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) IS NULL
        OR (SELECT expires_at FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) > NEW.occurred_at)
        THEN RAISE(ABORT, 'invalid expiry event') END;
    SELECT CASE WHEN NEW.event_type = 'superseded' AND (
        (SELECT status FROM regulated_access_grants WHERE id = NEW.regulated_access_grant_id) <> 'active'
        OR NEW.actor_id IS NULL OR NEW.reauthenticated_at IS NULL
        OR NOT EXISTS (SELECT 1 FROM clinic_regulated_trust_managers manager
            WHERE manager.study_id = NEW.study_id AND manager.user_id = NEW.actor_id)
        OR NOT EXISTS (
            SELECT 1 FROM regulated_access_grants successor WHERE successor.id = NEW.related_grant_id
              AND successor.previous_grant_id = NEW.regulated_access_grant_id AND successor.status = 'pending'))
        THEN RAISE(ABORT, 'invalid supersession event') END;
END;

CREATE TRIGGER regulated_grant_event_v2_apply
AFTER INSERT ON regulated_access_grant_events
FOR EACH ROW BEGIN
    UPDATE regulated_access_grants SET status = 'active', is_active = 1,
        training_confirmed_at = NEW.occurred_at, training_confirmed_by = NEW.actor_id,
        approved_by = NEW.actor_id, approved_at = NEW.occurred_at, granted_by = NEW.actor_id,
        approval_evidence_sha256 = NEW.evidence_sha256, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id AND NEW.event_type = 'approved';
    UPDATE regulated_access_grants SET status = 'revoked', is_active = 0,
        revoked_by = NEW.actor_id, revoked_at = NEW.occurred_at, revocation_reason = NEW.reason,
        revocation_evidence_sha256 = NEW.evidence_sha256, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id AND NEW.event_type = 'revoked';
    UPDATE regulated_access_grants SET status = 'expired', is_active = 0,
        expired_at = NEW.occurred_at, updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id AND NEW.event_type = 'expired';
    UPDATE regulated_access_grants SET status = 'superseded', is_active = 0,
        superseded_by_grant_id = NEW.related_grant_id, superseded_at = NEW.occurred_at,
        updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.regulated_access_grant_id AND NEW.event_type = 'superseded';
END;
CREATE TRIGGER regulated_grant_event_v2_update BEFORE UPDATE ON regulated_access_grant_events
BEGIN SELECT RAISE(ABORT, 'regulated grant events are immutable'); END;
CREATE TRIGGER regulated_grant_event_v2_delete BEFORE DELETE ON regulated_access_grant_events
BEGIN SELECT RAISE(ABORT, 'regulated grant events are append-only'); END;
SQL;
    }

    private function legacyPostgresControlsSql(): string
    {
        return <<<'SQL'
CREATE OR REPLACE FUNCTION protect_regulated_access_grant_lifecycle()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status = 'pending' AND (NEW.is_active IS TRUE OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
            OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.training_confirmed_by IS NOT NULL
            OR NEW.training_confirmed_at IS NOT NULL) THEN
            RAISE EXCEPTION 'pending regulated grant cannot be active or pre-approved';
        END IF;
        IF NEW.status = 'active' AND (NEW.is_active IS NOT TRUE OR NEW.requested_by IS NULL OR NEW.requested_at IS NULL
            OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.training_confirmed_by IS NULL
            OR NEW.training_confirmed_at IS NULL OR NEW.training_confirmed_by <> NEW.approved_by
            OR NEW.approved_by = NEW.requested_by OR NEW.approved_by = NEW.user_id) THEN
            RAISE EXCEPTION 'active regulated grant requires independent approval';
        END IF;
        IF NEW.status NOT IN ('pending','active') THEN RAISE EXCEPTION 'unsupported regulated grant status'; END IF;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'regulated access grants are append-only'; END IF;
    IF NEW.study_id <> OLD.study_id OR NEW.user_id <> OLD.user_id
        OR NEW.study_site_id IS DISTINCT FROM OLD.study_site_id OR NEW.scope <> OLD.scope
        OR NEW.training_evidence_reference <> OLD.training_evidence_reference
        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at OR NEW.requested_by IS DISTINCT FROM OLD.requested_by
        OR NEW.requested_at <> OLD.requested_at THEN
        RAISE EXCEPTION 'regulated access grant request is immutable';
    END IF;
    IF OLD.status <> 'pending' OR NEW.status <> 'active' OR NEW.is_active IS NOT TRUE
        OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.training_confirmed_by IS NULL
        OR NEW.training_confirmed_at IS NULL OR NEW.training_confirmed_by <> NEW.approved_by
        OR NEW.approved_by = NEW.requested_by OR NEW.approved_by = NEW.user_id THEN
        RAISE EXCEPTION 'regulated access grant requires independent controlled activation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER regulated_access_grants_controlled_lifecycle
BEFORE INSERT OR UPDATE OR DELETE ON regulated_access_grants
FOR EACH ROW EXECUTE FUNCTION protect_regulated_access_grant_lifecycle();

CREATE OR REPLACE FUNCTION protect_regulated_profile_lifecycle()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'regulated study profiles are append-only'; END IF;
    IF NEW.study_id <> OLD.study_id OR NEW.version <> OLD.version OR NEW.profile_code <> OLD.profile_code
        OR NEW.features::text <> OLD.features::text OR NEW.configured_by IS DISTINCT FROM OLD.configured_by THEN
        RAISE EXCEPTION 'regulated profile definition is immutable';
    END IF;
    IF OLD.status = 'draft' AND (NEW.status <> 'active' OR NEW.activated_by IS NULL
        OR NEW.activated_at IS NULL OR NEW.superseded_at IS NOT NULL) THEN
        RAISE EXCEPTION 'draft regulated profile may only transition to independently activated';
    END IF;
    IF OLD.status = 'active' AND (NEW.status <> 'superseded' OR NEW.superseded_at IS NULL
        OR NEW.activated_by IS DISTINCT FROM OLD.activated_by OR NEW.activated_at IS DISTINCT FROM OLD.activated_at) THEN
        RAISE EXCEPTION 'active regulated profile may only transition to superseded';
    END IF;
    IF OLD.status = 'superseded' THEN RAISE EXCEPTION 'superseded regulated profile is immutable'; END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER regulated_study_profiles_controlled_lifecycle
BEFORE UPDATE OR DELETE ON regulated_study_profiles
FOR EACH ROW EXECUTE FUNCTION protect_regulated_profile_lifecycle();

CREATE OR REPLACE FUNCTION protect_study_build_evidence()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'study build releases are append-only'; END IF;
    IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at']
        IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_at','updated_at'] THEN
        RAISE EXCEPTION 'study build definition is immutable';
    END IF;
    IF NOT ((OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL)
        OR (OLD.status = 'approved' AND NEW.status = 'superseded' AND NEW.superseded_at IS NOT NULL)) THEN
        RAISE EXCEPTION 'invalid study build lifecycle transition';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER study_build_releases_protected
BEFORE UPDATE OR DELETE ON study_build_releases
FOR EACH ROW EXECUTE FUNCTION protect_study_build_evidence();
SQL;
    }
};
