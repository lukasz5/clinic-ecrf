<?php

namespace App\Http\Controllers;

use App\Models\PersonalDataIncident;
use App\Services\Privacy\PersonalDataIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrivacyIncidentNotificationController extends Controller
{
    public function propose(
        Request $request,
        PersonalDataIncident $personalDataIncident,
        PersonalDataIncidentService $service,
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate([
            'disposition' => ['required', Rule::in(['exempt_protected', 'exempt_risk_removed', 'public_communication'])],
            'exception_code' => ['required', Rule::in(['34_3_a', '34_3_b', '34_3_c'])],
            'evidence_sha256' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'password' => ['required', 'string', 'max:1000'],
        ]);
        $incident = $service->proposeSubjectNotificationDisposition(
            $personalDataIncident,
            $validated,
            $request->user(),
            $validated['password'],
        );

        return $this->response($request, $incident, 'Propozycja rozstrzygnięcia art. 34 ust. 3 została zapisana.');
    }

    public function approve(
        Request $request,
        PersonalDataIncident $personalDataIncident,
        PersonalDataIncidentService $service,
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate([
            'evidence_sha256' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'password' => ['required', 'string', 'max:1000'],
        ]);
        $incident = $service->approveSubjectNotificationDisposition(
            $personalDataIncident,
            $validated,
            $request->user(),
            $validated['password'],
        );

        return $this->response($request, $incident, 'Niezależne zatwierdzenie rozstrzygnięcia art. 34 ust. 3 zostało zapisane.');
    }

    public function recordPublicCommunication(
        Request $request,
        PersonalDataIncident $personalDataIncident,
        PersonalDataIncidentService $service,
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate([
            'occurred_at' => ['required', 'date'],
            'evidence_sha256' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'password' => ['required', 'string', 'max:1000'],
        ]);
        $incident = $service->recordPublicCommunication(
            $personalDataIncident,
            $validated,
            $request->user(),
            $validated['password'],
        );

        return $this->response($request, $incident, 'Dowód komunikatu publicznego został zapisany.');
    }

    private function response(Request $request, PersonalDataIncident $incident, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'incident_uuid' => $incident->uuid,
                'status' => $incident->status,
                'subject_notification_disposition' => $incident->subject_notification_disposition,
                'subject_notification_exception_code' => $incident->subject_notification_exception_code,
                'subject_notification_approved_at' => $incident->subject_notification_approved_at?->utc()->toIso8601String(),
                'public_communication_at' => $incident->public_communication_at?->utc()->toIso8601String(),
                'subject_notification_satisfied_at' => $incident->subject_notification_satisfied_at?->utc()->toIso8601String(),
            ]);
        }

        return back()->with('status', $message);
    }
}
