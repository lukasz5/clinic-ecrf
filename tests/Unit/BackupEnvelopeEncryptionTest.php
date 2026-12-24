<?php

namespace Tests\Unit;

use App\Services\Operations\BackupEnvelopeEncryption;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class BackupEnvelopeEncryptionTest extends TestCase
{
    private string $directory;

    private string $decrypted;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/clinic-envelope-test-'.bin2hex(random_bytes(8));
        $this->decrypted = sys_get_temp_dir().'/clinic-envelope-plain-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory.'/database.dump', str_repeat('database-', 10000));
        file_put_contents($this->directory.'/storage.tar.gz', str_repeat('storage-', 10000));
        config([
            'operations.backup.envelope.driver' => 'local-test',
            'operations.backup.envelope.key_id' => 'test-key-v1',
            'operations.backup.envelope.local_test_key' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        File::deleteDirectory($this->decrypted);
        parent::tearDown();
    }

    public function test_plaintext_is_removed_and_authenticated_round_trip_restores_both_artifacts(): void
    {
        $service = app(BackupEnvelopeEncryption::class);
        $evidence = $service->encrypt($this->directory, ['database.dump', 'storage.tar.gz']);

        $this->assertFileDoesNotExist($this->directory.'/database.dump');
        $this->assertFileDoesNotExist($this->directory.'/storage.tar.gz');
        $this->assertFileExists($this->directory.'/database.dump.enc');
        $this->assertFileExists($this->directory.'/storage.tar.gz.enc');

        $files = $service->decrypt($this->directory, ['encryption' => $evidence], $this->decrypted);
        $this->assertSame(str_repeat('database-', 10000), file_get_contents($files['database.dump']));
        $this->assertSame(str_repeat('storage-', 10000), file_get_contents($files['storage.tar.gz']));
    }

    public function test_ciphertext_tampering_is_rejected_before_decryption(): void
    {
        $service = app(BackupEnvelopeEncryption::class);
        $evidence = $service->encrypt($this->directory, ['database.dump', 'storage.tar.gz']);
        file_put_contents($this->directory.'/database.dump.enc', 'tamper', FILE_APPEND);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ciphertext verification');
        $service->decrypt($this->directory, ['encryption' => $evidence], $this->decrypted);
    }

    public function test_process_kms_adapter_contract_wraps_and_unwraps_the_data_key(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $adapter = $this->directory.'/kms-adapter.php';
        file_put_contents($adapter, <<<'PHP'
            <?php
            $mode = $argv[1];
            $secret = base64_decode($argv[2], true);
            $keyId = $argv[3];
            if ($mode === 'wrap') {
                $wrapped = trim(stream_get_contents(STDIN));
                $payload = ['key_id' => $keyId, 'wrapped_data_key' => $wrapped, 'wrap_receipt_id' => 'process-receipt-1'];
                ksort($payload);
                echo json_encode($payload + ['provider_signature' => base64_encode(sodium_crypto_sign_detached(json_encode($payload, JSON_UNESCAPED_SLASHES), $secret))]);
                exit;
            }
            $document = json_decode(stream_get_contents(STDIN), true);
            echo json_encode(['data_key' => $document['wrapped_data_key']]);
            PHP);
        config([
            'operations.backup.envelope.driver' => 'process',
            'operations.backup.envelope.key_id' => 'process-key-v1',
            'operations.backup.envelope.wrap_command' => [PHP_BINARY, $adapter, 'wrap', base64_encode($secretKey), 'process-key-v1'],
            'operations.backup.envelope.unwrap_command' => [PHP_BINARY, $adapter, 'unwrap', base64_encode($secretKey), 'process-key-v1'],
            'operations.backup.envelope.receipt_public_key' => base64_encode($publicKey),
        ]);

        $service = app(BackupEnvelopeEncryption::class);
        $evidence = $service->encrypt($this->directory, ['database.dump', 'storage.tar.gz']);
        $files = $service->decrypt($this->directory, ['encryption' => $evidence], $this->decrypted);

        $this->assertSame('process', $evidence['key_wrap_driver']);
        $this->assertSame('process-receipt-1', $evidence['wrap_receipt_id']);
        $this->assertSame(str_repeat('database-', 10000), file_get_contents($files['database.dump']));
    }
}
