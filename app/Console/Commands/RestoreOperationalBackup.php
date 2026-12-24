<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Operations\BackupEnvelopeEncryption;
use App\Services\Operations\BackupManifestService;
use App\Services\Operations\BackupScratchSpace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class RestoreOperationalBackup extends Command
{
    protected $signature = 'clinic:restore {backupId} {--dry-run} {--confirm=}';

    protected $description = 'Verify and restore a backup into an empty non-production recovery environment.';

    public function handle(
        BackupManifestService $manifests,
        BackupEnvelopeEncryption $encryption,
        BackupScratchSpace $scratchSpace,
        AuditChainVerifier $auditVerifier,
    ): int {
        $scratch = null;
        try {
            if (app()->environment('production')) {
                throw new RuntimeException('Restore is refused while APP_ENV=production. Use an isolated recovery environment.');
            }
            if (config('database.default') !== 'pgsql') {
                throw new RuntimeException('Operational restore requires a PostgreSQL recovery database.');
            }

            $backupId = (string) $this->argument('backupId');
            if ($backupId === '' || basename($backupId) !== $backupId) {
                throw new RuntimeException('backupId must be a directory name, not a path.');
            }
            $root = rtrim((string) config('operations.backup.root'), DIRECTORY_SEPARATOR);
            $directory = $root.DIRECTORY_SEPARATOR.$backupId;
            $realRoot = realpath($root);
            $realDirectory = realpath($directory);
            if ($realRoot === false || $realDirectory === false || ! str_starts_with($realDirectory.DIRECTORY_SEPARATOR, $realRoot.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Backup directory is outside the configured root or does not exist.');
            }

            $manifest = $manifests->verify($realDirectory);
            $offsiteReceipt = $manifests->verifyOffsiteReceipt($realDirectory);
            if (($manifest['backup_id'] ?? null) !== $backupId) {
                throw new RuntimeException('Backup id does not match its manifest.');
            }
            if (($offsiteReceipt['backup_id'] ?? null) !== $backupId) {
                throw new RuntimeException('Off-site receipt does not match the selected backup.');
            }
            if (! hash_equals(
                (string) ($manifest['app_key_fingerprint_sha256'] ?? ''),
                $manifests->appKeyFingerprint((string) config('app.key')),
            )) {
                throw new RuntimeException('APP_KEY fingerprint does not match the backup. Retrieve the escrowed key before restore.');
            }
            if (($manifest['app_key_escrow_id'] ?? null) !== config('operations.backup.app_key_escrow_id')) {
                throw new RuntimeException('Configured APP_KEY escrow id does not match the backup manifest.');
            }

            $tools = $this->tools(['pg_restore', 'tar']);
            $this->assertRecoveryTargetsAreEmpty();
            $scratch = $scratchSpace->allocate('restore');
            $decryptedDirectory = $scratch.DIRECTORY_SEPARATOR.'decrypted';
            $stagingDirectory = $scratch.DIRECTORY_SEPARATOR.'storage-staging';
            mkdir($stagingDirectory, 0700, true);
            $artifacts = $encryption->decrypt($realDirectory, $manifest, $decryptedDirectory);
            $this->validateTarEntries($tools['tar'], $artifacts['storage.tar.gz']);
            $this->extractAndVerifyStorageArchive($tools['tar'], $artifacts['storage.tar.gz'], $stagingDirectory);
            $confirmation = 'RESTORE:'.$backupId;
            if ($this->option('dry-run')) {
                $this->info('Restore dry-run passed. Checksums, off-site receipt, APP_KEY escrow and empty-target guards are valid.');
                $this->line('confirmation_token='.$confirmation);

                return self::SUCCESS;
            }
            if (! hash_equals($confirmation, (string) $this->option('confirm'))) {
                throw new RuntimeException("Restore requires --confirm={$confirmation}.");
            }

            $this->runProcess([
                $tools['pg_restore'],
                '--host='.config('database.connections.pgsql.host'),
                '--port='.config('database.connections.pgsql.port'),
                '--username='.config('database.connections.pgsql.username'),
                '--dbname='.config('database.connections.pgsql.database'),
                '--no-owner', '--no-acl', '--exit-on-error',
                $artifacts['database.dump'],
            ], $this->postgresEnvironment());
            if (! File::copyDirectory($stagingDirectory.DIRECTORY_SEPARATOR.'app', storage_path('app'))) {
                throw new RuntimeException('Verified private storage staging could not be copied to the recovery target.');
            }

            DB::purge();
            DB::reconnect();
            foreach (Tenant::query()->cursor() as $tenant) {
                $result = $auditVerifier->verify($tenant);
                if (! $result['valid']) {
                    throw new RuntimeException("Restored audit chain failed for tenant {$tenant->uuid}.");
                }
            }

            $this->info('Restore completed in the isolated recovery environment and audit chains are valid.');
            $this->warn('Do not promote this recovery environment before application smoke tests and an operator-approved cutover.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $scratchSpace->cleanup($scratch);
        }
    }

    private function assertRecoveryTargetsAreEmpty(): void
    {
        $tables = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) AS aggregate
            FROM information_schema.tables
            WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
            SQL);
        if ((int) $tables->aggregate !== 0) {
            throw new RuntimeException('Recovery database is not empty. Restore refuses in-place overwrite.');
        }

        $finder = (new Finder)->files()->in(storage_path('app'))->ignoreDotFiles(false);
        foreach ($finder as $file) {
            if ($file->getFilename() !== '.gitignore') {
                throw new RuntimeException('Recovery private storage is not empty.');
            }
        }
    }

    private function validateTarEntries(string $tar, string $archive): void
    {
        $names = new Process([$tar, '-tzf', $archive]);
        $names->run();
        if (! $names->isSuccessful()) {
            throw new RuntimeException('Storage archive cannot be listed.');
        }
        foreach (preg_split('/\R/', trim($names->getOutput())) ?: [] as $entry) {
            $segments = explode('/', rtrim($entry, '/'));
            if ($entry === ''
                || str_starts_with($entry, '/')
                || in_array('..', $segments, true)
                || ($entry !== 'app' && ! str_starts_with($entry, 'app/'))) {
                throw new RuntimeException('Storage archive contains an unsafe path.');
            }
        }

        $types = new Process([$tar, '-tvzf', $archive]);
        $types->run();
        if (! $types->isSuccessful()) {
            throw new RuntimeException('Storage archive type listing failed.');
        }
        foreach (preg_split('/\R/', trim($types->getOutput())) ?: [] as $entry) {
            if ($entry === '' || ! in_array($entry[0], ['-', 'd'], true)) {
                throw new RuntimeException('Storage archive contains a link, device or other forbidden entry type.');
            }
        }
    }

    private function extractAndVerifyStorageArchive(string $tar, string $archive, string $staging): void
    {
        $this->runProcess([$tar, '-xzf', $archive, '-C', $staging]);
        $root = realpath($staging.DIRECTORY_SEPARATOR.'app');
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException('Storage archive does not contain the required app directory.');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || (! $entry->isDir() && ! $entry->isFile())) {
                throw new RuntimeException('Extracted storage staging contains a forbidden filesystem object.');
            }
            $real = $entry->getRealPath();
            if ($real === false || ! str_starts_with($real.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Extracted storage staging escaped its verification root.');
            }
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
        $process = new Process($command, base_path(), $environment, null, (float) config('operations.backup.process_timeout_seconds', 3600));
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Restore subprocess failed: '.trim($process->getErrorOutput()));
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
}
