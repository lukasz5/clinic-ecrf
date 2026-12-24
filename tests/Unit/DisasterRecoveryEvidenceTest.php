<?php

namespace Tests\Unit;

use App\Services\Audit\CanonicalJson;
use App\Services\Operations\BackupManifestService;
use App\Services\Operations\DisasterRecoveryEvidence;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class DisasterRecoveryEvidenceTest extends TestCase
{
    private string $directory;

    private string $backupRoot;

    private string $providerSecretKey;

    private string $drSecretKey;

    private string $recoveryPoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/clinic-dr-evidence-'.bin2hex(random_bytes(8));
        $this->backupRoot = sys_get_temp_dir().'/clinic-dr-backups-'.bin2hex(random_bytes(8));
        $providerKeypair = sodium_crypto_sign_keypair();
        $this->providerSecretKey = sodium_crypto_sign_secretkey($providerKeypair);
        $providerPublicKey = base64_encode(sodium_crypto_sign_publickey($providerKeypair));
        $drKeypair = sodium_crypto_sign_keypair();
        $this->drSecretKey = sodium_crypto_sign_secretkey($drKeypair);
        $drPublicKey = base64_encode(sodium_crypto_sign_publickey($drKeypair));
        config([
            'operations.backup.root' => $this->backupRoot,
            'operations.backup.envelope.key_id' => 'kms-key-version-1',
            'operations.backup.envelope.receipt_public_key' => $providerPublicKey,
            'operations.backup.offsite.receipt_public_key' => $providerPublicKey,
            'operations.disaster_recovery.evidence_path' => $this->directory,
            'operations.disaster_recovery.rpo_minutes' => 60,
            'operations.disaster_recovery.rto_minutes' => 120,
            'operations.disaster_recovery.drill_max_age_days' => 180,
            'operations.disaster_recovery.pitr_service_id' => 'pitr-service-1',
            'operations.disaster_recovery.runbook_id' => 'runbook-1',
            'operations.disaster_recovery.owner_id' => 'owner-1',
            'operations.disaster_recovery.receipt_public_key' => $drPublicKey,
        ]);
        $this->recoveryPoint = now()->utc()->subMinutes(45)->startOfSecond()->toIso8601String();
        $this->createVerifiedBackup('backup-drill-1', $this->recoveryPoint);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        File::deleteDirectory($this->backupRoot);
        parent::tearDown();
    }

    public function test_recent_independently_signed_drill_with_verified_backup_is_healthy(): void
    {
        $service = app(DisasterRecoveryEvidence::class);
        $record = $service->record($this->signedInput());
        $status = $service->status();

        $this->assertTrue($record['result']['objectives_met']);
        $this->assertTrue($status['healthy']);
        $this->assertSame($record['drill_id'], $status['meta']['drill_id']);
        $this->assertSame('backup-drill-1', $status['meta']['backup_id']);
        $this->assertCount(1, $service->verifiedRecords());
    }

    public function test_missed_rto_is_signed_and_recorded_but_fails_status(): void
    {
        config(['operations.disaster_recovery.rto_minutes' => 10]);
        $service = app(DisasterRecoveryEvidence::class);
        $record = $service->record($this->signedInput());

        $this->assertFalse($record['result']['rto_met']);
        $this->assertFalse($service->status()['healthy']);
    }

    public function test_forged_dr_attestation_is_rejected(): void
    {
        $service = app(DisasterRecoveryEvidence::class);
        $input = $this->validInput();
        $input['attestation_signature'] = base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Provider receipt signature verification failed.');
        $service->record($input);
    }

    public function test_missing_or_out_of_root_backup_is_rejected(): void
    {
        $service = app(DisasterRecoveryEvidence::class);
        $input = $this->validInput();
        $input['backup_id'] = 'missing-backup';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside ECRF_BACKUP_ROOT or does not exist');
        $service->prepare($input);
    }

    public function test_tampered_dr_evidence_breaks_signature_and_chain_verification(): void
    {
        $service = app(DisasterRecoveryEvidence::class);
        $service->record($this->signedInput());
        $path = (glob($this->directory.'/*.json') ?: [])[0];
        $contents = (string) file_get_contents($path);
        file_put_contents($path, str_replace('restore-evidence-1', 'restore-evidence-forged', $contents));

        $this->assertFalse($service->status()['healthy']);
        $this->assertSame('DR evidence chain verification failed.', $service->status()['message']);
    }

    public function test_status_revalidates_the_embedded_offsite_signature(): void
    {
        $service = app(DisasterRecoveryEvidence::class);
        $service->record($this->signedInput());
        $receiptPath = $this->backupRoot.'/backup-drill-1/offsite-receipt.json';
        $receipt = json_decode((string) file_get_contents($receiptPath), true, 64, JSON_THROW_ON_ERROR);
        $receipt['provider_signature'] = base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES));
        file_put_contents($receiptPath, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        file_put_contents(
            $this->backupRoot.'/backup-drill-1/offsite-receipt.sha256',
            hash_file('sha256', $receiptPath)."  offsite-receipt.json\n",
        );

        $this->assertFalse($service->status()['healthy']);
        $this->assertSame('DR evidence chain verification failed.', $service->status()['message']);
    }

    /** @return array<string, string> */
    private function signedInput(): array
    {
        $service = app(DisasterRecoveryEvidence::class);
        $input = $this->validInput();
        $payload = $service->prepare($input);
        $input['attestation_signature'] = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($payload),
            $this->drSecretKey,
        ));

        return $input;
    }

    /** @return array<string, string> */
    private function validInput(): array
    {
        return [
            'backup_id' => 'backup-drill-1',
            'recovery_point' => $this->recoveryPoint,
            'started_at' => now()->utc()->subMinutes(30)->startOfSecond()->toIso8601String(),
            'completed_at' => now()->utc()->subMinutes(5)->startOfSecond()->toIso8601String(),
            'environment_id' => 'recovery-environment-1',
            'restore_evidence_id' => 'restore-evidence-1',
            'audit_evidence_id' => 'audit-evidence-1',
            'operator_id' => 'operator-1',
            'attestation_id' => 'dr-attestation-1',
            'attestor_id' => 'independent-attestor-1',
            'attested_at' => now()->utc()->subMinute()->startOfSecond()->toIso8601String(),
        ];
    }

    private function createVerifiedBackup(string $backupId, string $createdAt): void
    {
        $directory = $this->backupRoot.'/'.$backupId;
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
            'key_id' => 'kms-key-version-1',
            'wrapped_data_key' => 'opaque-provider-wrapped-key',
            'wrap_receipt_id' => 'kms-receipt-1',
        ];
        $wrapSignature = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($wrapPayload),
            $this->providerSecretKey,
        ));
        $manifest = app(BackupManifestService::class)->create($directory, [
            'backup_id' => $backupId,
            'created_at' => $createdAt,
            'artifact_files' => array_keys($files),
            'encryption' => [
                'format' => 'clinic-envelope-secretstream.v1',
                'cipher' => 'XChaCha20-Poly1305-secretstream',
                'key_wrap_driver' => 'process',
                'key_id' => 'kms-key-version-1',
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
        $receipt = [
            'provider_receipt_id' => 'receipt-drill-1',
            'object_version_id' => 'object-version-drill-1',
            'replication_evidence_id' => 'replication-drill-1',
            'remote_manifest_sha256' => hash_file('sha256', $directory.'/manifest.json'),
            'retain_until' => now()->utc()->addDays(366)->toIso8601String(),
        ];
        $receiptPayload = [
            'backup_id' => $manifest['backup_id'],
            'provider_id' => data_get($manifest, 'offsite.provider_id'),
            'repository_id' => data_get($manifest, 'offsite.repository_id'),
            'object_lock_mode' => data_get($manifest, 'offsite.object_lock_mode'),
            ...$receipt,
        ];
        $receipt['provider_signature'] = base64_encode(sodium_crypto_sign_detached(
            CanonicalJson::encode($receiptPayload),
            $this->providerSecretKey,
        ));
        app(BackupManifestService::class)->recordOffsiteReceipt($directory, $receipt);
    }
}
