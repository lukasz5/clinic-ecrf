<?php

namespace App\Services\Operations;

use App\Services\Audit\CanonicalJson;
use RuntimeException;

class ProviderReceiptVerifier
{
    /** @param array<string, mixed> $payload */
    public function verify(array $payload, string $signatureBase64, ?string $publicKeyBase64): string
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('The sodium extension is required for provider receipt verification.');
        }

        $publicKey = base64_decode((string) $publicKeyBase64, true);
        $signature = base64_decode($signatureBase64, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Provider receipt public key is missing or invalid.');
        }
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Provider receipt signature is missing or invalid.');
        }

        $document = CanonicalJson::encode($payload);
        if (! sodium_crypto_sign_verify_detached($signature, $document, $publicKey)) {
            throw new RuntimeException('Provider receipt signature verification failed.');
        }

        return hash('sha256', $signature);
    }
}
