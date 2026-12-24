<?php

namespace App\Services\Regulated;

use App\Models\E2bAdapterNonce;
use App\Models\E2bReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class E2bAdapterAuthenticator
{
    /**
     * @return array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string}
     */
    public function authenticate(Request $request): array
    {
        $configuredId = (string) config('services.e2b_adapter.identifier');
        $secret = (string) config('services.e2b_adapter.shared_secret');
        $adapterId = (string) $request->header('X-E2B-Adapter-Id');
        $timestamp = (string) $request->header('X-E2B-Timestamp');
        $nonce = (string) $request->header('X-E2B-Nonce');
        $signature = (string) $request->header('X-E2B-Signature');
        $body = $request->getContent();

        if ($configuredId === '' || strlen($secret) < 32) {
            abort(503, 'E2B transport adapter is not configured.');
        }
        if (! hash_equals($configuredId, $adapterId)
            || ! ctype_digit($timestamp)
            || ! preg_match('/^[A-Za-z0-9_-]{16,100}$/', $nonce)
            || $signature === '') {
            abort(401, 'Invalid E2B adapter credentials.');
        }

        $signedAt = CarbonImmutable::createFromTimestampUTC((int) $timestamp);
        $tolerance = max(30, (int) config('services.e2b_adapter.signature_tolerance', 300));
        if (abs(now('UTC')->getTimestamp() - $signedAt->getTimestamp()) > $tolerance) {
            abort(401, 'Expired E2B adapter signature.');
        }
        if (E2bReceipt::query()->where('nonce', $nonce)->exists()
            || E2bAdapterNonce::query()->where('nonce', $nonce)->exists()) {
            abort(409, 'E2B adapter nonce has already been consumed.');
        }

        $signed = implode("\n", [
            $timestamp,
            $nonce,
            strtoupper($request->method()),
            '/'.$request->path(),
            hash('sha256', $body),
        ]);
        $expected = base64_encode(hash_hmac('sha256', $signed, $secret, true));
        if (! hash_equals($expected, $signature)) {
            abort(401, 'Invalid E2B adapter signature.');
        }

        try {
            E2bAdapterNonce::query()->create([
                'uuid' => (string) Str::uuid(),
                'adapter_identifier' => $adapterId,
                'nonce' => $nonce,
                'request_method' => strtoupper($request->method()),
                'request_path' => '/'.$request->path(),
                'request_body_sha256' => hash('sha256', $body),
                'signed_at' => $signedAt,
                'consumed_at' => now('UTC'),
            ]);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                abort(409, 'E2B adapter nonce has already been consumed.');
            }

            throw $exception;
        }

        return [
            'adapter_identifier' => $adapterId,
            'nonce' => $nonce,
            'signed_at' => $signedAt,
            'request_body_sha256' => hash('sha256', $body),
            'signature_sha256' => hash('sha256', $signature),
            'body' => $body,
        ];
    }
}
