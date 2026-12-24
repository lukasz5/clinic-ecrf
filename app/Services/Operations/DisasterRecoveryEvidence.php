<?php

namespace App\Services\Operations;

use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

class DisasterRecoveryEvidence
{
    private const FORMAT_VERSION = 2;

    private const ATTESTATION_FORMAT = 'clinic-ecrf-dr-attestation';

    public function __construct(
        private readonly BackupManifestService $backups,
        private readonly ProviderReceiptVerifier $receipts,
    ) {}

    /**
     * Build the exact canonical contract that the independent DR attestor must
     * sign. No evidence is persisted by this method.
     *
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     */
    public function prepare(array $input): array
    {
        foreach ([
            'backup_id', 'recovery_point', 'started_at', 'completed_at',
            'environment_id', 'restore_evidence_id', 'audit_evidence_id',
            'operator_id', 'attestation_id', 'attestor_id', 'attested_at',
        ] as $field) {
            if (! $this->evidenceValue($input[$field] ?? null)) {
                throw new RuntimeException("DR drill requires a non-placeholder {$field}.");
            }
        }
        if (hash_equals($input['operator_id'], $input['attestor_id'])) {
            throw new RuntimeException('DR attestor must be independent from the restore operator.');
        }

        $recoveryPoint = $this->date($input['recovery_point'], 'recovery_point');
        $startedAt = $this->date($input['started_at'], 'started_at');
        $completedAt = $this->date($input['completed_at'], 'completed_at');
        $attestedAt = $this->date($input['attested_at'], 'attested_at');
        if ($recoveryPoint->isAfter($startedAt)) {
            throw new RuntimeException('DR recovery_point cannot be later than started_at.');
        }
        if (! $completedAt->isAfter($startedAt)) {
            throw new RuntimeException('DR completed_at must be later than started_at.');
        }
        if ($attestedAt->isBefore($completedAt)) {
            throw new RuntimeException('DR attested_at cannot be earlier than completed_at.');
        }
        if ($completedAt->isAfter(now()->utc()->addMinutes(5)) || $attestedAt->isAfter(now()->utc()->addMinutes(5))) {
            throw new RuntimeException('DR completion and attestation timestamps cannot be in the future.');
        }

        $rpoObjective = (int) config('operations.disaster_recovery.rpo_minutes', 0);
        $rtoObjective = (int) config('operations.disaster_recovery.rto_minutes', 0);
        $configuration = $this->configurationBinding();
        if ($rpoObjective <= 0 || $rtoObjective <= 0) {
            throw new RuntimeException('Positive ECRF_DR_RPO_MINUTES and ECRF_DR_RTO_MINUTES are required before recording a drill.');
        }
        foreach ($configuration as $field => $value) {
            if (! $this->evidenceValue($value)) {
                throw new RuntimeException("DR configuration requires a non-placeholder {$field}.");
            }
        }

        $backup = $this->verifiedBackupBinding($input['backup_id']);
        $manifestRecoveryPoint = $this->date((string) $backup['created_at'], 'backup.created_at');
        if (! hash_equals($manifestRecoveryPoint->toIso8601String(), $recoveryPoint->toIso8601String())) {
            throw new RuntimeException('DR recovery_point must equal the signed backup manifest created_at timestamp.');
        }
        $retainUntil = $this->date((string) data_get($backup, 'offsite_receipt.retain_until'), 'backup.retain_until');
        if ($retainUntil->isBefore($attestedAt)) {
            throw new RuntimeException('The off-site backup Object Lock expired before the DR attestation.');
        }

        $rpoMinutes = (int) ceil($recoveryPoint->diffInSeconds($startedAt) / 60);
        $rtoMinutes = (int) ceil($startedAt->diffInSeconds($completedAt) / 60);
        $objectives = ['rpo_minutes' => $rpoObjective, 'rto_minutes' => $rtoObjective];
        $measured = ['rpo_minutes' => $rpoMinutes, 'rto_minutes' => $rtoMinutes];
        $result = [
            'rpo_met' => $rpoMinutes <= $rpoObjective,
            'rto_met' => $rtoMinutes <= $rtoObjective,
            'objectives_met' => $rpoMinutes <= $rpoObjective && $rtoMinutes <= $rtoObjective,
        ];

        return [
            'format' => self::ATTESTATION_FORMAT,
            'format_version' => 1,
            'attestation_id' => $input['attestation_id'],
            'attestor_id' => $input['attestor_id'],
            'attested_at' => $attestedAt->toIso8601String(),
            'backup' => $backup,
            'drill' => [
                'backup_id' => $input['backup_id'],
                'recovery_point' => $recoveryPoint->toIso8601String(),
                'started_at' => $startedAt->toIso8601String(),
                'completed_at' => $completedAt->toIso8601String(),
                'environment_id' => $input['environment_id'],
                'restore_evidence_id' => $input['restore_evidence_id'],
                'audit_evidence_id' => $input['audit_evidence_id'],
                'operator_id' => $input['operator_id'],
            ],
            'objectives' => $objectives,
            'measured' => $measured,
            'result' => $result,
            'configuration' => $configuration,
        ];
    }

    /**
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     */
    public function record(array $input): array
    {
        if (! is_string($input['attestation_signature'] ?? null)
            || trim($input['attestation_signature']) === '') {
            throw new RuntimeException('DR drill requires attestation_signature.');
        }
        $payload = $this->prepare($input);
        $signatureHash = $this->receipts->verify(
            $payload,
            $input['attestation_signature'],
            config('operations.disaster_recovery.receipt_public_key'),
        );

        $directory = $this->directory();
        File::ensureDirectoryExists($directory, 0700, true);
        $lock = fopen($directory.DIRECTORY_SEPARATOR.'.record.lock', 'c+');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not acquire the DR evidence lock.');
        }

        try {
            // Re-evaluate all signed backup and configuration bindings while the
            // append lock is held. A changed source cannot reuse the signature.
            $lockedPayload = $this->prepare($input);
            if (! hash_equals(CanonicalJson::encode($payload), CanonicalJson::encode($lockedPayload))) {
                throw new RuntimeException('DR attestation inputs changed before evidence persistence.');
            }
            $records = $this->verifiedRecords();
            $previous = $records === [] ? null : end($records)['record_sha256'];
            $record = [
                'format' => 'clinic-ecrf-dr-drill',
                'format_version' => self::FORMAT_VERSION,
                'drill_id' => (string) Str::uuid(),
                'recorded_at' => now()->utc()->toIso8601String(),
                'backup_id' => data_get($payload, 'drill.backup_id'),
                'recovery_point' => data_get($payload, 'drill.recovery_point'),
                'started_at' => data_get($payload, 'drill.started_at'),
                'completed_at' => data_get($payload, 'drill.completed_at'),
                'environment_id' => data_get($payload, 'drill.environment_id'),
                'restore_evidence_id' => data_get($payload, 'drill.restore_evidence_id'),
                'audit_evidence_id' => data_get($payload, 'drill.audit_evidence_id'),
                'operator_id' => data_get($payload, 'drill.operator_id'),
                'backup' => $payload['backup'],
                'objectives' => $payload['objectives'],
                'measured' => $payload['measured'],
                'result' => $payload['result'],
                'configuration' => $payload['configuration'],
                'attestation' => [
                    'attestation_id' => $payload['attestation_id'],
                    'attestor_id' => $payload['attestor_id'],
                    'attested_at' => $payload['attested_at'],
                    'provider_signature' => $input['attestation_signature'],
                    'provider_signature_sha256' => $signatureHash,
                ],
                'previous_record_sha256' => $previous,
            ];
            $record['record_sha256'] = $this->recordHash($record);
            $filename = now()->utc()->format('Ymd\THis.u\Z').'-'.$record['drill_id'].'.json';
            $path = $directory.DIRECTORY_SEPARATOR.$filename;
            $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
            $handle = fopen($path, 'x');
            if ($handle === false) {
                throw new RuntimeException('Could not persist DR drill evidence.');
            }
            try {
                if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                    throw new RuntimeException('Could not persist DR drill evidence.');
                }
            } catch (Throwable $exception) {
                @unlink($path);
                throw $exception;
            } finally {
                fclose($handle);
            }
            chmod($path, 0600);

            return $record;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{healthy: bool, message: string, meta: array<string, mixed>} */
    public function status(): array
    {
        $rpo = (int) config('operations.disaster_recovery.rpo_minutes', 0);
        $rto = (int) config('operations.disaster_recovery.rto_minutes', 0);
        $maxAge = (int) config('operations.disaster_recovery.drill_max_age_days', 0);
        $configurationValid = $rpo > 0
            && $rto > 0
            && $maxAge > 0
            && $this->validSigningKey(config('operations.disaster_recovery.receipt_public_key'))
            && collect($this->configurationBinding())->every(fn (mixed $value): bool => $this->evidenceValue($value));

        if (! $configurationValid) {
            return ['healthy' => false, 'message' => 'DR objectives, receipt key, PITR service, runbook and owner must be configured.', 'meta' => []];
        }

        try {
            $records = $this->verifiedRecords();
        } catch (RuntimeException $exception) {
            return ['healthy' => false, 'message' => 'DR evidence chain verification failed.', 'meta' => ['exception' => $exception::class]];
        }
        if ($records === []) {
            return ['healthy' => false, 'message' => 'No signed completed DR drill evidence is recorded.', 'meta' => ['record_count' => 0]];
        }

        $latest = end($records);
        $completedAt = $this->date((string) $latest['completed_at'], 'completed_at');
        $ageDays = $completedAt->diffInDays(now()->utc());
        $fresh = $completedAt->greaterThanOrEqualTo(now()->utc()->subDays($maxAge));
        $configurationCurrent = hash_equals(
            CanonicalJson::encode($this->configurationBinding()),
            CanonicalJson::encode((array) ($latest['configuration'] ?? [])),
        );
        $objectivesMet = ($latest['result']['objectives_met'] ?? false) === true
            && (int) ($latest['objectives']['rpo_minutes'] ?? -1) === $rpo
            && (int) ($latest['objectives']['rto_minutes'] ?? -1) === $rto
            && (int) ($latest['measured']['rpo_minutes'] ?? PHP_INT_MAX) <= $rpo
            && (int) ($latest['measured']['rto_minutes'] ?? PHP_INT_MAX) <= $rto;
        $healthy = $fresh && $objectivesMet && $configurationCurrent;

        return [
            'healthy' => $healthy,
            'message' => $healthy
                ? 'Latest independently signed DR drill is current, backup-bound and met configured RPO/RTO.'
                : 'Latest signed DR drill is stale, configuration-mismatched or missed configured RPO/RTO.',
            'meta' => [
                'drill_id' => $latest['drill_id'],
                'attestation_id' => data_get($latest, 'attestation.attestation_id'),
                'backup_id' => $latest['backup_id'],
                'completed_at' => $latest['completed_at'],
                'age_days' => $ageDays,
                'record_count' => count($records),
                'measured' => $latest['measured'],
                'objectives' => ['rpo_minutes' => $rpo, 'rto_minutes' => $rto],
                'objectives_met' => $objectivesMet,
                'configuration_current' => $configurationCurrent,
                'fresh' => $fresh,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function verifiedRecords(): array
    {
        $directory = $this->directory();
        if (! is_dir($directory)) {
            return [];
        }

        $paths = glob($directory.DIRECTORY_SEPARATOR.'*.json') ?: [];
        sort($paths, SORT_STRING);
        $records = [];
        $previous = null;
        foreach ($paths as $path) {
            try {
                $record = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('DR evidence is not valid JSON.', previous: $exception);
            }
            if (! is_array($record)
                || ($record['format'] ?? null) !== 'clinic-ecrf-dr-drill'
                || ($record['format_version'] ?? null) !== self::FORMAT_VERSION
                || ! is_string($record['record_sha256'] ?? null)
                || ! hash_equals((string) $record['record_sha256'], $this->recordHash($record))
                || ($record['previous_record_sha256'] ?? null) !== $previous) {
                throw new RuntimeException('DR evidence chain contains an invalid record.');
            }

            $payload = $this->attestationPayload($record);
            $signatureHash = $this->receipts->verify(
                $payload,
                (string) data_get($record, 'attestation.provider_signature'),
                config('operations.disaster_recovery.receipt_public_key'),
            );
            if (! hash_equals($signatureHash, (string) data_get($record, 'attestation.provider_signature_sha256'))) {
                throw new RuntimeException('DR attestation signature hash is inconsistent.');
            }

            $currentBackup = $this->verifiedBackupBinding((string) ($record['backup_id'] ?? ''));
            if (! hash_equals(CanonicalJson::encode($currentBackup), CanonicalJson::encode((array) ($record['backup'] ?? [])))) {
                throw new RuntimeException('DR evidence backup binding no longer matches verified source evidence.');
            }
            $this->verifyEmbeddedOffsiteReceipt((array) ($record['backup'] ?? []));

            $previous = $record['record_sha256'];
            $records[] = $record;
        }

        return $records;
    }

    /** @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function attestationPayload(array $record): array
    {
        return [
            'format' => self::ATTESTATION_FORMAT,
            'format_version' => 1,
            'attestation_id' => data_get($record, 'attestation.attestation_id'),
            'attestor_id' => data_get($record, 'attestation.attestor_id'),
            'attested_at' => data_get($record, 'attestation.attested_at'),
            'backup' => $record['backup'] ?? null,
            'drill' => [
                'backup_id' => $record['backup_id'] ?? null,
                'recovery_point' => $record['recovery_point'] ?? null,
                'started_at' => $record['started_at'] ?? null,
                'completed_at' => $record['completed_at'] ?? null,
                'environment_id' => $record['environment_id'] ?? null,
                'restore_evidence_id' => $record['restore_evidence_id'] ?? null,
                'audit_evidence_id' => $record['audit_evidence_id'] ?? null,
                'operator_id' => $record['operator_id'] ?? null,
            ],
            'objectives' => $record['objectives'] ?? null,
            'measured' => $record['measured'] ?? null,
            'result' => $record['result'] ?? null,
            'configuration' => $record['configuration'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function verifiedBackupBinding(string $backupId): array
    {
        if ($backupId === '' || basename($backupId) !== $backupId || str_contains($backupId, "\0")) {
            throw new RuntimeException('DR backup_id must be a directory name, not a path.');
        }
        $root = realpath(rtrim((string) config('operations.backup.root'), DIRECTORY_SEPARATOR));
        $directory = $root === false ? false : realpath($root.DIRECTORY_SEPARATOR.$backupId);
        if ($root === false || $directory === false
            || ! str_starts_with($directory.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('DR backup is outside ECRF_BACKUP_ROOT or does not exist.');
        }

        $manifest = $this->backups->verify($directory);
        $receipt = $this->backups->verifyOffsiteReceipt($directory);
        if (($manifest['backup_id'] ?? null) !== $backupId || ($receipt['backup_id'] ?? null) !== $backupId) {
            throw new RuntimeException('DR backup id does not match its signed manifest and receipt.');
        }

        return [
            'backup_id' => $backupId,
            'created_at' => $this->date((string) ($manifest['created_at'] ?? ''), 'backup.created_at')->toIso8601String(),
            'manifest_sha256' => hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'manifest.json'),
            'manifest_checksum_sha256' => hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'manifest.sha256'),
            'kms_wrap_receipt_id' => data_get($manifest, 'encryption.wrap_receipt_id'),
            'kms_wrap_receipt_signature_sha256' => data_get($manifest, 'encryption.wrap_receipt_signature_sha256'),
            'offsite_receipt_sha256' => hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'offsite-receipt.json'),
            'offsite_receipt_checksum_sha256' => hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'offsite-receipt.sha256'),
            'offsite_receipt' => $receipt,
        ];
    }

    /** @param array<string, mixed> $binding */
    private function verifyEmbeddedOffsiteReceipt(array $binding): void
    {
        $receipt = $binding['offsite_receipt'] ?? null;
        if (! is_array($receipt)) {
            throw new RuntimeException('DR backup binding is missing the embedded off-site receipt.');
        }
        $payload = [
            'backup_id' => $binding['backup_id'] ?? null,
            'provider_id' => $receipt['provider_id'] ?? null,
            'repository_id' => $receipt['repository_id'] ?? null,
            'object_lock_mode' => $receipt['object_lock_mode'] ?? null,
            'provider_receipt_id' => $receipt['provider_receipt_id'] ?? null,
            'object_version_id' => $receipt['object_version_id'] ?? null,
            'replication_evidence_id' => $receipt['replication_evidence_id'] ?? null,
            'remote_manifest_sha256' => $receipt['remote_manifest_sha256'] ?? null,
            'retain_until' => $receipt['retain_until'] ?? null,
        ];
        $signatureHash = $this->receipts->verify(
            $payload,
            (string) ($receipt['provider_signature'] ?? ''),
            config('operations.backup.offsite.receipt_public_key'),
        );
        if (! hash_equals($signatureHash, (string) ($receipt['provider_signature_sha256'] ?? ''))) {
            throw new RuntimeException('Embedded off-site receipt signature hash is inconsistent.');
        }
    }

    /** @return array{pitr_service_id: mixed, runbook_id: mixed, owner_id: mixed} */
    private function configurationBinding(): array
    {
        return [
            'pitr_service_id' => config('operations.disaster_recovery.pitr_service_id'),
            'runbook_id' => config('operations.disaster_recovery.runbook_id'),
            'owner_id' => config('operations.disaster_recovery.owner_id'),
        ];
    }

    /** @param array<string, mixed> $record */
    private function recordHash(array $record): string
    {
        unset($record['record_sha256']);

        return hash('sha256', CanonicalJson::encode($record));
    }

    private function directory(): string
    {
        $directory = rtrim((string) config('operations.disaster_recovery.evidence_path'), DIRECTORY_SEPARATOR);
        if ($directory === '' || ! str_starts_with($directory, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('ECRF_DR_EVIDENCE_PATH must be an absolute path.');
        }

        return $directory;
    }

    private function date(string $value, string $field): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new RuntimeException("DR {$field} must be an explicit ISO-8601 timestamp.");
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable $exception) {
            throw new RuntimeException("DR {$field} must be a valid ISO-8601 timestamp.", previous: $exception);
        }
    }

    private function validSigningKey(mixed $value): bool
    {
        $decoded = is_string($value) ? base64_decode($value, true) : false;

        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
    }

    private function evidenceValue(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $normalized = strtolower(trim($value));

        return $normalized !== ''
            && ! in_array($normalized, ['null', 'none', 'unknown', 'pending', 'todo', 'tbd'], true)
            && ! str_contains($normalized, 'change-me')
            && ! str_contains($normalized, 'changeme')
            && ! str_contains($normalized, 'example');
    }
}
