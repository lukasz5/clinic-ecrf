<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Study;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditTrailController extends Controller
{
    public function index(Request $request, Study $study, ClinicalAccessService $access): JsonResponse
    {
        $access->assertStudy($request->user(), $study, 'audit.read');
        if ($request->boolean('include_payload')) {
            $access->assertStudy($request->user(), $study, 'audit.payload.read');
        }
        $events = AuditEvent::query()
            ->where('study_id', $study->id)
            ->with('actor:id,uuid,name,email')
            ->when($request->filled('event_type'), fn ($query) => $query->where('event_type', $request->string('event_type')))
            ->when($request->filled('entity_type'), fn ($query) => $query->where('entity_type', $request->string('entity_type')))
            ->orderByDesc('id')
            ->paginate(min(100, max(10, $request->integer('per_page', 50))));

        if (! $request->boolean('include_payload')) {
            $events->getCollection()->each->makeHidden('payload');
        }

        return response()->json($events);
    }

    public function verify(Request $request, Study $study, ClinicalAccessService $access, AuditChainVerifier $verifier): JsonResponse
    {
        $access->assertStudy($request->user(), $study, 'audit.read');
        $study->loadMissing('tenant');

        return response()->json($verifier->verify($study->tenant));
    }
}
