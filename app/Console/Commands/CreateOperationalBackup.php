<?php

namespace App\Console\Commands;

use App\Services\Operations\BackupEnvelopeEncryption;
use App\Services\Operations\BackupManifestService;
use App\Services\Operations\BackupScratchSpace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class CreateOperationalBackup extends Command
{
    protected $signature = 'clinic:backup {--dry-run}';

    protected $description = 'Create an envelope-encrypted PostgreSQL and private-storage backup with KMS evidence and checksums.';

    public function handle(
        BackupManifestService $manifests,
        BackupEnvelopeEncryption $encryption,
        BackupScratchSpace $scratchSpace,
    ): int {
        $scratch = null;
        try {
            $this->assertConfiguration($scratchSpace);
            $tools = $this->tools(['pg_dump', 'tar']);
            $root = rtrim((string) config('operations.backup.root'), DIRECTORY_SEPARATOR);
            if ($this->option('dry-run')) {
                $this->info('Backup dry-run passed. No files were written.');
                $this->line('destination='.$root);
                $this->line('database_driver=pgsql');
                $this->line('artifacts=database.dump.enc,storage.tar.gz.enc,manifest.json,manifest.sha256');

                return self::SUCCESS;
            }

            File::ensureDirectoryExists($root, 0700, true);
            $release = Str::slug((string) config('operations.release')) ?: 'unreleased';
            $backupId = now()->utc()->format('Ymd\THis\Z').'-'.$release;
            $partial = $root.DIRECTORY_SEPARATOR.'.partial-'.Str::uuid();
            $final = $root.DIRECTORY_SEPARATOR.$backupId;
            if (file_exists($final)) {
                throw new RuntimeException('Backup destination already exists.');
            }

            File::ensureDirectoryExists($partial, 0700, true);
            $scratch = $scratchSpace->allocate('create');
            try {
                $this->runProcess([
                    $tools['pg_dump'],
                    '--host='.config('database.connections.pgsql.host'),
                    '--port='.config('database.connections.pgsql.port'),
                    '--username='.config('database.connections.pgsql.username'),
                    '--dbname='.config('database.connections.pgsql.database'),
                    '--format=custom', '--no-owner', '--no-acl',
                    '--file='.$scratch.DIRECTORY_SEPARATOR.'database.dump',
                ], $this->postgresEnvironment());
                $this->runProcess([
                    $tools['tar'], '-C', storage_path(), '-czf',
                    $scratch.DIRECTORY_SEPARATOR.'storage.tar.gz', 'app',
                ]);
                foreach (['database.dump', 'storage.tar.gz'] as $filename) {
                    chmod($scratch.DIRECTORY_SEPARATOR.$filename, 0600);
                }
                $encryptionEvidence = $encryption->encrypt(
                    $scratch,
                    ['database.dump', 'storage.tar.gz'],
                    $partial,
                );

                $manifests->create($partial, [
                    'backup_id' => $backupId,
                    'created_at' => now()->utc()->toIso8601String(),
                    'release' => (string) config('operations.release'),
                    'database_driver' => 'pgsql',
                    'database_name' => (string) config('database.connections.pgsql.database'),
                    'app_key_fingerprint_sha256' => $manifests->appKeyFingerprint((string) config('app.key')),
                    'app_key_escrow_id' => (string) config('operations.backup.app_key_escrow_id'),
                    'encryption_provider' => (string) config('operations.backup.encryption_provider'),
                    'encryption' => $encryptionEvidence,
                    'artifact_files' => array_keys($encryptionEvidence['files']),
                    'offsite' => [
                        'transfer_status' => 'pending_external_receipt',
                        'provider_id' => (string) config('operations.backup.offsite.provider_id'),
                        'contract_id' => (string) config('operations.backup.offsite.contract_id'),
                        'repository_id' => (string) config('operations.backup.offsite.repository_id'),
                        'region' => (string) config('operations.backup.offsite.region'),
                        'replication_target_id' => (string) config('operations.backup.offsite.replication_target_id'),
                        'provider_evidence_at' => (string) config('operations.backup.offsite.evidence_at'),
                        'object_lock_mode' => strtoupper((string) config('operations.backup.offsite.object_lock_mode')),
                        'retention_days' => (int) config('operations.backup.offsite.retention_days'),
                        'minimum_retain_until' => now()->utc()->addDays((int) config('operations.backup.offsite.retention_days'))->toIso8601String(),
                    ],
                ]);
                if (! rename($partial, $final)) {
                    throw new RuntimeException('Could not atomically finalize backup directory.');
                }
            } catch (Throwable $exception) {
                File::deleteDirectory($partial);
                throw $exception;
            } finally {
                $scratchSpace->cleanup($scratch);
                $scratch = null;
            }

            $this->info('Backup created and checksummed.');
            $this->line('backup_id='.$backupId);
            $this->line('path='.$final);
            $this->warn('This artifact contains clinical data. Upload it to the declared immutable off-site destination, then record the provider receipt.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $scratchSpace->cleanup($scratch);
        }
    }

    private function assertConfiguration(BackupScratchSpace $scratchSpace): void
    {
        if (config('database.default') !== 'pgsql') {
            throw new RuntimeException('Operational backup requires DB_CONNECTION=pgsql.');
        }
        if ((string) config('app.key') === '') {
            throw new RuntimeException('APP_KEY is missing.');
        }
        if (! $this->evidenceValue(config('operations.backup.app_key_escrow_id'))) {
            throw new RuntimeException('ECRF_BACKUP_APP_KEY_ESCROW_ID is required before backup.');
        }
        if (! $this->evidenceValue(config('operations.backup.encryption_provider'))) {
            throw new RuntimeException('ECRF_BACKUP_ENCRYPTION_PROVIDER is required before backup.');
        }
        if ((string) config('operations.backup.envelope.driver') !== 'process') {
            throw new RuntimeException('Production backup requires ECRF_BACKUP_ENVELOPE_DRIVER=process.');
        }
        if (! $this->evidenceValue(config('operations.backup.envelope.key_id'))
            || ! hash_equals(
                (string) config('operations.backup.envelope.key_id'),
                (string) config('operations.infrastructure.providers.kms.attributes.key_version_id'),
            )) {
            throw new RuntimeException('Backup envelope key id must equal the qualified KMS key version id.');
        }
        foreach (['wrap_command', 'unwrap_command'] as $command) {
            $argv = config("operations.backup.envelope.{$command}");
            if (! is_array($argv) || $argv === [] || collect($argv)->contains(fn ($part) => ! is_string($part) || trim($part) === '')) {
                throw new RuntimeException("Backup KMS {$command} must be a non-empty JSON command array.");
            }
            $exists = str_contains($argv[0], DIRECTORY_SEPARATOR)
                ? is_file($argv[0]) && is_executable($argv[0])
                : (new ExecutableFinder)->find($argv[0]) !== null;
            if (! $exists) {
                throw new RuntimeException("Backup KMS {$command} executable was not found.");
            }
        }
        $kmsReceiptKey = base64_decode((string) config('operations.backup.envelope.receipt_public_key'), true);
        if ($kmsReceiptKey === false || strlen($kmsReceiptKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Backup KMS receipt public key is required.');
        }
        $offsiteReceiptKey = base64_decode((string) config('operations.backup.offsite.receipt_public_key'), true);
        if ($offsiteReceiptKey === false || strlen($offsiteReceiptKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Off-site backup receipt public key is required.');
        }
        foreach (['provider_id', 'contract_id', 'repository_id', 'region', 'replication_target_id'] as $field) {
            if (! $this->evidenceValue(config("operations.backup.offsite.{$field}"))) {
                throw new RuntimeException("Off-site backup {$field} is required before backup.");
            }
        }
        try {
            $providerEvidenceAt = CarbonImmutable::parse((string) config('operations.backup.offsite.evidence_at'))->utc();
        } catch (Throwable $exception) {
            throw new RuntimeException('Off-site backup evidence timestamp is required and must be ISO-8601.', previous: $exception);
        }
        $maximumEvidenceAge = (int) config('operations.infrastructure.evidence_max_age_days', 0);
        if ($maximumEvidenceAge <= 0
            || $providerEvidenceAt->isAfter(now()->utc()->addMinutes(5))
            || $providerEvidenceAt->isBefore(now()->utc()->subDays($maximumEvidenceAge))) {
            throw new RuntimeException('Off-site backup evidence timestamp is future or stale.');
        }
        if (strtoupper((string) config('operations.backup.offsite.object_lock_mode')) !== 'COMPLIANCE') {
            throw new RuntimeException('Off-site backup object lock must use COMPLIANCE mode.');
        }
        if ((int) config('operations.backup.offsite.retention_days') <= 0) {
            throw new RuntimeException('Off-site backup retention must be greater than zero days.');
        }
        $scratchSpace->assertReady();

        $root = (string) config('operations.backup.root');
        if (! str_starts_with($root, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('ECRF_BACKUP_ROOT must be an absolute path.');
        }
        $writablePath = is_dir($root) ? $root : dirname($root);
        if (! is_dir($writablePath) || ! is_writable($writablePath)) {
            throw new RuntimeException('Backup root or its parent is not writable.');
        }
    }

    /** @param list<string> $names
     * @return array<string, string>
     */
    private function tools(array $names): array
    {
        $finder = new ExecutableFinder;
        $result = [];
        foreach ($names as $name) {
            $path = $finder->find($name);
            if ($path === null) {
                throw new RuntimeException("Required executable {$name} was not found.");
            }
            $result[$name] = $path;
        }

        return $result;
    }

    /** @param list<string> $command
     * @param  array<string, string>  $environment
     */
    private function runProcess(array $command, array $environment = []): void
    {
        $process = new Process(
            $command,
            base_path(),
            $environment,
            null,
            (float) config('operations.backup.process_timeout_seconds', 3600),
        );
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Backup subprocess failed: '.trim($process->getErrorOutput()));
        }
    }

    /** @return array<string, string> */
    private function postgresEnvironment(): array
    {
        return array_filter([
            'PGPASSWORD' => (string) config('database.connections.pgsql.password'),
            'PGSSLMODE' => (string) config('database.connections.pgsql.sslmode'),
            'PGSSLROOTCERT' => (string) env('DB_SSLROOTCERT', ''),
        ], fn (string $value): bool => $value !== '');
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
}
