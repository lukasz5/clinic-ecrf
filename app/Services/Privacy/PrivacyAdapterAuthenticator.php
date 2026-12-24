<?php

namespace App\Services\Privacy;

use App\Models\PrivacyAdapterNonce;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PrivacyAdapterAuthenticator
{
    /** @return array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,body:string,body_sha256:string} */
    public function authenticate(Request $request): array
    {
        $verified = $this->verify($request);
        $this->consume($verified);

        return $verified;
    }

    /** @return array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,body:string,body_sha256:string,method:string,path:string} */
    public function verify(Request $request): array
    {
        $configuredId = (string) config('clinic.privacy.adapter.identifier');
        $secret = (string) config('clinic.privacy.adapter.shared_secret');
        $adapterId = (string) $request->header('X-Privacy-Adapter-Id');
        $timestamp = (string) $request->header('X-Privacy-Timestamp');
        $nonce = (string) $request->header('X-Privacy-Nonce');
        $signature = (string) $request->header('X-Privacy-Signature');
        $body = $request->getContent();
        $path = '/'.$request->path();

        if ($configuredId === '' || strlen($secret) < 32) {
            abort(503, 'Privacy operations adapter is not configured.');
        }
        if (! hash_equals($configuredId, $adapterId) || ! ctype_digit($timestamp)
            || ! preg_match('/^[A-Za-z0-9_-]{16,100}$/', $nonce) || $signature === '') {
            abort(401, 'Invalid privacy adapter credentials.');
        }

        $signedAt = CarbonImmutable::createFromTimestampUTC((int) $timestamp);
        $tolerance = max(30, (int) config('clinic.privacy.adapter.signature_tolerance_seconds', 300));
        if (abs(CarbonImmutable::now('UTC')->timestamp - $signedAt->timestamp) > $tolerance) {
            abort(401, 'Expired privacy adapter signature.');
        }
        if (PrivacyAdapterNonce::query()->where('nonce', $nonce)->exists()) {
            abort(409, 'Privacy adapter nonce has already been consumed.');
        }

        $bodyHash = hash('sha256', $body);
        $expected = base64_encode(hash_hmac('sha256', implode("\n", [
            $timestamp, $nonce, strtoupper($request->method()), $path, $bodyHash,
        ]), $secret, true));
        if (! hash_equals($expected, $signature)) {
            abort(401, 'Invalid privacy adapter signature.');
        }

        return [
            'adapter_identifier' => $adapterId,
            'nonce' => $nonce,
            'signed_at' => $signedAt,
            'body' => $body,
            'body_sha256' => $bodyHash,
            'method' => strtoupper($request->method()),
            'path' => $path,
        ];
    }

    /** @param array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,body:string,body_sha256:string,method:string,path:string} $verified */
    public function consume(array $verified): void
    {
        try {
            PrivacyAdapterNonce::query()->create([
                'uuid' => (string) Str::uuid(),
                'adapter_identifier' => $verified['adapter_identifier'],
                'nonce' => $verified['nonce'],
                'request_method' => $verified['method'],
                'request_path' => $verified['path'],
                'request_body_sha256' => $verified['body_sha256'],
                'signed_at' => $verified['signed_at'],
                'consumed_at' => CarbonImmutable::now('UTC'),
            ]);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                abort(409, 'Privacy adapter nonce has already been consumed.');
            }
            throw $exception;
        }

    }
}
