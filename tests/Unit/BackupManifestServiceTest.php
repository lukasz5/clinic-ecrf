<?php

namespace Tests\Unit;

use App\Services\Audit\CanonicalJson;
use App\Services\Operations\BackupManifestService;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class BackupManifestServiceTest extends TestCase
{
    private string $directory;

    private string $receiptSecretKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/clinic-backup-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory.'/database.dump', 'database-backup');
        file_put_contents($this->directory.'/storage.tar.gz', 'storage-backup');
        $keypair = sodium_crypto_sign_keypair();
        $this->receiptSecretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = base64_encode(sodium_crypto_sign_publickey($keypair));
        config([
            'operations.backup.offsite.receipt_public_key' => $publicKey,
            'operations.backup.envelope.receipt_public_key' => $publicKey,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_manifest_round_trip_verifies_checksums_and_key_fingerprint(): void
    {
        $service = new BackupManifestService;
        $fingerprint = $service->appKeyFingerprint('base64:example-key-material');
        $service->create($this->directory, [
            'backup_id' => 'backup-1',
            'app_key_fingerprint_sha256' => $fingerprint,
        ]);

        $verified = $service->verify($this->directory);

        $this->assertSame('backup-1', $verified['backup_id']);
        $this->assertSame($fingerprint, $verified['app_key_fingerprint_sha256']);
        $this->assertArrayHasKey('database.dump', $verified['files']);
        $this->assertArrayHasKey('storage.tar.gz', $verified['files']);
    }

    public function test_tampered_artifact_is_rejected(): void
    {
        $service = new BackupManifestService;
        $service->create($this->directory, ['backup_id' => 'backup-1']);
        file_put_contents($this->directory.'/database.dump', 'tampered');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed integrity verification');
        $service->verify($this->directory);
    }

    public function test_offsite_receipt_is_bound_to_manifest_checksum_and_worm_retention(): void
    {
        $service = new BackupManifestService;
        $service->create($this->directory, [
            'backup_id' => 'backup-1',
            'offsite' => [
                'transfer_status' => 'pending_external_receipt',
                'provider_id' => 'backup-provider-1',
                'repository_id' => 'repository-1',
                'object_lock_mode' => 'COMPLIANCE',
                'minimum_retain_until' => now()->utc()->addDays(30)->toIso8601String(),
            ],
        ]);
        $manifestHash = hash_file('sha256', $this->directory.'/manifest.json');

        $receiptData = [
            'provider_receipt_id' => 'receipt-1',
            'object_version_id' => 'object-version-1',
            'replication_evidence_id' => 'replication-evidence-1',
            'remote_manifest_sha256' => $manifestHash,
            'retain_until' => now()->utc()->addDays(31)->toIso8601String(),
        ];
        $receiptData['provider_signature'] = $this->signReceipt('backup-1', 'backup-provider-1', 'repository-1', $receiptData);
        $receipt = $service->recordOffsiteReceipt($this->directory, $receiptData);

        $this->assertSame('receipt-1', $receipt['provider_receipt_id']);
        $this->assertSame('receipt-1', $service->verifyOffsiteReceipt($this->directory)['provider_receipt_id']);
    }

    public function test_offsite_receipt_rejects_remote_checksum_mismatch(): void
    {
        $service = new BackupManifestService;
        $service->create($this->directory, [
            'backup_id' => 'backup-1',
            'offsite' => [
                'transfer_status' => 'pending_external_receipt',
                'minimum_retain_until' => now()->utc()->addDay()->toIso8601String(),
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Remote manifest checksum');
        $service->recordOffsiteReceipt($this->directory, [
            'provider_receipt_id' => 'receipt-1',
            'object_version_id' => 'object-version-1',
            'replication_evidence_id' => 'replication-evidence-1',
            'remote_manifest_sha256' => str_repeat('0', 64),
            'retain_until' => now()->utc()->addDays(2)->toIso8601String(),
            'provider_signature' => base64_encode(str_repeat('x', SODIUM_CRYPTO_SIGN_BYTES)),
        ]);
    }

    public function test_offsite_receipt_rejects_a_manifest_without_an_explicit_minimum_retention(): void
    {
        $service = new BackupManifestService;
        $service->create($this->directory, [
            'backup_id' => 'backup-no-minimum',
            'offsite' => [
                'transfer_status' => 'pending_external_receipt',
                'provider_id' => 'backup-provider-1',
                'repository_id' => 'repository-1',
                'object_lock_mode' => 'COMPLIANCE',
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('minimum_retain_until');
        $service->recordOffsiteReceipt($this->directory, [
            'provider_receipt_id' => 'receipt-1',
            'object_version_id' => 'object-version-1',
            'replication_evidence_id' => 'replication-evidence-1',
            'remote_manifest_sha256' => hash_file('sha256', $this->directory.'/manifest.json'),
            'retain_until' => now()->addYear()->toIso8601String(),
            'provider_signature' => base64_encode(str_repeat('x', SODIUM_CRYPTO_SIGN_BYTES)),
        ]);
    }

    public function test_manifest_verification_rejects_a_forged_kms_wrap_receipt(): void
    {
        unlink($this->directory.'/database.dump');
        unlink($this->directory.'/storage.tar.gz');
        file_put_contents($this->directory.'/database.dump.enc', 'cipher-database');
        file_put_contents($this->directory.'/storage.tar.gz.enc', 'cipher-storage');
        $files = [];
        foreach (['database.dump.enc' => 'database.dump', 'storage.tar.gz.enc' => 'storage.tar.gz'] as $encrypted => $plain) {
            $files[$encrypted] = [
                'plaintext_name' => $plain,
                'ciphertext_sha256' => hash_file('sha256', $this->directory.'/'.$encrypted),
            ];
        }
        $forgedSignature = base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES));
        $service = new BackupManifestService;
        $service->create($this->directory, [
            'backup_id' => 'backup-forged-kms',
            'created_at' => now()->utc()->toIso8601String(),
            'artifact_files' => array_keys($files),
            'offsite' => [
                'transfer_status' => 'pending_external_receipt',
                'provider_id' => 'backup-provider-1',
                'repository_id' => 'repository-1',
                'object_lock_mode' => 'COMPLIANCE',
                'minimum_retain_until' => now()->addYear()->utc()->toIso8601String(),
            ],
            'encryption' => [
                'format' => 'clinic-envelope-secretstream.v1',
                'key_wrap_driver' => 'process',
                'key_id' => 'kms-key-v1',
                'wrapped_data_key' => 'forged-wrapped-key',
                'wrap_receipt_id' => 'forged-receipt',
                'wrap_receipt_signature' => $forgedSignature,
                'wrap_receipt_signature_sha256' => hash('sha256', base64_decode($forgedSignature, true)),
                'files' => $files,
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('signature verification failed');
        $service->verify($this->directory);
    }

    public function test_encrypted_manifest_requires_an_explicit_creation_timestamp(): void
    {
        unlink($this->directory.'/database.dump');
        unlink($this->directory.'/storage.tar.gz');
        file_put_contents($this->directory.'/database.dump.enc', 'cipher-database');
        file_put_contents($this->directory.'/storage.tar.gz.enc', 'cipher-storage');
        $files = [];
        foreach (['database.dump.enc' => 'database.dump', 'storage.tar.gz.enc' => 'storage.tar.gz'] as $encrypted => $plain) {
            $files[$encrypted] = [
                'plaintext_name' => $plain,
                'ciphertext_sha256' => hash_file('sha256', $this->directory.'/'.$encrypted),
            ];
        }
        $wrap = ['key_id' => 'kms-key-v1', 'wrapped_data_key' => 'wrapped-key', 'wrap_receipt_id' => 'receipt-1'];
        $signature = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($wrap), $this->receiptSecretKey));
        $service = new BackupManifestService;
        $service->create($this->directory, [
            'backup_id' => 'backup-without-time',
            'artifact_files' => array_keys($files),
            'encryption' => $wrap + [
                'format' => 'clinic-envelope-secretstream.v1',
                'key_wrap_driver' => 'process',
                'wrap_receipt_signature' => $signature,
                'wrap_receipt_signature_sha256' => hash('sha256', base64_decode($signature, true)),
                'files' => $files,
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('created_at');
        $service->verify($this->directory);
    }

    /** @param array<string, string> $receipt */
    private function signReceipt(string $backupId, string $providerId, string $repositoryId, array $receipt): string
    {
        $payload = [
            'backup_id' => $backupId,
            'provider_id' => $providerId,
            'repository_id' => $repositoryId,
            'object_lock_mode' => 'COMPLIANCE',
            'provider_receipt_id' => $receipt['provider_receipt_id'],
            'object_version_id' => $receipt['object_version_id'],
            'replication_evidence_id' => $receipt['replication_evidence_id'],
            'remote_manifest_sha256' => $receipt['remote_manifest_sha256'],
            'retain_until' => $receipt['retain_until'],
        ];

        return base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($payload), $this->receiptSecretKey));
    }
}
