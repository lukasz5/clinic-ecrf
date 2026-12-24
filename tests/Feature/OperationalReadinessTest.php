<?php

namespace Tests\Feature;

use App\Services\Operations\AuditChainOperationalHealth;
use App\Services\Operations\ClinicalOperationalBacklog;
use App\Services\Operations\OperationalHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class OperationalReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'readiness-test-token-with-sufficient-entropy';

    public function test_readiness_endpoint_reports_healthy_dependencies(): void
    {
        config([
            'operations.heartbeat.require_worker' => false,
            'operations.heartbeat.require_scheduler' => false,
            'operations.readiness.minimum_free_bytes' => 1,
            'operations.readiness.token' => self::TOKEN,
            'operations.readiness.cache_seconds' => 0,
        ]);

        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.migrations.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok')
            ->assertJsonPath('checks.storage.status', 'ok');
    }

    public function test_required_heartbeats_fail_closed_until_recorded(): void
    {
        config([
            'operations.heartbeat.require_worker' => true,
            'operations.heartbeat.require_scheduler' => true,
            'operations.readiness.minimum_free_bytes' => 1,
            'operations.readiness.token' => self::TOKEN,
            'operations.readiness.cache_seconds' => 0,
        ]);

        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertStatus(503)
            ->assertJsonPath('checks.worker_heartbeat.status', 'failed')
            ->assertJsonPath('checks.scheduler_heartbeat.status', 'failed');

        $heartbeat = app(OperationalHeartbeat::class);
        $heartbeat->beat('worker');
        $heartbeat->beat('scheduler');

        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertOk()
            ->assertJsonPath('checks.worker_heartbeat.status', 'ok')
            ->assertJsonPath('checks.scheduler_heartbeat.status', 'ok');
    }

    public function test_liveness_is_cheap_and_readiness_requires_a_bearer_token(): void
    {
        config(['operations.readiness.token' => self::TOKEN]);

        $this->getJson('/api/operations/live')
            ->assertOk()
            ->assertJsonPath('status', 'alive')
            ->assertJsonMissingPath('checks');
        $this->getJson('/api/operations/readiness')->assertUnauthorized();
        $this->withToken('wrong-token')->getJson('/api/operations/readiness')->assertUnauthorized();
    }

    public function test_critical_clinical_backlogs_fail_readiness_without_exposing_identifiers(): void
    {
        config([
            'operations.heartbeat.require_worker' => false,
            'operations.heartbeat.require_scheduler' => false,
            'operations.readiness.minimum_free_bytes' => 1,
            'operations.readiness.token' => self::TOKEN,
            'operations.readiness.cache_seconds' => 0,
        ]);
        $this->mock(ClinicalOperationalBacklog::class, function ($mock): void {
            $mock->shouldReceive('privacy')->once()->andReturn([
                'privacy_dead_letters' => 1,
                'overdue_privacy_requests' => 2,
                'processor_notices_overdue' => 0,
                'controller_72h_clocks_overdue' => 1,
                'critical_total' => 4,
            ]);
            $mock->shouldReceive('regulated')->once()->andReturn([
                'e2b_dead_letters' => 1,
                'susar_initial_ack_overdue' => 1,
                'pv_discrepancies_overdue' => 2,
                'ctis_notifications_overdue' => 0,
                'critical_total' => 4,
            ]);
        });

        $response = $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertStatus(503)
            ->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('checks.privacy_operations.status', 'failed')
            ->assertJsonPath('checks.privacy_operations.meta.controller_72h_clocks_overdue', 1)
            ->assertJsonPath('checks.regulated_operations.status', 'failed')
            ->assertJsonPath('checks.regulated_operations.meta.susar_initial_ack_overdue', 1);

        $this->assertStringNotContainsString('SUBJECT-PHI-001', (string) $response->getContent());
        $this->assertStringNotContainsString('person@example.test', (string) $response->getContent());
    }

    public function test_startup_probe_checks_only_bootstrap_dependencies(): void
    {
        config([
            'operations.readiness.minimum_free_bytes' => 1,
            'operations.infrastructure.require_runtime_health' => true,
            'queue.default' => 'database',
        ]);
        $this->mock(ClinicalOperationalBacklog::class)
            ->shouldNotReceive('privacy', 'regulated');
        $this->mock(AuditChainOperationalHealth::class)
            ->shouldNotReceive('status');

        $this->assertSame(0, Artisan::call('clinic:readiness', [
            '--startup-only' => true,
            '--json' => true,
        ]));
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['ready']);
        $this->assertSame(['database', 'migrations', 'cache', 'storage', 'queue'], array_keys($result['checks']));
        $this->assertSame('ok', $result['checks']['queue']['status']);
    }
}
