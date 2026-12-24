<?php

namespace App\Http\Controllers;

use App\Models\CrfFormInstance;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\DataManagement\DataReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DataReviewController extends Controller
{
    public function store(
        Request $request,
        CrfFormInstance $instance,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataReviewService $reviews,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'monitoring.verify');
        $gate->assertReviewAllowed($instance->visit->subject);
        $data = $request->validate([
            'review_type' => ['required', 'in:sdv,sdr'],
            'field_path' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $mark = $reviews->record(
            $instance,
            $request->user(),
            $data['review_type'],
            $data['field_path'] ?? null,
            $data['notes'] ?? null,
            $request,
        );

        return $request->expectsJson()
            ? response()->json($mark, 201)
            : back()->with('status', strtoupper($mark->review_type).' zostało zapisane dla bieżącej rewizji CRF.');
    }
}
