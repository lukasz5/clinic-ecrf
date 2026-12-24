<?php

namespace App\Http\Controllers;

use App\Models\PvReconciliationItem;
use App\Models\PvReconciliationRun;
use App\Models\Study;
use App\Services\Regulated\PvReconciliationV2Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PvReconciliationV2Controller extends Controller
{
    public function store(Request $request, Study $study, PvReconciliationV2Service $service): JsonResponse
    {
        $data = $request->validate([
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'source_system' => ['required', 'string', 'max:255'],
            'source_snapshot_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/i'],
            'signing_key_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'detached_signature' => ['required', 'string', 'max:1000'],
            'default_owner_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'default_due_at' => ['required', 'date', 'after:now'],
            'lines' => ['present', 'array', 'max:100000'],
            'lines.*.case_number' => ['required', 'string', 'max:100'],
            'lines.*.case_version' => ['required', 'integer', 'min:1'],
            'lines.*.message_identifier' => ['nullable', 'string', 'max:255'],
            'lines.*.ack_code' => ['nullable', 'string', 'max:100'],
            'lines.*.owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'lines.*.due_at' => ['nullable', 'date', 'after:now'],
        ]);

        return response()->json($service->reconcile($study, $request->user(), $data), 201);
    }

    public function resolve(Request $request, PvReconciliationItem $item, PvReconciliationV2Service $service): JsonResponse
    {
        $data = $request->validate([
            'resolution_code' => ['required', Rule::in(['source_corrected', 'edc_corrected', 'ack_confirmed', 'duplicate_confirmed', 'not_applicable'])],
            'resolution_notes' => ['required', 'string', 'min:10', 'max:10000'],
        ]);

        return response()->json($service->resolve($item, $request->user(), $data));
    }

    public function approve(Request $request, PvReconciliationRun $run, PvReconciliationV2Service $service): JsonResponse
    {
        return response()->json($service->approve($run, $request->user()));
    }
}
