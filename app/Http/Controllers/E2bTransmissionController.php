<?php

namespace App\Http\Controllers;

use App\Models\E2bOutbox;
use App\Models\E2bTransmission;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyFollowup;
use App\Services\Regulated\E2bAdapterAuthenticator;
use App\Services\Regulated\E2bTransmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class E2bTransmissionController extends Controller
{
    public function store(Request $request, RegulatedSafetyCase $case, E2bTransmissionService $service): JsonResponse
    {
        $data = $request->validate([
            'safety_followup_id' => ['nullable', 'integer', 'exists:regulated_safety_followups,id'],
            'receiver_identifier' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ]);
        $followup = isset($data['safety_followup_id']) ? RegulatedSafetyFollowup::query()->findOrFail($data['safety_followup_id']) : null;

        return response()->json($service->draft($case, $followup, $request->user(), $data['receiver_identifier']), 201);
    }

    public function approve(Request $request, E2bTransmission $transmission, E2bTransmissionService $service): JsonResponse
    {
        return response()->json($service->approve($transmission, $request->user()));
    }

    public function queue(Request $request, E2bTransmission $transmission, E2bTransmissionService $service): JsonResponse
    {
        return response()->json($service->queue($transmission, $request->user()));
    }

    public function transportResult(Request $request, string $transmission, E2bAdapterAuthenticator $authenticator, E2bTransmissionService $service): JsonResponse
    {
        $receipt = $authenticator->authenticate($request);
        $transmission = E2bTransmission::query()->findOrFail($transmission);
        $data = $request->validate([
            'outbox_uuid' => ['required', 'uuid'],
            'claim_token' => ['required', 'string', 'min:32', 'max:200'],
            'accepted_by_gateway' => ['required', 'boolean'],
            'error' => ['nullable', 'string', 'max:4000'],
        ]);
        $outbox = E2bOutbox::query()
            ->where('uuid', $data['outbox_uuid'])
            ->where('transmission_id', $transmission->id)
            ->firstOrFail();

        return response()->json($service->recordClaimTransportResult(
            $outbox,
            $receipt,
            $data['claim_token'],
            $data['accepted_by_gateway'],
            $data['error'] ?? null,
        ));
    }

    public function acknowledge(Request $request, string $transmission, E2bAdapterAuthenticator $authenticator, E2bTransmissionService $service): JsonResponse
    {
        $receipt = $authenticator->authenticate($request);
        $transmission = E2bTransmission::query()->findOrFail($transmission);
        $data = $request->validate([
            'ack_xml' => ['nullable', 'string', 'max:1048576', 'required_without:code'],
            'code' => ['nullable', 'required_without:ack_xml', Rule::in(['ACK', 'NACK'])],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        if (isset($data['ack_xml'])) {
            return response()->json($service->acknowledgeXml($transmission, $receipt, $data['ack_xml']));
        }

        return response()->json($service->acknowledge($transmission, $receipt, $data['code'], $data['message'] ?? null));
    }
}
