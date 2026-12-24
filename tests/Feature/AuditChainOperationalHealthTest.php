<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditTrailService;
use App\Services\Operations\AuditChainOperationalHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditChainOperationalHealthTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'audit-health-readiness-token-with-sufficient-entropy';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(AuditChainOperationalHealth::CACHE_KEY);
    }

    protected function tearDown(): void
    {
        Cache::forget(AuditChainOperationalHealth::CACHE_KEY);
        parent::tearDown();
    }

    public function test_readiness_requires_a_cached_audit_sweep_once_evidence_exists(): void
    {
        config([
            'operations.heartbeat.require_worker' => false,
            'operations.heartbeat.require_scheduler' => false,
            'operations.readiness.minimum_free_bytes' => 1,
            'operations.readiness.token' => self::TOKEN,
            'operations.readiness.cache_seconds' => 0,
        ]);
        $tenant = $this->tenant();
        $firstEvent = app(AuditTrailService::class)->record(
            $tenant,
            null,
            null,
            'operations.audit_health_fixture',
            'aggregate-only-fixture',
            ['contains_direct_identifiers' => false],
            'Operational audit health fixture',
        );

        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertStatus(503)
            ->assertJsonPath('checks.audit_chain.status', 'failed');
        $this->assertSame(1, Artisan::call('clinic:readiness', ['--skip-heartbeats' => true]));
        $this->assertSame(0, Artisan::call('clinic:readiness', [
            '--startup-only' => true,
        ]));

        $this->assertSame(0, Artisan::call('clinic:audit-chain-sweep'));
        $output = Artisan::output();
        $this->assertStringContainsString('"valid":true', $output);
        $this->assertStringContainsString('"tenants_checked":1', $output);
        $this->assertStringNotContainsString($tenant->name, $output);
        $this->assertStringNotContainsString($tenant->slug, $output);
        $storedCheckpoint = Cache::get(AuditChainOperationalHealth::CACHE_KEY);
        $this->assertIsArray($storedCheckpoint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $storedCheckpoint['checkpoint_hmac']);

        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertOk()
            ->assertJsonPath('checks.audit_chain.status', 'ok')
            ->assertJsonPath('checks.audit_chain.meta.events_at_checkpoint', 1)
            ->assertJsonPath('checks.audit_chain.meta.events_after_checkpoint', 0);

        // New links are guarded by the database insert chain. They remain a
        // bounded aggregate counter until the next scheduled full checkpoint.
        app(AuditTrailService::class)->record(
            $tenant,
            null,
            null,
            'operations.audit_health_fixture_appended',
            'second-aggregate-only-fixture',
            ['contains_direct_identifiers' => false],
        );
        $this->withToken(self::TOKEN)->getJson('/api/operations/readiness')
            ->assertOk()
            ->assertJsonPath('checks.audit_chain.meta.events_after_checkpoint', 1);
        $cutoffResult = app(AuditChainVerifier::class)->verify($tenant, $firstEvent->id);
        $this->assertTrue($cutoffResult['valid']);
        $this->assertSame(1, $cutoffResult['checked']);
    }

    public function test_stale_or_invalid_audit_checkpoint_is_fail_closed(): void
    {
        $tenant = $this->tenant();
        app(AuditTrailService::class)->record(
            $tenant,
            null,
            null,
            'operations.audit_health_stale_fixture',
            'stale-aggregate-only-fixture',
        );
        $health = app(AuditChainOperationalHealth::class);
        $health->refresh(force: true);

        $tampered = Cache::get(AuditChainOperationalHealth::CACHE_KEY);
        $tampered['events_at_cutoff']++;
        Cache::put(AuditChainOperationalHealth::CACHE_KEY, $tampered);
        $this->assertFalse($health->status()['healthy']);
        $this->assertSame('Audit-chain verification checkpoint is missing or untrusted.', $health->status()['message']);

        $health->refresh(force: true);
        $appKey = config('app.key');
        config(['app.key' => 'too-short']);
        $this->assertFalse($health->status()['healthy']);
        $this->assertSame('Audit-chain verification checkpoint is missing or untrusted.', $health->status()['message']);
        config(['app.key' => $appKey]);
        $health->refresh(force: true);
        $this->travel((int) config('operations.readiness.audit_chain_checkpoint_max_age_seconds') + 1)->seconds();

        $this->assertFalse($health->status()['healthy']);
        $this->assertSame('Audit-chain verification checkpoint is stale.', $health->status()['message']);
    }

    public function test_audit_sweep_persists_a_signed_failure_without_identifiers(): void
    {
        $tenant = $this->tenant();
        $event = app(AuditTrailService::class)->record(
            $tenant,
            null,
            null,
            'operations.audit_health_invalid_fixture',
            'invalid-aggregate-only-fixture',
        );
        $verifier = $this->mock(AuditChainVerifier::class);
        $verifier->shouldReceive('verify')->once()
            ->withArgs(fn (Tenant $candidate, int $cutoff): bool => $candidate->is($tenant) && $cutoff === $event->id)
            ->andReturn(['valid' => false, 'checked' => 0]);
        $health = new AuditChainOperationalHealth($verifier);
        $this->app->instance(AuditChainOperationalHealth::class, $health);

        $this->assertSame(1, Artisan::call('clinic:audit-chain-sweep', ['--force' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('"valid":false', $output);
        $this->assertStringNotContainsString($tenant->name, $output);
        $this->assertFalse($health->status()['healthy']);
        $this->assertSame('Audit-chain verification failed.', $health->status()['message']);
        $this->assertSame(1, Artisan::call('clinic:audit-chain-sweep'));
        $output = Artisan::output();
        $this->assertStringContainsString('"valid":false', $output);
        $this->assertStringContainsString('"reused":true', $output);
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Sensitive Sponsor Name '.Str::random(6),
            'slug' => 'sensitive-sponsor-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
    }
}
