<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regulated_device_incidents', function (Blueprint $table): void {
            $table->foreignId('execution_release_id')->nullable()->after('study_site_id')
                ->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->unique(['id', 'study_id', 'study_site_id'], 'reg_device_incident_scope_unique');
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_device_incident_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_mdr_safety_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('device_incident_id')->constrained('regulated_device_incidents')->restrictOnDelete();
            $table->foreignId('device_id')->constrained('regulated_devices')->restrictOnDelete();
            $table->foreignId('device_unit_id')->nullable()->constrained('regulated_device_units')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('version_type', 30);
            $table->string('classification', 40);
            $table->string('schema_version', 80)->default('clinic-mdr-safety.v1');
            $table->text('canonical_payload');
            $table->string('payload_sha256', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['device_incident_id', 'version'], 'reg_mdr_safety_version_unique');
            $table->unique(['id', 'study_id', 'study_site_id'], 'reg_mdr_safety_scope_unique');
            $table->index(['study_id', 'classification', 'recorded_at'], 'reg_mdr_safety_worklist_idx');
            $table->foreign(
                ['device_incident_id', 'study_id', 'study_site_id'],
                'reg_mdr_safety_incident_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_device_incidents')->restrictOnDelete();
            $table->foreign(
                ['device_id', 'study_id', 'study_site_id'],
                'reg_mdr_safety_device_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_devices')->restrictOnDelete();
            $table->foreign(
                ['device_unit_id', 'study_id', 'study_site_id'],
                'reg_mdr_safety_unit_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_device_units')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_mdr_safety_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        $this->dropSqliteSafetyAssessmentTriggers();
        Schema::table('regulated_safety_assessments', function (Blueprint $table): void {
            $table->unsignedBigInteger('safety_case_version_id')->nullable()->change();
            $table->foreignId('mdr_safety_version_id')->nullable()->after('safety_case_version_id')
                ->constrained('regulated_mdr_safety_versions')->restrictOnDelete();
            $table->unique(
                ['mdr_safety_version_id', 'assessment_type'],
                'reg_mdr_safety_assessment_type_unique',
            );
        });
        $this->restoreSqliteProfileBSafetyAssessmentTriggers();

        Schema::create('regulated_mdr_reportability_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('mdr_safety_version_id')->unique()->constrained('regulated_mdr_safety_versions')->restrictOnDelete();
            $table->foreignId('device_incident_id')->constrained('regulated_device_incidents')->restrictOnDelete();
            $table->string('classification', 40);
            $table->string('reportability', 30);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('clock_started_at');
            $table->timestamp('initial_due_at')->nullable();
            $table->timestamp('follow_up_due_at')->nullable();
            $table->string('deadline_policy_version', 100);
            $table->text('snapshot_payload');
            $table->string('payload_sha256', 64)->unique();
            $table->foreignId('finalized_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('finalized_at');
            $table->timestamps();
            $table->unique(['id', 'study_id', 'study_site_id'], 'reg_mdr_reportability_scope_unique');
            $table->index(['study_id', 'reportability', 'initial_due_at'], 'reg_mdr_reportability_worklist_idx');
            $table->foreign(
                ['mdr_safety_version_id', 'study_id', 'study_site_id'],
                'reg_mdr_reportability_version_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_mdr_safety_versions')->restrictOnDelete();
            $table->foreign(
                ['device_incident_id', 'study_id', 'study_site_id'],
                'reg_mdr_reportability_incident_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_device_incidents')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_mdr_reportability_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_mdr_capas', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('reportability_snapshot_id')->constrained('regulated_mdr_reportability_snapshots')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->text('root_cause');
            $table->string('root_cause_method', 100);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('target_close_date');
            $table->string('definition_sha256', 64)->unique();
            $table->string('status', 30)->default('open');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->foreignId('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['reportability_snapshot_id', 'sequence'], 'reg_mdr_capa_sequence_unique');
            $table->unique(['id', 'study_id'], 'reg_mdr_capa_study_unique');
            $table->index(['study_id', 'status', 'target_close_date'], 'reg_mdr_capa_worklist_idx');
            $table->foreign(
                ['reportability_snapshot_id', 'study_id', 'study_site_id'],
                'reg_mdr_capa_snapshot_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_mdr_reportability_snapshots')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_mdr_capa_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_mdr_capa_actions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('capa_id')->constrained('regulated_mdr_capas')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('action_type', 30);
            $table->text('description');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('due_date');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 30)->default('open');
            $table->text('completion_evidence')->nullable();
            $table->string('completion_sha256', 64)->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['capa_id', 'sequence'], 'reg_mdr_capa_action_sequence_unique');
            $table->foreign(
                ['capa_id', 'study_id'],
                'reg_mdr_capa_action_capa_fk',
            )->references(['id', 'study_id'])->on('regulated_mdr_capas')->restrictOnDelete();
        });

        Schema::create('regulated_mdr_capa_effectiveness_reviews', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('capa_id')->constrained('regulated_mdr_capas')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('outcome', 30);
            $table->text('evidence');
            $table->string('payload_sha256', 64)->unique();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->timestamps();
            $table->unique(['capa_id', 'sequence'], 'reg_mdr_capa_effectiveness_sequence_unique');
            $table->foreign(
                ['capa_id', 'study_id'],
                'reg_mdr_capa_effectiveness_capa_fk',
            )->references(['id', 'study_id'])->on('regulated_mdr_capas')->restrictOnDelete();
        });

        Schema::table('regulated_specimens', function (Blueprint $table): void {
            $table->foreignId('execution_release_id')->nullable()->after('study_site_id')
                ->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_specimen_execution_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });
        Schema::table('regulated_specimen_chain', function (Blueprint $table): void {
            $table->foreignId('study_id')->nullable()->after('specimen_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->nullable()->after('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->nullable()->after('study_site_id')
                ->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['specimen_id', 'study_id', 'study_site_id'],
                'reg_specimen_chain_scope_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_specimen_chain_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });
        Schema::table('regulated_specimen_volume_events', function (Blueprint $table): void {
            $table->foreignId('execution_release_id')->nullable()->after('study_site_id')
                ->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'study_id'],
                'reg_specimen_volume_release_fk',
            )->references(['id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
        });

        Schema::create('regulated_ivdr_result_sources', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_site_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('plan_endpoint_id')->constrained('regulated_plan_endpoints')->restrictOnDelete();
            $table->foreignId('lab_run_id')->constrained('regulated_lab_runs')->restrictOnDelete();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->string('source_mode', 30);
            $table->foreignId('clinical_integration_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('inbound_clinical_message_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('clinical_mapping_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('mapping_crf_form_id')->nullable()->constrained('crf_forms')->restrictOnDelete();
            $table->string('external_identifier', 255)->nullable();
            $table->string('source_payload_sha256', 64);
            $table->text('proposed_value')->nullable();
            $table->string('proposed_unit', 100)->nullable();
            $table->text('snapshot_payload');
            $table->string('snapshot_sha256', 64)->unique();
            $table->string('status', 30)->default('pending');
            $table->foreignId('staged_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('staged_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->unique(
                ['id', 'study_id', 'study_site_id', 'lab_run_id', 'execution_release_id', 'plan_endpoint_id'],
                'reg_ivdr_result_source_scope_unique',
            );
            $table->index(['study_id', 'status', 'staged_at'], 'reg_ivdr_result_source_worklist_idx');
            $table->foreign(
                ['lab_run_id', 'study_id', 'study_site_id'],
                'reg_ivdr_result_source_run_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_lab_runs')->restrictOnDelete();
            $table->foreign(
                ['specimen_id', 'study_id', 'study_site_id'],
                'reg_ivdr_result_source_specimen_fk',
            )->references(['id', 'study_id', 'study_site_id'])->on('regulated_specimens')->restrictOnDelete();
            $table->foreign(
                ['execution_release_id', 'plan_version_id', 'study_id'],
                'reg_ivdr_result_source_release_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['plan_endpoint_id', 'plan_version_id', 'study_id'],
                'reg_ivdr_result_source_endpoint_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_plan_endpoints')->restrictOnDelete();
            $table->foreign(
                ['inbound_clinical_message_id', 'clinical_integration_id'],
                'reg_ivdr_result_source_message_fk',
            )->references(['id', 'clinical_integration_id'])->on('inbound_clinical_messages')->restrictOnDelete();
            $table->foreign(
                ['clinical_mapping_version_id', 'clinical_integration_id', 'study_id', 'mapping_crf_form_id'],
                'reg_ivdr_result_source_mapping_fk',
            )->references(['id', 'clinical_integration_id', 'study_id', 'crf_form_id'])
                ->on('clinical_mapping_versions')->restrictOnDelete();
        });

        Schema::table('regulated_performance_results', function (Blueprint $table): void {
            $table->foreignId('execution_release_id')->nullable()->after('study_site_id')
                ->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('result_source_id')->nullable()->after('execution_release_id')
                ->constrained('regulated_ivdr_result_sources')->restrictOnDelete();
            $table->foreign(
                ['result_source_id', 'study_id', 'study_site_id', 'lab_run_id', 'execution_release_id', 'plan_endpoint_id'],
                'reg_performance_result_source_scope_fk',
            )->references(['id', 'study_id', 'study_site_id', 'lab_run_id', 'execution_release_id', 'plan_endpoint_id'])
                ->on('regulated_ivdr_result_sources')->restrictOnDelete();
        });

        Schema::create('regulated_ivdr_analysis_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained('regulated_plan_versions')->restrictOnDelete();
            $table->foreignId('plan_endpoint_id')->constrained('regulated_plan_endpoints')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('denominator');
            $table->unsignedInteger('included_count');
            $table->unsignedInteger('excluded_count');
            $table->unsignedInteger('valid_count');
            $table->unsignedInteger('invalid_count');
            $table->unsignedInteger('indeterminate_count');
            $table->text('snapshot_payload');
            $table->string('snapshot_sha256', 64)->unique();
            $table->string('status', 30)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'plan_endpoint_id', 'version'], 'reg_ivdr_analysis_version_unique');
            $table->index(['study_id', 'status', 'created_at'], 'reg_ivdr_analysis_worklist_idx');
            $table->foreign(
                ['execution_release_id', 'plan_version_id', 'study_id'],
                'reg_ivdr_analysis_release_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_execution_releases')->restrictOnDelete();
            $table->foreign(
                ['plan_endpoint_id', 'plan_version_id', 'study_id'],
                'reg_ivdr_analysis_endpoint_fk',
            )->references(['id', 'plan_version_id', 'study_id'])->on('regulated_plan_endpoints')->restrictOnDelete();
        });

        Schema::table('regulated_ivdr_analysis_snapshots', function (Blueprint $table): void {
            $table->unique(
                ['id', 'study_id', 'execution_release_id', 'plan_endpoint_id'],
                'reg_ivdr_analysis_population_scope_unique',
            );
        });

        Schema::create('regulated_ivdr_analysis_population', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('analysis_snapshot_id')->constrained('regulated_ivdr_analysis_snapshots')->restrictOnDelete();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->constrained('regulated_execution_releases')->restrictOnDelete();
            $table->foreignId('plan_endpoint_id')->constrained('regulated_plan_endpoints')->restrictOnDelete();
            $table->foreignId('performance_result_id')->nullable()->constrained('regulated_performance_results')->restrictOnDelete();
            $table->foreignId('specimen_id')->constrained('regulated_specimens')->restrictOnDelete();
            $table->string('disposition', 20);
            $table->string('validity', 30)->nullable();
            $table->text('exclusion_reason')->nullable();
            $table->string('source_snapshot_sha256', 64)->nullable();
            $table->timestamps();
            $table->unique(['analysis_snapshot_id', 'specimen_id'], 'reg_ivdr_analysis_population_specimen_unique');
            $table->unique(['analysis_snapshot_id', 'performance_result_id'], 'reg_ivdr_analysis_population_result_unique');
            $table->foreign(
                ['analysis_snapshot_id', 'study_id', 'execution_release_id', 'plan_endpoint_id'],
                'reg_ivdr_analysis_population_snapshot_fk',
            )->references(['id', 'study_id', 'execution_release_id', 'plan_endpoint_id'])
                ->on('regulated_ivdr_analysis_snapshots')->restrictOnDelete();
        });

        $this->createActorScopeViews();

        if (DB::getDriverName() === 'pgsql') {
            $this->postgresControls();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->sqliteControls();
        }
    }

    private function createActorScopeViews(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE VIEW clinic_profiles_cd_current_memberships AS
            SELECT membership.id AS membership_id,
                   membership.user_id,
                   membership.study_id,
                   membership.study_site_id,
                   membership.role,
                   user_account.tenant_role
            FROM study_memberships membership
            JOIN users user_account ON user_account.id = membership.user_id
            JOIN studies study ON study.id = membership.study_id AND study.tenant_id = user_account.tenant_id
            WHERE membership.is_active = TRUE
              AND user_account.status = 'active'
              AND membership.training_confirmed_at IS NOT NULL
              AND (membership.training_expires_at IS NULL OR membership.training_expires_at > CURRENT_TIMESTAMP)
              AND (membership.access_review_due_at IS NULL OR membership.access_review_due_at > CURRENT_TIMESTAMP)
              AND NOT EXISTS (
                  SELECT 1
                  FROM access_review_items review_item
                  JOIN access_review_campaigns campaign ON campaign.id = review_item.access_review_campaign_id
                  WHERE review_item.study_membership_id = membership.id
                    AND review_item.decision = 'pending'
                    AND campaign.status = 'open'
                    AND campaign.due_at < CURRENT_TIMESTAMP
              );

            CREATE VIEW clinic_profiles_cd_current_regulated_scopes AS
            SELECT membership.user_id,
                   membership.study_id,
                   membership.study_site_id AS membership_site_id,
                   access_grant.study_site_id AS grant_site_id,
                   access_grant.scope
            FROM clinic_profiles_cd_current_memberships membership
            JOIN regulated_access_grants access_grant
              ON access_grant.study_id = membership.study_id
             AND access_grant.user_id = membership.user_id
            WHERE access_grant.status = 'active'
              AND access_grant.is_active = TRUE
              AND access_grant.training_confirmed_at IS NOT NULL
              AND access_grant.training_confirmed_by IS NOT NULL
              AND access_grant.approved_by IS NOT NULL
              AND access_grant.approved_at IS NOT NULL
              AND (access_grant.expires_at IS NULL OR access_grant.expires_at > CURRENT_TIMESTAMP);
        SQL);
    }

    private function postgresControls(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE EXTENSION IF NOT EXISTS pgcrypto;

            ALTER TABLE regulated_mdr_safety_versions
                ADD CONSTRAINT reg_mdr_safety_version_type_check CHECK (version_type IN ('initial', 'follow_up', 'correction', 'nullification')),
                ADD CONSTRAINT reg_mdr_safety_classification_check CHECK (classification IN ('ae', 'ade', 'sae', 'sade', 'usade', 'device_deficiency', 'new_finding'));
            ALTER TABLE regulated_safety_assessments
                ADD CONSTRAINT regulated_safety_assessment_one_root_check CHECK (
                    (safety_case_version_id IS NOT NULL AND mdr_safety_version_id IS NULL)
                    OR (safety_case_version_id IS NULL AND mdr_safety_version_id IS NOT NULL)
                );
            ALTER TABLE regulated_mdr_reportability_snapshots
                ADD CONSTRAINT reg_mdr_reportability_value_check CHECK (reportability IN ('reportable', 'not_reportable', 'pending_follow_up')),
                ADD CONSTRAINT reg_mdr_reportability_clock_check CHECK (
                    (reportability = 'reportable' AND initial_due_at IS NOT NULL)
                    OR (reportability <> 'reportable' AND initial_due_at IS NULL)
                );
            ALTER TABLE regulated_mdr_capas
                ADD CONSTRAINT reg_mdr_capa_status_check CHECK (status IN ('open', 'closed')),
                ADD CONSTRAINT reg_mdr_capa_approval_check CHECK (
                    (status = 'open' AND accepted_by IS NULL AND accepted_at IS NULL)
                    OR (status = 'closed' AND accepted_by IS NOT NULL AND accepted_at IS NOT NULL AND accepted_by IS DISTINCT FROM opened_by)
                );
            ALTER TABLE regulated_mdr_capa_actions
                ADD CONSTRAINT reg_mdr_capa_action_type_check CHECK (action_type IN ('corrective', 'preventive')),
                ADD CONSTRAINT reg_mdr_capa_action_status_check CHECK (status IN ('open', 'completed')),
                ADD CONSTRAINT reg_mdr_capa_action_completion_check CHECK (
                    (status = 'open' AND completion_evidence IS NULL AND completion_sha256 IS NULL AND completed_by IS NULL AND completed_at IS NULL)
                    OR (status = 'completed' AND completion_evidence IS NOT NULL AND completion_sha256 IS NOT NULL AND completed_by IS NOT NULL AND completed_at IS NOT NULL)
                );
            ALTER TABLE regulated_mdr_capa_effectiveness_reviews
                ADD CONSTRAINT reg_mdr_capa_effectiveness_outcome_check CHECK (outcome IN ('effective', 'ineffective'));
            ALTER TABLE regulated_ivdr_result_sources
                ADD CONSTRAINT reg_ivdr_result_source_mode_check CHECK (source_mode IN ('authenticated_inbound', 'manual')),
                ADD CONSTRAINT reg_ivdr_result_source_status_check CHECK (status IN ('pending', 'approved', 'rejected')),
                ADD CONSTRAINT reg_ivdr_result_source_origin_check CHECK (
                    (source_mode = 'authenticated_inbound' AND clinical_integration_id IS NOT NULL AND inbound_clinical_message_id IS NOT NULL AND clinical_mapping_version_id IS NOT NULL AND mapping_crf_form_id IS NOT NULL)
                    OR (source_mode = 'manual' AND clinical_integration_id IS NULL AND inbound_clinical_message_id IS NULL AND clinical_mapping_version_id IS NULL AND mapping_crf_form_id IS NULL AND external_identifier IS NOT NULL)
                ),
                ADD CONSTRAINT reg_ivdr_result_source_review_check CHECK (
                    (status = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL AND review_reason IS NULL)
                    OR (status IN ('approved', 'rejected') AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND review_reason IS NOT NULL AND reviewed_by IS DISTINCT FROM staged_by)
                );
            ALTER TABLE regulated_ivdr_analysis_snapshots
                ADD CONSTRAINT reg_ivdr_analysis_counts_check CHECK (
                    denominator = included_count + excluded_count
                    AND included_count = valid_count + invalid_count + indeterminate_count
                ),
                ADD CONSTRAINT reg_ivdr_analysis_status_check CHECK (status IN ('building', 'draft', 'approved')),
                ADD CONSTRAINT reg_ivdr_analysis_approval_check CHECK (
                    (status IN ('building', 'draft') AND approved_by IS NULL AND approved_at IS NULL)
                    OR (status = 'approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by IS DISTINCT FROM created_by)
                );

            ALTER TABLE regulated_ivdr_analysis_population
                ADD CONSTRAINT reg_ivdr_analysis_population_disposition_check CHECK (disposition IN ('included', 'excluded')),
                ADD CONSTRAINT reg_ivdr_analysis_population_shape_check CHECK (
                    (disposition = 'included' AND performance_result_id IS NOT NULL AND validity IN ('valid','invalid','indeterminate')
                        AND exclusion_reason IS NULL AND source_snapshot_sha256 IS NOT NULL)
                    OR (disposition = 'excluded' AND performance_result_id IS NULL AND validity IS NULL
                        AND exclusion_reason IS NOT NULL AND source_snapshot_sha256 IS NULL)
                );

            CREATE OR REPLACE FUNCTION clinic_profiles_cd_actor_has_scope(
                candidate_user bigint,
                target_study bigint,
                target_site bigint,
                required_scope text
            ) RETURNS boolean AS $$
            BEGIN
                RETURN candidate_user IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = candidate_user
                      AND actor_scope.study_id = target_study
                      AND actor_scope.scope = required_scope
                      AND (
                          (target_site IS NULL AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL)
                          OR (target_site IS NOT NULL
                              AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = target_site)
                              AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = target_site))
                      )
                );
            END;
            $$ LANGUAGE plpgsql STABLE;

            CREATE OR REPLACE FUNCTION clinic_profiles_cd_actor_can_manage(candidate_user bigint, target_study bigint)
            RETURNS boolean AS $$
            BEGIN
                RETURN candidate_user IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM users user_account
                    JOIN studies study ON study.id = target_study AND study.tenant_id = user_account.tenant_id
                    WHERE user_account.id = candidate_user
                      AND user_account.status = 'active'
                      AND (
                          user_account.tenant_role IN ('tenant_admin','platform_admin')
                          OR EXISTS (
                              SELECT 1 FROM clinic_profiles_cd_current_memberships membership
                              WHERE membership.user_id = candidate_user
                                AND membership.study_id = target_study
                                AND membership.study_site_id IS NULL
                                AND membership.role IN ('sponsor_admin','data_manager')
                          )
                      )
                );
            END;
            $$ LANGUAGE plpgsql STABLE;

            CREATE OR REPLACE FUNCTION clinic_profiles_cd_execution_manifest_matches(
                candidate_manifest text,
                candidate_sha256 text,
                target_study bigint,
                target_plan bigint,
                target_build bigint,
                target_plan_type text
            ) RETURNS boolean AS $$
            DECLARE document jsonb;
            BEGIN
                document := candidate_manifest::jsonb;
                RETURN COALESCE(
                    encode(digest(candidate_manifest, 'sha256'), 'hex') = candidate_sha256
                    AND document->>'contract' = 'clinic-regulated-execution-release.v1'
                    AND (document->>'study_id')::bigint = target_study
                    AND EXISTS (
                        SELECT 1
                        FROM regulated_plan_versions plan
                        JOIN regulated_study_profiles profile ON profile.id = plan.regulated_study_profile_id
                        JOIN study_build_releases build ON build.id = target_build
                        WHERE plan.id = target_plan AND plan.study_id = target_study
                          AND plan.plan_type = target_plan_type AND build.study_id = target_study
                          AND build.regulated_profile_id = profile.id
                          AND (document->>'profile_id')::bigint = profile.id
                          AND (document->>'profile_version')::integer = profile.version
                          AND document->'plan'->>'uuid' = plan.uuid::text
                          AND document->'plan'->>'type' = plan.plan_type
                          AND (document->'plan'->>'version')::integer = plan.version
                          AND document->'plan'->>'definition_sha256' = plan.definition_sha256
                          AND document->'study_build'->>'uuid' = build.uuid::text
                          AND (document->'study_build'->>'version')::integer = build.version
                          AND document->'study_build'->>'manifest_sha256' = build.manifest_sha256
                          AND jsonb_typeof(document->'endpoints') = 'array'
                          AND jsonb_array_length(document->'endpoints') = (
                              SELECT COUNT(*) FROM regulated_plan_endpoints endpoint
                              WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id
                          )
                          AND NOT EXISTS (
                              SELECT 1 FROM regulated_plan_endpoints endpoint
                              WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id
                                AND NOT EXISTS (
                                    SELECT 1 FROM jsonb_array_elements(document->'endpoints') AS manifest_endpoint(value)
                                    WHERE manifest_endpoint.value->>'uuid' = endpoint.uuid::text
                                      AND manifest_endpoint.value->>'code' = endpoint.endpoint_code
                                      AND manifest_endpoint.value->>'role' = endpoint.endpoint_role
                                      AND manifest_endpoint.value->>'domain' = endpoint.endpoint_domain
                                      AND (manifest_endpoint.value->>'unit') IS NOT DISTINCT FROM endpoint.unit
                                      AND manifest_endpoint.value->>'definition_sha256' = endpoint.definition_sha256
                                )
                          )
                    ),
                    FALSE
                );
            END;
            $$ LANGUAGE plpgsql STABLE;

            CREATE OR REPLACE FUNCTION validate_profiles_cd_execution_release_insert()
            RETURNS trigger AS $$
            DECLARE expected_version integer;
            BEGIN
                SELECT COALESCE(MAX(release.version), 0) + 1 INTO expected_version
                FROM regulated_execution_releases release
                WHERE release.study_id = NEW.study_id AND release.plan_type = NEW.plan_type;
                IF NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR NEW.superseded_by_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
                    OR NEW.version <> expected_version OR NEW.manifest_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_execution_manifest_matches(
                        NEW.manifest, NEW.manifest_sha256, NEW.study_id,
                        NEW.plan_version_id, NEW.study_build_release_id, NEW.plan_type
                    )
                    OR NOT clinic_profiles_cd_actor_can_manage(NEW.created_by, NEW.study_id)
                    OR NOT EXISTS (
                        SELECT 1
                        FROM regulated_plan_versions plan
                        JOIN regulated_study_profiles profile
                          ON profile.id = plan.regulated_study_profile_id
                         AND profile.study_id = plan.study_id
                        JOIN study_build_releases build
                          ON build.id = NEW.study_build_release_id
                         AND build.study_id = plan.study_id
                         AND build.regulated_profile_id = profile.id
                        WHERE plan.id = NEW.plan_version_id
                          AND plan.study_id = NEW.study_id
                          AND plan.plan_type = NEW.plan_type
                          AND plan.status = 'approved'
                          AND profile.status = 'active'
                          AND profile.activated_at IS NOT NULL
                          AND build.status = 'approved'
                          AND build.approved_at IS NOT NULL
                          AND EXISTS (
                              SELECT 1 FROM regulated_plan_endpoints endpoint
                              WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id
                          )
                    ) THEN
                    RAISE EXCEPTION 'execution release must start as a scoped draft over approved plan/build sources';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_execution_releases_insert_gate
            BEFORE INSERT ON regulated_execution_releases
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_execution_release_insert();

            CREATE OR REPLACE FUNCTION protect_regulated_execution_release()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'regulated execution releases are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at'] THEN
                    RAISE EXCEPTION 'regulated execution release definition is immutable';
                END IF;
                IF OLD.status = 'draft' AND NEW.status = 'active' THEN
                    IF NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = NEW.created_by
                        OR NOT clinic_profiles_cd_execution_manifest_matches(
                            NEW.manifest, NEW.manifest_sha256, NEW.study_id,
                            NEW.plan_version_id, NEW.study_build_release_id, NEW.plan_type
                        )
                        OR NOT clinic_profiles_cd_actor_can_manage(NEW.approved_by, NEW.study_id)
                        OR NOT EXISTS (
                            SELECT 1
                            FROM regulated_plan_versions plan
                            JOIN regulated_study_profiles profile ON profile.id = plan.regulated_study_profile_id
                            JOIN study_build_releases build ON build.id = NEW.study_build_release_id
                            WHERE plan.id = NEW.plan_version_id AND plan.study_id = NEW.study_id
                              AND plan.plan_type = NEW.plan_type AND plan.status = 'approved'
                              AND profile.id = build.regulated_profile_id AND profile.status = 'active'
                              AND profile.activated_at IS NOT NULL AND build.study_id = NEW.study_id
                              AND build.status = 'approved' AND build.approved_at IS NOT NULL
                        ) THEN RAISE EXCEPTION 'execution release activation requires current sources and independent scoped approval'; END IF;
                ELSIF OLD.status = 'active' AND NEW.status = 'superseded' THEN
                    IF NEW.superseded_by_id IS NULL OR NEW.superseded_at IS NULL OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases successor
                        WHERE successor.id = NEW.superseded_by_id AND successor.id <> NEW.id
                          AND successor.study_id = NEW.study_id AND successor.plan_type = NEW.plan_type
                          AND successor.status = 'draft' AND successor.version > NEW.version
                    ) THEN RAISE EXCEPTION 'active execution release requires a scoped draft successor'; END IF;
                ELSE
                    RAISE EXCEPTION 'invalid regulated execution release lifecycle';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION validate_profiles_cd_device_unit_insert()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.status <> 'received' OR NEW.current_subject_id IS NOT NULL OR NEW.event_sequence <> 0
                    OR NEW.ledger_hash <> repeat('0', 64)
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.registered_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_type = 'cip' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'device unit must start received under active CIP and a scoped MDR actor'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_device_units_insert_gate BEFORE INSERT ON regulated_device_units
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_device_unit_insert();

            CREATE OR REPLACE FUNCTION validate_profiles_cd_device_unit_event_insert()
            RETURNS trigger AS $$
            DECLARE unit_row regulated_device_units%ROWTYPE;
            DECLARE last_occurred timestamp;
            BEGIN
                SELECT * INTO unit_row FROM regulated_device_units WHERE id = NEW.device_unit_id FOR UPDATE;
                SELECT occurred_at INTO last_occurred FROM regulated_device_unit_events
                    WHERE device_unit_id = NEW.device_unit_id ORDER BY sequence DESC LIMIT 1;
                IF unit_row.id IS NULL OR NEW.study_id <> unit_row.study_id OR NEW.study_site_id <> unit_row.study_site_id
                    OR NEW.sequence <> unit_row.event_sequence + 1
                    OR NEW.event_hash !~ '^[0-9a-f]{64}$'
                    OR (NEW.sequence = 1 AND (NEW.action <> 'received' OR NEW.previous_hash IS NOT NULL OR NEW.subject_id IS NOT NULL))
                    OR (NEW.sequence > 1 AND NEW.previous_hash IS DISTINCT FROM unit_row.ledger_hash)
                    OR (last_occurred IS NOT NULL AND NEW.occurred_at < last_occurred)
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.recorded_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_type = 'cip' AND release.status = 'active'
                    )
                    OR (NEW.sequence > 1 AND NOT (
                        (unit_row.status = 'received' AND NEW.action IN ('assigned','quarantined','returned','destroyed','reconciled'))
                        OR (unit_row.status = 'assigned' AND NEW.action IN ('used','implanted','quarantined','returned'))
                        OR (unit_row.status = 'used' AND NEW.action IN ('implanted','explanted','quarantined','returned'))
                        OR (unit_row.status = 'implanted' AND NEW.action = 'explanted')
                        OR (unit_row.status = 'explanted' AND NEW.action IN ('quarantined','returned','destroyed'))
                        OR (unit_row.status = 'quarantined' AND NEW.action IN ('released','returned','destroyed'))
                        OR (unit_row.status = 'released' AND NEW.action IN ('assigned','used','returned'))
                        OR (unit_row.status = 'returned' AND NEW.action IN ('destroyed','reconciled'))
                    ))
                    OR (NEW.action IN ('assigned','used','implanted','explanted') AND NEW.subject_id IS NULL)
                    OR (NEW.action IN ('quarantined','released','destroyed','reconciled') AND NEW.reason IS NULL)
                    OR (NEW.action = 'destroyed' AND (NEW.witnessed_by IS NULL OR NEW.witnessed_by = NEW.recorded_by
                        OR NOT clinic_profiles_cd_actor_has_scope(NEW.witnessed_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')))
                THEN RAISE EXCEPTION 'invalid device-unit ledger event sequence, transition, release or actor scope'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_device_unit_events_insert_gate BEFORE INSERT ON regulated_device_unit_events
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_device_unit_event_insert();

            CREATE OR REPLACE FUNCTION validate_profiles_cd_assay_insert()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.status <> 'active' OR NEW.version < 1 OR NEW.definition_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.created_by, NEW.study_id, NULL, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        JOIN regulated_plan_endpoints endpoint
                          ON endpoint.id = NEW.plan_endpoint_id
                         AND endpoint.plan_version_id = release.plan_version_id
                         AND endpoint.study_id = release.study_id
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_version_id = NEW.plan_version_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'assay requires active PSP endpoint and scoped IVDR actor'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_assays_insert_gate BEFORE INSERT ON regulated_assays
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_assay_insert();

            CREATE OR REPLACE FUNCTION validate_profiles_cd_lab_run_insert()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.status <> 'open' OR NEW.completed_at IS NOT NULL
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.recorded_by, NEW.study_id, NEW.study_site_id, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1
                        FROM regulated_execution_releases release
                        JOIN regulated_assays assay ON assay.id = NEW.assay_id
                          AND assay.study_id = NEW.study_id AND assay.execution_release_id = release.id AND assay.status = 'active'
                        JOIN regulated_specimens specimen ON specimen.id = NEW.specimen_id
                          AND specimen.study_id = NEW.study_id AND specimen.study_site_id = NEW.study_site_id
                          AND specimen.execution_release_id = release.id
                        JOIN regulated_analyzers analyzer ON analyzer.id = NEW.analyzer_id
                          AND analyzer.study_id = NEW.study_id
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                          AND specimen.status IN ('received','aliquoted','in_analysis','stored')
                          AND analyzer.status = 'qualified' AND analyzer.last_calibrated_at IS NOT NULL
                          AND analyzer.last_calibrated_at <= NEW.started_at
                          AND (analyzer.study_site_id IS NULL OR analyzer.study_site_id = NEW.study_site_id)
                    ) THEN RAISE EXCEPTION 'lab run must start open with controlled PSP specimen, assay, analyzer and actor'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_lab_runs_insert_gate BEFORE INSERT ON regulated_lab_runs
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_lab_run_insert();

            CREATE OR REPLACE FUNCTION validate_profiles_cd_lab_qc_result_insert()
            RETURNS trigger AS $$
            DECLARE run_row regulated_lab_runs%ROWTYPE;
            DECLARE expected_sequence integer;
            BEGIN
                SELECT * INTO run_row FROM regulated_lab_runs WHERE id = NEW.lab_run_id FOR UPDATE;
                SELECT COALESCE(MAX(result.sequence), 0) + 1 INTO expected_sequence
                    FROM regulated_lab_qc_results result WHERE result.lab_run_id = NEW.lab_run_id;
                IF run_row.id IS NULL OR NEW.study_id <> run_row.study_id OR run_row.status <> 'open'
                    OR NEW.sequence <> expected_sequence OR NEW.expected_min > NEW.expected_max
                    OR NEW.passed IS DISTINCT FROM (NEW.observed_value BETWEEN NEW.expected_min AND NEW.expected_max)
                    OR NEW.occurred_at < run_row.started_at
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.recorded_by, run_row.study_id, run_row.study_site_id, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = run_row.execution_release_id AND release.study_id = run_row.study_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'invalid QC result sequence, range, active run or actor scope'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_lab_qc_results_insert_gate BEFORE INSERT ON regulated_lab_qc_results
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_lab_qc_result_insert();

            CREATE OR REPLACE FUNCTION validate_profiles_cd_lab_qc_decision_insert()
            RETURNS trigger AS $$
            DECLARE run_row regulated_lab_runs%ROWTYPE;
            DECLARE failed_count integer;
            DECLARE result_count integer;
            BEGIN
                SELECT * INTO run_row FROM regulated_lab_runs WHERE id = NEW.lab_run_id FOR UPDATE;
                SELECT COUNT(*), COUNT(*) FILTER (WHERE passed = FALSE) INTO result_count, failed_count
                    FROM regulated_lab_qc_results WHERE lab_run_id = NEW.lab_run_id;
                IF run_row.id IS NULL OR NEW.study_id <> run_row.study_id OR run_row.status <> 'open'
                    OR NEW.version <> 1 OR EXISTS (SELECT 1 FROM regulated_lab_qc_decisions WHERE lab_run_id = NEW.lab_run_id)
                    OR NEW.decision NOT IN ('accepted','rejected','pending_override')
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR result_count = 0
                    OR (NEW.decision = 'accepted' AND failed_count > 0)
                    OR (NEW.decision = 'pending_override' AND failed_count = 0)
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.decided_by, run_row.study_id, run_row.study_site_id, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = run_row.execution_release_id AND release.study_id = run_row.study_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'invalid initial QC decision, evidence or actor scope'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_lab_qc_decisions_insert_gate BEFORE INSERT ON regulated_lab_qc_decisions
            FOR EACH ROW EXECUTE FUNCTION validate_profiles_cd_lab_qc_decision_insert();

            CREATE OR REPLACE FUNCTION prevent_profiles_cd_operations_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'profiles C/D operational evidence is append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER regulated_mdr_safety_versions_append_only BEFORE UPDATE OR DELETE ON regulated_mdr_safety_versions FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_operations_mutation();
            CREATE TRIGGER regulated_mdr_reportability_snapshots_append_only BEFORE UPDATE OR DELETE ON regulated_mdr_reportability_snapshots FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_operations_mutation();
            CREATE TRIGGER regulated_mdr_capa_effectiveness_append_only BEFORE UPDATE OR DELETE ON regulated_mdr_capa_effectiveness_reviews FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_operations_mutation();

            CREATE OR REPLACE FUNCTION protect_regulated_mdr_capa_action()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'CAPA actions are append-only'; END IF;
                IF NEW.capa_id <> OLD.capa_id OR NEW.study_id <> OLD.study_id OR NEW.sequence <> OLD.sequence
                    OR NEW.action_type <> OLD.action_type OR NEW.description <> OLD.description
                    OR NEW.owner_id <> OLD.owner_id OR NEW.due_date <> OLD.due_date OR NEW.created_by <> OLD.created_by
                    OR OLD.status <> 'open' OR NEW.status <> 'completed'
                    OR NEW.completion_evidence IS NULL OR NEW.completion_sha256 IS NULL
                    OR NEW.completion_sha256 !~ '^[0-9a-f]{64}$'
                    OR NEW.completed_by IS NULL OR NEW.completed_at IS NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_mdr_capas capa
                        WHERE capa.id = NEW.capa_id AND capa.study_id = NEW.study_id AND capa.status = 'open'
                          AND clinic_profiles_cd_actor_has_scope(NEW.completed_by, capa.study_id, capa.study_site_id, 'mdr.vigilance')
                    ) THEN
                    RAISE EXCEPTION 'invalid CAPA action lifecycle';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_capa_actions_controlled BEFORE UPDATE OR DELETE ON regulated_mdr_capa_actions FOR EACH ROW EXECUTE FUNCTION protect_regulated_mdr_capa_action();

            CREATE OR REPLACE FUNCTION protect_regulated_mdr_capa()
            RETURNS trigger AS $$
            DECLARE latest_reviewer bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'CAPA evidence is append-only'; END IF;
                IF NEW.study_id <> OLD.study_id OR NEW.study_site_id <> OLD.study_site_id
                    OR NEW.execution_release_id <> OLD.execution_release_id OR NEW.reportability_snapshot_id <> OLD.reportability_snapshot_id
                    OR NEW.sequence <> OLD.sequence OR NEW.root_cause <> OLD.root_cause
                    OR NEW.root_cause_method <> OLD.root_cause_method OR NEW.owner_id <> OLD.owner_id
                    OR NEW.target_close_date <> OLD.target_close_date OR NEW.definition_sha256 <> OLD.definition_sha256
                    OR NEW.opened_by <> OLD.opened_by OR NEW.opened_at <> OLD.opened_at
                    OR OLD.status <> 'open' OR NEW.status <> 'closed' OR NEW.accepted_by IS NULL OR NEW.accepted_at IS NULL THEN
                    RAISE EXCEPTION 'invalid CAPA lifecycle';
                END IF;
                IF EXISTS (SELECT 1 FROM regulated_mdr_capa_actions a WHERE a.capa_id = OLD.id AND a.status <> 'completed')
                    OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capa_actions a WHERE a.capa_id = OLD.id)
                    OR (SELECT r.outcome FROM regulated_mdr_capa_effectiveness_reviews r WHERE r.capa_id = OLD.id ORDER BY r.sequence DESC LIMIT 1) IS DISTINCT FROM 'effective' THEN
                    RAISE EXCEPTION 'CAPA closure requires completed actions and effective review';
                END IF;
                SELECT reviewed_by INTO latest_reviewer FROM regulated_mdr_capa_effectiveness_reviews WHERE capa_id = OLD.id ORDER BY sequence DESC LIMIT 1;
                IF NEW.accepted_by = OLD.opened_by OR NEW.accepted_by = OLD.owner_id OR NEW.accepted_by = latest_reviewer
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.accepted_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance') THEN
                    RAISE EXCEPTION 'CAPA closure requires independent acceptance';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_capas_controlled BEFORE UPDATE OR DELETE ON regulated_mdr_capas FOR EACH ROW EXECUTE FUNCTION protect_regulated_mdr_capa();

            CREATE OR REPLACE FUNCTION protect_ivdr_result_source()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'IVDR result sources are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['status','reviewed_by','reviewed_at','review_reason','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','reviewed_by','reviewed_at','review_reason','updated_at']
                    OR OLD.status <> 'pending' OR NEW.status NOT IN ('approved','rejected')
                    OR NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL OR NEW.review_reason IS NULL
                    OR NEW.reviewed_by = OLD.staged_by
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.reviewed_by, NEW.study_id, NEW.study_site_id, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                    ) THEN
                    RAISE EXCEPTION 'invalid IVDR result-source review lifecycle';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_ivdr_result_sources_controlled BEFORE UPDATE OR DELETE ON regulated_ivdr_result_sources FOR EACH ROW EXECUTE FUNCTION protect_ivdr_result_source();

            CREATE OR REPLACE FUNCTION require_controlled_ivdr_result_source()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.status <> 'pending' OR NEW.reviewed_by IS NOT NULL OR NEW.reviewed_at IS NOT NULL OR NEW.review_reason IS NOT NULL
                    OR NEW.source_payload_sha256 !~ '^[0-9a-f]{64}$' OR NEW.snapshot_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.staged_by, NEW.study_id, NEW.study_site_id, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1
                        FROM regulated_execution_releases release
                        JOIN regulated_lab_runs run ON run.id = NEW.lab_run_id
                          AND run.study_id = NEW.study_id AND run.study_site_id = NEW.study_site_id
                          AND run.execution_release_id = release.id AND run.specimen_id = NEW.specimen_id
                        JOIN regulated_assays assay ON assay.id = run.assay_id
                          AND assay.study_id = run.study_id AND assay.execution_release_id = release.id
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_version_id = NEW.plan_version_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                          AND run.status = 'accepted' AND assay.plan_endpoint_id = NEW.plan_endpoint_id
                    ) THEN
                    RAISE EXCEPTION 'IVDR result source requires accepted scoped run, active PSP and staged actor';
                END IF;
                IF NEW.source_mode = 'authenticated_inbound' AND NOT EXISTS (
                    SELECT 1
                    FROM clinical_integrations i
                    JOIN inbound_clinical_messages m
                      ON m.id = NEW.inbound_clinical_message_id AND m.clinical_integration_id = i.id
                    JOIN clinical_mapping_versions v
                      ON v.id = NEW.clinical_mapping_version_id AND v.clinical_integration_id = i.id
                     AND v.study_id = NEW.study_id AND v.crf_form_id = NEW.mapping_crf_form_id
                    WHERE i.id = NEW.clinical_integration_id AND i.study_id = NEW.study_id
                      AND (i.study_site_id IS NULL OR i.study_site_id = NEW.study_site_id)
                      AND i.status = 'active'
                      AND m.status = 'received' AND m.validation_status = 'locally_validated'
                      AND m.payload IS NOT NULL AND m.payload_sha256 = NEW.source_payload_sha256
                      AND v.status = 'approved' AND v.approved_at IS NOT NULL
                      AND v.approved_by IS NOT NULL AND v.approved_by IS DISTINCT FROM v.created_by
                      AND (v.effective_from IS NULL OR v.effective_from <= CURRENT_TIMESTAMP)
                ) THEN
                    RAISE EXCEPTION 'authenticated IVDR source requires validated message and independently approved effective mapping';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_ivdr_result_sources_origin_gate
            BEFORE INSERT ON regulated_ivdr_result_sources
            FOR EACH ROW EXECUTE FUNCTION require_controlled_ivdr_result_source();

            CREATE OR REPLACE FUNCTION validate_ivdr_analysis_snapshot_insert()
            RETURNS trigger AS $$
            DECLARE expected_version integer;
            BEGIN
                SELECT COALESCE(MAX(snapshot.version), 0) + 1 INTO expected_version
                FROM regulated_ivdr_analysis_snapshots snapshot
                WHERE snapshot.study_id = NEW.study_id AND snapshot.plan_endpoint_id = NEW.plan_endpoint_id;
                IF NEW.status <> 'building' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                    OR NEW.version <> expected_version OR NEW.included_count = 0
                    OR NEW.snapshot_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.created_by, NEW.study_id, NULL, 'ivdr.laboratory')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        JOIN regulated_plan_endpoints endpoint
                          ON endpoint.id = NEW.plan_endpoint_id
                         AND endpoint.plan_version_id = release.plan_version_id
                         AND endpoint.study_id = release.study_id
                        WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                          AND release.plan_version_id = NEW.plan_version_id
                          AND release.plan_type = 'psp' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'IVDR analysis must start building over active PSP with scoped creator'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_ivdr_analysis_snapshots_insert_gate
            BEFORE INSERT ON regulated_ivdr_analysis_snapshots
            FOR EACH ROW EXECUTE FUNCTION validate_ivdr_analysis_snapshot_insert();

            CREATE OR REPLACE FUNCTION validate_ivdr_analysis_population_insert()
            RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM regulated_ivdr_analysis_snapshots snapshot
                    WHERE snapshot.id = NEW.analysis_snapshot_id AND snapshot.study_id = NEW.study_id
                      AND snapshot.execution_release_id = NEW.execution_release_id
                      AND snapshot.plan_endpoint_id = NEW.plan_endpoint_id AND snapshot.status = 'building'
                ) THEN RAISE EXCEPTION 'analysis population may only be attached to a building scoped snapshot'; END IF;
                IF NEW.disposition = 'included' THEN
                    IF NEW.performance_result_id IS NULL OR NEW.validity IS NULL OR NEW.exclusion_reason IS NOT NULL
                        OR NEW.source_snapshot_sha256 !~ '^[0-9a-f]{64}$'
                        OR NOT EXISTS (
                            SELECT 1 FROM regulated_performance_results result
                            JOIN regulated_ivdr_result_sources source ON source.id = result.result_source_id
                            WHERE result.id = NEW.performance_result_id AND result.study_id = NEW.study_id
                              AND result.execution_release_id = NEW.execution_release_id
                              AND result.plan_endpoint_id = NEW.plan_endpoint_id
                              AND result.specimen_id = NEW.specimen_id AND result.validity = NEW.validity
                              AND source.status = 'approved' AND source.snapshot_sha256 = NEW.source_snapshot_sha256
                        ) THEN RAISE EXCEPTION 'included analysis member requires approved result lineage'; END IF;
                ELSIF NEW.disposition = 'excluded' THEN
                    IF NEW.performance_result_id IS NOT NULL OR NEW.validity IS NOT NULL
                        OR NEW.exclusion_reason IS NULL OR NEW.source_snapshot_sha256 IS NOT NULL
                        OR NOT EXISTS (
                            SELECT 1 FROM regulated_specimens specimen
                            WHERE specimen.id = NEW.specimen_id AND specimen.study_id = NEW.study_id
                              AND specimen.execution_release_id = NEW.execution_release_id
                        ) THEN RAISE EXCEPTION 'excluded analysis member requires scoped specimen and reason'; END IF;
                ELSE
                    RAISE EXCEPTION 'invalid analysis population disposition';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_ivdr_analysis_population_insert_gate
            BEFORE INSERT ON regulated_ivdr_analysis_population
            FOR EACH ROW EXECUTE FUNCTION validate_ivdr_analysis_population_insert();

            CREATE TRIGGER regulated_ivdr_analysis_population_append_only
            BEFORE UPDATE OR DELETE ON regulated_ivdr_analysis_population
            FOR EACH ROW EXECUTE FUNCTION prevent_profiles_cd_operations_mutation();

            CREATE OR REPLACE FUNCTION protect_ivdr_analysis_snapshot()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'IVDR analysis snapshots are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','updated_at'] THEN
                    RAISE EXCEPTION 'invalid IVDR analysis approval lifecycle';
                END IF;
                IF OLD.status = 'building' AND NEW.status = 'draft' THEN
                    IF NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
                        OR NEW.denominator <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id)
                        OR NEW.included_count <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included')
                        OR NEW.excluded_count <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'excluded')
                        OR NEW.valid_count <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'valid')
                        OR NEW.invalid_count <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'invalid')
                        OR NEW.indeterminate_count <> (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'indeterminate') THEN
                        RAISE EXCEPTION 'IVDR analysis draft requires its complete immutable normalized population';
                    END IF;
                ELSIF OLD.status = 'draft' AND NEW.status = 'approved' THEN
                    IF NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.created_by
                        OR NOT clinic_profiles_cd_actor_has_scope(NEW.approved_by, NEW.study_id, NULL, 'ivdr.laboratory')
                        OR NOT EXISTS (
                            SELECT 1 FROM regulated_execution_releases release
                            WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                              AND release.plan_type = 'psp' AND release.status = 'active'
                        ) THEN RAISE EXCEPTION 'invalid independent IVDR analysis approval'; END IF;
                ELSE
                    RAISE EXCEPTION 'invalid IVDR analysis approval lifecycle';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_ivdr_analysis_snapshots_controlled BEFORE UPDATE OR DELETE ON regulated_ivdr_analysis_snapshots FOR EACH ROW EXECUTE FUNCTION protect_ivdr_analysis_snapshot();

            CREATE OR REPLACE FUNCTION protect_regulated_device_unit_summary()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'physical device units are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['status','current_subject_id','event_sequence','ledger_hash','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','current_subject_id','event_sequence','ledger_hash','updated_at']
                    OR NEW.event_sequence <> OLD.event_sequence + 1
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_device_unit_events e
                        WHERE e.device_unit_id = OLD.id AND e.sequence = NEW.event_sequence
                          AND e.action = NEW.status AND e.event_hash = NEW.ledger_hash
                          AND e.study_id = NEW.study_id AND e.study_site_id = NEW.study_site_id
                    ) THEN RAISE EXCEPTION 'device unit summary requires its next immutable ledger event'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_device_units_controlled BEFORE UPDATE OR DELETE ON regulated_device_units FOR EACH ROW EXECUTE FUNCTION protect_regulated_device_unit_summary();

            CREATE OR REPLACE FUNCTION protect_regulated_lab_run()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'lab runs are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['status','completed_at','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','completed_at','updated_at'] THEN
                    RAISE EXCEPTION 'lab run provenance is immutable';
                END IF;
                IF NOT ((OLD.status = 'open' AND NEW.status IN ('accepted','rejected','pending_override')) OR (OLD.status = 'pending_override' AND NEW.status = 'accepted')) THEN
                    RAISE EXCEPTION 'invalid lab run lifecycle';
                END IF;
                IF NEW.status = 'pending_override' AND NEW.completed_at IS NOT NULL THEN RAISE EXCEPTION 'pending override cannot complete a run'; END IF;
                IF NEW.status IN ('accepted','rejected') AND NEW.completed_at IS NULL THEN RAISE EXCEPTION 'terminal lab run requires completion time'; END IF;
                IF OLD.status = 'open' AND NOT EXISTS (
                    SELECT 1 FROM regulated_lab_qc_decisions decision
                    WHERE decision.lab_run_id = NEW.id AND (
                        decision.decision = NEW.status
                        OR (NEW.status = 'pending_override' AND decision.decision = 'pending_override')
                    )
                ) THEN RAISE EXCEPTION 'lab run transition requires its controlled QC decision'; END IF;
                IF OLD.status = 'pending_override' AND NOT EXISTS (
                    SELECT 1 FROM regulated_lab_qc_decisions decision
                    WHERE decision.lab_run_id = NEW.id AND decision.decision = 'override_accepted'
                ) THEN RAISE EXCEPTION 'accepted override run requires independently approved QC decision'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_lab_runs_controlled BEFORE UPDATE OR DELETE ON regulated_lab_runs FOR EACH ROW EXECUTE FUNCTION protect_regulated_lab_run();

            CREATE OR REPLACE FUNCTION protect_regulated_lab_qc_decision()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'QC decisions are append-only'; END IF;
                IF to_jsonb(NEW) - ARRAY['decision','approved_by','approved_at','updated_at']
                    IS DISTINCT FROM to_jsonb(OLD) - ARRAY['decision','approved_by','approved_at','updated_at']
                    OR OLD.decision <> 'pending_override' OR NEW.decision <> 'override_accepted'
                    OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.decided_by THEN
                    RAISE EXCEPTION 'invalid QC override lifecycle';
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM regulated_lab_runs run
                    JOIN regulated_execution_releases release ON release.id = run.execution_release_id
                    WHERE run.id = NEW.lab_run_id AND run.study_id = NEW.study_id AND run.status = 'pending_override'
                      AND release.study_id = run.study_id AND release.plan_type = 'psp' AND release.status = 'active'
                      AND clinic_profiles_cd_actor_has_scope(NEW.approved_by, run.study_id, run.study_site_id, 'ivdr.laboratory')
                ) THEN RAISE EXCEPTION 'QC override approver lacks active run or IVDR scope'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_lab_qc_decisions_controlled BEFORE UPDATE OR DELETE ON regulated_lab_qc_decisions FOR EACH ROW EXECUTE FUNCTION protect_regulated_lab_qc_decision();

            CREATE OR REPLACE FUNCTION require_profiles_cd_event_release()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.execution_release_id IS NULL OR NEW.study_id IS NULL OR NEW.study_site_id IS NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases x
                        WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id
                          AND x.plan_type = 'psp' AND x.status = 'active'
                    ) THEN RAISE EXCEPTION 'IVDR evidence requires an active scoped PSP execution release'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_specimen_chain_release_gate BEFORE INSERT ON regulated_specimen_chain FOR EACH ROW EXECUTE FUNCTION require_profiles_cd_event_release();
            CREATE TRIGGER regulated_specimen_volume_release_gate BEFORE INSERT ON regulated_specimen_volume_events FOR EACH ROW EXECUTE FUNCTION require_profiles_cd_event_release();

            CREATE OR REPLACE FUNCTION require_mdr_execution_release()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.execution_release_id IS NULL OR NOT EXISTS (
                    SELECT 1 FROM regulated_execution_releases x
                    WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id
                      AND x.plan_type = 'cip' AND x.status = 'active'
                ) THEN RAISE EXCEPTION 'MDR evidence requires an active scoped CIP execution release'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_safety_release_gate BEFORE INSERT ON regulated_mdr_safety_versions FOR EACH ROW EXECUTE FUNCTION require_mdr_execution_release();
            CREATE TRIGGER regulated_mdr_reportability_release_gate BEFORE INSERT ON regulated_mdr_reportability_snapshots FOR EACH ROW EXECUTE FUNCTION require_mdr_execution_release();
            CREATE TRIGGER regulated_mdr_capa_release_gate BEFORE INSERT ON regulated_mdr_capas FOR EACH ROW EXECUTE FUNCTION require_mdr_execution_release();

            CREATE OR REPLACE FUNCTION validate_mdr_safety_version_insert()
            RETURNS trigger AS $$
            DECLARE expected_version integer;
            BEGIN
                PERFORM 1 FROM regulated_device_incidents incident WHERE incident.id = NEW.device_incident_id FOR UPDATE;
                SELECT COALESCE(MAX(version.version), 0) + 1 INTO expected_version
                    FROM regulated_mdr_safety_versions version WHERE version.device_incident_id = NEW.device_incident_id;
                IF NEW.version <> expected_version OR NEW.schema_version <> 'clinic-mdr-safety.v1'
                    OR (NEW.version = 1 AND NEW.version_type <> 'initial')
                    OR (NEW.version > 1 AND NEW.version_type = 'initial')
                    OR NEW.payload_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.created_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_device_incidents incident
                        WHERE incident.id = NEW.device_incident_id AND incident.study_id = NEW.study_id
                          AND incident.study_site_id = NEW.study_site_id AND incident.device_id = NEW.device_id
                          AND incident.execution_release_id = NEW.execution_release_id
                    )
                    OR (NEW.device_unit_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM regulated_device_units unit
                        WHERE unit.id = NEW.device_unit_id AND unit.study_id = NEW.study_id
                          AND unit.study_site_id = NEW.study_site_id AND unit.device_id = NEW.device_id
                    )) THEN RAISE EXCEPTION 'invalid MDR safety sequence, incident lineage or actor scope'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_safety_versions_insert_gate BEFORE INSERT ON regulated_mdr_safety_versions
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_safety_version_insert();

            CREATE OR REPLACE FUNCTION validate_mdr_safety_assessment_insert()
            RETURNS trigger AS $$
            DECLARE version_row regulated_mdr_safety_versions%ROWTYPE;
            BEGIN
                IF NEW.mdr_safety_version_id IS NULL THEN RETURN NEW; END IF;
                SELECT * INTO version_row FROM regulated_mdr_safety_versions WHERE id = NEW.mdr_safety_version_id FOR UPDATE;
                IF version_row.id IS NULL
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = version_row.execution_release_id AND release.study_id = version_row.study_id
                          AND release.plan_type = 'cip' AND release.status = 'active'
                    )
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.assessed_by, version_row.study_id,
                        CASE WHEN NEW.assessment_type = 'investigator' THEN version_row.study_site_id ELSE NULL END,
                        'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM clinic_profiles_cd_current_memberships membership
                        WHERE membership.user_id = NEW.assessed_by AND membership.study_id = version_row.study_id
                          AND membership.role = CASE WHEN NEW.assessment_type = 'investigator' THEN 'investigator' ELSE 'safety_officer' END
                          AND ((NEW.assessment_type = 'investigator'
                                AND (membership.study_site_id IS NULL OR membership.study_site_id = version_row.study_site_id))
                               OR (NEW.assessment_type = 'sponsor' AND membership.study_site_id IS NULL))
                    )
                    OR EXISTS (
                        SELECT 1 FROM regulated_safety_assessments assessment
                        WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id
                          AND assessment.assessed_by = NEW.assessed_by
                    ) THEN RAISE EXCEPTION 'MDR assessment requires active release, correct role/scope and independent actor'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_safety_assessments_mdr_insert_gate BEFORE INSERT ON regulated_safety_assessments
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_safety_assessment_insert();

            CREATE OR REPLACE FUNCTION validate_mdr_reportability_insert()
            RETURNS trigger AS $$
            DECLARE version_row regulated_mdr_safety_versions%ROWTYPE;
            BEGIN
                SELECT * INTO version_row FROM regulated_mdr_safety_versions WHERE id = NEW.mdr_safety_version_id FOR UPDATE;
                IF version_row.id IS NULL OR NEW.device_incident_id <> version_row.device_incident_id
                    OR NEW.classification <> version_row.classification OR NEW.execution_release_id <> version_row.execution_release_id
                    OR NEW.payload_sha256 !~ '^[0-9a-f]{64}$'
                    OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                        WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id
                          AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                    OR EXISTS (
                        SELECT 1 FROM regulated_safety_assessments assessment
                        WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id
                          AND assessment.assessed_by = NEW.finalized_by
                    )
                    OR NEW.finalized_by = version_row.created_by
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.finalized_by, NEW.study_id, NULL, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM clinic_profiles_cd_current_memberships membership
                        WHERE membership.user_id = NEW.finalized_by AND membership.study_id = NEW.study_id
                          AND membership.study_site_id IS NULL AND membership.role = 'safety_officer'
                    )
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.owner_id, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_device_incidents incident
                        WHERE incident.id = NEW.device_incident_id AND incident.study_id = NEW.study_id
                          AND incident.study_site_id = NEW.study_site_id AND incident.awareness_at = NEW.clock_started_at
                    ) THEN RAISE EXCEPTION 'MDR reportability requires complete assessments, independent finalizer and scoped owner'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_reportability_insert_gate BEFORE INSERT ON regulated_mdr_reportability_snapshots
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_reportability_insert();

            CREATE OR REPLACE FUNCTION validate_mdr_capa_insert()
            RETURNS trigger AS $$
            DECLARE expected_sequence integer;
            BEGIN
                PERFORM 1 FROM regulated_mdr_reportability_snapshots snapshot WHERE snapshot.id = NEW.reportability_snapshot_id FOR UPDATE;
                SELECT COALESCE(MAX(capa.sequence), 0) + 1 INTO expected_sequence
                    FROM regulated_mdr_capas capa WHERE capa.reportability_snapshot_id = NEW.reportability_snapshot_id;
                IF NEW.status <> 'open' OR NEW.accepted_by IS NOT NULL OR NEW.accepted_at IS NOT NULL
                    OR NEW.sequence <> expected_sequence OR NEW.definition_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.opened_by, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.owner_id, NEW.study_id, NEW.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_mdr_reportability_snapshots snapshot
                        WHERE snapshot.id = NEW.reportability_snapshot_id AND snapshot.study_id = NEW.study_id
                          AND snapshot.study_site_id = NEW.study_site_id AND snapshot.execution_release_id = NEW.execution_release_id
                    ) THEN RAISE EXCEPTION 'CAPA must start open with sequential source and scoped actors'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_capas_insert_gate BEFORE INSERT ON regulated_mdr_capas
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_capa_insert();

            CREATE OR REPLACE FUNCTION validate_mdr_capa_action_insert()
            RETURNS trigger AS $$
            DECLARE capa_row regulated_mdr_capas%ROWTYPE;
            DECLARE expected_sequence integer;
            BEGIN
                SELECT * INTO capa_row FROM regulated_mdr_capas WHERE id = NEW.capa_id FOR UPDATE;
                SELECT COALESCE(MAX(action.sequence), 0) + 1 INTO expected_sequence
                    FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id;
                IF capa_row.id IS NULL OR capa_row.status <> 'open' OR NEW.study_id <> capa_row.study_id
                    OR NEW.sequence <> expected_sequence OR NEW.status <> 'open'
                    OR NEW.completion_evidence IS NOT NULL OR NEW.completion_sha256 IS NOT NULL
                    OR NEW.completed_by IS NOT NULL OR NEW.completed_at IS NOT NULL
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.owner_id, capa_row.study_id, capa_row.study_site_id, 'mdr.vigilance')
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.created_by, capa_row.study_id, capa_row.study_site_id, 'mdr.vigilance')
                    OR (SELECT review.outcome FROM regulated_mdr_capa_effectiveness_reviews review
                        WHERE review.capa_id = NEW.capa_id ORDER BY review.sequence DESC LIMIT 1) = 'effective'
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = capa_row.execution_release_id AND release.study_id = capa_row.study_id
                          AND release.plan_type = 'cip' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'CAPA action requires open parent, sequence, active release and scoped actors'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_capa_actions_insert_gate BEFORE INSERT ON regulated_mdr_capa_actions
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_capa_action_insert();

            CREATE OR REPLACE FUNCTION validate_mdr_capa_effectiveness_insert()
            RETURNS trigger AS $$
            DECLARE capa_row regulated_mdr_capas%ROWTYPE;
            DECLARE expected_sequence integer;
            BEGIN
                SELECT * INTO capa_row FROM regulated_mdr_capas WHERE id = NEW.capa_id FOR UPDATE;
                SELECT COALESCE(MAX(review.sequence), 0) + 1 INTO expected_sequence
                    FROM regulated_mdr_capa_effectiveness_reviews review WHERE review.capa_id = NEW.capa_id;
                IF capa_row.id IS NULL OR capa_row.status <> 'open' OR NEW.study_id <> capa_row.study_id
                    OR NEW.sequence <> expected_sequence OR NEW.payload_sha256 !~ '^[0-9a-f]{64}$'
                    OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id)
                    OR EXISTS (SELECT 1 FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id AND action.status <> 'completed')
                    OR EXISTS (SELECT 1 FROM regulated_mdr_capa_effectiveness_reviews review
                        WHERE review.capa_id = NEW.capa_id AND review.outcome = 'effective')
                    OR NEW.reviewed_by IN (capa_row.opened_by, capa_row.owner_id)
                    OR EXISTS (
                        SELECT 1 FROM regulated_mdr_capa_actions action
                        WHERE action.capa_id = NEW.capa_id
                          AND NEW.reviewed_by IN (action.owner_id, action.completed_by, action.created_by)
                    )
                    OR NOT clinic_profiles_cd_actor_has_scope(NEW.reviewed_by, capa_row.study_id, capa_row.study_site_id, 'mdr.vigilance')
                    OR NOT EXISTS (
                        SELECT 1 FROM regulated_execution_releases release
                        WHERE release.id = capa_row.execution_release_id AND release.study_id = capa_row.study_id
                          AND release.plan_type = 'cip' AND release.status = 'active'
                    ) THEN RAISE EXCEPTION 'CAPA effectiveness requires completed actions and independent scoped reviewer'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER regulated_mdr_capa_effectiveness_insert_gate BEFORE INSERT ON regulated_mdr_capa_effectiveness_reviews
            FOR EACH ROW EXECUTE FUNCTION validate_mdr_capa_effectiveness_insert();

            CREATE OR REPLACE FUNCTION require_accepted_qc_for_performance_result()
            RETURNS trigger AS $$
            BEGIN
                IF NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL
                    OR NEW.execution_release_id IS NULL OR NEW.result_source_id IS NULL THEN
                    RAISE EXCEPTION 'performance result requires release, reviewed source, lab run, endpoint and QC decision';
                END IF;
                IF NOT EXISTS (
                    SELECT 1
                    FROM regulated_lab_runs r
                    JOIN regulated_assays a ON a.id = r.assay_id
                    JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                    JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                    JOIN regulated_ivdr_result_sources s ON s.id = NEW.result_source_id
                    WHERE r.id = NEW.lab_run_id AND r.study_id = NEW.study_id AND r.study_site_id = NEW.study_site_id
                      AND r.specimen_id = NEW.specimen_id AND r.analyzer_id = NEW.analyzer_id AND r.status = 'accepted'
                      AND q.decision IN ('accepted','override_accepted') AND a.plan_endpoint_id = NEW.plan_endpoint_id
                      AND x.id = NEW.execution_release_id AND x.status = 'active' AND x.plan_type = 'psp'
                      AND s.status = 'approved' AND s.lab_run_id = r.id AND s.specimen_id = NEW.specimen_id
                      AND s.execution_release_id = x.id AND s.plan_endpoint_id = NEW.plan_endpoint_id
                      AND s.source_payload_sha256 = NEW.source_payload_sha256
                ) THEN RAISE EXCEPTION 'performance result requires accepted QC and independently reviewed source'; END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }

    private function sqliteControls(): void
    {
        foreach (['regulated_mdr_safety_versions', 'regulated_mdr_reportability_snapshots', 'regulated_mdr_capa_effectiveness_reviews'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'profiles C/D operational evidence is append-only'); END");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'profiles C/D operational evidence is append-only'); END");
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS regulated_execution_releases_lifecycle;
            CREATE TRIGGER regulated_execution_releases_insert_gate BEFORE INSERT ON regulated_execution_releases
            WHEN NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
              OR NEW.superseded_by_id IS NOT NULL OR NEW.superseded_at IS NOT NULL
              OR NEW.version <> COALESCE((SELECT MAX(release.version) FROM regulated_execution_releases release
                    WHERE release.study_id = NEW.study_id AND release.plan_type = NEW.plan_type), 0) + 1
              OR length(NEW.manifest_sha256) <> 64 OR lower(NEW.manifest_sha256) <> NEW.manifest_sha256
              OR json_valid(NEW.manifest) = 0 OR clinic_sha256(NEW.manifest) <> NEW.manifest_sha256
              OR NOT EXISTS (
                SELECT 1 FROM users user_account JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = user_account.tenant_id
                WHERE user_account.id = NEW.created_by AND user_account.status = 'active'
                  AND (user_account.tenant_role IN ('tenant_admin','platform_admin') OR EXISTS (
                    SELECT 1 FROM clinic_profiles_cd_current_memberships membership
                    WHERE membership.user_id = NEW.created_by AND membership.study_id = NEW.study_id
                      AND membership.study_site_id IS NULL AND membership.role IN ('sponsor_admin','data_manager')
                  ))
              )
              OR NOT EXISTS (
                SELECT 1 FROM regulated_plan_versions plan
                JOIN regulated_study_profiles profile ON profile.id = plan.regulated_study_profile_id AND profile.study_id = plan.study_id
                JOIN study_build_releases build ON build.id = NEW.study_build_release_id AND build.study_id = plan.study_id AND build.regulated_profile_id = profile.id
                WHERE plan.id = NEW.plan_version_id AND plan.study_id = NEW.study_id AND plan.plan_type = NEW.plan_type
                  AND plan.status = 'approved' AND profile.status = 'active' AND profile.activated_at IS NOT NULL
                  AND build.status = 'approved' AND build.approved_at IS NOT NULL
                  AND json_extract(NEW.manifest, '$.contract') = 'clinic-regulated-execution-release.v1'
                  AND CAST(json_extract(NEW.manifest, '$.study_id') AS INTEGER) = NEW.study_id
                  AND CAST(json_extract(NEW.manifest, '$.profile_id') AS INTEGER) = profile.id
                  AND CAST(json_extract(NEW.manifest, '$.profile_version') AS INTEGER) = profile.version
                  AND json_extract(NEW.manifest, '$.plan.uuid') = plan.uuid
                  AND json_extract(NEW.manifest, '$.plan.type') = plan.plan_type
                  AND CAST(json_extract(NEW.manifest, '$.plan.version') AS INTEGER) = plan.version
                  AND json_extract(NEW.manifest, '$.plan.definition_sha256') = plan.definition_sha256
                  AND json_extract(NEW.manifest, '$.study_build.uuid') = build.uuid
                  AND CAST(json_extract(NEW.manifest, '$.study_build.version') AS INTEGER) = build.version
                  AND json_extract(NEW.manifest, '$.study_build.manifest_sha256') = build.manifest_sha256
                  AND json_array_length(NEW.manifest, '$.endpoints') = (SELECT COUNT(*) FROM regulated_plan_endpoints endpoint
                        WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id)
                  AND NOT EXISTS (SELECT 1 FROM regulated_plan_endpoints endpoint
                        WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id
                          AND NOT EXISTS (SELECT 1 FROM json_each(NEW.manifest, '$.endpoints') manifest_endpoint
                            WHERE json_extract(manifest_endpoint.value, '$.uuid') = endpoint.uuid
                              AND json_extract(manifest_endpoint.value, '$.code') = endpoint.endpoint_code
                              AND json_extract(manifest_endpoint.value, '$.role') = endpoint.endpoint_role
                              AND json_extract(manifest_endpoint.value, '$.domain') = endpoint.endpoint_domain
                              AND json_extract(manifest_endpoint.value, '$.unit') IS endpoint.unit
                              AND json_extract(manifest_endpoint.value, '$.definition_sha256') = endpoint.definition_sha256))
                  AND EXISTS (SELECT 1 FROM regulated_plan_endpoints endpoint WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id)
              )
            BEGIN SELECT RAISE(ABORT, 'execution release must start as a scoped draft over approved plan/build sources'); END;

            CREATE TRIGGER regulated_execution_releases_lifecycle BEFORE UPDATE ON regulated_execution_releases
            WHEN NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.plan_version_id IS NOT OLD.plan_version_id
              OR NEW.study_build_release_id IS NOT OLD.study_build_release_id OR NEW.plan_type IS NOT OLD.plan_type
              OR NEW.version IS NOT OLD.version OR NEW.manifest IS NOT OLD.manifest OR NEW.manifest_sha256 IS NOT OLD.manifest_sha256
              OR NEW.created_by IS NOT OLD.created_by
              OR NOT (
                (OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL
                  AND NEW.approved_by IS NOT NEW.created_by
                  AND json_valid(NEW.manifest) = 1 AND clinic_sha256(NEW.manifest) = NEW.manifest_sha256
                  AND EXISTS (
                    SELECT 1 FROM users user_account JOIN studies study ON study.id = NEW.study_id AND study.tenant_id = user_account.tenant_id
                    WHERE user_account.id = NEW.approved_by AND user_account.status = 'active'
                      AND (user_account.tenant_role IN ('tenant_admin','platform_admin') OR EXISTS (
                        SELECT 1 FROM clinic_profiles_cd_current_memberships membership
                        WHERE membership.user_id = NEW.approved_by AND membership.study_id = NEW.study_id
                          AND membership.study_site_id IS NULL AND membership.role IN ('sponsor_admin','data_manager')
                      ))
                  )
                  AND EXISTS (
                    SELECT 1 FROM regulated_plan_versions plan
                    JOIN regulated_study_profiles profile ON profile.id = plan.regulated_study_profile_id
                    JOIN study_build_releases build ON build.id = NEW.study_build_release_id
                    WHERE plan.id = NEW.plan_version_id AND plan.study_id = NEW.study_id AND plan.plan_type = NEW.plan_type
                      AND plan.status = 'approved' AND profile.id = build.regulated_profile_id AND profile.status = 'active'
                      AND profile.activated_at IS NOT NULL AND build.study_id = NEW.study_id
                      AND build.status = 'approved' AND build.approved_at IS NOT NULL
                      AND json_extract(NEW.manifest, '$.contract') = 'clinic-regulated-execution-release.v1'
                      AND CAST(json_extract(NEW.manifest, '$.study_id') AS INTEGER) = NEW.study_id
                      AND CAST(json_extract(NEW.manifest, '$.profile_id') AS INTEGER) = profile.id
                      AND CAST(json_extract(NEW.manifest, '$.profile_version') AS INTEGER) = profile.version
                      AND json_extract(NEW.manifest, '$.plan.uuid') = plan.uuid
                      AND json_extract(NEW.manifest, '$.plan.type') = plan.plan_type
                      AND CAST(json_extract(NEW.manifest, '$.plan.version') AS INTEGER) = plan.version
                      AND json_extract(NEW.manifest, '$.plan.definition_sha256') = plan.definition_sha256
                      AND json_extract(NEW.manifest, '$.study_build.uuid') = build.uuid
                      AND CAST(json_extract(NEW.manifest, '$.study_build.version') AS INTEGER) = build.version
                      AND json_extract(NEW.manifest, '$.study_build.manifest_sha256') = build.manifest_sha256
                      AND json_array_length(NEW.manifest, '$.endpoints') = (SELECT COUNT(*) FROM regulated_plan_endpoints endpoint
                            WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id)
                      AND NOT EXISTS (SELECT 1 FROM regulated_plan_endpoints endpoint
                            WHERE endpoint.plan_version_id = plan.id AND endpoint.study_id = plan.study_id
                              AND NOT EXISTS (SELECT 1 FROM json_each(NEW.manifest, '$.endpoints') manifest_endpoint
                                WHERE json_extract(manifest_endpoint.value, '$.uuid') = endpoint.uuid
                                  AND json_extract(manifest_endpoint.value, '$.code') = endpoint.endpoint_code
                                  AND json_extract(manifest_endpoint.value, '$.role') = endpoint.endpoint_role
                                  AND json_extract(manifest_endpoint.value, '$.domain') = endpoint.endpoint_domain
                                  AND json_extract(manifest_endpoint.value, '$.unit') IS endpoint.unit
                                  AND json_extract(manifest_endpoint.value, '$.definition_sha256') = endpoint.definition_sha256))
                  ))
                OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL
                  AND EXISTS (SELECT 1 FROM regulated_execution_releases successor
                    WHERE successor.id = NEW.superseded_by_id AND successor.id <> NEW.id AND successor.study_id = NEW.study_id
                      AND successor.plan_type = NEW.plan_type AND successor.status = 'draft' AND successor.version > NEW.version))
              )
            BEGIN SELECT RAISE(ABORT, 'invalid regulated execution release lifecycle or actor/source scope'); END;

            CREATE TRIGGER regulated_device_units_insert_gate BEFORE INSERT ON regulated_device_units
            WHEN NEW.status <> 'received' OR NEW.current_subject_id IS NOT NULL OR NEW.event_sequence <> 0 OR NEW.ledger_hash <> printf('%064d', 0)
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id AND release.plan_type = 'cip' AND release.status = 'active')
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.registered_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'device unit must start received under active CIP and a scoped MDR actor'); END;

            CREATE TRIGGER regulated_device_unit_events_insert_gate BEFORE INSERT ON regulated_device_unit_events
            WHEN NOT EXISTS (SELECT 1 FROM regulated_device_units unit WHERE unit.id = NEW.device_unit_id
                    AND unit.study_id = NEW.study_id AND unit.study_site_id = NEW.study_site_id)
              OR NEW.sequence <> (SELECT unit.event_sequence + 1 FROM regulated_device_units unit WHERE unit.id = NEW.device_unit_id)
              OR length(NEW.event_hash) <> 64 OR lower(NEW.event_hash) <> NEW.event_hash
              OR (NEW.sequence = 1 AND (NEW.action <> 'received' OR NEW.previous_hash IS NOT NULL OR NEW.subject_id IS NOT NULL))
              OR (NEW.sequence > 1 AND NEW.previous_hash IS NOT (SELECT unit.ledger_hash FROM regulated_device_units unit WHERE unit.id = NEW.device_unit_id))
              OR NEW.occurred_at < COALESCE((SELECT MAX(event.occurred_at) FROM regulated_device_unit_events event WHERE event.device_unit_id = NEW.device_unit_id), NEW.occurred_at)
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id AND release.plan_type = 'cip' AND release.status = 'active')
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.recorded_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR (NEW.sequence > 1 AND NOT EXISTS (SELECT 1 FROM regulated_device_units unit WHERE unit.id = NEW.device_unit_id AND (
                    (unit.status = 'received' AND NEW.action IN ('assigned','quarantined','returned','destroyed','reconciled'))
                    OR (unit.status = 'assigned' AND NEW.action IN ('used','implanted','quarantined','returned'))
                    OR (unit.status = 'used' AND NEW.action IN ('implanted','explanted','quarantined','returned'))
                    OR (unit.status = 'implanted' AND NEW.action = 'explanted')
                    OR (unit.status = 'explanted' AND NEW.action IN ('quarantined','returned','destroyed'))
                    OR (unit.status = 'quarantined' AND NEW.action IN ('released','returned','destroyed'))
                    OR (unit.status = 'released' AND NEW.action IN ('assigned','used','returned'))
                    OR (unit.status = 'returned' AND NEW.action IN ('destroyed','reconciled')))))
              OR (NEW.action IN ('assigned','used','implanted','explanted') AND NEW.subject_id IS NULL)
              OR (NEW.action IN ('quarantined','released','destroyed','reconciled') AND NEW.reason IS NULL)
              OR (NEW.action = 'destroyed' AND (NEW.witnessed_by IS NULL OR NEW.witnessed_by = NEW.recorded_by
                    OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                        WHERE actor_scope.user_id = NEW.witnessed_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                          AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                          AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))))
            BEGIN SELECT RAISE(ABORT, 'invalid device-unit ledger event sequence, transition, release or actor scope'); END;

            CREATE TRIGGER regulated_assays_insert_gate BEFORE INSERT ON regulated_assays
            WHEN NEW.status <> 'active' OR NEW.version < 1 OR length(NEW.definition_sha256) <> 64 OR lower(NEW.definition_sha256) <> NEW.definition_sha256
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.created_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL)
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release
                    JOIN regulated_plan_endpoints endpoint ON endpoint.id = NEW.plan_endpoint_id AND endpoint.plan_version_id = release.plan_version_id AND endpoint.study_id = release.study_id
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id AND release.plan_version_id = NEW.plan_version_id
                      AND release.plan_type = 'psp' AND release.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'assay requires active PSP endpoint and scoped IVDR actor'); END;

            CREATE TRIGGER regulated_lab_runs_insert_gate BEFORE INSERT ON regulated_lab_runs
            WHEN NEW.status <> 'open' OR NEW.completed_at IS NOT NULL
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.recorded_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release
                    JOIN regulated_assays assay ON assay.id = NEW.assay_id AND assay.study_id = NEW.study_id AND assay.execution_release_id = release.id AND assay.status = 'active'
                    JOIN regulated_specimens specimen ON specimen.id = NEW.specimen_id AND specimen.study_id = NEW.study_id
                        AND specimen.study_site_id = NEW.study_site_id AND specimen.execution_release_id = release.id
                    JOIN regulated_analyzers analyzer ON analyzer.id = NEW.analyzer_id AND analyzer.study_id = NEW.study_id
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id AND release.plan_type = 'psp' AND release.status = 'active'
                      AND specimen.status IN ('received','aliquoted','in_analysis','stored') AND analyzer.status = 'qualified'
                      AND analyzer.last_calibrated_at IS NOT NULL AND analyzer.last_calibrated_at <= NEW.started_at
                      AND (analyzer.study_site_id IS NULL OR analyzer.study_site_id = NEW.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'lab run must start open with controlled PSP specimen, assay, analyzer and actor'); END;

            CREATE TRIGGER regulated_lab_qc_results_insert_gate BEFORE INSERT ON regulated_lab_qc_results
            WHEN NOT EXISTS (SELECT 1 FROM regulated_lab_runs run JOIN regulated_execution_releases release ON release.id = run.execution_release_id
                    WHERE run.id = NEW.lab_run_id AND run.study_id = NEW.study_id AND run.status = 'open'
                      AND release.study_id = run.study_id AND release.plan_type = 'psp' AND release.status = 'active')
              OR NEW.sequence <> COALESCE((SELECT MAX(result.sequence) FROM regulated_lab_qc_results result WHERE result.lab_run_id = NEW.lab_run_id), 0) + 1
              OR NEW.expected_min > NEW.expected_max OR NEW.passed IS NOT (NEW.observed_value BETWEEN NEW.expected_min AND NEW.expected_max)
              OR NEW.occurred_at < (SELECT run.started_at FROM regulated_lab_runs run WHERE run.id = NEW.lab_run_id)
              OR NOT EXISTS (SELECT 1 FROM regulated_lab_runs run JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.user_id = NEW.recorded_by AND actor_scope.study_id = run.study_id AND actor_scope.scope = 'ivdr.laboratory'
                    WHERE run.id = NEW.lab_run_id AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = run.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = run.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'invalid QC result sequence, range, active run or actor scope'); END;

            CREATE TRIGGER regulated_lab_qc_decisions_insert_gate BEFORE INSERT ON regulated_lab_qc_decisions
            WHEN NEW.version <> 1 OR NEW.decision NOT IN ('accepted','rejected','pending_override')
              OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
              OR EXISTS (SELECT 1 FROM regulated_lab_qc_decisions decision WHERE decision.lab_run_id = NEW.lab_run_id)
              OR NOT EXISTS (SELECT 1 FROM regulated_lab_runs run JOIN regulated_execution_releases release ON release.id = run.execution_release_id
                    WHERE run.id = NEW.lab_run_id AND run.study_id = NEW.study_id AND run.status = 'open'
                      AND release.study_id = run.study_id AND release.plan_type = 'psp' AND release.status = 'active')
              OR NOT EXISTS (SELECT 1 FROM regulated_lab_qc_results result WHERE result.lab_run_id = NEW.lab_run_id)
              OR (NEW.decision = 'accepted' AND EXISTS (SELECT 1 FROM regulated_lab_qc_results result WHERE result.lab_run_id = NEW.lab_run_id AND result.passed = 0))
              OR (NEW.decision = 'pending_override' AND NOT EXISTS (SELECT 1 FROM regulated_lab_qc_results result WHERE result.lab_run_id = NEW.lab_run_id AND result.passed = 0))
              OR NOT EXISTS (SELECT 1 FROM regulated_lab_runs run JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.user_id = NEW.decided_by AND actor_scope.study_id = run.study_id AND actor_scope.scope = 'ivdr.laboratory'
                    WHERE run.id = NEW.lab_run_id AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = run.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = run.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'invalid initial QC decision, evidence or actor scope'); END;

            CREATE TRIGGER regulated_mdr_safety_versions_values_insert BEFORE INSERT ON regulated_mdr_safety_versions
            WHEN NEW.version_type NOT IN ('initial','follow_up','correction','nullification')
              OR NEW.classification NOT IN ('ae','ade','sae','sade','usade','device_deficiency','new_finding')
            BEGIN SELECT RAISE(ABORT, 'invalid MDR safety classification or version type'); END;

            CREATE TRIGGER regulated_safety_assessment_one_root_insert
            BEFORE INSERT ON regulated_safety_assessments
            WHEN NOT ((NEW.safety_case_version_id IS NOT NULL AND NEW.mdr_safety_version_id IS NULL) OR (NEW.safety_case_version_id IS NULL AND NEW.mdr_safety_version_id IS NOT NULL))
            BEGIN SELECT RAISE(ABORT, 'safety assessment requires exactly one version root'); END;

            CREATE TRIGGER regulated_mdr_reportability_values_insert BEFORE INSERT ON regulated_mdr_reportability_snapshots
            WHEN NEW.reportability NOT IN ('reportable','not_reportable','pending_follow_up')
              OR (NEW.reportability = 'reportable' AND NEW.initial_due_at IS NULL)
              OR (NEW.reportability <> 'reportable' AND NEW.initial_due_at IS NOT NULL)
            BEGIN SELECT RAISE(ABORT, 'invalid MDR reportability snapshot'); END;

            CREATE TRIGGER regulated_mdr_capas_values_insert BEFORE INSERT ON regulated_mdr_capas
            WHEN NEW.status <> 'open' OR NEW.accepted_by IS NOT NULL OR NEW.accepted_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'CAPA must start open'); END;
            CREATE TRIGGER regulated_mdr_capa_actions_values_insert BEFORE INSERT ON regulated_mdr_capa_actions
            WHEN NEW.action_type NOT IN ('corrective','preventive') OR NEW.status <> 'open'
              OR NEW.completion_evidence IS NOT NULL OR NEW.completion_sha256 IS NOT NULL OR NEW.completed_by IS NOT NULL OR NEW.completed_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'invalid CAPA action'); END;
            CREATE TRIGGER regulated_mdr_capa_effectiveness_values_insert BEFORE INSERT ON regulated_mdr_capa_effectiveness_reviews
            WHEN NEW.outcome NOT IN ('effective','ineffective')
            BEGIN SELECT RAISE(ABORT, 'invalid CAPA effectiveness outcome'); END;

            CREATE TRIGGER regulated_mdr_safety_versions_insert_gate BEFORE INSERT ON regulated_mdr_safety_versions
            WHEN NEW.version <> COALESCE((SELECT MAX(version.version) FROM regulated_mdr_safety_versions version
                    WHERE version.device_incident_id = NEW.device_incident_id), 0) + 1
              OR NEW.schema_version <> 'clinic-mdr-safety.v1' OR (NEW.version = 1 AND NEW.version_type <> 'initial')
              OR (NEW.version > 1 AND NEW.version_type = 'initial') OR length(NEW.payload_sha256) <> 64 OR lower(NEW.payload_sha256) <> NEW.payload_sha256
              OR NOT EXISTS (SELECT 1 FROM regulated_device_incidents incident WHERE incident.id = NEW.device_incident_id
                    AND incident.study_id = NEW.study_id AND incident.study_site_id = NEW.study_site_id
                    AND incident.device_id = NEW.device_id AND incident.execution_release_id = NEW.execution_release_id)
              OR (NEW.device_unit_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM regulated_device_units unit
                    WHERE unit.id = NEW.device_unit_id AND unit.study_id = NEW.study_id
                      AND unit.study_site_id = NEW.study_site_id AND unit.device_id = NEW.device_id))
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.created_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'invalid MDR safety sequence, incident lineage or actor scope'); END;

            CREATE TRIGGER regulated_safety_assessments_mdr_insert_gate BEFORE INSERT ON regulated_safety_assessments
            WHEN NEW.mdr_safety_version_id IS NOT NULL AND (
              NOT EXISTS (SELECT 1 FROM regulated_mdr_safety_versions version JOIN regulated_execution_releases release ON release.id = version.execution_release_id
                    WHERE version.id = NEW.mdr_safety_version_id AND release.study_id = version.study_id AND release.plan_type = 'cip' AND release.status = 'active')
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_safety_versions version JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.user_id = NEW.assessed_by AND actor_scope.study_id = version.study_id AND actor_scope.scope = 'mdr.vigilance'
                    WHERE version.id = NEW.mdr_safety_version_id
                      AND ((NEW.assessment_type = 'investigator' AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = version.study_site_id)
                            AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = version.study_site_id))
                           OR (NEW.assessment_type = 'sponsor' AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL)))
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_safety_versions version JOIN clinic_profiles_cd_current_memberships membership
                    ON membership.user_id = NEW.assessed_by AND membership.study_id = version.study_id
                    WHERE version.id = NEW.mdr_safety_version_id
                      AND membership.role = CASE WHEN NEW.assessment_type = 'investigator' THEN 'investigator' ELSE 'safety_officer' END
                      AND ((NEW.assessment_type = 'investigator' AND (membership.study_site_id IS NULL OR membership.study_site_id = version.study_site_id))
                           OR (NEW.assessment_type = 'sponsor' AND membership.study_site_id IS NULL)))
              OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                    WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id AND assessment.assessed_by = NEW.assessed_by)
            ) BEGIN SELECT RAISE(ABORT, 'MDR assessment requires active release, correct role/scope and independent actor'); END;

            CREATE TRIGGER regulated_mdr_reportability_insert_gate BEFORE INSERT ON regulated_mdr_reportability_snapshots
            WHEN NOT EXISTS (SELECT 1 FROM regulated_mdr_safety_versions version WHERE version.id = NEW.mdr_safety_version_id
                    AND version.device_incident_id = NEW.device_incident_id AND version.classification = NEW.classification
                    AND version.execution_release_id = NEW.execution_release_id)
              OR length(NEW.payload_sha256) <> 64 OR lower(NEW.payload_sha256) <> NEW.payload_sha256
              OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                    WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
              OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                    WHERE assessment.mdr_safety_version_id = NEW.mdr_safety_version_id AND assessment.assessed_by = NEW.finalized_by)
              OR NEW.finalized_by = (SELECT version.created_by FROM regulated_mdr_safety_versions version WHERE version.id = NEW.mdr_safety_version_id)
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    JOIN clinic_profiles_cd_current_memberships membership ON membership.user_id = actor_scope.user_id AND membership.study_id = actor_scope.study_id
                    WHERE actor_scope.user_id = NEW.finalized_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL
                      AND membership.study_site_id IS NULL AND membership.role = 'safety_officer')
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.owner_id AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR NEW.clock_started_at IS NOT (SELECT incident.awareness_at FROM regulated_device_incidents incident WHERE incident.id = NEW.device_incident_id)
            BEGIN SELECT RAISE(ABORT, 'MDR reportability requires complete assessments, independent finalizer and scoped owner'); END;

            CREATE TRIGGER regulated_mdr_capas_insert_gate BEFORE INSERT ON regulated_mdr_capas
            WHEN NEW.status <> 'open' OR NEW.accepted_by IS NOT NULL OR NEW.accepted_at IS NOT NULL
              OR NEW.sequence <> COALESCE((SELECT MAX(capa.sequence) FROM regulated_mdr_capas capa
                    WHERE capa.reportability_snapshot_id = NEW.reportability_snapshot_id), 0) + 1
              OR length(NEW.definition_sha256) <> 64 OR lower(NEW.definition_sha256) <> NEW.definition_sha256
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_reportability_snapshots snapshot WHERE snapshot.id = NEW.reportability_snapshot_id
                    AND snapshot.study_id = NEW.study_id AND snapshot.study_site_id = NEW.study_site_id AND snapshot.execution_release_id = NEW.execution_release_id)
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.opened_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.owner_id AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'CAPA must start open with sequential source and scoped actors'); END;

            CREATE TRIGGER regulated_mdr_capa_actions_insert_gate BEFORE INSERT ON regulated_mdr_capa_actions
            WHEN NEW.sequence <> COALESCE((SELECT MAX(action.sequence) FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id), 0) + 1
              OR NEW.status <> 'open' OR NEW.completion_evidence IS NOT NULL OR NEW.completion_sha256 IS NOT NULL OR NEW.completed_by IS NOT NULL OR NEW.completed_at IS NOT NULL
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN regulated_execution_releases release ON release.id = capa.execution_release_id
                    WHERE capa.id = NEW.capa_id AND capa.study_id = NEW.study_id AND capa.status = 'open'
                      AND release.study_id = capa.study_id AND release.plan_type = 'cip' AND release.status = 'active')
              OR (SELECT review.outcome FROM regulated_mdr_capa_effectiveness_reviews review
                    WHERE review.capa_id = NEW.capa_id ORDER BY review.sequence DESC LIMIT 1) = 'effective'
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.study_id = capa.study_id AND actor_scope.scope = 'mdr.vigilance' AND actor_scope.user_id = NEW.owner_id
                    WHERE capa.id = NEW.capa_id AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = capa.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = capa.study_site_id))
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.study_id = capa.study_id AND actor_scope.scope = 'mdr.vigilance' AND actor_scope.user_id = NEW.created_by
                    WHERE capa.id = NEW.capa_id AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = capa.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = capa.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'CAPA action requires open parent, sequence, active release and scoped actors'); END;

            CREATE TRIGGER regulated_mdr_capa_effectiveness_insert_gate BEFORE INSERT ON regulated_mdr_capa_effectiveness_reviews
            WHEN NEW.sequence <> COALESCE((SELECT MAX(review.sequence) FROM regulated_mdr_capa_effectiveness_reviews review WHERE review.capa_id = NEW.capa_id), 0) + 1
              OR length(NEW.payload_sha256) <> 64 OR lower(NEW.payload_sha256) <> NEW.payload_sha256
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN regulated_execution_releases release ON release.id = capa.execution_release_id
                    WHERE capa.id = NEW.capa_id AND capa.study_id = NEW.study_id AND capa.status = 'open'
                      AND release.study_id = capa.study_id AND release.plan_type = 'cip' AND release.status = 'active')
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id)
              OR EXISTS (SELECT 1 FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id AND action.status <> 'completed')
              OR EXISTS (SELECT 1 FROM regulated_mdr_capa_effectiveness_reviews review WHERE review.capa_id = NEW.capa_id AND review.outcome = 'effective')
              OR NEW.reviewed_by IN ((SELECT capa.opened_by FROM regulated_mdr_capas capa WHERE capa.id = NEW.capa_id),
                                     (SELECT capa.owner_id FROM regulated_mdr_capas capa WHERE capa.id = NEW.capa_id))
              OR EXISTS (SELECT 1 FROM regulated_mdr_capa_actions action WHERE action.capa_id = NEW.capa_id
                    AND NEW.reviewed_by IN (action.owner_id, action.completed_by, action.created_by))
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.study_id = capa.study_id AND actor_scope.scope = 'mdr.vigilance' AND actor_scope.user_id = NEW.reviewed_by
                    WHERE capa.id = NEW.capa_id AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = capa.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = capa.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'CAPA effectiveness requires completed actions and independent scoped reviewer'); END;

            CREATE TRIGGER regulated_mdr_capa_actions_no_delete BEFORE DELETE ON regulated_mdr_capa_actions BEGIN SELECT RAISE(ABORT, 'CAPA actions are append-only'); END;
            CREATE TRIGGER regulated_mdr_capa_actions_controlled BEFORE UPDATE ON regulated_mdr_capa_actions
            WHEN OLD.status <> 'open' OR NEW.status <> 'completed' OR NEW.completion_evidence IS NULL OR NEW.completion_sha256 IS NULL OR NEW.completed_by IS NULL OR NEW.completed_at IS NULL
              OR length(NEW.completion_sha256) <> 64 OR lower(NEW.completion_sha256) <> NEW.completion_sha256
              OR NEW.capa_id <> OLD.capa_id OR NEW.study_id <> OLD.study_id OR NEW.sequence <> OLD.sequence OR NEW.action_type <> OLD.action_type OR NEW.description <> OLD.description OR NEW.owner_id <> OLD.owner_id OR NEW.due_date <> OLD.due_date OR NEW.created_by <> OLD.created_by
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capas capa JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                    ON actor_scope.study_id = capa.study_id AND actor_scope.scope = 'mdr.vigilance' AND actor_scope.user_id = NEW.completed_by
                    WHERE capa.id = NEW.capa_id AND capa.status = 'open'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = capa.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = capa.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'invalid CAPA action lifecycle'); END;

            CREATE TRIGGER regulated_mdr_capas_no_delete BEFORE DELETE ON regulated_mdr_capas BEGIN SELECT RAISE(ABORT, 'CAPA evidence is append-only'); END;
            CREATE TRIGGER regulated_mdr_capas_controlled BEFORE UPDATE ON regulated_mdr_capas
            WHEN OLD.status <> 'open' OR NEW.status <> 'closed' OR NEW.accepted_by IS NULL OR NEW.accepted_at IS NULL OR NEW.accepted_by IN (OLD.opened_by, OLD.owner_id)
              OR NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
              OR NEW.execution_release_id IS NOT OLD.execution_release_id OR NEW.reportability_snapshot_id IS NOT OLD.reportability_snapshot_id
              OR NEW.sequence IS NOT OLD.sequence OR NEW.root_cause IS NOT OLD.root_cause OR NEW.root_cause_method IS NOT OLD.root_cause_method
              OR NEW.owner_id IS NOT OLD.owner_id OR NEW.target_close_date IS NOT OLD.target_close_date OR NEW.definition_sha256 IS NOT OLD.definition_sha256
              OR NEW.opened_by IS NOT OLD.opened_by OR NEW.opened_at IS NOT OLD.opened_at
              OR EXISTS (SELECT 1 FROM regulated_mdr_capa_actions a WHERE a.capa_id = OLD.id AND a.status <> 'completed')
              OR NOT EXISTS (SELECT 1 FROM regulated_mdr_capa_actions a WHERE a.capa_id = OLD.id)
              OR (SELECT r.outcome FROM regulated_mdr_capa_effectiveness_reviews r WHERE r.capa_id = OLD.id ORDER BY r.sequence DESC LIMIT 1) IS NOT 'effective'
              OR NEW.accepted_by = (SELECT reviewed_by FROM regulated_mdr_capa_effectiveness_reviews WHERE capa_id = OLD.id ORDER BY sequence DESC LIMIT 1)
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.accepted_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'mdr.vigilance'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
            BEGIN SELECT RAISE(ABORT, 'invalid CAPA lifecycle'); END;

            CREATE TRIGGER regulated_ivdr_result_sources_values_insert BEFORE INSERT ON regulated_ivdr_result_sources
            WHEN NEW.source_mode NOT IN ('authenticated_inbound','manual') OR NEW.status <> 'pending'
              OR NEW.reviewed_by IS NOT NULL OR NEW.reviewed_at IS NOT NULL OR NEW.review_reason IS NOT NULL
              OR length(NEW.source_payload_sha256) <> 64 OR lower(NEW.source_payload_sha256) <> NEW.source_payload_sha256
              OR length(NEW.snapshot_sha256) <> 64 OR lower(NEW.snapshot_sha256) <> NEW.snapshot_sha256
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.staged_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release
                    JOIN regulated_lab_runs run ON run.id = NEW.lab_run_id AND run.study_id = NEW.study_id
                      AND run.study_site_id = NEW.study_site_id AND run.execution_release_id = release.id AND run.specimen_id = NEW.specimen_id
                    JOIN regulated_assays assay ON assay.id = run.assay_id AND assay.study_id = run.study_id AND assay.execution_release_id = release.id
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                      AND release.plan_version_id = NEW.plan_version_id AND release.plan_type = 'psp' AND release.status = 'active'
                      AND run.status = 'accepted' AND assay.plan_endpoint_id = NEW.plan_endpoint_id)
              OR (NEW.source_mode = 'authenticated_inbound' AND (NEW.clinical_integration_id IS NULL OR NEW.inbound_clinical_message_id IS NULL OR NEW.clinical_mapping_version_id IS NULL OR NEW.mapping_crf_form_id IS NULL))
              OR (NEW.source_mode = 'manual' AND (NEW.clinical_integration_id IS NOT NULL OR NEW.inbound_clinical_message_id IS NOT NULL OR NEW.clinical_mapping_version_id IS NOT NULL OR NEW.mapping_crf_form_id IS NOT NULL OR NEW.external_identifier IS NULL))
              OR (NEW.source_mode = 'authenticated_inbound' AND NOT EXISTS (
                SELECT 1 FROM clinical_integrations i
                JOIN inbound_clinical_messages m ON m.id = NEW.inbound_clinical_message_id AND m.clinical_integration_id = i.id
                JOIN clinical_mapping_versions v ON v.id = NEW.clinical_mapping_version_id AND v.clinical_integration_id = i.id
                  AND v.study_id = NEW.study_id AND v.crf_form_id = NEW.mapping_crf_form_id
                WHERE i.id = NEW.clinical_integration_id AND i.study_id = NEW.study_id
                  AND (i.study_site_id IS NULL OR i.study_site_id = NEW.study_site_id) AND i.status = 'active'
                  AND m.status = 'received' AND m.validation_status = 'locally_validated' AND m.payload IS NOT NULL
                  AND m.payload_sha256 = NEW.source_payload_sha256
                  AND v.status = 'approved' AND v.approved_at IS NOT NULL AND v.approved_by IS NOT NULL AND v.approved_by IS NOT v.created_by
                  AND (v.effective_from IS NULL OR v.effective_from <= CURRENT_TIMESTAMP)
              ))
            BEGIN SELECT RAISE(ABORT, 'invalid IVDR result source origin'); END;

            CREATE TRIGGER regulated_ivdr_result_sources_no_delete BEFORE DELETE ON regulated_ivdr_result_sources BEGIN SELECT RAISE(ABORT, 'IVDR result sources are append-only'); END;
            CREATE TRIGGER regulated_ivdr_result_sources_controlled BEFORE UPDATE ON regulated_ivdr_result_sources
            WHEN OLD.status <> 'pending' OR NEW.status NOT IN ('approved','rejected') OR NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL OR NEW.review_reason IS NULL OR NEW.reviewed_by = OLD.staged_by
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.reviewed_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = NEW.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = NEW.study_site_id))
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release WHERE release.id = NEW.execution_release_id
                    AND release.study_id = NEW.study_id AND release.plan_type = 'psp' AND release.status = 'active')
              OR NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
              OR NEW.execution_release_id IS NOT OLD.execution_release_id OR NEW.plan_version_id IS NOT OLD.plan_version_id
              OR NEW.plan_endpoint_id IS NOT OLD.plan_endpoint_id OR NEW.lab_run_id IS NOT OLD.lab_run_id OR NEW.specimen_id IS NOT OLD.specimen_id
              OR NEW.source_mode IS NOT OLD.source_mode OR NEW.clinical_integration_id IS NOT OLD.clinical_integration_id
              OR NEW.inbound_clinical_message_id IS NOT OLD.inbound_clinical_message_id OR NEW.clinical_mapping_version_id IS NOT OLD.clinical_mapping_version_id
              OR NEW.mapping_crf_form_id IS NOT OLD.mapping_crf_form_id OR NEW.external_identifier IS NOT OLD.external_identifier
              OR NEW.source_payload_sha256 IS NOT OLD.source_payload_sha256 OR NEW.proposed_value IS NOT OLD.proposed_value
              OR NEW.proposed_unit IS NOT OLD.proposed_unit OR NEW.snapshot_payload IS NOT OLD.snapshot_payload
              OR NEW.snapshot_sha256 IS NOT OLD.snapshot_sha256 OR NEW.staged_by IS NOT OLD.staged_by OR NEW.staged_at IS NOT OLD.staged_at
            BEGIN SELECT RAISE(ABORT, 'invalid IVDR result-source review lifecycle'); END;

            CREATE TRIGGER regulated_ivdr_analysis_snapshots_values_insert BEFORE INSERT ON regulated_ivdr_analysis_snapshots
            WHEN NEW.denominator <> NEW.included_count + NEW.excluded_count
              OR NEW.included_count <> NEW.valid_count + NEW.invalid_count + NEW.indeterminate_count
              OR NEW.included_count = 0 OR NEW.status <> 'building' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL
              OR NEW.version <> COALESCE((SELECT MAX(snapshot.version) FROM regulated_ivdr_analysis_snapshots snapshot
                    WHERE snapshot.study_id = NEW.study_id AND snapshot.plan_endpoint_id = NEW.plan_endpoint_id), 0) + 1
              OR length(NEW.snapshot_sha256) <> 64 OR lower(NEW.snapshot_sha256) <> NEW.snapshot_sha256
              OR NOT EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.created_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL)
              OR NOT EXISTS (SELECT 1 FROM regulated_execution_releases release JOIN regulated_plan_endpoints endpoint
                    ON endpoint.id = NEW.plan_endpoint_id AND endpoint.plan_version_id = release.plan_version_id AND endpoint.study_id = release.study_id
                    WHERE release.id = NEW.execution_release_id AND release.study_id = NEW.study_id
                      AND release.plan_version_id = NEW.plan_version_id AND release.plan_type = 'psp' AND release.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'invalid IVDR analysis counts'); END;

            CREATE TRIGGER regulated_ivdr_analysis_population_values_insert BEFORE INSERT ON regulated_ivdr_analysis_population
            WHEN NOT EXISTS (SELECT 1 FROM regulated_ivdr_analysis_snapshots snapshot
                    WHERE snapshot.id = NEW.analysis_snapshot_id AND snapshot.study_id = NEW.study_id
                      AND snapshot.execution_release_id = NEW.execution_release_id AND snapshot.plan_endpoint_id = NEW.plan_endpoint_id
                      AND snapshot.status = 'building')
              OR (NEW.disposition = 'included' AND (NEW.performance_result_id IS NULL OR NEW.validity NOT IN ('valid','invalid','indeterminate')
                    OR NEW.exclusion_reason IS NOT NULL OR NEW.source_snapshot_sha256 IS NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_performance_results result JOIN regulated_ivdr_result_sources source ON source.id = result.result_source_id
                        WHERE result.id = NEW.performance_result_id AND result.study_id = NEW.study_id
                          AND result.execution_release_id = NEW.execution_release_id AND result.plan_endpoint_id = NEW.plan_endpoint_id
                          AND result.specimen_id = NEW.specimen_id AND result.validity = NEW.validity
                          AND source.status = 'approved' AND source.snapshot_sha256 = NEW.source_snapshot_sha256)))
              OR (NEW.disposition = 'excluded' AND (NEW.performance_result_id IS NOT NULL OR NEW.validity IS NOT NULL
                    OR NEW.exclusion_reason IS NULL OR NEW.source_snapshot_sha256 IS NOT NULL
                    OR NOT EXISTS (SELECT 1 FROM regulated_specimens specimen WHERE specimen.id = NEW.specimen_id
                        AND specimen.study_id = NEW.study_id AND specimen.execution_release_id = NEW.execution_release_id)))
              OR NEW.disposition NOT IN ('included','excluded')
            BEGIN SELECT RAISE(ABORT, 'invalid IVDR analysis population lineage'); END;
            CREATE TRIGGER regulated_ivdr_analysis_population_no_update BEFORE UPDATE ON regulated_ivdr_analysis_population
            BEGIN SELECT RAISE(ABORT, 'IVDR analysis population is append-only'); END;
            CREATE TRIGGER regulated_ivdr_analysis_population_no_delete BEFORE DELETE ON regulated_ivdr_analysis_population
            BEGIN SELECT RAISE(ABORT, 'IVDR analysis population is append-only'); END;

            CREATE TRIGGER regulated_ivdr_analysis_snapshots_no_delete BEFORE DELETE ON regulated_ivdr_analysis_snapshots BEGIN SELECT RAISE(ABORT, 'IVDR analysis snapshots are append-only'); END;
            CREATE TRIGGER regulated_ivdr_analysis_snapshots_controlled BEFORE UPDATE ON regulated_ivdr_analysis_snapshots
            WHEN NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.execution_release_id IS NOT OLD.execution_release_id
              OR NEW.plan_version_id IS NOT OLD.plan_version_id OR NEW.plan_endpoint_id IS NOT OLD.plan_endpoint_id OR NEW.version IS NOT OLD.version
              OR NEW.denominator IS NOT OLD.denominator OR NEW.included_count IS NOT OLD.included_count OR NEW.excluded_count IS NOT OLD.excluded_count
              OR NEW.valid_count IS NOT OLD.valid_count OR NEW.invalid_count IS NOT OLD.invalid_count OR NEW.indeterminate_count IS NOT OLD.indeterminate_count
              OR NEW.snapshot_payload IS NOT OLD.snapshot_payload OR NEW.snapshot_sha256 IS NOT OLD.snapshot_sha256 OR NEW.created_by IS NOT OLD.created_by
              OR NOT (
                (OLD.status = 'building' AND NEW.status = 'draft' AND NEW.approved_by IS NULL AND NEW.approved_at IS NULL
                  AND NEW.denominator = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id)
                  AND NEW.included_count = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included')
                  AND NEW.excluded_count = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'excluded')
                  AND NEW.valid_count = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'valid')
                  AND NEW.invalid_count = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'invalid')
                  AND NEW.indeterminate_count = (SELECT COUNT(*) FROM regulated_ivdr_analysis_population population WHERE population.analysis_snapshot_id = NEW.id AND population.disposition = 'included' AND population.validity = 'indeterminate'))
                OR (OLD.status = 'draft' AND NEW.status = 'approved' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by <> OLD.created_by
                  AND EXISTS (SELECT 1 FROM clinic_profiles_cd_current_regulated_scopes actor_scope
                    WHERE actor_scope.user_id = NEW.approved_by AND actor_scope.study_id = NEW.study_id AND actor_scope.scope = 'ivdr.laboratory'
                      AND actor_scope.membership_site_id IS NULL AND actor_scope.grant_site_id IS NULL)
                  AND EXISTS (SELECT 1 FROM regulated_execution_releases release WHERE release.id = NEW.execution_release_id
                    AND release.study_id = NEW.study_id AND release.plan_type = 'psp' AND release.status = 'active'))
              )
            BEGIN SELECT RAISE(ABORT, 'invalid IVDR analysis approval lifecycle'); END;

            CREATE TRIGGER IF NOT EXISTS regulated_specimen_chain_no_update BEFORE UPDATE ON regulated_specimen_chain BEGIN SELECT RAISE(ABORT, 'specimen custody is append-only'); END;
            CREATE TRIGGER IF NOT EXISTS regulated_specimen_chain_no_delete BEFORE DELETE ON regulated_specimen_chain BEGIN SELECT RAISE(ABORT, 'specimen custody is append-only'); END;
            CREATE TRIGGER IF NOT EXISTS regulated_specimen_volume_events_no_update BEFORE UPDATE ON regulated_specimen_volume_events BEGIN SELECT RAISE(ABORT, 'specimen volume evidence is append-only'); END;
            CREATE TRIGGER IF NOT EXISTS regulated_specimen_volume_events_no_delete BEFORE DELETE ON regulated_specimen_volume_events BEGIN SELECT RAISE(ABORT, 'specimen volume evidence is append-only'); END;
            CREATE TRIGGER IF NOT EXISTS regulated_performance_results_no_update BEFORE UPDATE ON regulated_performance_results BEGIN SELECT RAISE(ABORT, 'performance results are append-only'); END;
            CREATE TRIGGER IF NOT EXISTS regulated_performance_results_no_delete BEFORE DELETE ON regulated_performance_results BEGIN SELECT RAISE(ABORT, 'performance results are append-only'); END;

            CREATE TRIGGER regulated_device_units_no_delete BEFORE DELETE ON regulated_device_units BEGIN SELECT RAISE(ABORT, 'physical device units are append-only'); END;
            CREATE TRIGGER regulated_device_units_controlled BEFORE UPDATE ON regulated_device_units
            WHEN NEW.event_sequence <> OLD.event_sequence + 1 OR NOT EXISTS (
                SELECT 1 FROM regulated_device_unit_events e WHERE e.device_unit_id = OLD.id AND e.sequence = NEW.event_sequence AND e.action = NEW.status AND e.event_hash = NEW.ledger_hash
            )
              OR NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.device_id IS NOT OLD.device_id
              OR NEW.study_site_id IS NOT OLD.study_site_id OR NEW.execution_release_id IS NOT OLD.execution_release_id
              OR NEW.unit_identifier IS NOT OLD.unit_identifier OR NEW.udi_pi IS NOT OLD.udi_pi OR NEW.serial_number IS NOT OLD.serial_number
              OR NEW.lot_number IS NOT OLD.lot_number OR NEW.batch_number IS NOT OLD.batch_number OR NEW.role IS NOT OLD.role
              OR NEW.registered_by IS NOT OLD.registered_by OR NEW.registered_at IS NOT OLD.registered_at
            BEGIN SELECT RAISE(ABORT, 'device unit summary requires its next immutable ledger event'); END;

            CREATE TRIGGER regulated_lab_runs_no_delete BEFORE DELETE ON regulated_lab_runs BEGIN SELECT RAISE(ABORT, 'lab runs are append-only'); END;
            CREATE TRIGGER regulated_lab_runs_controlled BEFORE UPDATE ON regulated_lab_runs
            WHEN NOT ((OLD.status = 'open' AND NEW.status IN ('accepted','rejected','pending_override')) OR (OLD.status = 'pending_override' AND NEW.status = 'accepted'))
              OR (NEW.status = 'pending_override' AND NEW.completed_at IS NOT NULL) OR (NEW.status IN ('accepted','rejected') AND NEW.completed_at IS NULL)
              OR (OLD.status = 'open' AND NOT EXISTS (SELECT 1 FROM regulated_lab_qc_decisions decision
                    WHERE decision.lab_run_id = NEW.id AND (decision.decision = NEW.status OR (NEW.status = 'pending_override' AND decision.decision = 'pending_override'))))
              OR (OLD.status = 'pending_override' AND NOT EXISTS (SELECT 1 FROM regulated_lab_qc_decisions decision
                    WHERE decision.lab_run_id = NEW.id AND decision.decision = 'override_accepted'))
              OR NEW.uuid IS NOT OLD.uuid OR NEW.study_id IS NOT OLD.study_id OR NEW.study_site_id IS NOT OLD.study_site_id
              OR NEW.specimen_id IS NOT OLD.specimen_id OR NEW.analyzer_id IS NOT OLD.analyzer_id OR NEW.assay_id IS NOT OLD.assay_id
              OR NEW.execution_release_id IS NOT OLD.execution_release_id OR NEW.run_number IS NOT OLD.run_number
              OR NEW.reagent_lot IS NOT OLD.reagent_lot OR NEW.calibrator_lot IS NOT OLD.calibrator_lot OR NEW.control_lot IS NOT OLD.control_lot
              OR NEW.started_at IS NOT OLD.started_at OR NEW.recorded_by IS NOT OLD.recorded_by
            BEGIN SELECT RAISE(ABORT, 'invalid lab run lifecycle'); END;

            CREATE TRIGGER regulated_lab_qc_decisions_no_delete BEFORE DELETE ON regulated_lab_qc_decisions BEGIN SELECT RAISE(ABORT, 'QC decisions are append-only'); END;
            CREATE TRIGGER regulated_lab_qc_decisions_controlled BEFORE UPDATE ON regulated_lab_qc_decisions
            WHEN OLD.decision <> 'pending_override' OR NEW.decision <> 'override_accepted' OR NEW.approved_by IS NULL OR NEW.approved_at IS NULL OR NEW.approved_by = OLD.decided_by
              OR NOT EXISTS (SELECT 1 FROM regulated_lab_runs run JOIN regulated_execution_releases release ON release.id = run.execution_release_id
                    JOIN clinic_profiles_cd_current_regulated_scopes actor_scope
                      ON actor_scope.user_id = NEW.approved_by AND actor_scope.study_id = run.study_id AND actor_scope.scope = 'ivdr.laboratory'
                    WHERE run.id = NEW.lab_run_id AND run.study_id = NEW.study_id AND run.status = 'pending_override'
                      AND release.study_id = run.study_id AND release.plan_type = 'psp' AND release.status = 'active'
                      AND (actor_scope.membership_site_id IS NULL OR actor_scope.membership_site_id = run.study_site_id)
                      AND (actor_scope.grant_site_id IS NULL OR actor_scope.grant_site_id = run.study_site_id))
              OR NEW.uuid IS NOT OLD.uuid OR NEW.lab_run_id IS NOT OLD.lab_run_id OR NEW.study_id IS NOT OLD.study_id
              OR NEW.version IS NOT OLD.version OR NEW.reason IS NOT OLD.reason OR NEW.decided_by IS NOT OLD.decided_by OR NEW.decided_at IS NOT OLD.decided_at
            BEGIN SELECT RAISE(ABORT, 'invalid QC override lifecycle'); END;

            CREATE TRIGGER regulated_specimen_chain_release_gate BEFORE INSERT ON regulated_specimen_chain
            WHEN NEW.execution_release_id IS NULL OR NEW.study_id IS NULL OR NEW.study_site_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM regulated_execution_releases x WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id AND x.plan_type = 'psp' AND x.status = 'active'
            ) BEGIN SELECT RAISE(ABORT, 'IVDR evidence requires an active scoped PSP execution release'); END;
            CREATE TRIGGER regulated_specimen_volume_release_gate BEFORE INSERT ON regulated_specimen_volume_events
            WHEN NEW.execution_release_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM regulated_execution_releases x WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id AND x.plan_type = 'psp' AND x.status = 'active'
            ) BEGIN SELECT RAISE(ABORT, 'IVDR evidence requires an active scoped PSP execution release'); END;

            CREATE TRIGGER regulated_mdr_safety_release_gate BEFORE INSERT ON regulated_mdr_safety_versions
            WHEN NOT EXISTS (SELECT 1 FROM regulated_execution_releases x WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id AND x.plan_type = 'cip' AND x.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'MDR evidence requires an active scoped CIP execution release'); END;
            CREATE TRIGGER regulated_mdr_reportability_release_gate BEFORE INSERT ON regulated_mdr_reportability_snapshots
            WHEN NOT EXISTS (SELECT 1 FROM regulated_execution_releases x WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id AND x.plan_type = 'cip' AND x.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'MDR evidence requires an active scoped CIP execution release'); END;
            CREATE TRIGGER regulated_mdr_capa_release_gate BEFORE INSERT ON regulated_mdr_capas
            WHEN NOT EXISTS (SELECT 1 FROM regulated_execution_releases x WHERE x.id = NEW.execution_release_id AND x.study_id = NEW.study_id AND x.plan_type = 'cip' AND x.status = 'active')
            BEGIN SELECT RAISE(ABORT, 'MDR evidence requires an active scoped CIP execution release'); END;

            DROP TRIGGER IF EXISTS regulated_performance_results_qc_gate;
            CREATE TRIGGER regulated_performance_results_qc_gate BEFORE INSERT ON regulated_performance_results
            WHEN NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL OR NEW.execution_release_id IS NULL OR NEW.result_source_id IS NULL
              OR NOT EXISTS (
                SELECT 1 FROM regulated_lab_runs r
                JOIN regulated_assays a ON a.id = r.assay_id
                JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                JOIN regulated_ivdr_result_sources s ON s.id = NEW.result_source_id
                WHERE r.id = NEW.lab_run_id AND r.study_id = NEW.study_id AND r.study_site_id = NEW.study_site_id
                  AND r.specimen_id = NEW.specimen_id AND r.analyzer_id = NEW.analyzer_id AND r.status = 'accepted'
                  AND q.decision IN ('accepted','override_accepted') AND a.plan_endpoint_id = NEW.plan_endpoint_id
                  AND x.id = NEW.execution_release_id AND x.status = 'active' AND x.plan_type = 'psp'
                  AND s.status = 'approved' AND s.lab_run_id = r.id AND s.specimen_id = NEW.specimen_id
                  AND s.execution_release_id = x.id AND s.plan_endpoint_id = NEW.plan_endpoint_id
                  AND s.source_payload_sha256 = NEW.source_payload_sha256
              )
            BEGIN SELECT RAISE(ABORT, 'performance result requires accepted QC and independently reviewed source'); END;
        SQL);
    }

    public function down(): void
    {
        $isPostgres = DB::getDriverName() === 'pgsql';
        if ($isPostgres) {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_safety_assessments_append_only ON regulated_safety_assessments;
                ALTER TABLE regulated_safety_assessments DROP CONSTRAINT IF EXISTS regulated_safety_assessment_one_root_check;
                DROP FUNCTION IF EXISTS validate_mdr_capa_effectiveness_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_mdr_capa_action_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_mdr_capa_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_mdr_reportability_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_mdr_safety_assessment_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_mdr_safety_version_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_ivdr_analysis_population_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_ivdr_analysis_snapshot_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_lab_qc_decision_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_lab_qc_result_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_lab_run_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_assay_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_device_unit_event_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_device_unit_insert() CASCADE;
                DROP FUNCTION IF EXISTS validate_profiles_cd_execution_release_insert() CASCADE;
                DROP FUNCTION IF EXISTS require_mdr_execution_release() CASCADE;
                DROP FUNCTION IF EXISTS require_profiles_cd_event_release() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_lab_qc_decision() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_lab_run() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_device_unit_summary() CASCADE;
                DROP FUNCTION IF EXISTS protect_ivdr_analysis_snapshot() CASCADE;
                DROP FUNCTION IF EXISTS require_controlled_ivdr_result_source() CASCADE;
                DROP FUNCTION IF EXISTS protect_ivdr_result_source() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_mdr_capa() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_mdr_capa_action() CASCADE;
                DROP FUNCTION IF EXISTS prevent_profiles_cd_operations_mutation() CASCADE;
                DROP FUNCTION IF EXISTS protect_regulated_execution_release() CASCADE;
                DROP FUNCTION IF EXISTS clinic_profiles_cd_execution_manifest_matches(text, text, bigint, bigint, bigint, text) CASCADE;
                DROP FUNCTION IF EXISTS clinic_profiles_cd_actor_has_scope(bigint, bigint, bigint, text) CASCADE;
                DROP FUNCTION IF EXISTS clinic_profiles_cd_actor_can_manage(bigint, bigint) CASCADE;
                DROP VIEW IF EXISTS clinic_profiles_cd_current_regulated_scopes;
                DROP VIEW IF EXISTS clinic_profiles_cd_current_memberships;

                CREATE OR REPLACE FUNCTION protect_regulated_execution_release()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'regulated execution releases are append-only'; END IF;
                    IF to_jsonb(NEW) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at']
                        IS DISTINCT FROM to_jsonb(OLD) - ARRAY['status','approved_by','approved_at','superseded_by_id','superseded_at','updated_at'] THEN
                        RAISE EXCEPTION 'regulated execution release definition is immutable';
                    END IF;
                    IF NOT (
                        (OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS DISTINCT FROM NEW.created_by)
                        OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL)
                    ) THEN RAISE EXCEPTION 'invalid regulated execution release lifecycle'; END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER regulated_execution_releases_lifecycle
                BEFORE UPDATE OR DELETE ON regulated_execution_releases
                FOR EACH ROW EXECUTE FUNCTION protect_regulated_execution_release();
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->dropSqliteSafetyAssessmentTriggers();
            $this->dropSqliteProfilesCdOperationTriggers();
            DB::unprepared(<<<'SQL'
                DROP VIEW IF EXISTS clinic_profiles_cd_current_regulated_scopes;
                DROP VIEW IF EXISTS clinic_profiles_cd_current_memberships;
                CREATE TRIGGER regulated_execution_releases_lifecycle
                BEFORE UPDATE ON regulated_execution_releases
                WHEN NOT (
                    (OLD.status = 'draft' AND NEW.status = 'active' AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL AND NEW.approved_by IS NOT NEW.created_by)
                    OR (OLD.status = 'active' AND NEW.status = 'superseded' AND NEW.superseded_by_id IS NOT NULL AND NEW.superseded_at IS NOT NULL)
                )
                BEGIN SELECT RAISE(ABORT, 'invalid regulated execution release lifecycle'); END;
            SQL);
        }

        Schema::dropIfExists('regulated_ivdr_analysis_population');
        Schema::dropIfExists('regulated_ivdr_analysis_snapshots');
        Schema::table('regulated_performance_results', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_performance_result_source_scope_fk');
            } else {
                $table->dropForeign(['result_source_id', 'study_id', 'study_site_id', 'lab_run_id', 'execution_release_id', 'plan_endpoint_id']);
            }
            $table->dropConstrainedForeignId('result_source_id');
            $table->dropConstrainedForeignId('execution_release_id');
        });
        Schema::dropIfExists('regulated_ivdr_result_sources');
        $this->restorePreviousPerformanceResultGate();
        Schema::table('regulated_specimen_volume_events', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_specimen_volume_release_fk');
            } else {
                $table->dropForeign(['execution_release_id', 'study_id']);
            }
            $table->dropConstrainedForeignId('execution_release_id');
        });
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER IF NOT EXISTS regulated_specimen_volume_events_no_update BEFORE UPDATE ON regulated_specimen_volume_events BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END;
                CREATE TRIGGER IF NOT EXISTS regulated_specimen_volume_events_no_delete BEFORE DELETE ON regulated_specimen_volume_events BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END;
            SQL);
        }
        Schema::table('regulated_specimen_chain', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_specimen_chain_release_fk');
                $table->dropForeign('reg_specimen_chain_scope_fk');
            } else {
                $table->dropForeign(['execution_release_id', 'study_id']);
                $table->dropForeign(['specimen_id', 'study_id', 'study_site_id']);
            }
            $table->dropConstrainedForeignId('execution_release_id');
            $table->dropConstrainedForeignId('study_site_id');
            $table->dropConstrainedForeignId('study_id');
        });
        Schema::table('regulated_specimens', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_specimen_execution_release_fk');
            } else {
                $table->dropForeign(['execution_release_id', 'study_id']);
            }
            $table->dropConstrainedForeignId('execution_release_id');
        });
        Schema::dropIfExists('regulated_mdr_capa_effectiveness_reviews');
        Schema::dropIfExists('regulated_mdr_capa_actions');
        Schema::dropIfExists('regulated_mdr_capas');
        Schema::dropIfExists('regulated_mdr_reportability_snapshots');
        DB::table('regulated_safety_assessments')->whereNotNull('mdr_safety_version_id')->delete();
        Schema::table('regulated_safety_assessments', function (Blueprint $table): void {
            $table->dropUnique('reg_mdr_safety_assessment_type_unique');
            $table->dropConstrainedForeignId('mdr_safety_version_id');
            $table->unsignedBigInteger('safety_case_version_id')->nullable(false)->change();
        });
        if ($isPostgres) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER regulated_safety_assessments_append_only
                BEFORE UPDATE OR DELETE ON regulated_safety_assessments
                FOR EACH ROW EXECUTE FUNCTION prevent_clinical_evidence_mutation();
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->restoreSqliteProfileBSafetyAssessmentTriggers();
        }
        Schema::dropIfExists('regulated_mdr_safety_versions');
        Schema::table('regulated_device_incidents', function (Blueprint $table) use ($isPostgres): void {
            if ($isPostgres) {
                $table->dropForeign('reg_device_incident_release_fk');
            } else {
                $table->dropForeign(['execution_release_id', 'study_id']);
            }
            $table->dropUnique('reg_device_incident_scope_unique');
            $table->dropConstrainedForeignId('execution_release_id');
        });
    }

    private function dropSqliteProfilesCdOperationTriggers(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS regulated_mdr_safety_versions_no_update;
            DROP TRIGGER IF EXISTS regulated_mdr_safety_versions_no_delete;
            DROP TRIGGER IF EXISTS regulated_mdr_reportability_snapshots_no_update;
            DROP TRIGGER IF EXISTS regulated_mdr_reportability_snapshots_no_delete;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_effectiveness_reviews_no_update;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_effectiveness_reviews_no_delete;
            DROP TRIGGER IF EXISTS regulated_execution_releases_insert_gate;
            DROP TRIGGER IF EXISTS regulated_execution_releases_lifecycle;
            DROP TRIGGER IF EXISTS regulated_device_units_insert_gate;
            DROP TRIGGER IF EXISTS regulated_device_unit_events_insert_gate;
            DROP TRIGGER IF EXISTS regulated_assays_insert_gate;
            DROP TRIGGER IF EXISTS regulated_lab_runs_insert_gate;
            DROP TRIGGER IF EXISTS regulated_lab_qc_results_insert_gate;
            DROP TRIGGER IF EXISTS regulated_lab_qc_decisions_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_safety_versions_values_insert;
            DROP TRIGGER IF EXISTS regulated_safety_assessment_one_root_insert;
            DROP TRIGGER IF EXISTS regulated_mdr_reportability_values_insert;
            DROP TRIGGER IF EXISTS regulated_mdr_capas_values_insert;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_actions_values_insert;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_effectiveness_values_insert;
            DROP TRIGGER IF EXISTS regulated_mdr_safety_versions_insert_gate;
            DROP TRIGGER IF EXISTS regulated_safety_assessments_mdr_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_reportability_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_capas_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_actions_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_effectiveness_insert_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_actions_no_delete;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_actions_controlled;
            DROP TRIGGER IF EXISTS regulated_mdr_capas_no_delete;
            DROP TRIGGER IF EXISTS regulated_mdr_capas_controlled;
            DROP TRIGGER IF EXISTS regulated_ivdr_result_sources_values_insert;
            DROP TRIGGER IF EXISTS regulated_ivdr_result_sources_no_delete;
            DROP TRIGGER IF EXISTS regulated_ivdr_result_sources_controlled;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_snapshots_values_insert;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_population_values_insert;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_population_no_update;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_population_no_delete;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_snapshots_no_delete;
            DROP TRIGGER IF EXISTS regulated_ivdr_analysis_snapshots_controlled;
            DROP TRIGGER IF EXISTS regulated_specimen_chain_no_update;
            DROP TRIGGER IF EXISTS regulated_specimen_chain_no_delete;
            DROP TRIGGER IF EXISTS regulated_specimen_volume_events_no_update;
            DROP TRIGGER IF EXISTS regulated_specimen_volume_events_no_delete;
            DROP TRIGGER IF EXISTS regulated_performance_results_no_update;
            DROP TRIGGER IF EXISTS regulated_performance_results_no_delete;
            DROP TRIGGER IF EXISTS regulated_device_units_no_delete;
            DROP TRIGGER IF EXISTS regulated_device_units_controlled;
            DROP TRIGGER IF EXISTS regulated_lab_runs_no_delete;
            DROP TRIGGER IF EXISTS regulated_lab_runs_controlled;
            DROP TRIGGER IF EXISTS regulated_lab_qc_decisions_no_delete;
            DROP TRIGGER IF EXISTS regulated_lab_qc_decisions_controlled;
            DROP TRIGGER IF EXISTS regulated_specimen_chain_release_gate;
            DROP TRIGGER IF EXISTS regulated_specimen_volume_release_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_safety_release_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_reportability_release_gate;
            DROP TRIGGER IF EXISTS regulated_mdr_capa_release_gate;
            DROP TRIGGER IF EXISTS regulated_performance_results_qc_gate;
        SQL);
    }

    private function dropSqliteSafetyAssessmentTriggers(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS regulated_safety_assessments_insert_gate;
            DROP TRIGGER IF EXISTS regulated_safety_assessments_prevent_update;
            DROP TRIGGER IF EXISTS regulated_safety_assessments_prevent_delete;
            DROP TRIGGER IF EXISTS regulated_safety_assessment_one_root_insert;
            DROP TRIGGER IF EXISTS regulated_safety_medical_reviews_insert_gate;
            DROP TRIGGER IF EXISTS regulated_susar_snapshots_insert_gate;
        SQL);
    }

    private function restoreSqliteProfileBSafetyAssessmentTriggers(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER regulated_safety_assessments_insert_gate BEFORE INSERT ON regulated_safety_assessments
            WHEN NEW.assessment_type NOT IN ('investigator','sponsor')
                OR NEW.causality NOT IN ('not_related','unlikely','possible','probable','definite')
                OR NEW.expectedness NOT IN ('expected','unexpected','unknown')
                OR json_valid(NEW.seriousness_criteria) = 0
                OR (NEW.serious = 1 AND json_array_length(NEW.seriousness_criteria) = 0)
                OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                    WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                        AND assessment.assessed_by = NEW.assessed_by)
            BEGIN SELECT RAISE(ABORT, 'invalid or non-independent safety assessment insert'); END;

            CREATE TRIGGER regulated_safety_medical_reviews_insert_gate BEFORE INSERT ON regulated_safety_medical_reviews
            WHEN NEW.sequence <> COALESCE((SELECT MAX(review.sequence) FROM regulated_safety_medical_reviews review
                    WHERE review.safety_case_version_id = NEW.safety_case_version_id), 0) + 1
                OR NEW.decision NOT IN ('approved','rework')
                OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                    WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                        AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                OR EXISTS (SELECT 1 FROM regulated_safety_assessments assessment
                    WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                        AND assessment.assessed_by = NEW.reviewed_by)
            BEGIN SELECT RAISE(ABORT, 'invalid or non-independent safety medical review insert'); END;

            CREATE TRIGGER regulated_susar_snapshots_insert_gate BEFORE INSERT ON regulated_susar_snapshots
            WHEN NOT EXISTS (SELECT 1 FROM regulated_safety_case_versions version
                    WHERE version.id = NEW.safety_case_version_id AND version.study_id = NEW.study_id)
                OR (SELECT COUNT(DISTINCT assessment.assessment_type) FROM regulated_safety_assessments assessment
                    WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                        AND assessment.assessment_type IN ('investigator','sponsor')) <> 2
                OR NOT EXISTS (SELECT 1 FROM regulated_safety_medical_reviews review
                    WHERE review.safety_case_version_id = NEW.safety_case_version_id AND review.decision = 'approved')
                OR NEW.decision IS NOT (SELECT CASE WHEN assessment.serious = 1
                            AND assessment.causality IN ('possible','probable','definite')
                            AND assessment.expectedness = 'unexpected'
                        THEN 'susar' ELSE 'not_susar' END
                    FROM regulated_safety_assessments assessment
                    WHERE assessment.safety_case_version_id = NEW.safety_case_version_id
                        AND assessment.assessment_type = 'sponsor')
            BEGIN SELECT RAISE(ABORT, 'invalid SUSAR snapshot source state or study scope'); END;

            CREATE TRIGGER regulated_safety_assessments_prevent_update BEFORE UPDATE ON regulated_safety_assessments BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END;
            CREATE TRIGGER regulated_safety_assessments_prevent_delete BEFORE DELETE ON regulated_safety_assessments BEGIN SELECT RAISE(ABORT, 'clinical evidence is append-only'); END;
        SQL);
    }

    private function restorePreviousPerformanceResultGate(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION require_accepted_qc_for_performance_result()
                RETURNS trigger AS $$
                BEGIN
                    IF NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL THEN
                        RAISE EXCEPTION 'performance result requires lab run, approved endpoint and QC decision';
                    END IF;
                    IF NOT EXISTS (
                        SELECT 1
                        FROM regulated_lab_runs r
                        JOIN regulated_assays a ON a.id = r.assay_id
                        JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                        JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                        WHERE r.id = NEW.lab_run_id AND r.study_id = NEW.study_id
                          AND r.study_site_id = NEW.study_site_id AND r.specimen_id = NEW.specimen_id
                          AND r.analyzer_id = NEW.analyzer_id AND r.status = 'accepted'
                          AND q.decision IN ('accepted','override_accepted')
                          AND a.plan_endpoint_id = NEW.plan_endpoint_id AND x.status = 'active'
                    ) THEN
                        RAISE EXCEPTION 'performance result requires an accepted QC run under an active execution release';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS regulated_performance_results_qc_gate;
                CREATE TRIGGER regulated_performance_results_qc_gate BEFORE INSERT ON regulated_performance_results
                WHEN NEW.lab_run_id IS NULL OR NEW.plan_endpoint_id IS NULL OR NEW.qc_decision_id IS NULL
                  OR NOT EXISTS (
                    SELECT 1 FROM regulated_lab_runs r
                    JOIN regulated_assays a ON a.id = r.assay_id
                    JOIN regulated_execution_releases x ON x.id = r.execution_release_id
                    JOIN regulated_lab_qc_decisions q ON q.id = NEW.qc_decision_id AND q.lab_run_id = r.id
                    WHERE r.id = NEW.lab_run_id AND r.study_id = NEW.study_id AND r.study_site_id = NEW.study_site_id
                      AND r.specimen_id = NEW.specimen_id AND r.analyzer_id = NEW.analyzer_id AND r.status = 'accepted'
                      AND q.decision IN ('accepted','override_accepted') AND a.plan_endpoint_id = NEW.plan_endpoint_id AND x.status = 'active'
                  )
                BEGIN SELECT RAISE(ABORT, 'performance result requires an accepted QC run under an active execution release'); END;
                CREATE TRIGGER IF NOT EXISTS regulated_performance_results_no_update BEFORE UPDATE ON regulated_performance_results BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END;
                CREATE TRIGGER IF NOT EXISTS regulated_performance_results_no_delete BEFORE DELETE ON regulated_performance_results BEGIN SELECT RAISE(ABORT, 'profiles C/D evidence is append-only'); END;
            SQL);
        }
    }
};
