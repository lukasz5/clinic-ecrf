<?php

namespace App\Http\Controllers;

use App\Models\E2bOutbox;
use App\Services\Regulated\E2bAdapterAuthenticator;
use App\Services\Regulated\E2bOutboxService;
use App\Services\Regulated\E2bTransmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class E2bOutboxController extends Controller
{
    public function claim(Request $request, E2bAdapterAuthenticator $authenticator, E2bOutboxService $outbox): JsonResponse
    {
        $verified = $authenticator->authenticate($request);
        $claimed = $outbox->claim($verified['adapter_identifier']);
        if ($claimed === null) {
            return response()->json(null, 204);
        }
        $response = response()->json($claimed['delivery']);
        $signature = $outbox->signDelivery((string) $response->getContent());

        return $response->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-E2B-Response-Timestamp' => $signature['timestamp'],
            'X-E2B-Response-Body-SHA256' => $signature['body_sha256'],
            'X-E2B-Response-Signature' => $signature['signature'],
        ]);
    }

    public function transportResult(
        Request $request,
        E2bOutbox $outbox,
        E2bAdapterAuthenticator $authenticator,
        E2bTransmissionService $service,
    ): JsonResponse {
        $verified = $authenticator->authenticate($request);
        $data = $request->validate([
            'claim_token' => ['required', 'string', 'min:32', 'max:200'],
            'accepted_by_gateway' => ['required', 'boolean'],
            'error' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json($service->recordClaimTransportResult(
            $outbox,
            $verified,
            $data['claim_token'],
            $data['accepted_by_gateway'],
            $data['error'] ?? null,
        ));
    }
}
