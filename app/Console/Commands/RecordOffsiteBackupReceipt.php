<?php

namespace App\Console\Commands;

use App\Services\Operations\BackupManifestService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class RecordOffsiteBackupReceipt extends Command
{
    protected $signature = 'clinic:backup-offsite-receipt
        {backupId}
        {--provider-receipt-id=}
        {--object-version-id=}
        {--replication-evidence-id=}
        {--remote-manifest-sha256=}
        {--retain-until= : Provider-enforced object-lock timestamp in ISO-8601}
        {--provider-signature= : Base64 Ed25519 signature over the provider receipt contract}
        {--confirm= : Must equal RECORD-OFFSITE-RECEIPT}';

    protected $description = 'Record a checksum-bound provider receipt after immutable off-site backup replication.';

    public function handle(BackupManifestService $manifests): int
    {
        try {
            if (! hash_equals('RECORD-OFFSITE-RECEIPT', (string) $this->option('confirm'))) {
                throw new RuntimeException('Recording requires --confirm=RECORD-OFFSITE-RECEIPT.');
            }
            $backupId = (string) $this->argument('backupId');
            if ($backupId === '' || basename($backupId) !== $backupId) {
                throw new RuntimeException('backupId must be a directory name, not a path.');
            }
            $root = realpath(rtrim((string) config('operations.backup.root'), DIRECTORY_SEPARATOR));
            $directory = realpath((string) $root.DIRECTORY_SEPARATOR.$backupId);
            if ($root === false || $directory === false || ! str_starts_with($directory.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Backup directory is outside the configured root or does not exist.');
            }

            $receipt = $manifests->recordOffsiteReceipt($directory, [
                'provider_receipt_id' => (string) $this->option('provider-receipt-id'),
                'object_version_id' => (string) $this->option('object-version-id'),
                'replication_evidence_id' => (string) $this->option('replication-evidence-id'),
                'remote_manifest_sha256' => strtolower((string) $this->option('remote-manifest-sha256')),
                'retain_until' => (string) $this->option('retain-until'),
                'provider_signature' => (string) $this->option('provider-signature'),
            ]);

            $this->info('Off-site immutable backup receipt recorded and checksummed.');
            $this->line('provider_receipt_id='.$receipt['provider_receipt_id']);
            $this->line('object_version_id='.$receipt['object_version_id']);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
