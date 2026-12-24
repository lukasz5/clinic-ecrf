<?php

namespace Tests\Feature;

use App\Services\Operations\AuditChainOperationalHealth;
use App\Services\Operations\ProductionPreflight;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ProductionReleaseGateTest extends TestCase
{
    public function test_compose_startup_healthchecks_use_the_explicit_bootstrap_contract(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.production.yml'] as $compose) {
            $contents = (string) file_get_contents(base_path($compose));
            $this->assertStringContainsString(
                '"clinic:readiness", "--startup-only", "--quiet"',
                $contents,
                $compose,
            );
        }

        $production = (string) file_get_contents(base_path('docker-compose.production.yml'));
        $this->assertStringContainsString('ECRF_AUDIT_CHAIN_VERIFY_INTERVAL', $production);
        $this->assertStringContainsString('ECRF_AUDIT_CHAIN_CHECKPOINT_MAX_AGE', $production);
    }

    public function test_production_web_is_structurally_blocked_by_the_one_shot_release_gate(): void
    {
        $production = (string) file_get_contents(base_path('docker-compose.production.yml'));

        $this->assertStringNotContainsString('profiles: [release]', $production);
        $this->assertMatchesRegularExpression(
            '/\n  web:.*?\n    depends_on:\n      release-gate:\n        condition: service_completed_successfully\n/s',
            $production,
        );
        $this->assertMatchesRegularExpression(
            '/\n  release-gate:.*?\n    depends_on:\n      app:\n        condition: service_healthy\n      worker:\n        condition: service_healthy\n      scheduler:\n        condition: service_healthy\n/s',
            $production,
        );
    }

    public function test_release_gate_forces_audit_sweep_before_full_preflight(): void
    {
        $audit = $this->mock(AuditChainOperationalHealth::class);
        $audit->shouldReceive('refresh')->once()->with(true)->globally()->ordered()->andReturn([
            'valid' => true,
        ]);
        $preflight = $this->mock(ProductionPreflight::class);
        $preflight->shouldReceive('check')->once()->with(true)->globally()->ordered()->andReturn([
            'passed' => true,
            'checks' => [],
        ]);

        $this->assertSame(0, Artisan::call('clinic:production-preflight', ['--quiet' => true]));
    }

    public function test_release_gate_stops_before_preflight_when_audit_chain_is_invalid(): void
    {
        $audit = $this->mock(AuditChainOperationalHealth::class);
        $audit->shouldReceive('refresh')->once()->with(true)->andReturn([
            'valid' => false,
        ]);
        $this->mock(ProductionPreflight::class)
            ->shouldNotReceive('check');

        $this->assertSame(1, Artisan::call('clinic:production-preflight', ['--quiet' => true]));
    }

    public function test_production_release_gate_cannot_skip_runtime_readiness(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->mock(AuditChainOperationalHealth::class)->shouldNotReceive('refresh');
        $this->mock(ProductionPreflight::class)->shouldNotReceive('check');

        $this->assertSame(1, Artisan::call('clinic:production-preflight', [
            '--skip-readiness' => true,
            '--quiet' => true,
        ]));
    }
}
