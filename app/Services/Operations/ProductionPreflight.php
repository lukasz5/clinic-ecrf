<?php

namespace App\Services\Operations;

use App\Services\Privacy\PrivacyHostEndpointPolicy;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class ProductionPreflight
{
    public function __construct(
        private readonly OperationalReadiness $readiness,
        private readonly InfrastructureProviderGate $providers,
        private readonly DisasterRecoveryEvidence $disasterRecovery,
        private readonly BackupManifestService $backups,
        private readonly PrivacyHostEndpointPolicy $privacyHostEndpoint,
    ) {}

    /** @return array{passed: bool, checked_at: string, checks: array<string, array{status: string, message: string}>} */
    public function check(bool $includeReadiness = true): array
    {
        $checks = [];
        $this->add($checks, 'environment', config('app.env') === 'production', 'APP_ENV must be production.');
        $this->add($checks, 'debug', config('app.debug') === false, 'APP_DEBUG must be false.');

        $url = (string) config('app.url');
        $domain = (string) config('clinic.domain');
        $this->add($checks, 'https_url', str_starts_with($url, 'https://'), 'APP_URL must use HTTPS.');
        $this->add($checks, 'canonical_host', parse_url($url, PHP_URL_HOST) === $domain, 'APP_URL host must equal CLINIC_DOMAIN.');
        $this->add($checks, 'app_key', $this->validAppKey((string) config('app.key')), 'APP_KEY must contain at least 256 bits of key material.');
        $this->add($checks, 'release', ! $this->placeholder((string) config('operations.release')), 'ECRF_RELEASE must identify an immutable release.');

        $this->add($checks, 'secure_cookie', config('session.secure') === true, 'SESSION_SECURE_COOKIE must be true.');
        $this->add($checks, 'encrypted_session', config('session.encrypt') === true, 'SESSION_ENCRYPT must be true.');
        $this->add($checks, 'same_site_cookie', in_array(config('session.same_site'), ['lax', 'strict'], true), 'SESSION_SAME_SITE must be lax or strict.');
        $this->add($checks, 'mfa', config('clinic.auth.mfa_required') === true, 'CLINIC_MFA_REQUIRED must be true.');
        $this->add($checks, 'independent_approval', config('clinic.release.require_independent_approval') === true, 'Independent regulated approval must remain mandatory.');
        $this->add($checks, 'active_study_build', config('clinic.release.require_active_study_build') === true, 'Clinical execution must require an active approved study build.');
        $this->add($checks, 'dm_signature_before_lock', config('clinic.release.require_data_management_signature_before_lock') === true, 'Data-management signature must be required before database lock.');
        $this->add($checks, 'registered_consent_document', config('clinic.release.require_registered_consent_document') === true, 'Enrollment and capture must require a registered effective consent document.');

        $this->add($checks, 'database_driver', config('database.default') === 'pgsql', 'DB_CONNECTION must be pgsql.');
        $this->add($checks, 'database_tls', in_array(config('database.connections.pgsql.sslmode'), ['require', 'verify-ca', 'verify-full'], true), 'DB_SSLMODE must require TLS.');
        $this->add($checks, 'database_password', ! $this->placeholder((string) config('database.connections.pgsql.password')), 'DB_PASSWORD must be a non-placeholder secret.');
        $this->add($checks, 'cache_driver', config('cache.default') === 'redis', 'CACHE_STORE must be redis.');
        $this->add($checks, 'redis_tls', config('database.redis.default.scheme') === 'tls', 'REDIS_SCHEME must be tls.');
        $this->add($checks, 'redis_password', ! $this->placeholder((string) config('database.redis.default.password')), 'REDIS_PASSWORD must be a non-placeholder secret.');

        $queueName = (string) config('queue.default');
        $queue = config("queue.connections.{$queueName}", []);
        $queueDriver = $queue['driver'] ?? null;
        $this->add($checks, 'queue_driver', in_array($queueDriver, ['database', 'redis', 'sqs'], true), 'A durable queue driver is required.');
        if (in_array($queueDriver, ['database', 'redis'], true)) {
            $workerTimeout = (int) config('operations.worker.timeout_seconds', 120);
            $this->add($checks, 'queue_visibility_timeout', (int) ($queue['retry_after'] ?? 0) > $workerTimeout, 'Queue retry_after must exceed worker timeout.');
            $this->add($checks, 'queue_after_commit', ($queue['after_commit'] ?? false) === true, 'Queue after_commit must be true.');
        }

        $this->add($checks, 'mailer', ! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER must deliver through a qualified provider.');
        $this->add($checks, 'structured_logging', in_array(config('logging.default'), ['json_stderr', 'stderr', 'syslog'], true), 'LOG_CHANNEL must emit to an operational sink.');

        if ((bool) config('clinic.ai.enabled')) {
            $aiUrl = (string) config('clinic.ai.broker_url');
            $aiHost = strtolower((string) parse_url($aiUrl, PHP_URL_HOST));
            $this->add($checks, 'ai_broker_https', str_starts_with($aiUrl, 'https://'), 'Enabled clinical AI requires an HTTPS broker URL.');
            $this->add($checks, 'ai_broker_host', in_array($aiHost, config('clinic.ai.approved_broker_hosts', []), true), 'Clinical AI broker host must be explicitly approved.');
            $this->add($checks, 'ai_broker_endpoint', $this->validAiBrokerUrl($aiUrl), 'Clinical AI broker URL must be an exact HTTPS endpoint without userinfo, query, fragment, traversal or a non-standard port.');
            $this->add($checks, 'ai_broker_secret', ! $this->placeholder((string) config('clinic.ai.broker_shared_secret')), 'Clinical AI broker HMAC secret is required.');
            $this->add($checks, 'ai_data_region', ! $this->placeholder((string) config('clinic.ai.data_region')), 'Clinical AI data region must be approved.');
            $this->add($checks, 'ai_retention', in_array(config('clinic.ai.retention_mode'), ['zero_retention', 'no_store'], true), 'Clinical AI retention must be zero_retention or no_store.');
            $this->add(
                $checks,
                'ai_guardrails',
                config('clinic.ai.allow_raw_clinical_data') === false
                    && config('clinic.ai.human_review_required') === true
                    && config('clinic.ai.autonomous_mutations') === false,
                'Clinical AI safety guardrails must remain fail-closed.',
            );
        }

        $privacyEndpoint = (string) config('clinic.privacy.host.endpoint');
        $privacyHost = strtolower((string) parse_url($privacyEndpoint, PHP_URL_HOST));
        $approvedPrivacyHost = strtolower((string) config('clinic.privacy.host.approved_host'));
        $privacyDisk = (string) config('clinic.privacy.artifact_disk');
        $this->add($checks, 'privacy_policy_enforcement', config('clinic.privacy.enforce_policy') === true, 'Production must fail closed on approved privacy policies.');
        $this->add($checks, 'privacy_adapter_id', ! $this->placeholder((string) config('clinic.privacy.adapter.identifier')), 'Privacy adapter identifier is required.');
        $privacySecret = (string) config('clinic.privacy.adapter.shared_secret');
        $this->add($checks, 'privacy_adapter_secret', strlen($privacySecret) >= 32 && ! $this->placeholder($privacySecret), 'Privacy adapter HMAC secret must contain at least 32 non-placeholder bytes.');
        $this->add($checks, 'privacy_host_https', str_starts_with($privacyEndpoint, 'https://') && parse_url($privacyEndpoint, PHP_URL_QUERY) === null, 'Privacy host endpoint must be HTTPS without a query string.');
        $this->add($checks, 'privacy_host_allowlist', $approvedPrivacyHost !== '' && hash_equals($approvedPrivacyHost, $privacyHost), 'Privacy host must match the explicit approved host.');
        try {
            $this->privacyHostEndpoint->assertConfigured();
            $privacyEndpointExact = true;
        } catch (Throwable) {
            $privacyEndpointExact = false;
        }
        $this->add($checks, 'privacy_host_exact_endpoint', $privacyEndpointExact, 'Privacy host must use the exact approved HTTPS host, port and path without userinfo, query, fragment or traversal.');
        $this->add($checks, 'privacy_signature_tolerance', in_array((int) config('clinic.privacy.adapter.signature_tolerance_seconds'), range(30, 900), true), 'Privacy signature tolerance must be 30-900 seconds.');
        $this->add($checks, 'privacy_host_timeout', in_array((int) config('clinic.privacy.host.timeout_seconds'), range(1, 60), true), 'Privacy host timeout must be 1-60 seconds.');
        $this->add($checks, 'privacy_host_attempts', in_array((int) config('clinic.privacy.host.max_attempts'), range(1, 20), true), 'Privacy host attempts must be 1-20.');
        $this->add($checks, 'privacy_host_lease', in_array((int) config('clinic.privacy.host.claim_lease_seconds'), range(30, 900), true), 'Privacy host claim lease must be 30-900 seconds.');
        $this->add($checks, 'privacy_host_retry', in_array((int) config('clinic.privacy.host.retry_base_seconds'), range(1, 3600), true), 'Privacy host retry base must be 1-3600 seconds.');
        $this->add($checks, 'privacy_processor_clock', in_array((int) config('clinic.privacy.host.processor_notify_minutes'), range(1, 240), true), 'Processor notification clock must be 1-240 minutes.');
        $this->add($checks, 'privacy_artifact_disk', $privacyDisk !== '' && $privacyDisk !== 'public' && is_array(config("filesystems.disks.{$privacyDisk}")), 'Privacy artifacts require a configured non-public filesystem disk.');

        $e2bSecret = (string) config('services.e2b_adapter.shared_secret');
        $this->add($checks, 'e2b_adapter_id', ! $this->placeholder((string) config('services.e2b_adapter.identifier')), 'Profile B requires a named E2B transport adapter.');
        $this->add($checks, 'e2b_adapter_secret', strlen($e2bSecret) >= 32 && ! $this->placeholder($e2bSecret), 'E2B adapter HMAC secret must contain at least 32 non-placeholder bytes.');
        $this->add($checks, 'e2b_signature_tolerance', in_array((int) config('services.e2b_adapter.signature_tolerance'), range(30, 900), true), 'E2B signature tolerance must be 30-900 seconds.');
        $this->add($checks, 'e2b_retry_policy', in_array((int) config('services.e2b_adapter.max_attempts'), range(1, 20), true)
            && in_array((int) config('services.e2b_adapter.claim_lease_seconds'), range(30, 900), true)
            && in_array((int) config('services.e2b_adapter.retry_base_seconds'), range(1, 3600), true),
            'E2B retry attempts, lease and backoff must remain within controlled bounds.');
        $this->add($checks, 'regulated_evidence_keys', $this->validTrustedEvidenceKeys(config('services.regulated_evidence.trusted_ed25519_keys')), 'At least one named Ed25519 trust key is required for signed regulated schedules and evidence.');

        $trustedProxies = config('operations.trusted_proxies', []);
        $this->add($checks, 'trusted_proxies', is_array($trustedProxies) && $trustedProxies !== [] && ! in_array('*', $trustedProxies, true), 'ECRF_TRUSTED_PROXIES must contain explicit proxy addresses or CIDRs.');

        $backupRoot = (string) config('operations.backup.root');
        $this->add($checks, 'backup_root', str_starts_with($backupRoot, '/'), 'ECRF_BACKUP_ROOT must be an absolute mounted path.');
        $this->add($checks, 'app_key_escrow', ! $this->placeholder((string) config('operations.backup.app_key_escrow_id')), 'ECRF_BACKUP_APP_KEY_ESCROW_ID is required.');
        $this->add($checks, 'backup_encryption', ! $this->placeholder((string) config('operations.backup.encryption_provider')), 'ECRF_BACKUP_ENCRYPTION_PROVIDER is required.');
        $this->add($checks, 'backup_envelope_driver', config('operations.backup.envelope.driver') === 'process', 'Backup envelope driver must execute the qualified KMS adapter.');
        $this->add(
            $checks,
            'backup_envelope_key_binding',
            ! $this->placeholder((string) config('operations.backup.envelope.key_id'))
                && hash_equals(
                    (string) config('operations.backup.envelope.key_id'),
                    (string) config('operations.infrastructure.providers.kms.attributes.key_version_id'),
                ),
            'Backup envelope key id must equal the qualified KMS key version.',
        );
        $this->add($checks, 'backup_kms_wrap_command', $this->validCommand(config('operations.backup.envelope.wrap_command')), 'KMS wrap adapter command is required.');
        $this->add($checks, 'backup_kms_unwrap_command', $this->validCommand(config('operations.backup.envelope.unwrap_command')), 'KMS unwrap adapter command is required.');
        $this->add($checks, 'backup_kms_receipt_key', $this->validSigningKey(config('operations.backup.envelope.receipt_public_key')), 'KMS receipt verification key is required.');
        $this->add($checks, 'backup_offsite_receipt_key', $this->validSigningKey(config('operations.backup.offsite.receipt_public_key')), 'Off-site receipt verification key is required.');
        $this->add($checks, 'dr_receipt_key', $this->validSigningKey(config('operations.disaster_recovery.receipt_public_key')), 'Independent DR attestation verification key is required.');
        $archiveDiskName = (string) config('clinic.archive.disk');
        $archiveDisk = config("filesystems.disks.{$archiveDiskName}");
        $primaryDisk = config('filesystems.disks.'.config('filesystems.default'));
        $this->add($checks, 'archive_provider', ! $this->placeholder((string) config('clinic.archive.provider_id')), 'Qualified archive provider id is required.');
        $this->add($checks, 'archive_receipt_key', $this->validSigningKey(config('clinic.archive.receipt_public_key')), 'Archive receipt verification key is required.');
        $this->add($checks, 'archive_independent_disk', ! $this->placeholder($archiveDiskName) && $archiveDiskName !== config('filesystems.default') && $archiveDiskName !== 'public' && is_array($archiveDisk), 'Archive storage must be an existing disk independent from primary and public storage.');
        $this->add($checks, 'archive_disk_driver', is_array($archiveDisk) && ($archiveDisk['driver'] ?? null) === 's3', 'Production archive disk must use the qualified S3-compatible adapter.');
        $this->add($checks, 'archive_disk_fail_closed', is_array($archiveDisk) && ($archiveDisk['throw'] ?? false) === true, 'Archive storage errors must throw and fail closed.');
        $this->add($checks, 'archive_disk_location', is_array($archiveDisk)
            && ! $this->placeholder((string) ($archiveDisk['region'] ?? ''))
            && ! $this->placeholder((string) ($archiveDisk['bucket'] ?? '')),
            'Archive region and bucket must be explicit.');
        $this->add($checks, 'archive_disk_endpoint', is_array($archiveDisk) && $this->validOptionalHttpsEndpoint($archiveDisk['endpoint'] ?? null), 'A custom archive endpoint must be HTTPS without credentials, query or fragment.');
        $this->add($checks, 'archive_storage_identity', is_array($archiveDisk) && ! $this->sameStorageIdentity($archiveDisk, $primaryDisk), 'Archive storage must not alias the primary S3 endpoint and bucket under another disk name.');
        $this->add(
            $checks,
            'app_key_escrow_kms_binding',
            (string) config('operations.backup.app_key_escrow_id') !== ''
                && hash_equals(
                    (string) config('operations.backup.app_key_escrow_id'),
                    (string) config('operations.infrastructure.providers.kms.attributes.key_version_id'),
                ),
            'APP_KEY escrow id must equal the qualified KMS key version id.',
        );
        $this->add($checks, 'worker_heartbeat_required', config('operations.heartbeat.require_worker') === true, 'Worker heartbeat must be required.');
        $this->add($checks, 'scheduler_heartbeat_required', config('operations.heartbeat.require_scheduler') === true, 'Scheduler heartbeat must be required.');
        $this->add($checks, 'readiness_token', ! $this->placeholder((string) config('operations.readiness.token')), 'Protected readiness bearer token is required.');
        $readinessCache = (int) config('operations.readiness.cache_seconds', 0);
        $this->add($checks, 'readiness_cache', $readinessCache >= 5 && $readinessCache <= 60, 'Readiness cache must be between 5 and 60 seconds.');
        $auditInterval = (int) config('operations.readiness.audit_chain_verify_interval_seconds', 0);
        $auditMaximumAge = (int) config('operations.readiness.audit_chain_checkpoint_max_age_seconds', 0);
        $this->add($checks, 'audit_chain_verify_interval', $auditInterval >= 60 && $auditInterval <= 86400, 'Audit-chain verification interval must be between 60 and 86400 seconds.');
        $this->add(
            $checks,
            'audit_chain_checkpoint_window',
            $auditMaximumAge >= $auditInterval + 300 && $auditMaximumAge <= 172800,
            'Audit-chain checkpoint maximum age must exceed the verification interval by at least 300 seconds and must not exceed 172800 seconds.',
        );
        $this->add($checks, 'external_provider_health_required', config('operations.infrastructure.require_runtime_health') === true, 'External provider health probes must be required.');
        $timeout = (int) config('operations.infrastructure.health_timeout_seconds', 0);
        $cacheSeconds = (int) config('operations.infrastructure.health_cache_seconds', 0);
        $evidenceAge = (int) config('operations.infrastructure.evidence_max_age_days', 0);
        $this->add($checks, 'provider_health_timeout', $timeout >= 1 && $timeout <= 10, 'Provider health timeout must be between 1 and 10 seconds.');
        $this->add($checks, 'provider_health_cache', $cacheSeconds >= 1 && $cacheSeconds <= 300, 'Provider health cache must be between 1 and 300 seconds.');
        $this->add($checks, 'provider_evidence_max_age', $evidenceAge >= 1 && $evidenceAge <= 365, 'Provider evidence maximum age must be between 1 and 365 days.');
        foreach (['app', 'web', 'worker', 'scheduler'] as $component) {
            $this->add(
                $checks,
                "ha_{$component}_replicas",
                (int) config("operations.infrastructure.desired_replicas.{$component}", 0) >= 2,
                "At least two {$component} replicas must be declared.",
            );
        }

        foreach ($this->providers->configurationChecks() as $name => $providerCheck) {
            $this->add($checks, 'provider_'.$name, $providerCheck['passed'], $providerCheck['message']);
        }

        $dr = $this->disasterRecovery->status();
        $this->add($checks, 'disaster_recovery', $dr['healthy'], $dr['message']);
        $backup = $this->backups->latestVerifiedOffsiteBackup(
            (string) config('operations.backup.root'),
            (int) config('operations.backup.maximum_verified_age_hours', 0),
        );
        $this->add($checks, 'recent_verified_offsite_backup', $backup['healthy'], $backup['message']);

        if ($includeReadiness) {
            $runtime = $this->readiness->check();
            $this->add($checks, 'runtime_readiness', $runtime['ready'], 'Runtime readiness checks must pass.');
        }

        return [
            'passed' => collect($checks)->every(fn (array $check): bool => $check['status'] === 'ok'),
            'checked_at' => now()->utc()->toIso8601String(),
            'checks' => $checks,
        ];
    }

    /** @param array<string, array{status: string, message: string}> $checks */
    private function add(array &$checks, string $name, bool $passed, string $message): void
    {
        $checks[$name] = ['status' => $passed ? 'ok' : 'failed', 'message' => $message];
    }

    private function validAppKey(string $key): bool
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return $decoded !== false && strlen($decoded) >= 32;
        }

        return strlen($key) >= 32;
    }

    private function placeholder(string $value): bool
    {
        $normalized = strtolower(trim($value));

        return $normalized === ''
            || in_array($normalized, ['null', 'password', 'secret', 'development', 'unknown'], true)
            || str_contains($normalized, 'change-me')
            || str_contains($normalized, 'changeme')
            || str_contains($normalized, 'example');
    }

    private function validSigningKey(mixed $value): bool
    {
        $decoded = is_string($value) ? base64_decode($value, true) : false;

        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
    }

    private function validAiBrokerUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && $host !== ''
            && in_array($host, config('clinic.ai.approved_broker_hosts', []), true)
            && (int) ($parts['port'] ?? 443) === 443
            && ! array_key_exists('user', $parts)
            && ! array_key_exists('pass', $parts)
            && ! array_key_exists('query', $parts)
            && ! array_key_exists('fragment', $parts)
            && ! str_contains(rawurldecode((string) ($parts['path'] ?? '')), '..');
    }

    private function validOptionalHttpsEndpoint(mixed $endpoint): bool
    {
        if ($endpoint === null || trim((string) $endpoint) === '') {
            return true;
        }

        $parts = parse_url((string) $endpoint);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && (string) ($parts['host'] ?? '') !== ''
            && ! array_key_exists('user', $parts)
            && ! array_key_exists('pass', $parts)
            && ! array_key_exists('query', $parts)
            && ! array_key_exists('fragment', $parts);
    }

    private function validTrustedEvidenceKeys(mixed $keys): bool
    {
        if (! is_array($keys) || $keys === []) {
            return false;
        }

        foreach ($keys as $keyId => $encoded) {
            if (! is_string($keyId) || $this->placeholder($keyId) || ! $this->validSigningKey($encoded)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $archive */
    private function sameStorageIdentity(array $archive, mixed $primary): bool
    {
        if (! is_array($primary)
            || ($archive['driver'] ?? null) !== 's3'
            || ($primary['driver'] ?? null) !== 's3') {
            return false;
        }

        $archiveBucket = strtolower(trim((string) ($archive['bucket'] ?? '')));
        $primaryBucket = strtolower(trim((string) ($primary['bucket'] ?? '')));
        if ($archiveBucket === '' || $primaryBucket === '' || ! hash_equals($archiveBucket, $primaryBucket)) {
            return false;
        }

        $normalizeEndpoint = static function (mixed $endpoint): string {
            $value = strtolower(rtrim(trim((string) $endpoint), '/'));

            return $value === '' ? 'aws-default' : $value;
        };

        return hash_equals(
            $normalizeEndpoint($archive['endpoint'] ?? null),
            $normalizeEndpoint($primary['endpoint'] ?? null),
        );
    }

    private function validCommand(mixed $value): bool
    {
        if (! (is_array($value)
            && $value !== []
            && collect($value)->every(fn ($part): bool => is_string($part) && trim($part) !== ''))) {
            return false;
        }

        return str_contains($value[0], DIRECTORY_SEPARATOR)
            ? is_file($value[0]) && is_executable($value[0])
            : (new ExecutableFinder)->find($value[0]) !== null;
    }
}
