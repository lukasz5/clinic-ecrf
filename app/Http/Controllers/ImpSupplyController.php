<?php

namespace App\Http\Controllers;

use App\Models\ImpBatch;
use App\Models\ImpProduct;
use App\Models\ImpReconciliation;
use App\Models\ImpShipment;
use App\Models\Study;
use App\Services\Regulated\ImpSupplyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ImpSupplyController extends Controller
{
    public function product(Request $request, Study $study, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'product_code' => ['required', 'string', 'max:100', Rule::unique('regulated_imp_products')->where('study_id', $study->id)],
            'blinded_name' => ['required', 'string', 'max:255'],
            'treatment_arm' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json($service->createProduct($study, $request->user(), $data), 201);
    }

    public function batch(Request $request, ImpProduct $product, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'batch_number' => ['required', 'string', 'max:100', Rule::unique('regulated_imp_batches')->where('study_id', $product->study_id)],
            'expires_at' => ['required', 'date', 'after:today'],
            'released_quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
        ]);

        return response()->json($service->createBatch($product, $request->user(), $data), 201);
    }

    public function qpDecision(Request $request, ImpBatch $batch, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['released', 'rejected'])],
            'evidence' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return response()->json($service->qpDecision($batch, $request->user(), $data['decision'], $data['evidence']));
    }

    public function dispatch(Request $request, ImpBatch $batch, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'destination_site_id' => ['required', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $batch->study_id)],
            'shipment_number' => ['required', 'string', 'max:100', Rule::unique('regulated_imp_shipments')->where('study_id', $batch->study_id)],
            'origin_depot' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
            'dispatch_evidence' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return response()->json($service->dispatch($batch, $request->user(), $data), 201);
    }

    public function receive(Request $request, ImpShipment $shipment, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'receipt_evidence' => ['required', 'array', 'min:1', 'max:100'],
            'temperature_excursion' => ['required', 'boolean'],
            'temperature_evidence' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return response()->json($service->receive($shipment, $request->user(), $data));
    }

    public function quarantineDecision(Request $request, ImpShipment $shipment, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['released', 'rejected'])],
            'evidence' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        return response()->json($service->decideQuarantine($shipment, $request->user(), $data['decision'], $data['evidence']));
    }

    public function reconciliation(Request $request, Study $study, ImpSupplyService $service): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'imp_batch_id' => ['nullable', 'integer', Rule::exists('regulated_imp_batches', 'id')->where('study_id', $study->id)],
            'reconciliation_type' => ['required', Rule::in(['periodic', 'closeout'])],
            'cutoff_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->prepareReconciliation($study, $request->user(), $data), 201);
    }

    public function approveReconciliation(Request $request, ImpReconciliation $reconciliation, ImpSupplyService $service): JsonResponse
    {
        return response()->json($service->approveReconciliation($reconciliation, $request->user()));
    }
}
