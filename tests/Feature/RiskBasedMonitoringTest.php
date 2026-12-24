<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\MonitoringCapaAction;
use App\Models\MonitoringFinding;
use App\Models\MonitoringFindingEvent;
use App\Models\MonitoringPlanRelease;
use App\Models\MonitoringRiskSnapshot;
use App\Models\ProtocolDeviation;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\StudyBuildReleaseService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class RiskBasedMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_versioned_plan_risk_snapshot_finding_and_capa_are_controlled_end_to_end(): void
    {
        $this->travelTo('2026-07-13 12:00:00');
        [$study, $site, $maker, $checker, $monitor, $coordinator] = $this->domain();

        $this->actingAs($maker)->postJson("/monitoring/studies/{$study->id}/plans", $this->planPayload())
            ->assertCreated()
            ->assertJsonPath('status', 'draft');
        $plan = MonitoringPlanRelease::query()->sole();

        $this->actingAs($maker)->postJson("/monitoring/plans/{$plan->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/monitoring/plans/{$plan->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk()->assertJsonPath('status', 'approved');

        ProtocolDeviation::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'deviation_number' => 'DEV-001',
            'category' => 'protocol_procedure',
            'title' => 'Critical procedure omitted',
            'description' => 'A required protocol procedure was omitted and requires review.',
            'priority' => 'critical',
            'status' => 'open',
            'detected_at' => now()->subHour(),
            'due_at' => now()->addDay(),
            'assigned_to' => $coordinator->id,
            'reported_by' => $monitor->id,
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $cutoff = now('UTC')->toIso8601String();
        $snapshotResponse = $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
            'cutoff_at' => $cutoff,
        ])->assertCreated()
            ->assertJsonPath('risk_level', 'critical')
            ->assertJsonPath('metrics.0.key', 'critical_deviations')
            ->assertJsonPath('metrics.0.value', 1);
        $snapshot = MonitoringRiskSnapshot::query()->findOrFail($snapshotResponse->json('id'));
        $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
            'cutoff_at' => $cutoff,
        ])->assertOk()->assertJsonPath('uuid', $snapshot->uuid);
        $this->assertDatabaseCount('monitoring_risk_snapshots', 1);

        $findingResponse = $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/findings", [
            'study_site_id' => $site->id,
            'risk_snapshot_id' => $snapshot->id,
            'category' => 'protocol',
            'severity' => 'critical',
            'title' => 'Critical protocol process finding',
            'description' => 'The central monitoring signal requires documented correction and prevention.',
            'owner_id' => $coordinator->id,
            'due_at' => now()->addWeek()->toIso8601String(),
            'reason' => 'Critical KRI threshold was crossed.',
        ])->assertCreated()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('lifecycle_version', 1);
        $finding = MonitoringFinding::query()->findOrFail($findingResponse->json('id'));
        $this->assertSame($finding->last_event_hash, MonitoringFindingEvent::query()->sole()->event_hash);

        $capaResponse = $this->actingAs($coordinator)->postJson("/monitoring/findings/{$finding->id}/capa", [
            'action_type' => 'corrective',
            'description' => 'Retrain delegated staff and verify the next protocol procedure against source.',
            'owner_id' => $coordinator->id,
            'due_at' => now()->addDays(5)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'planned');
        $capa = MonitoringCapaAction::query()->findOrFail($capaResponse->json('id'));

        $this->actingAs($coordinator)->postJson("/monitoring/findings/{$finding->id}/respond", [
            'expected_version' => 1,
            'response' => 'The site confirmed the omission, retrained staff and initiated the corrective action.',
            'reason' => 'Site response submitted with CAPA.',
        ])->assertOk()->assertJsonPath('status', 'response_submitted')->assertJsonPath('lifecycle_version', 2);
        $this->actingAs($coordinator)->postJson("/monitoring/findings/{$finding->id}/verify", [
            'expected_version' => 2,
            'accepted' => true,
            'reason' => 'Self verification must be rejected.',
        ])->assertForbidden();
        $this->actingAs($monitor)->postJson("/monitoring/findings/{$finding->id}/verify", [
            'expected_version' => 2,
            'accepted' => true,
            'reason' => 'Response is supported by the monitoring evidence.',
        ])->assertOk()->assertJsonPath('status', 'verified')->assertJsonPath('lifecycle_version', 3);

        $evidenceHash = hash('sha256', 'controlled-capa-evidence');
        $this->actingAs($coordinator)->postJson("/monitoring/capa/{$capa->id}/complete", [
            'expected_version' => 1,
            'completion_evidence_sha256' => $evidenceHash,
        ])->assertOk()->assertJsonPath('status', 'completed');
        $this->actingAs($coordinator)->postJson("/monitoring/capa/{$capa->id}/verify", [
            'expected_version' => 2,
            'effective' => true,
            'reason' => 'Self verification is not permitted.',
        ])->assertForbidden();
        $this->actingAs($monitor)->postJson("/monitoring/capa/{$capa->id}/verify", [
            'expected_version' => 2,
            'effective' => true,
            'reason' => 'Effectiveness was confirmed against the subsequent procedure.',
        ])->assertOk()->assertJsonPath('status', 'verified')->assertJsonPath('effectiveness_confirmed', true);

        $this->actingAs($monitor)->postJson("/monitoring/findings/{$finding->id}/close", [
            'expected_version' => 3,
            'reason' => 'Response and CAPA effectiveness are independently verified.',
        ])->assertOk()->assertJsonPath('status', 'closed')->assertJsonPath('lifecycle_version', 4);
        $this->assertDatabaseCount('monitoring_finding_events', 4);

        $event = MonitoringFindingEvent::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $event->update(['action' => 'tampered']);
    }

    public function test_snapshot_excludes_post_cutoff_sources_and_persists_immutable_high_water(): void
    {
        $this->travelTo('2026-07-13 12:00:00');
        [$study, $site, $maker, $checker, $monitor, $coordinator] = $this->domain('snapshot-high-water');
        $plan = $this->approvedPlan($study, $maker, $checker);
        $beforeCutoff = $this->openFinding(
            $study,
            $site,
            $plan,
            $monitor,
            $coordinator,
            'BEFORE-CUTOFF',
        );

        $this->travelTo('2026-07-13 12:02:00');
        $cutoff = now('UTC')->subMinute()->toIso8601String();
        $afterCutoff = $this->openFinding(
            $study,
            $site,
            $plan,
            $monitor,
            $coordinator,
            'AFTER-CUTOFF',
        );

        $response = $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
            'cutoff_at' => $cutoff,
        ])->assertCreated()
            ->assertJsonPath('source_counts.open_monitoring_findings', 1)
            ->assertJsonPath('source_high_water.contract', 'clinic-monitoring-source-high-water.v1')
            ->assertJsonPath('source_high_water.sources.monitoring_findings.max_id', $beforeCutoff->id)
            ->assertJsonPath('source_high_water.sources.monitoring_findings.eligible_rows', 1);

        $snapshot = MonitoringRiskSnapshot::query()->findOrFail($response->json('id'));
        $this->assertSame(1, $snapshot->source_counts['open_monitoring_findings']);
        $this->assertSame($beforeCutoff->id, $snapshot->source_high_water['sources']['monitoring_findings']['max_id']);
        $this->assertSame(1, $snapshot->source_high_water['sources']['monitoring_findings']['eligible_rows']);
        $this->assertSame(
            'temporal_cutoff_plus_source_max_id',
            $snapshot->source_high_water['consistency']['boundary_strategy'],
        );
        $this->assertGreaterThan($beforeCutoff->id, $afterCutoff->id);
        $originalHash = $snapshot->snapshot_sha256;

        $this->travelTo('2026-07-13 12:03:00');
        $this->openFinding($study, $site, $plan, $monitor, $coordinator, 'AFTER-SNAPSHOT');
        $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
            'cutoff_at' => $cutoff,
        ])->assertOk()
            ->assertJsonPath('id', $snapshot->id)
            ->assertJsonPath('snapshot_sha256', $originalHash)
            ->assertJsonPath('source_counts.open_monitoring_findings', 1)
            ->assertJsonPath('source_high_water.sources.monitoring_findings.max_id', $beforeCutoff->id);

        $this->assertDatabaseCount('monitoring_risk_snapshots', 1);
        $this->assertSame($originalHash, $snapshot->fresh()->snapshot_sha256);
    }

    public function test_cross_study_site_and_unapproved_plan_are_rejected(): void
    {
        [$study, $site, $maker, $checker, $monitor] = $this->domain();
        [$foreignStudy, $foreignSite] = $this->domain('foreign');
        $this->actingAs($maker)->postJson("/monitoring/studies/{$study->id}/plans", $this->planPayload())->assertCreated();

        $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('monitoring_plan');
        $this->actingAs($checker)->postJson('/monitoring/plans/'.MonitoringPlanRelease::query()->where('study_id', $study->id)->sole()->id.'/approve', [
            'password' => 'Clinical!Password2026',
        ])->assertOk();
        $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $foreignSite->id,
        ])->assertNotFound();

        $this->assertNotSame($study->id, $foreignStudy->id);
    }

    public function test_database_insert_guards_reject_preapproved_plan_and_invalid_finding_scope(): void
    {
        [$study, $site, $maker, $checker, $monitor] = $this->domain('insert-guards');
        $build = StudyBuildRelease::query()->where('study_id', $study->id)->sole();

        $this->assertQueryRejected(fn () => DB::table('monitoring_plan_releases')->insert([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_build_release_id' => $build->id,
            'version' => 99,
            'status' => 'approved',
            'strategy' => 'direct-sql-strategy',
            'metric_definitions' => 'direct-sql-metrics',
            'plan_sha256' => str_repeat('a', 64),
            'created_by' => $maker->id,
            'approved_by' => $checker->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $plan = $this->approvedPlan($study, $maker, $checker);
        $snapshotResponse = $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
        ])->assertCreated();
        $snapshot = MonitoringRiskSnapshot::query()->findOrFail($snapshotResponse->json('id'));
        $foreignSite = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'PL02',
            'name' => 'Second Monitoring Site',
            'country_code' => 'PL',
            'timezone' => 'Europe/Warsaw',
            'status' => 'active',
            'activated_at' => now(),
        ]);

        $this->assertQueryRejected(fn () => DB::table('monitoring_findings')->insert([
            ...$this->directFindingPayload($study, $site, $plan, $snapshot, $maker, 'MON-DIRECT-CLOSED'),
            'status' => 'closed',
            'lifecycle_version' => 99,
            'closed_by' => $maker->id,
            'closed_at' => now(),
        ]));
        $this->assertQueryRejected(fn () => DB::table('monitoring_findings')->insert(
            $this->directFindingPayload($study, $foreignSite, $plan, $snapshot, $maker, 'MON-CROSS-SITE'),
        ));
        $this->assertDatabaseCount('monitoring_findings', 0);
    }

    public function test_plan_approval_revalidates_the_active_build_for_direct_sql(): void
    {
        [$study, , $maker, $checker] = $this->domain('plan-approval-positive');
        $build = StudyBuildRelease::query()->where('study_id', $study->id)->sole();
        $planId = $this->directDraftPlan($study, $build, $maker, 1);
        DB::table('monitoring_plan_releases')->where('id', $planId)->update([
            'status' => 'approved',
            'approved_by' => $checker->id,
            'approved_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('monitoring_plan_releases', ['id' => $planId, 'status' => 'approved']);

        [$changedStudy, , $changedMaker, $changedChecker] = $this->domain('plan-approval-stale');
        $originalBuild = StudyBuildRelease::query()->where('study_id', $changedStudy->id)->sole();
        $stalePlanId = $this->directDraftPlan($changedStudy, $originalBuild, $changedMaker, 1);
        $replacementBuild = $this->replacementBuild($changedStudy, $changedMaker, $changedChecker);
        $changedStudy->update(['active_study_build_release_id' => $replacementBuild->id]);

        $this->assertQueryRejected(fn () => DB::table('monitoring_plan_releases')->where('id', $stalePlanId)->update([
            'status' => 'approved',
            'approved_by' => $changedChecker->id,
            'approved_at' => now(),
            'updated_at' => now(),
        ]));
    }

    public function test_capa_database_guards_enforce_initial_scope_and_evidence_lifecycle(): void
    {
        [$study, $site, $maker, $checker, $monitor, $coordinator] = $this->domain('capa-guards');
        [, , , , , $foreignCoordinator] = $this->domain('capa-foreign');
        $plan = $this->approvedPlan($study, $maker, $checker);
        $finding = $this->openFinding($study, $site, $plan, $monitor, $coordinator, 'CAPA-GUARD');

        $this->assertQueryRejected(fn () => DB::table('monitoring_capa_actions')->insert([
            ...$this->directCapaPayload($finding, $coordinator, $coordinator, 90),
            'status' => 'verified',
            'lifecycle_version' => 3,
            'completed_by' => $coordinator->id,
            'completed_at' => now(),
            'completion_evidence_sha256' => str_repeat('a', 64),
            'verified_by' => $monitor->id,
            'verified_at' => now(),
            'effectiveness_confirmed' => true,
            'verification_reason' => 'Bypassed lifecycle',
        ]));
        $this->assertQueryRejected(fn () => DB::table('monitoring_capa_actions')->insert(
            $this->directCapaPayload($finding, $foreignCoordinator, $coordinator, 91),
        ));

        $capaId = DB::table('monitoring_capa_actions')->insertGetId(
            $this->directCapaPayload($finding, $coordinator, $coordinator, 1),
        );
        $evidenceHash = hash('sha256', 'raw-capa-evidence');
        DB::table('monitoring_capa_actions')->where('id', $capaId)->update([
            'status' => 'completed',
            'lifecycle_version' => 2,
            'completed_by' => $coordinator->id,
            'completed_at' => now(),
            'completion_evidence_sha256' => $evidenceHash,
            'updated_at' => now(),
        ]);
        DB::table('monitoring_capa_actions')->where('id', $capaId)->update([
            'status' => 'verified',
            'lifecycle_version' => 3,
            'verified_by' => $monitor->id,
            'verified_at' => now(),
            'effectiveness_confirmed' => true,
            'verification_reason' => 'Independent raw-SQL effectiveness evidence.',
            'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('monitoring_capa_actions', ['id' => $capaId, 'status' => 'verified']);

        $rejectedId = DB::table('monitoring_capa_actions')->insertGetId(
            $this->directCapaPayload($finding, $coordinator, $coordinator, 2),
        );
        DB::table('monitoring_capa_actions')->where('id', $rejectedId)->update([
            'status' => 'completed',
            'lifecycle_version' => 2,
            'completed_by' => $coordinator->id,
            'completed_at' => now(),
            'completion_evidence_sha256' => $evidenceHash,
            'updated_at' => now(),
        ]);
        $this->assertQueryRejected(fn () => DB::table('monitoring_capa_actions')->where('id', $rejectedId)->update([
            'status' => 'verified',
            'lifecycle_version' => 3,
            'verified_by' => $monitor->id,
            'verified_at' => now(),
            'effectiveness_confirmed' => false,
            'verification_reason' => 'A verified CAPA cannot carry an ineffective outcome.',
            'updated_at' => now(),
        ]));
    }

    #[Group('postgres')]
    public function test_postgres_requires_an_event_for_every_finding_update_and_accepts_atomic_chain(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL deferred lifecycle-chain test.');
        }
        [$study, $site, $maker, $checker, $monitor, $coordinator] = $this->domain('finding-chain-pg');
        $plan = $this->approvedPlan($study, $maker, $checker);
        $finding = $this->openFinding($study, $site, $plan, $monitor, $coordinator, 'PG-CHAIN');
        $oldHash = $finding->last_event_hash;
        $newHash = hash('sha256', 'pg-finding-response-event');
        $occurredAt = now();

        $this->assertQueryRejected(function () use ($finding, $coordinator, $newHash, $occurredAt): void {
            DB::table('monitoring_findings')->where('id', $finding->id)->update([
                'status' => 'response_submitted',
                'lifecycle_version' => 2,
                'responded_by' => $coordinator->id,
                'responded_at' => $occurredAt,
                'last_event_hash' => $newHash,
                'updated_at' => $occurredAt,
            ]);
            DB::statement('SET CONSTRAINTS monitoring_finding_event_chain_required IMMEDIATE');
        });
        DB::statement('SET CONSTRAINTS monitoring_finding_event_chain_required DEFERRED');

        DB::transaction(function () use ($finding, $coordinator, $oldHash, $newHash, $occurredAt): void {
            DB::table('monitoring_findings')->where('id', $finding->id)->update([
                'status' => 'response_submitted',
                'lifecycle_version' => 2,
                'responded_by' => $coordinator->id,
                'responded_at' => $occurredAt,
                'last_event_hash' => $newHash,
                'updated_at' => $occurredAt,
            ]);
            DB::table('monitoring_finding_events')->insert($this->directFindingEventPayload(
                $finding,
                $coordinator,
                2,
                'response_submitted',
                'open',
                'response_submitted',
                $occurredAt,
                $oldHash,
                $newHash,
            ));
            DB::statement('SET CONSTRAINTS monitoring_finding_event_chain_required IMMEDIATE');
            DB::statement('SET CONSTRAINTS monitoring_finding_event_chain_required DEFERRED');
        });

        $this->assertDatabaseHas('monitoring_findings', [
            'id' => $finding->id,
            'status' => 'response_submitted',
            'lifecycle_version' => 2,
            'last_event_hash' => $newHash,
        ]);
        $this->assertDatabaseCount('monitoring_finding_events', 2);
    }

    #[Group('sqlite')]
    public function test_sqlite_requires_a_preinserted_event_for_finding_update_and_accepts_atomic_chain(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite lifecycle-chain trigger test.');
        }
        [$study, $site, $maker, $checker, $monitor, $coordinator] = $this->domain('finding-chain-sqlite');
        $plan = $this->approvedPlan($study, $maker, $checker);
        $finding = $this->openFinding($study, $site, $plan, $monitor, $coordinator, 'SQLITE-CHAIN');
        $oldHash = $finding->last_event_hash;
        $newHash = hash('sha256', 'sqlite-finding-response-event');
        $occurredAt = now();

        $this->assertQueryRejected(fn () => DB::table('monitoring_findings')->where('id', $finding->id)->update([
            'status' => 'response_submitted',
            'lifecycle_version' => 2,
            'responded_by' => $coordinator->id,
            'responded_at' => $occurredAt,
            'last_event_hash' => $newHash,
            'updated_at' => $occurredAt,
        ]));

        DB::transaction(function () use ($finding, $coordinator, $oldHash, $newHash, $occurredAt): void {
            DB::table('monitoring_finding_events')->insert($this->directFindingEventPayload(
                $finding,
                $coordinator,
                2,
                'response_submitted',
                'open',
                'response_submitted',
                $occurredAt,
                $oldHash,
                $newHash,
            ));
            DB::table('monitoring_findings')->where('id', $finding->id)->update([
                'status' => 'response_submitted',
                'lifecycle_version' => 2,
                'responded_by' => $coordinator->id,
                'responded_at' => $occurredAt,
                'last_event_hash' => $newHash,
                'updated_at' => $occurredAt,
            ]);
        });

        $this->assertDatabaseHas('monitoring_findings', [
            'id' => $finding->id,
            'status' => 'response_submitted',
            'lifecycle_version' => 2,
            'last_event_hash' => $newHash,
        ]);
        $this->assertDatabaseCount('monitoring_finding_events', 2);
    }

    #[Group('postgres')]
    public function test_postgres_requires_a_matching_first_finding_event(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL deferred constraint test.');
        }
        [$study, $site, $maker, $checker] = $this->domain('first-event');
        $plan = $this->approvedPlan($study, $maker, $checker);
        $hash = str_repeat('c', 64);

        $this->assertQueryRejected(function () use ($study, $site, $plan, $maker): void {
            DB::table('monitoring_findings')->insert(
                $this->directFindingPayload($study, $site, $plan, null, $maker, 'MON-NO-EVENT'),
            );
            DB::statement('SET CONSTRAINTS monitoring_finding_first_event_required IMMEDIATE');
        });

        $this->assertQueryRejected(function () use ($study, $site, $plan, $maker, $hash): void {
            $openedAt = now();
            $findingId = DB::table('monitoring_findings')->insertGetId([
                ...$this->directFindingPayload($study, $site, $plan, null, $maker, 'MON-BAD-EVENT'),
                'opened_at' => $openedAt,
                'last_event_hash' => $hash,
            ]);
            DB::table('monitoring_finding_events')->insert([
                'uuid' => (string) Str::uuid(),
                'monitoring_finding_id' => $findingId,
                'sequence' => 1,
                'action' => 'tampered',
                'status_before' => null,
                'status_after' => 'open',
                'lifecycle_version' => 1,
                'actor_id' => $maker->id,
                'reason' => 'Direct SQL event does not match the opening contract.',
                'payload' => '{}',
                'occurred_at' => $openedAt,
                'previous_hash' => null,
                'event_hash' => $hash,
                'created_at' => now(),
            ]);
            DB::statement('SET CONSTRAINTS monitoring_finding_first_event_required IMMEDIATE');
        });
    }

    #[Group('postgres')]
    public function test_postgres_rejects_direct_mutation_of_monitoring_evidence(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity test.');
        }
        [$study, $site, $maker, $checker, $monitor] = $this->domain('pg');
        $this->actingAs($maker)->postJson("/monitoring/studies/{$study->id}/plans", $this->planPayload())->assertCreated();
        $plan = MonitoringPlanRelease::query()->sole();
        $this->actingAs($checker)->postJson("/monitoring/plans/{$plan->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk();
        $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/risk-snapshots", [
            'study_site_id' => $site->id,
        ])->assertCreated();
        $snapshot = MonitoringRiskSnapshot::query()->sole();

        $this->assertQueryRejected(fn () => DB::table('monitoring_risk_snapshots')->where('id', $snapshot->id)->update([
            'risk_level' => 'low',
        ]));
        $this->assertQueryRejected(fn () => DB::table('monitoring_plan_releases')->where('id', $plan->id)->update([
            'plan_sha256' => str_repeat('0', 64),
        ]));
    }

    private function domain(string $suffix = 'main'): array
    {
        config(['clinic.release.require_active_study_build' => true]);
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Monitoring Sponsor '.$suffix,
            'slug' => 'monitoring-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $maker = $this->user($tenant, "maker-$suffix@example.test", TenantRole::Member);
        $checker = $this->user($tenant, "checker-$suffix@example.test", TenantRole::Member);
        $monitor = $this->user($tenant, "monitor-$suffix@example.test", TenantRole::Member);
        $coordinator = $this->user($tenant, "coordinator-$suffix@example.test", TenantRole::Member);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'MON-'.Str::upper(Str::random(6)),
            'protocol_number' => 'PROT-'.Str::upper(Str::random(8)),
            'title' => 'Risk-based monitoring study',
            'sponsor_name' => 'Monitoring Sponsor',
            'status' => 'active',
            'protocol_version' => 1,
            'released_at' => now(),
            'created_by' => $maker->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'PL01',
            'name' => 'Monitoring Site',
            'country_code' => 'PL',
            'timezone' => 'Europe/Warsaw',
            'status' => 'active',
            'activated_at' => now(),
        ]);
        $this->membership($study, $maker, StudyRole::SponsorAdmin);
        $this->membership($study, $checker, StudyRole::SponsorAdmin);
        $this->membership($study, $monitor, StudyRole::Monitor);
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);
        $builds = app(StudyBuildReleaseService::class);
        $build = $builds->generate($study, $maker);
        $builds->approve($build, $checker, 'Clinical!Password2026');

        return [$study, $site, $maker, $checker, $monitor, $coordinator];
    }

    private function user(Tenant $tenant, string $email, TenantRole $role): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'study_site_id' => $site?->id,
            'role' => $role,
            'is_active' => true,
            'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);
    }

    private function approvedPlan(Study $study, User $maker, User $checker): MonitoringPlanRelease
    {
        $this->actingAs($maker)->postJson("/monitoring/studies/{$study->id}/plans", $this->planPayload())
            ->assertCreated();
        $plan = MonitoringPlanRelease::query()->where('study_id', $study->id)->sole();
        $this->actingAs($checker)->postJson("/monitoring/plans/{$plan->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk();

        return $plan->fresh();
    }

    private function directDraftPlan(Study $study, StudyBuildRelease $build, User $creator, int $version): int
    {
        return DB::table('monitoring_plan_releases')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_build_release_id' => $build->id,
            'version' => $version,
            'status' => 'draft',
            'strategy' => 'controlled-direct-sql-strategy',
            'metric_definitions' => 'controlled-direct-sql-metrics',
            'plan_sha256' => hash('sha256', "direct-plan-{$study->uuid}-{$version}"),
            'created_by' => $creator->id,
            'approved_by' => null,
            'approved_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function replacementBuild(Study $study, User $maker, User $checker): StudyBuildRelease
    {
        $manifest = [
            'contract' => 'clinic-study-build.v1',
            'study' => ['uuid' => $study->uuid, 'protocol_version' => 1],
            'forms' => [], 'visits' => [], 'consent_documents' => [],
            'counts' => ['replacement' => 1],
        ];

        $release = StudyBuildRelease::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'version' => 2,
            'protocol_version' => 1,
            'status' => 'draft',
            'manifest' => $manifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
            'generated_by' => $maker->id,
        ]);
        $release->update([
            'status' => 'approved',
            'approved_by' => $checker->id,
            'approved_at' => now(),
        ]);

        return $release->fresh();
    }

    private function openFinding(
        Study $study,
        StudySite $site,
        MonitoringPlanRelease $plan,
        User $monitor,
        User $owner,
        string $suffix,
    ): MonitoringFinding {
        $response = $this->actingAs($monitor)->postJson("/monitoring/studies/{$study->id}/findings", [
            'study_site_id' => $site->id,
            'category' => 'site_process',
            'severity' => 'high',
            'title' => "Controlled finding {$suffix}",
            'description' => 'Controlled monitoring finding used to exercise database lifecycle invariants.',
            'owner_id' => $owner->id,
            'due_at' => now()->addWeek()->toIso8601String(),
            'reason' => 'Database lifecycle guard regression fixture.',
        ])->assertCreated();
        $finding = MonitoringFinding::query()->findOrFail($response->json('id'));
        $this->assertSame($plan->id, $finding->monitoring_plan_release_id);

        return $finding;
    }

    private function directCapaPayload(
        MonitoringFinding $finding,
        User $owner,
        User $creator,
        int $sequence,
    ): array {
        return [
            'uuid' => (string) Str::uuid(),
            'monitoring_finding_id' => $finding->id,
            'sequence' => $sequence,
            'action_type' => 'corrective',
            'description' => 'Controlled direct-SQL CAPA action for database lifecycle verification.',
            'owner_id' => $owner->id,
            'due_at' => now()->addWeek(),
            'status' => 'planned',
            'lifecycle_version' => 1,
            'created_by' => $creator->id,
            'completed_by' => null,
            'completed_at' => null,
            'completion_evidence_sha256' => null,
            'verified_by' => null,
            'verified_at' => null,
            'effectiveness_confirmed' => null,
            'verification_reason' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function directFindingEventPayload(
        MonitoringFinding $finding,
        User $actor,
        int $sequence,
        string $action,
        ?string $before,
        string $after,
        mixed $occurredAt,
        ?string $previousHash,
        string $eventHash,
    ): array {
        return [
            'uuid' => (string) Str::uuid(),
            'monitoring_finding_id' => $finding->id,
            'sequence' => $sequence,
            'action' => $action,
            'status_before' => $before,
            'status_after' => $after,
            'lifecycle_version' => $sequence,
            'actor_id' => $actor->id,
            'reason' => 'Controlled direct-SQL lifecycle event.',
            'payload' => '{}',
            'occurred_at' => $occurredAt,
            'previous_hash' => $previousHash,
            'event_hash' => $eventHash,
            'created_at' => now(),
        ];
    }

    private function directFindingPayload(
        Study $study,
        StudySite $site,
        MonitoringPlanRelease $plan,
        ?MonitoringRiskSnapshot $snapshot,
        User $actor,
        string $number,
    ): array {
        return [
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'monitoring_plan_release_id' => $plan->id,
            'risk_snapshot_id' => $snapshot?->id,
            'finding_number' => $number,
            'category' => 'protocol',
            'severity' => 'critical',
            'status' => 'open',
            'title' => 'Direct SQL monitoring finding',
            'description' => 'Direct SQL evidence used to verify database fail-closed controls.',
            'owner_id' => null,
            'due_at' => null,
            'lifecycle_version' => 1,
            'opened_by' => $actor->id,
            'opened_at' => now(),
            'responded_by' => null,
            'responded_at' => null,
            'verified_by' => null,
            'verified_at' => null,
            'closed_by' => null,
            'closed_at' => null,
            'last_event_hash' => str_repeat('c', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function assertQueryRejected(callable $operation): void
    {
        try {
            DB::transaction(function () use ($operation): void {
                $operation();
            });
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the database to reject the direct SQL operation.');
    }

    private function planPayload(): array
    {
        return [
            'strategy' => [
                'objective' => 'Detect and control material data, safety and process risks before study closeout.',
                'review_frequency_days' => 14,
                'sdv_strategy' => 'risk_based',
                'central_monitoring' => true,
                'on_site_monitoring' => true,
            ],
            'metric_definitions' => [[
                'key' => 'critical_deviations',
                'label' => 'Open high or critical deviations',
                'warning_threshold' => 1,
                'critical_threshold' => 1,
                'weight' => 10,
                'critical_stop' => true,
            ]],
        ];
    }
}
