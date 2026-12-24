<?php

namespace App\Http\Controllers;

use App\Models\PvReconciliation;
use App\Models\Study;
use App\Services\Regulated\PvReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PvReconciliationController extends Controller
{
    public function store(Request $request, Study $study, PvReconciliationService $service): JsonResponse
    {
        $data = $request->validate([
            'period_from' => ['required', 'date'], 'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'external_source' => ['required', 'string', 'max:200'],
            'external_case_numbers' => ['required', 'array'], 'external_case_numbers.*' => ['string', 'max:100'],
        ]);

        return response()->json($service->reconcile($study, $request->user(), $data), 201);
    }

    public function approve(Request $request, PvReconciliation $reconciliation, PvReconciliationService $service): JsonResponse
    {
        return response()->json($service->approve($reconciliation, $request->user()));
    }
}
