<?php

namespace Tests\Unit;

use App\Services\Operations\InfrastructureProviderGate;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InfrastructureProviderGateTest extends TestCase
{
    public function test_complete_provider_contracts_and_health_endpoints_pass(): void
    {
        config([
            'operations.infrastructure.health_cache_seconds' => 0,
            'operations.infrastructure.evidence_max_age_days' => 180,
            'operations.infrastructure.providers' => $this->providers(),
            'operations.backup.offsite' => $this->offsite(),
        ]);
        Http::fake(['https://status.*' => Http::response(['status' => 'ok'])]);

        $gate = new InfrastructureProviderGate;
        $configuration = $gate->configurationChecks();
        $health = $gate->healthChecks();

        $this->assertNotEmpty($configuration);
        $this->assertTrue(collect($configuration)->every(fn (array $check): bool => $check['passed']));
        $this->assertCount(7, $health);
        $this->assertTrue(collect($health)->every(fn (array $check): bool => $check['status'] === 'ok'));
    }

    public function test_placeholder_evidence_and_health_url_with_query_fail_closed(): void
    {
        $providers = $this->providers();
        $providers['kms']['evidence_id'] = 'pending';
        $providers['siem']['health_url'] = 'https://status.siem.invalid/health?token=secret';
        $providers['waf']['evidence_at'] = now()->utc()->subDays(181)->toIso8601String();
        config([
            'operations.infrastructure.providers' => $providers,
            'operations.infrastructure.evidence_max_age_days' => 180,
            'operations.backup.offsite' => $this->offsite(),
        ]);

        $checks = (new InfrastructureProviderGate)->configurationChecks();

        $this->assertFalse($checks['kms_evidence_id']['passed']);
        $this->assertFalse($checks['siem_health_url']['passed']);
        $this->assertFalse($checks['waf_evidence_fresh']['passed']);
    }

    /** @return array<string, array<string, mixed>> */
    private function providers(): array
    {
        $provider = fn (string $name, array $attributes): array => [
            'label' => $name,
            'provider_id' => "provider-{$name}",
            'contract_id' => "contract-{$name}",
            'service_id' => "service-{$name}",
            'evidence_id' => "evidence-{$name}",
            'evidence_at' => now()->utc()->toIso8601String(),
            'health_url' => "https://status.{$name}.invalid/health",
            'attributes' => $attributes,
        ];

        return [
            'ha' => $provider('ha', ['redis_cluster_id' => 'redis-1', 'storage_service_id' => 'storage-1', 'availability_zones' => 2]),
            'kms' => $provider('kms', ['key_version_id' => 'key-version-1']),
            'waf' => $provider('waf', ['tls_certificate_id' => 'certificate-1', 'dns_failover_id' => 'dns-1']),
            'siem' => $provider('siem', ['alert_rule_id' => 'alert-1', 'retention_days' => 365]),
            'smtp' => $provider('smtp', ['dkim_evidence_id' => 'dkim-1', 'dmarc_policy_id' => 'dmarc-1']),
            'on_call' => $provider('oncall', ['escalation_policy_id' => 'escalation-1', 'schedule_id' => 'schedule-1']),
        ];
    }

    /** @return array<string, mixed> */
    private function offsite(): array
    {
        return [
            'provider_id' => 'provider-backup',
            'contract_id' => 'contract-backup',
            'repository_id' => 'repository-backup',
            'region' => 'eu-central-1',
            'replication_target_id' => 'replication-backup',
            'evidence_at' => now()->utc()->toIso8601String(),
            'object_lock_mode' => 'COMPLIANCE',
            'retention_days' => 365,
            'health_url' => 'https://status.backup.invalid/health',
        ];
    }
}
