<?php

namespace Tests\Feature;

use App\Services\Audit\CanonicalJson;
use App\Services\Operations\BackupManifestService;
use App\Services\Operations\DisasterRecoveryEvidence;
use App\Services\Operations\ProductionPreflight;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ProductionPreflightTest extends TestCase
{
    private string $drEvidencePath;

    private string $backupRoot;

    protected function tearDown(): void
    {
        if (isset($this->drEvidencePath)) {
            File::deleteDirectory($this->drEvidencePath);
        }
        if (isset($this->backupRoot)) {
            File::deleteDirectory($this->backupRoot);
        }

        parent::tearDown();
    }

    public function test_preflight_accepts_a_hardened_static_configuration(): void
    {
        $this->configureHardenedProduction();

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertTrue($result['passed'], json_encode($result['checks'], JSON_PRETTY_PRINT));
        $this->assertSame('ok', $result['checks']['mfa']['status']);
        $this->assertSame('ok', $result['checks']['queue_visibility_timeout']['status']);
        $this->assertSame('ok', $result['checks']['app_key_escrow']['status']);
        $this->assertSame('ok', $result['checks']['provider_ha_provider_id']['status']);
        $this->assertSame('ok', $result['checks']['provider_offsite_object_lock']['status']);
        $this->assertSame('ok', $result['checks']['disaster_recovery']['status']);
        $this->assertSame('ok', $result['checks']['dr_receipt_key']['status']);
    }

    public function test_preflight_fails_closed_for_debug_and_missing_mfa(): void
    {
        $this->configureHardenedProduction();
        config(['app.debug' => true, 'clinic.auth.mfa_required' => false]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['debug']['status']);
        $this->assertSame('failed', $result['checks']['mfa']['status']);
    }

    public function test_preflight_rejects_a_missing_kms_adapter_executable(): void
    {
        $this->configureHardenedProduction();
        config(['operations.backup.envelope.wrap_command' => ['/missing/clinic-kms-wrap']]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['backup_kms_wrap_command']['status']);
    }

    public function test_preflight_rejects_a_missing_dr_attestation_key(): void
    {
        $this->configureHardenedProduction();
        config(['operations.disaster_recovery.receipt_public_key' => null]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['dr_receipt_key']['status']);
        $this->assertSame('failed', $result['checks']['disaster_recovery']['status']);
    }

    public function test_preflight_fails_closed_when_clinical_ai_broker_is_not_approved(): void
    {
        $this->configureHardenedProduction();
        config([
            'clinic.ai.enabled' => true,
            'clinic.ai.broker_url' => 'http://unapproved-ai.example',
            'clinic.ai.broker_shared_secret' => 'change-me',
            'clinic.ai.approved_broker_hosts' => ['approved-ai.example'],
            'clinic.ai.data_region' => null,
            'clinic.ai.retention_mode' => 'provider_default',
        ]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['ai_broker_https']['status']);
        $this->assertSame('failed', $result['checks']['ai_broker_host']['status']);
        $this->assertSame('failed', $result['checks']['ai_broker_endpoint']['status']);
        $this->assertSame('failed', $result['checks']['ai_broker_secret']['status']);
        $this->assertSame('failed', $result['checks']['ai_data_region']['status']);
        $this->assertSame('failed', $result['checks']['ai_retention']['status']);
        $this->assertSame('ok', $result['checks']['ai_guardrails']['status']);
    }

    public function test_preflight_rejects_uncontrolled_privacy_transport(): void
    {
        $this->configureHardenedProduction();
        config([
            'clinic.privacy.enforce_policy' => false,
            'clinic.privacy.adapter.shared_secret' => 'change-me',
            'clinic.privacy.host.endpoint' => 'http://unapproved.example/events?token=raw',
        ]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['privacy_policy_enforcement']['status']);
        $this->assertSame('failed', $result['checks']['privacy_adapter_secret']['status']);
        $this->assertSame('failed', $result['checks']['privacy_host_https']['status']);
        $this->assertSame('failed', $result['checks']['privacy_host_allowlist']['status']);
    }

    public function test_preflight_rejects_a_missing_or_non_fail_closed_archive_disk(): void
    {
        $this->configureHardenedProduction();
        config(['clinic.archive.disk' => 'missing-archive-disk']);

        $missing = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($missing['passed']);
        $this->assertSame('failed', $missing['checks']['archive_independent_disk']['status']);
        $this->assertSame('failed', $missing['checks']['archive_disk_driver']['status']);

        config([
            'clinic.archive.disk' => 'unsafe-archive',
            'filesystems.disks.unsafe-archive' => [
                'driver' => 'local',
                'root' => storage_path('app/unsafe-archive'),
                'throw' => false,
            ],
        ]);
        $unsafe = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($unsafe['passed']);
        $this->assertSame('failed', $unsafe['checks']['archive_disk_driver']['status']);
        $this->assertSame('failed', $unsafe['checks']['archive_disk_fail_closed']['status']);
        $this->assertSame('failed', $unsafe['checks']['archive_disk_location']['status']);
    }

    public function test_preflight_rejects_missing_profile_b_adapter_and_regulated_trust_keys(): void
    {
        $this->configureHardenedProduction();
        config([
            'services.e2b_adapter.identifier' => null,
            'services.e2b_adapter.shared_secret' => 'change-me',
            'services.regulated_evidence.trusted_ed25519_keys' => [],
        ]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['e2b_adapter_id']['status']);
        $this->assertSame('failed', $result['checks']['e2b_adapter_secret']['status']);
        $this->assertSame('failed', $result['checks']['regulated_evidence_keys']['status']);
    }

    public function test_preflight_rejects_an_archive_alias_of_the_primary_bucket(): void
    {
        $this->configureHardenedProduction();
        $archive = config('filesystems.disks.qualified-worm-archive');
        config([
            'filesystems.default' => 'primary-s3-alias',
            'filesystems.disks.primary-s3-alias' => [
                'driver' => 's3',
                'region' => $archive['region'],
                'bucket' => $archive['bucket'],
                'endpoint' => rtrim($archive['endpoint'], '/').'/',
                'throw' => true,
            ],
        ]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['archive_storage_identity']['status']);
    }

    public function test_preflight_rejects_unsafe_audit_checkpoint_timing(): void
    {
        $this->configureHardenedProduction();
        config([
            'operations.readiness.audit_chain_verify_interval_seconds' => 30,
            'operations.readiness.audit_chain_checkpoint_max_age_seconds' => 30,
        ]);

        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertFalse($result['passed']);
        $this->assertSame('failed', $result['checks']['audit_chain_verify_interval']['status']);
        $this->assertSame('failed', $result['checks']['audit_chain_checkpoint_window']['status']);

        config([
            'operations.readiness.audit_chain_verify_interval_seconds' => 3600,
            'operations.readiness.audit_chain_checkpoint_max_age_seconds' => 3600,
        ]);
        $result = app(ProductionPreflight::class)->check(includeReadiness: false);

        $this->assertSame('ok', $result['checks']['audit_chain_verify_interval']['status']);
        $this->assertSame('failed', $result['checks']['audit_chain_checkpoint_window']['status']);
    }

    private function configureHardenedProduction(): void
    {
        $this->drEvidencePath = storage_path('framework/testing/dr-preflight-'.bin2hex(random_bytes(6)));
        $this->backupRoot = storage_path('framework/testing/backups-preflight-'.bin2hex(random_bytes(6)));
        $receiptKeypair = sodium_crypto_sign_keypair();
        $receiptSecretKey = sodium_crypto_sign_secretkey($receiptKeypair);
        $receiptPublicKey = base64_encode(sodium_crypto_sign_publickey($receiptKeypair));
        $drKeypair = sodium_crypto_sign_keypair();
        $drSecretKey = sodium_crypto_sign_secretkey($drKeypair);
        $drPublicKey = base64_encode(sodium_crypto_sign_publickey($drKeypair));
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://clinic.strefaankiet.pl',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'clinic.domain' => 'clinic.strefaankiet.pl',
            'clinic.auth.mfa_required' => true,
            'clinic.archive.disk' => 'qualified-worm-archive',
            'clinic.archive.provider_id' => 'qualified-archive-provider-1',
            'clinic.archive.receipt_public_key' => $receiptPublicKey,
            'clinic.release.require_independent_approval' => true,
            'clinic.release.require_active_study_build' => true,
            'clinic.release.require_data_management_signature_before_lock' => true,
            'clinic.release.require_registered_consent_document' => true,
            'clinic.privacy.enforce_policy' => true,
            'clinic.privacy.artifact_disk' => 'local',
            'clinic.privacy.adapter.identifier' => 'privacy-host-adapter-production',
            'clinic.privacy.adapter.shared_secret' => str_repeat('p', 64),
            'clinic.privacy.adapter.signature_tolerance_seconds' => 300,
            'clinic.privacy.host.endpoint' => 'https://privacy-host.internal.test/events',
            'clinic.privacy.host.approved_host' => 'privacy-host.internal.test',
            'clinic.privacy.host.timeout_seconds' => 15,
            'clinic.privacy.host.max_attempts' => 8,
            'clinic.privacy.host.claim_lease_seconds' => 120,
            'clinic.privacy.host.retry_base_seconds' => 30,
            'clinic.privacy.host.processor_notify_minutes' => 60,
            'services.e2b_adapter' => [
                'identifier' => 'qualified-e2b-adapter-1',
                'shared_secret' => str_repeat('e', 64),
                'signature_tolerance' => 300,
                'max_attempts' => 5,
                'claim_lease_seconds' => 300,
                'retry_base_seconds' => 30,
            ],
            'services.regulated_evidence.trusted_ed25519_keys' => [
                'statistician-primary-2026' => $receiptPublicKey,
            ],
            'filesystems.default' => 'local',
            'filesystems.disks.qualified-worm-archive' => [
                'driver' => 's3',
                'region' => 'eu-central-1',
                'bucket' => 'clinic-qualified-archive',
                'endpoint' => 'https://archive.internal.test',
                'throw' => true,
            ],
            'session.secure' => true,
            'session.encrypt' => true,
            'session.same_site' => 'lax',
            'database.default' => 'pgsql',
            'database.connections.pgsql.sslmode' => 'verify-full',
            'database.connections.pgsql.password' => 'a-real-database-secret',
            'database.redis.default.scheme' => 'tls',
            'database.redis.default.password' => 'a-real-redis-secret',
            'cache.default' => 'redis',
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 180,
            'queue.connections.database.after_commit' => true,
            'mail.default' => 'smtp',
            'logging.default' => 'json_stderr',
            'operations.release' => 'sha256-0123456789abcdef',
            'operations.trusted_proxies' => ['10.20.0.0/16'],
            'operations.backup.root' => $this->backupRoot,
            'operations.backup.app_key_escrow_id' => 'key-version-1',
            'operations.backup.encryption_provider' => 'encrypted-volume-plus-object-lock',
            'operations.backup.maximum_verified_age_hours' => 24,
            'operations.backup.envelope' => [
                'driver' => 'process',
                'key_id' => 'key-version-1',
                'wrap_command' => [PHP_BINARY, '--version'],
                'unwrap_command' => [PHP_BINARY, '--version'],
                'receipt_public_key' => $receiptPublicKey,
                'local_test_key' => null,
            ],
            'operations.backup.offsite' => [
                'provider_id' => 'provider-backup-1',
                'contract_id' => 'contract-backup-1',
                'repository_id' => 'repository-backup-1',
                'region' => 'eu-central-1',
                'replication_target_id' => 'replication-1',
                'evidence_at' => now()->utc()->toIso8601String(),
                'object_lock_mode' => 'COMPLIANCE',
                'retention_days' => 365,
                'receipt_public_key' => $receiptPublicKey,
                'health_url' => 'https://status.backup.invalid/health',
            ],
            'operations.infrastructure.require_runtime_health' => true,
            'operations.infrastructure.health_timeout_seconds' => 3,
            'operations.infrastructure.health_cache_seconds' => 30,
            'operations.infrastructure.evidence_max_age_days' => 180,
            'operations.infrastructure.desired_replicas' => ['app' => 2, 'web' => 2, 'worker' => 2, 'scheduler' => 2],
            'operations.infrastructure.providers' => $this->providerConfiguration(),
            'operations.disaster_recovery.evidence_path' => $this->drEvidencePath,
            'operations.disaster_recovery.rpo_minutes' => 60,
            'operations.disaster_recovery.rto_minutes' => 120,
            'operations.disaster_recovery.drill_max_age_days' => 180,
            'operations.disaster_recovery.pitr_service_id' => 'pitr-service-1',
            'operations.disaster_recovery.runbook_id' => 'runbook-dr-1',
            'operations.disaster_recovery.owner_id' => 'owner-ops-1',
            'operations.disaster_recovery.receipt_public_key' => $drPublicKey,
            'operations.heartbeat.require_worker' => true,
            'operations.heartbeat.require_scheduler' => true,
            'operations.readiness.token' => 'readiness-token-with-sufficient-entropy-2026',
            'operations.readiness.cache_seconds' => 15,
            'operations.readiness.audit_chain_verify_interval_seconds' => 3600,
            'operations.readiness.audit_chain_checkpoint_max_age_seconds' => 4500,
        ]);

        $recoveryPoint = $this->createVerifiedBackup($receiptSecretKey);
        $drInput = [
            'backup_id' => 'backup-preflight-1',
            'recovery_point' => $recoveryPoint,
            'started_at' => now()->utc()->subMinutes(20)->toIso8601String(),
            'completed_at' => now()->utc()->subMinutes(5)->toIso8601String(),
            'environment_id' => 'recovery-env-1',
            'restore_evidence_id' => 'restore-evidence-1',
            'audit_evidence_id' => 'audit-evidence-1',
            'operator_id' => 'operator-1',
            'attestation_id' => 'dr-attestation-preflight-1',
            'attestor_id' => 'independent-attestor-1',
            'attested_at' => now()->utc()->subMinute()->toIso8601String(),
        ];
        $drService = app(DisasterRecoveryEvidence::class);
        $drInput['attestation_signature'] = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($drService->prepare($drInput)),
            $drSecretKey,
        ));
        $drService->record($drInput);
    }

    private function createVerifiedBackup(string $receiptSecretKey): string
    {
        $directory = $this->backupRoot.'/backup-preflight-1';
        $createdAt = now()->utc()->subMinutes(30)->startOfSecond()->toIso8601String();
        File::ensureDirectoryExists($directory, 0700, true);
        file_put_contents($directory.'/database.dump.enc', 'encrypted-database');
        file_put_contents($directory.'/storage.tar.gz.enc', 'encrypted-storage');
        $files = [];
        foreach (['database.dump.enc' => 'database.dump', 'storage.tar.gz.enc' => 'storage.tar.gz'] as $encrypted => $plain) {
            $files[$encrypted] = [
                'plaintext_name' => $plain,
                'plaintext_sha256' => hash('sha256', $plain),
                'plaintext_bytes' => strlen($plain),
                'ciphertext_sha256' => hash_file('sha256', $directory.'/'.$encrypted),
                'ciphertext_bytes' => filesize($directory.'/'.$encrypted),
            ];
        }
        $wrapPayload = [
            'key_id' => 'key-version-1',
            'wrapped_data_key' => 'opaque-provider-wrapped-key',
            'wrap_receipt_id' => 'kms-receipt-1',
        ];
        $wrapSignature = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($wrapPayload),
            $receiptSecretKey,
        ));
        $manifest = app(BackupManifestService::class)->create($directory, [
            'backup_id' => 'backup-preflight-1',
            'created_at' => $createdAt,
            'artifact_files' => array_keys($files),
            'encryption' => [
                'format' => 'clinic-envelope-secretstream.v1',
                'cipher' => 'XChaCha20-Poly1305-secretstream',
                'key_wrap_driver' => 'process',
                'key_id' => 'key-version-1',
                'wrapped_data_key' => 'opaque-provider-wrapped-key',
                'wrap_receipt_id' => 'kms-receipt-1',
                'wrap_receipt_signature' => $wrapSignature,
                'wrap_receipt_signature_sha256' => hash('sha256', base64_decode($wrapSignature, true)),
                'files' => $files,
            ],
            'offsite' => [
                'transfer_status' => 'pending_external_receipt',
                'provider_id' => 'provider-backup-1',
                'repository_id' => 'repository-backup-1',
                'object_lock_mode' => 'COMPLIANCE',
                'minimum_retain_until' => now()->utc()->addDays(365)->toIso8601String(),
            ],
        ]);
        $manifestHash = hash_file('sha256', $directory.'/manifest.json');
        $receipt = [
            'provider_receipt_id' => 'receipt-preflight-1',
            'object_version_id' => 'object-version-preflight-1',
            'replication_evidence_id' => 'replication-preflight-1',
            'remote_manifest_sha256' => $manifestHash,
            'retain_until' => now()->utc()->addDays(366)->toIso8601String(),
        ];
        $payload = [
            'backup_id' => $manifest['backup_id'],
            'provider_id' => data_get($manifest, 'offsite.provider_id'),
            'repository_id' => data_get($manifest, 'offsite.repository_id'),
            'object_lock_mode' => data_get($manifest, 'offsite.object_lock_mode'),
            ...$receipt,
        ];
        $receipt['provider_signature'] = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($payload),
            $receiptSecretKey,
        ));
        app(BackupManifestService::class)->recordOffsiteReceipt($directory, $receipt);

        return $createdAt;
    }

    /** @return array<string, array<string, mixed>> */
    private function providerConfiguration(): array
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
}
