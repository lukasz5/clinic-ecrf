<?php

namespace App\Http\Controllers;

use App\Models\CrfFormInstance;
use App\Models\CrfUnlockRequest;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\DataManagement\ControlledUnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CrfUnlockController extends Controller
{
    public function store(
        Request $request,
        CrfFormInstance $instance,
        ClinicalAccessService $access,
        OperationalGate $gate,
        ControlledUnlockService $service,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.lock');
        $gate->assertReviewAllowed($instance->visit->subject);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:4000']]);
        $unlock = $service->requestUnlock($instance, $request->user(), $data['reason'], $request);

        return $request->expectsJson()
            ? response()->json($unlock, 201)
            : back()->with('status', 'Wniosek o odblokowanie oczekuje na decyzję drugiej uprawnionej osoby.');
    }

    public function approve(
        Request $request,
        CrfUnlockRequest $unlockRequest,
        ClinicalAccessService $access,
        OperationalGate $gate,
        ControlledUnlockService $service,
    ): JsonResponse|RedirectResponse {
        $unlockRequest->loadMissing('instance.visit.subject');
        $access->assertSubject($request->user(), $unlockRequest->instance->visit->subject, 'data.lock');
        $gate->assertReviewAllowed($unlockRequest->instance->visit->subject);
        $data = $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $instance = $service->approve($unlockRequest, $request->user(), $data['password'], $data['reason'], $request);

        return $request->expectsJson()
            ? response()->json($instance)
            : back()->with('status', 'Formularz eCRF został kontrolowanie odblokowany. Wcześniejsze podpisy pozostają w historii.');
    }

    public function reject(
        Request $request,
        CrfUnlockRequest $unlockRequest,
        ClinicalAccessService $access,
        OperationalGate $gate,
        ControlledUnlockService $service,
    ): JsonResponse|RedirectResponse {
        $unlockRequest->loadMissing('instance.visit.subject');
        $access->assertSubject($request->user(), $unlockRequest->instance->visit->subject, 'data.lock');
        $gate->assertReviewAllowed($unlockRequest->instance->visit->subject);
        $data = $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $unlock = $service->reject($unlockRequest, $request->user(), $data['password'], $data['reason'], $request);

        return $request->expectsJson()
            ? response()->json($unlock)
            : back()->with('status', 'Wniosek o odblokowanie został odrzucony.');
    }
}
