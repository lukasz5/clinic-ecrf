<?php

namespace App\Services\Operations;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

class BackupEnvelopeEncryption
{
    private const MAGIC = 'ECRFENC1';

    private const CHUNK_BYTES = 1048576;

    public function __construct(private readonly ProviderReceiptVerifier $receipts) {}

    /**
     * @param  list<string>  $filenames
     * @return array<string, mixed>
     */
    public function encrypt(string $directory, array $filenames, ?string $targetDirectory = null): array
    {
        $this->assertSodium();
        $targetDirectory ??= $directory;
        if (! is_dir($targetDirectory) || ! is_writable($targetDirectory)) {
            throw new RuntimeException('Encrypted backup target directory is not writable.');
        }
        $key = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);

        try {
            $wrapped = $this->wrapKey($key);
            $files = [];
            foreach ($filenames as $filename) {
                $this->assertFilename($filename);
                $source = $directory.DIRECTORY_SEPARATOR.$filename;
                $encryptedName = $filename.'.enc';
                $target = $targetDirectory.DIRECTORY_SEPARATOR.$encryptedName;
                $files[$encryptedName] = $this->encryptFile($source, $target, $key) + [
                    'plaintext_name' => $filename,
                ];
                if (! unlink($source)) {
                    throw new RuntimeException("Could not remove plaintext backup artifact {$filename}.");
                }
                chmod($target, 0600);
            }

            return [
                'format' => 'clinic-envelope-secretstream.v1',
                'cipher' => 'XChaCha20-Poly1305-secretstream',
                'key_wrap_driver' => (string) config('operations.backup.envelope.driver'),
                'key_id' => $wrapped['key_id'],
                'wrapped_data_key' => $wrapped['wrapped_data_key'],
                'wrap_receipt_id' => $wrapped['wrap_receipt_id'],
                'wrap_receipt_signature' => $wrapped['wrap_receipt_signature'],
                'wrap_receipt_signature_sha256' => $wrapped['wrap_receipt_signature_sha256'],
                'files' => $files,
            ];
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, string> plaintext filename => absolute path
     */
    public function decrypt(string $directory, array $manifest, string $targetDirectory): array
    {
        $this->assertSodium();
        $encryption = $manifest['encryption'] ?? null;
        if (! is_array($encryption) || ($encryption['format'] ?? null) !== 'clinic-envelope-secretstream.v1') {
            throw new RuntimeException('Backup is not protected by the supported envelope-encryption format.');
        }
        $key = $this->unwrapKey($encryption);
        if (! is_dir($targetDirectory) && ! mkdir($targetDirectory, 0700, true) && ! is_dir($targetDirectory)) {
            throw new RuntimeException('Could not create the temporary decryption directory.');
        }

        try {
            $result = [];
            foreach ($encryption['files'] ?? [] as $encryptedName => $metadata) {
                if (! is_array($metadata)) {
                    throw new RuntimeException('Encrypted artifact metadata is invalid.');
                }
                $this->assertFilename((string) $encryptedName);
                $plaintextName = (string) ($metadata['plaintext_name'] ?? '');
                $this->assertFilename($plaintextName);
                $source = $directory.DIRECTORY_SEPARATOR.$encryptedName;
                $target = $targetDirectory.DIRECTORY_SEPARATOR.$plaintextName;
                $this->decryptFile($source, $target, $key, $metadata);
                chmod($target, 0600);
                $result[$plaintextName] = $target;
            }
            if (array_keys($result) !== ['database.dump', 'storage.tar.gz']) {
                throw new RuntimeException('Encrypted backup artifact set is incomplete or unexpected.');
            }

            return $result;
        } finally {
            sodium_memzero($key);
        }
    }

    /** @return array<string, string> */
    private function wrapKey(string $key): array
    {
        $driver = (string) config('operations.backup.envelope.driver');
        $keyId = (string) config('operations.backup.envelope.key_id');
        if ($driver === 'local-test') {
            if (! app()->environment('testing')) {
                throw new RuntimeException('The local-test backup key wrapper is forbidden outside testing.');
            }
            $wrappingKey = $this->localWrappingKey();
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $wrapped = base64_encode($nonce.sodium_crypto_secretbox($key, $nonce, $wrappingKey));
            sodium_memzero($wrappingKey);

            return [
                'key_id' => $keyId,
                'wrapped_data_key' => $wrapped,
                'wrap_receipt_id' => 'local-test-'.hash('sha256', $wrapped),
                'wrap_receipt_signature' => base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES)),
                'wrap_receipt_signature_sha256' => hash('sha256', 'local-test'),
            ];
        }
        if ($driver !== 'process') {
            throw new RuntimeException('Backup envelope encryption requires the process KMS wrapper driver.');
        }

        $document = $this->runJsonProcess(
            config('operations.backup.envelope.wrap_command'),
            base64_encode($key)."\n",
        );
        foreach (['key_id', 'wrapped_data_key', 'wrap_receipt_id', 'provider_signature'] as $field) {
            if (! is_string($document[$field] ?? null) || trim($document[$field]) === '') {
                throw new RuntimeException("KMS wrap adapter response is missing {$field}.");
            }
        }
        if (! hash_equals($keyId, $document['key_id'])) {
            throw new RuntimeException('KMS wrap adapter used an unexpected key version.');
        }
        $payload = [
            'key_id' => $document['key_id'],
            'wrapped_data_key' => $document['wrapped_data_key'],
            'wrap_receipt_id' => $document['wrap_receipt_id'],
        ];
        $signatureHash = $this->receipts->verify(
            $payload,
            $document['provider_signature'],
            config('operations.backup.envelope.receipt_public_key'),
        );

        return $payload + [
            'wrap_receipt_signature' => $document['provider_signature'],
            'wrap_receipt_signature_sha256' => $signatureHash,
        ];
    }

    /** @param array<string, mixed> $encryption */
    private function unwrapKey(array $encryption): string
    {
        $driver = (string) config('operations.backup.envelope.driver');
        if (! hash_equals((string) config('operations.backup.envelope.key_id'), (string) ($encryption['key_id'] ?? ''))) {
            throw new RuntimeException('Configured KMS key version does not match the encrypted backup.');
        }
        if ($driver === 'local-test') {
            if (! app()->environment('testing')) {
                throw new RuntimeException('The local-test backup key wrapper is forbidden outside testing.');
            }
            $decoded = base64_decode((string) ($encryption['wrapped_data_key'] ?? ''), true);
            if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                throw new RuntimeException('Wrapped local test data key is invalid.');
            }
            $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $wrappingKey = $this->localWrappingKey();
            $key = sodium_crypto_secretbox_open(substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $wrappingKey);
            sodium_memzero($wrappingKey);
            if ($key === false) {
                throw new RuntimeException('Wrapped local test data key failed authentication.');
            }
        } elseif ($driver === 'process') {
            $document = $this->runJsonProcess(config('operations.backup.envelope.unwrap_command'), json_encode([
                'key_id' => $encryption['key_id'] ?? null,
                'wrapped_data_key' => $encryption['wrapped_data_key'] ?? null,
                'wrap_receipt_id' => $encryption['wrap_receipt_id'] ?? null,
            ], JSON_THROW_ON_ERROR)."\n");
            $key = base64_decode((string) ($document['data_key'] ?? ''), true);
        } else {
            throw new RuntimeException('Backup envelope decryption requires the process KMS wrapper driver.');
        }
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('KMS unwrap adapter returned an invalid data key.');
        }

        return $key;
    }

    /** @return array<string, int|string> */
    private function encryptFile(string $source, string $target, string $key): array
    {
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            throw new RuntimeException('Could not open backup artifact for envelope encryption.');
        }
        $plainHash = hash_init('sha256');
        $plainBytes = 0;
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        try {
            $this->writeAll($output, self::MAGIC.$header);
            do {
                $chunk = fread($input, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read backup artifact during encryption.');
                }
                $plainBytes += strlen($chunk);
                hash_update($plainHash, $chunk);
                $tag = feof($input)
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
                $this->writeAll($output, pack('N', strlen($ciphertext)).$ciphertext);
            } while (! feof($input));
        } catch (\Throwable $exception) {
            fclose($input);
            fclose($output);
            @unlink($target);
            throw $exception;
        }
        fclose($input);
        fclose($output);

        return [
            'plaintext_sha256' => hash_final($plainHash),
            'plaintext_bytes' => $plainBytes,
            'ciphertext_sha256' => hash_file('sha256', $target),
            'ciphertext_bytes' => filesize($target),
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function decryptFile(string $source, string $target, string $key, array $metadata): void
    {
        if (! is_file($source)
            || ! hash_equals((string) ($metadata['ciphertext_sha256'] ?? ''), hash_file('sha256', $source))) {
            throw new RuntimeException('Encrypted backup artifact failed ciphertext verification.');
        }
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        if ($input === false || $output === false) {
            throw new RuntimeException('Could not open envelope-encrypted backup artifact.');
        }
        $prefix = fread($input, strlen(self::MAGIC));
        $header = fread($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if ($prefix !== self::MAGIC || ! is_string($header) || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException('Encrypted backup header is invalid.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $plainHash = hash_init('sha256');
        $plainBytes = 0;
        $final = false;
        try {
            while (! feof($input)) {
                $lengthBytes = fread($input, 4);
                if ($lengthBytes === '' && feof($input)) {
                    break;
                }
                if (! is_string($lengthBytes) || strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('Encrypted backup frame length is invalid.');
                }
                $length = unpack('Nlength', $lengthBytes)['length'];
                if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                    || $length > self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new RuntimeException('Encrypted backup frame exceeds its bounded size.');
                }
                $ciphertext = $this->readExact($input, $length);
                $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $ciphertext);
                if ($pulled === false) {
                    throw new RuntimeException('Encrypted backup frame failed authentication.');
                }
                [$plaintext, $tag] = $pulled;
                if ($final) {
                    throw new RuntimeException('Encrypted backup contains data after its final frame.');
                }
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                $this->writeAll($output, $plaintext);
                hash_update($plainHash, $plaintext);
                $plainBytes += strlen($plaintext);
            }
        } catch (\Throwable $exception) {
            fclose($input);
            fclose($output);
            @unlink($target);
            throw $exception;
        }
        fclose($input);
        fclose($output);
        if (! $final
            || $plainBytes !== (int) ($metadata['plaintext_bytes'] ?? -1)
            || ! hash_equals((string) ($metadata['plaintext_sha256'] ?? ''), hash_final($plainHash))) {
            @unlink($target);
            throw new RuntimeException('Decrypted backup artifact failed plaintext verification.');
        }
    }

    /** @return array<string, mixed> */
    private function runJsonProcess(mixed $command, string $input): array
    {
        if (! is_array($command) || $command === [] || collect($command)->contains(fn ($part) => ! is_string($part) || trim($part) === '')) {
            throw new RuntimeException('KMS adapter command must be a non-empty JSON array of arguments.');
        }
        $process = new Process($command, base_path(), null, $input, (float) config('operations.backup.process_timeout_seconds', 3600));
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('KMS adapter failed without exposing its output.');
        }
        try {
            $document = json_decode(trim($process->getOutput()), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('KMS adapter did not return valid JSON.', previous: $exception);
        }
        if (! is_array($document)) {
            throw new RuntimeException('KMS adapter returned an invalid response.');
        }

        return $document;
    }

    private function localWrappingKey(): string
    {
        $key = base64_decode((string) config('operations.backup.envelope.local_test_key'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Testing envelope wrapping key is invalid.');
        }

        return $key;
    }

    private function assertFilename(string $filename): void
    {
        if ($filename === '' || basename($filename) !== $filename || str_contains($filename, "\0")) {
            throw new RuntimeException('Backup artifact filename is unsafe.');
        }
    }

    private function assertSodium(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException('The sodium extension is required for backup envelope encryption.');
        }
    }

    /** @param resource $stream */
    private function writeAll($stream, string $bytes): void
    {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($stream, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not write encrypted backup data.');
            }
            $offset += $written;
        }
    }

    /** @param resource $stream */
    private function readExact($stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Encrypted backup frame is truncated.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }
}
