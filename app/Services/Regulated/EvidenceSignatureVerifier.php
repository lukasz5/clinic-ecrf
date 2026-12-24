<?php

namespace App\Services\Regulated;

use Illuminate\Validation\ValidationException;

final class EvidenceSignatureVerifier
{
    public function message(string $purpose, string $contextSha256, string $sourceSha256): string
    {
        return $purpose."\n".$contextSha256."\n".$sourceSha256;
    }

    public function verify(
        string $purpose,
        string $contextSha256,
        string $sourceSha256,
        string $keyId,
        string $signature,
    ): void {
        $keys = config('services.regulated_evidence.trusted_ed25519_keys', []);
        $encodedKey = is_array($keys) ? ($keys[$keyId] ?? null) : null;
        $publicKey = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
        $detached = base64_decode($signature, true);
        if (! preg_match('/^[a-f0-9]{64}$/', $contextSha256)
            || ! preg_match('/^[a-f0-9]{64}$/', $sourceSha256)
            || ! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || ! is_string($detached) || strlen($detached) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached(
                $detached,
                $this->message($purpose, $contextSha256, $sourceSha256),
                $publicKey,
            )) {
            throw ValidationException::withMessages([
                'detached_signature' => 'Podpis Ed25519 nie odpowiada zaufanemu kluczowi, kontekstowi i hash source snapshotu.',
            ]);
        }
    }
}
