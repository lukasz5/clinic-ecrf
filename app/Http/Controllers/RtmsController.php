<?php

namespace App\Http\Controllers;

use App\Models\BlindBreakRequest;
use App\Models\EmergencyUnblindDisclosure;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Regulated\RtmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RtmsController extends Controller
{
    public function registerKit(Request $request, Study $study, RtmsService $service): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'kit_code' => ['required', 'string', 'max:100', Rule::unique('regulated_rtms_kits')->where('study_id', $study->id)],
            'blinded_label' => ['required', 'string', 'max:200'], 'treatment_arm' => ['required', 'string', 'max:500'],
            'lot_number' => ['nullable', 'string', 'max:100'], 'expires_at' => ['nullable', 'date', 'after_or_equal:today'],
            'imp_batch_id' => ['nullable', 'required_with:imp_shipment_id', 'integer', Rule::exists('regulated_imp_batches', 'id')->where('study_id', $study->id)],
            'imp_shipment_id' => ['nullable', 'required_with:imp_batch_id', 'integer', Rule::exists('regulated_imp_shipments', 'id')->where('study_id', $study->id)],
        ]);

        return response()->json($service->registerKit($study, $request->user(), $data), 201);
    }

    public function allocate(Request $request, Subject $subject, RtmsService $service): JsonResponse
    {
        $data = $request->validate([
            'allocation_reference' => ['required', 'string', 'max:100', Rule::unique('regulated_rtms_randomizations', 'randomization_number')->where('study_id', $subject->study_id)],
            'stratification' => ['nullable', 'array'], 'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        return response()->json($service->allocate($subject, $request->user(), $data), 201);
    }

    public function accountability(Request $request, RtmsKit $kit, RtmsService $service): JsonResponse
    {
        $data = $request->validate([
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')->where('study_id', $kit->study_id)],
            'action' => ['required', Rule::in(['received', 'dispensed', 'returned', 'destroyed', 'reconciled', 'correction'])],
            'quantity' => ['required', 'numeric', 'between:-1,1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'witnessed_by' => ['nullable', 'integer', 'different:recorded_by', Rule::exists('users', 'id')],
            'witness_evidence_sha256' => ['nullable', 'required_with:witnessed_by', 'regex:/\A[a-f0-9]{64}\z/i'],
        ]);

        return response()->json($service->recordAccountability($kit, $request->user(), $data), 201);
    }

    public function requestBlindBreak(Request $request, RtmsRandomization $randomization, RtmsService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:20', 'max:4000']]);

        return response()->json($service->requestBlindBreak($randomization, $request->user(), $data['reason']), 201);
    }

    public function approveBlindBreak(Request $request, BlindBreakRequest $blindBreak, RtmsService $service): JsonResponse
    {
        return response()->json($service->approveBlindBreak($blindBreak, $request->user()));
    }

    public function emergencyChallenge(Request $request, RtmsRandomization $randomization, RtmsService $service): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:1000']]);

        return response()->json($service->issueEmergencyUnblindChallenge(
            $randomization,
            $request->user(),
            $data['password'],
            $request->ip(),
        ))->withHeaders(['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }

    public function emergencyUnblind(Request $request, RtmsRandomization $randomization, RtmsService $service): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:1000'],
            'mfa_challenge_uuid' => ['nullable', 'uuid'],
            'mfa_code' => ['nullable', 'digits:6'],
            'reason' => ['required', 'string', 'min:20', 'max:4000'],
            'emergency_attestation' => ['required', 'accepted'],
        ]);

        return response()->json($service->emergencyUnblind(
            $randomization,
            $request->user(),
            $data,
            $request->ip(),
        ))->withHeaders(['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }

    public function reviewEmergencyUnblind(Request $request, EmergencyUnblindDisclosure $disclosure, RtmsService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accepted', 'follow_up_required'])],
            'notes' => ['required', 'string', 'min:20', 'max:4000'],
        ]);

        return response()->json($service->reviewEmergencyUnblind(
            $disclosure,
            $request->user(),
            $data['decision'],
            $data['notes'],
        ), 201);
    }
}
