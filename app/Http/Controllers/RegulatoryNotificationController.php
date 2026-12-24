<?php

namespace App\Http\Controllers;

use App\Models\RegulatoryNotification;
use App\Models\Study;
use App\Services\Regulated\CtrRegulatoryDeadlinePolicy;
use App\Services\Regulated\RegulatoryNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RegulatoryNotificationController extends Controller
{
    public function store(Request $request, Study $study, RegulatoryNotificationService $service): JsonResponse
    {
        $data = $request->validate([
            'reference_number' => [
                'required', 'string', 'max:100',
                Rule::unique('regulated_ctis_notifications')->where('study_id', $study->id),
            ],
            'notification_type' => ['required', Rule::in(CtrRegulatoryDeadlinePolicy::TYPES)],
            'summary' => ['required', 'string', 'min:20', 'max:30000'],
            'clock_started_at' => ['required', 'date', 'before_or_equal:now'],
            'deadline_at' => ['nullable', 'required_if:notification_type,asr,dsur', 'date', 'after:clock_started_at'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        return response()->json($service->create($study, $request->user(), $data), 201);
    }

    public function acknowledge(Request $request, RegulatoryNotification $notification, RegulatoryNotificationService $service): JsonResponse
    {
        $data = $request->validate(['notes' => ['required', 'string', 'min:10', 'max:4000']]);

        return response()->json($service->acknowledge($notification, $request->user(), $data['notes']), 201);
    }

    public function escalate(Request $request, RegulatoryNotification $notification, RegulatoryNotificationService $service): JsonResponse
    {
        $data = $request->validate([
            'escalation_level' => ['required', Rule::in(['warning', 'urgent', 'critical'])],
            'notes' => ['required', 'string', 'min:10', 'max:4000'],
        ]);

        return response()->json($service->escalate(
            $notification,
            $request->user(),
            $data['escalation_level'],
            $data['notes'],
        ), 201);
    }

    public function preparePackage(Request $request, RegulatoryNotification $notification, RegulatoryNotificationService $service): JsonResponse
    {
        $data = $request->validate(['package' => ['required', 'array', 'min:1']]);

        return response()->json($service->preparePackage($notification, $request->user(), $data['package']));
    }

    public function approvePackage(Request $request, RegulatoryNotification $notification, RegulatoryNotificationService $service): JsonResponse
    {
        return response()->json($service->approvePackage($notification, $request->user()));
    }

    public function recordReceipt(Request $request, RegulatoryNotification $notification, RegulatoryNotificationService $service): JsonResponse
    {
        $data = $request->validate([
            'external_reference' => ['required', 'string', 'min:3', 'max:500'],
            'submitted_at' => ['required', 'date', 'before_or_equal:now'],
            'receipt_evidence' => ['required', 'array', 'min:1'],
        ]);

        return response()->json($service->recordManualReceipt($notification, $request->user(), $data));
    }
}
