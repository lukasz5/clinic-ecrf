<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use FilesystemIterator;
use JsonException;
use RuntimeException;
use Throwable;

class BackupManifestService
{
    private const FORMAT_VERSION = 1;

    private ProviderReceiptVerifier $receiptVerifier;

    public function __construct(?ProviderReceiptVerifier $receiptVerifier = null)
    {
        $this->receiptVerifier = $receiptVerifier ?? new ProviderReceiptVerifier;
    }

    /** @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function create(string $directory, array $context): array
    {
        $artifactFiles = $context['artifact_files'] ?? ['database.dump', 'storage.tar.gz'];
        unset($context['artifact_files']);
        if (! is_array($artifactFiles)
            || $artifactFiles === []
            || collect($artifactFiles)->contains(fn ($filename) => ! is_string($filename) || ! $this->allowedArtifact($filename))) {
            throw new RuntimeException('Backup artifact set is invalid.');
        }
        $files = [];
        foreach ($artifactFiles as $filename) {
            $path = $directory.DIRECTORY_SEPARATOR.$filename;
            if (! is_file($path)) {
                throw new RuntimeException("Backup artifact {$filename} is missing.");
            }
            $files[$filename] = [
                'sha256' => hash_file('sha256', $path),
                'bytes' => filesize($path),
            ];
        }

        $manifest = [
            'format' => 'clinic-ecrf-operational-backup',
            'format_version' => self::FORMAT_VERSION,
            ...$context,
            'files' => $files,
        ];
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $manifestPath = $directory.DIRECTORY_SEPARATOR.'manifest.json';
        if (file_put_contents($manifestPath, $json, LOCK_EX) === false) {
            throw new RuntimeException('Could not write backup manifest.');
        }
        chmod($manifestPath, 0600);
        $manifestHash = hash_file('sha256', $manifestPath);
        file_put_contents(
            $directory.DIRECTORY_SEPARATOR.'manifest.sha256',
            $manifestHash."  manifest.json\n",
            LOCK_EX,
        );
        chmod($directory.DIRECTORY_SEPARATOR.'manifest.sha256', 0600);

        return $manifest;
    }

    /** @return array<string, mixed> */
    public function verify(string $directory): array
    {
        $manifestPath = $directory.DIRECTORY_SEPARATOR.'manifest.json';
        $checksumPath = $directory.DIRECTORY_SEPARATOR.'manifest.sha256';
        if (! is_file($manifestPath) || ! is_file($checksumPath)) {
            throw new RuntimeException('Manifest or its checksum is missing.');
        }

        $expectedManifestHash = strtok(trim((string) file_get_contents($checksumPath)), " \t");
        if (! is_string($expectedManifestHash) || ! hash_equals($expectedManifestHash, hash_file('sha256', $manifestPath))) {
            throw new RuntimeException('Manifest checksum mismatch.');
        }

        try {
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Manifest is not valid JSON.', previous: $exception);
        }
        if (! is_array($manifest)
            || ($manifest['format'] ?? null) !== 'clinic-ecrf-operational-backup'
            || ($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported backup manifest format.');
        }

        foreach ($manifest['files'] ?? [] as $filename => $metadata) {
            if (! $this->allowedArtifact((string) $filename)) {
                throw new RuntimeException('Manifest contains an unexpected artifact.');
            }
            $path = $directory.DIRECTORY_SEPARATOR.$filename;
            if (! is_file($path)
                || ! hash_equals((string) ($metadata['sha256'] ?? ''), hash_file('sha256', $path))
                || (int) ($metadata['bytes'] ?? -1) !== filesize($path)) {
                throw new RuntimeException("Backup artifact {$filename} failed integrity verification.");
            }
        }
        if (count($manifest['files'] ?? []) !== 2) {
            throw new RuntimeException('Backup manifest is incomplete.');
        }
        $encryption = $manifest['encryption'] ?? null;
        if (is_array($encryption)) {
            if (! is_string($manifest['backup_id'] ?? null) || trim($manifest['backup_id']) === '') {
                throw new RuntimeException('Encrypted backup manifest is missing backup_id.');
            }
            $this->requiredTimestamp($manifest['created_at'] ?? null, 'created_at');
            $offsite = $manifest['offsite'] ?? null;
            if (! is_array($offsite)
                || ($offsite['transfer_status'] ?? null) !== 'pending_external_receipt'
                || ($offsite['object_lock_mode'] ?? null) !== 'COMPLIANCE'
                || ! $this->evidenceValue($offsite['provider_id'] ?? null)
                || ! $this->evidenceValue($offsite['repository_id'] ?? null)) {
                throw new RuntimeException('Encrypted production backup requires a qualified COMPLIANCE off-site contract.');
            }
            $this->requiredTimestamp($offsite['minimum_retain_until'] ?? null, 'offsite.minimum_retain_until');
            if (($encryption['format'] ?? null) !== 'clinic-envelope-secretstream.v1'
                || array_keys($manifest['files']) !== array_keys($encryption['files'] ?? [])) {
                throw new RuntimeException('Backup encryption manifest is inconsistent.');
            }
            foreach ($encryption['files'] as $filename => $metadata) {
                if (! hash_equals(
                    (string) ($manifest['files'][$filename]['sha256'] ?? ''),
                    (string) ($metadata['ciphertext_sha256'] ?? ''),
                )) {
                    throw new RuntimeException('Encrypted artifact checksum is not bound to the manifest.');
                }
            }
            if (($encryption['key_wrap_driver'] ?? null) === 'process') {
                $wrapPayload = [
                    'key_id' => $encryption['key_id'] ?? null,
                    'wrapped_data_key' => $encryption['wrapped_data_key'] ?? null,
                    'wrap_receipt_id' => $encryption['wrap_receipt_id'] ?? null,
                ];
                $signatureHash = $this->receiptVerifier->verify(
                    $wrapPayload,
                    (string) ($encryption['wrap_receipt_signature'] ?? ''),
                    config('operations.backup.envelope.receipt_public_key'),
                );
                if (! hash_equals($signatureHash, (string) ($encryption['wrap_receipt_signature_sha256'] ?? ''))) {
                    throw new RuntimeException('KMS wrap receipt signature hash is inconsistent.');
                }
            }
        }

        return $manifest;
    }

    public function appKeyFingerprint(string $appKey): string
    {
        return hash('sha256', $appKey);
    }

    /** @return array{healthy: bool, message: string, meta: array<string, mixed>} */
    public function latestVerifiedOffsiteBackup(string $root, int $maximumAgeHours): array
    {
        if ($maximumAgeHours < 1 || ! is_dir($root)) {
            return ['healthy' => false, 'message' => 'Verified backup root or age threshold is invalid.', 'meta' => []];
        }
        $latest = null;
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (! $entry->isDir() || str_starts_with($entry->getFilename(), '.partial-')) {
                continue;
            }
            try {
                $manifest = $this->verify($entry->getPathname());
                $this->verifyOffsiteReceipt($entry->getPathname());
                if (data_get($manifest, 'encryption.format') !== 'clinic-envelope-secretstream.v1'
                    || data_get($manifest, 'encryption.key_wrap_driver') !== 'process') {
                    continue;
                }
                $createdAt = $this->requiredTimestamp($manifest['created_at'] ?? null, 'created_at');
                if ($createdAt->isAfter(now()->utc()->addMinutes(5))) {
                    continue;
                }
                if ($latest === null || $createdAt->isAfter($latest['created_at'])) {
                    $latest = ['created_at' => $createdAt, 'backup_id' => $manifest['backup_id'] ?? null];
                }
            } catch (Throwable) {
                // A corrupt or unsigned candidate never qualifies. Continue to
                // older independently verifiable backups.
            }
        }
        if ($latest === null) {
            return ['healthy' => false, 'message' => 'No envelope-encrypted backup with a signed off-site receipt was found.', 'meta' => []];
        }
        $ageMinutes = $latest['created_at']->diffInMinutes(now()->utc());
        $healthy = $ageMinutes <= $maximumAgeHours * 60;

        return [
            'healthy' => $healthy,
            'message' => $healthy
                ? 'A recent envelope-encrypted backup has a valid signed off-site receipt.'
                : 'The latest independently verified off-site backup is stale.',
            'meta' => ['backup_id' => $latest['backup_id'], 'age_minutes' => $ageMinutes],
        ];
    }

    /** @param array<string, string> $receipt
     * @return array<string, mixed>
     */
    public function recordOffsiteReceipt(string $directory, array $receipt): array
    {
        $manifest = $this->verify($directory);
        $offsite = $manifest['offsite'] ?? null;
        if (! is_array($offsite) || ($offsite['transfer_status'] ?? null) !== 'pending_external_receipt') {
            throw new RuntimeException('Backup manifest does not declare a pending off-site transfer.');
        }
        foreach (['provider_receipt_id', 'object_version_id', 'replication_evidence_id', 'remote_manifest_sha256', 'retain_until', 'provider_signature'] as $field) {
            if (! $this->evidenceValue($receipt[$field] ?? null)) {
                throw new RuntimeException("Off-site receipt requires {$field}.");
            }
        }

        $manifestHash = hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'manifest.json');
        if (! hash_equals($manifestHash, strtolower($receipt['remote_manifest_sha256']))) {
            throw new RuntimeException('Remote manifest checksum does not match the local backup manifest.');
        }
        $retainUntil = $this->requiredTimestamp($receipt['retain_until'], 'receipt.retain_until');
        $minimum = $this->requiredTimestamp($offsite['minimum_retain_until'] ?? null, 'offsite.minimum_retain_until');
        if ($retainUntil->isBefore($minimum)) {
            throw new RuntimeException('Provider object-lock retention is shorter than the backup manifest requirement.');
        }

        $signedPayload = $this->offsiteSignedPayload($manifest, $receipt);
        $signatureHash = $this->receiptVerifier->verify(
            $signedPayload,
            $receipt['provider_signature'],
            config('operations.backup.offsite.receipt_public_key'),
        );

        $document = [
            'format' => 'clinic-ecrf-offsite-backup-receipt',
            'format_version' => 1,
            'recorded_at' => now()->utc()->toIso8601String(),
            'backup_id' => $manifest['backup_id'] ?? null,
            'provider_id' => $offsite['provider_id'] ?? null,
            'repository_id' => $offsite['repository_id'] ?? null,
            'object_lock_mode' => $offsite['object_lock_mode'] ?? null,
            ...$receipt,
            'provider_signature_sha256' => $signatureHash,
        ];
        $path = $directory.DIRECTORY_SEPARATOR.'offsite-receipt.json';
        if (is_file($path)) {
            throw new RuntimeException('An off-site receipt is already recorded for this backup.');
        }
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('Could not persist off-site receipt.');
        }
        try {
            if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                throw new RuntimeException('Could not persist off-site receipt.');
            }
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        } finally {
            fclose($handle);
        }
        chmod($path, 0600);
        $checksumPath = $directory.DIRECTORY_SEPARATOR.'offsite-receipt.sha256';
        if (file_put_contents($checksumPath, hash_file('sha256', $path)."  offsite-receipt.json\n", LOCK_EX) === false) {
            @unlink($path);
            throw new RuntimeException('Could not persist off-site receipt checksum.');
        }
        chmod($checksumPath, 0600);

        return $document;
    }

    /** @return array<string, mixed> */
    public function verifyOffsiteReceipt(string $directory): array
    {
        $path = $directory.DIRECTORY_SEPARATOR.'offsite-receipt.json';
        $checksum = $directory.DIRECTORY_SEPARATOR.'offsite-receipt.sha256';
        if (! is_file($path) || ! is_file($checksum)) {
            throw new RuntimeException('Off-site receipt or checksum is missing.');
        }
        $expected = strtok(trim((string) file_get_contents($checksum)), " \t");
        if (! is_string($expected) || ! hash_equals($expected, hash_file('sha256', $path))) {
            throw new RuntimeException('Off-site receipt checksum mismatch.');
        }
        try {
            $receipt = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Off-site receipt is not valid JSON.', previous: $exception);
        }
        if (! is_array($receipt)
            || ($receipt['format'] ?? null) !== 'clinic-ecrf-offsite-backup-receipt'
            || ($receipt['format_version'] ?? null) !== 1) {
            throw new RuntimeException('Unsupported off-site receipt format.');
        }
        $manifest = $this->verify($directory);
        $manifestHash = hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'manifest.json');
        if (($receipt['backup_id'] ?? null) !== ($manifest['backup_id'] ?? null)
            || ! hash_equals($manifestHash, (string) ($receipt['remote_manifest_sha256'] ?? ''))) {
            throw new RuntimeException('Off-site receipt is not bound to the current backup manifest.');
        }
        $offsite = $manifest['offsite'] ?? [];
        if (($receipt['provider_id'] ?? null) !== ($offsite['provider_id'] ?? null)
            || ($receipt['repository_id'] ?? null) !== ($offsite['repository_id'] ?? null)
            || ($receipt['object_lock_mode'] ?? null) !== 'COMPLIANCE') {
            throw new RuntimeException('Off-site receipt provider or Object Lock contract does not match the manifest.');
        }
        try {
            $retainUntil = $this->requiredTimestamp($receipt['retain_until'] ?? null, 'receipt.retain_until');
            $minimum = $this->requiredTimestamp($offsite['minimum_retain_until'] ?? null, 'offsite.minimum_retain_until');
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Off-site receipt retention evidence is invalid.', previous: $exception);
        }
        if ($retainUntil->isBefore($minimum)) {
            throw new RuntimeException('Off-site receipt retention no longer satisfies the backup manifest.');
        }
        $signatureHash = $this->receiptVerifier->verify(
            $this->offsiteSignedPayload($manifest, $receipt),
            (string) ($receipt['provider_signature'] ?? ''),
            config('operations.backup.offsite.receipt_public_key'),
        );
        if (! hash_equals($signatureHash, (string) ($receipt['provider_signature_sha256'] ?? ''))) {
            throw new RuntimeException('Off-site receipt signature hash is inconsistent.');
        }

        return $receipt;
    }

    /** @param array<string, mixed> $manifest
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>
     */
    private function offsiteSignedPayload(array $manifest, array $receipt): array
    {
        return [
            'backup_id' => $manifest['backup_id'] ?? null,
            'provider_id' => data_get($manifest, 'offsite.provider_id'),
            'repository_id' => data_get($manifest, 'offsite.repository_id'),
            'object_lock_mode' => data_get($manifest, 'offsite.object_lock_mode'),
            'provider_receipt_id' => $receipt['provider_receipt_id'] ?? null,
            'object_version_id' => $receipt['object_version_id'] ?? null,
            'replication_evidence_id' => $receipt['replication_evidence_id'] ?? null,
            'remote_manifest_sha256' => $receipt['remote_manifest_sha256'] ?? null,
            'retain_until' => $receipt['retain_until'] ?? null,
        ];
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
            && ! str_contains($normalized, 'example');
    }

    private function allowedArtifact(string $filename): bool
    {
        return in_array($filename, [
            'database.dump', 'storage.tar.gz',
            'database.dump.enc', 'storage.tar.gz.enc',
        ], true);
    }

    private function requiredTimestamp(mixed $value, string $field): CarbonImmutable
    {
        if (! is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new RuntimeException("Backup manifest {$field} must be an explicit ISO-8601 timestamp.");
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable $exception) {
            throw new RuntimeException("Backup manifest {$field} is invalid.", previous: $exception);
        }
    }
}
