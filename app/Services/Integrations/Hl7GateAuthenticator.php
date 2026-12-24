<?php

namespace App\Services\Integrations;

use App\Models\ClinicalIntegration;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Hl7GateAuthenticator
{
    public function authenticate(Request $request): array
    {
        $keyId = (string) $request->header('X-Clinic-Key');
        $timestamp = (string) $request->header('X-Clinic-Timestamp');
        $nonce = (string) $request->header('X-Clinic-Nonce');
        $signature = (string) $request->header('X-Clinic-Signature');

        if ($keyId === '' || ! ctype_digit($timestamp) || ! preg_match('/^[A-Za-z0-9_-]{16,100}$/', $nonce) || $signature === '') {
            throw new HttpException(401, 'Missing or invalid integration authentication headers.');
        }
        if (abs(time() - (int) $timestamp) > (int) config('clinic.hl7_gate.signature_tolerance_seconds', 300)) {
            throw new HttpException(401, 'Integration request timestamp is outside the accepted window.');
        }

        $integration = ClinicalIntegration::query()->where('key_id', $keyId)->where('status', 'active')->first();
        if (! $integration) {
            throw new HttpException(401, 'Unknown integration key.');
        }

        $body = $request->getContent();
        $signed = $timestamp."\n".$nonce."\n".$body;
        $expected = base64_encode(hash_hmac('sha256', $signed, $integration->shared_secret, true));
        if (! hash_equals($expected, $signature)) {
            throw new HttpException(401, 'Invalid integration signature.');
        }

        return [$integration, $nonce, $body];
    }
}
