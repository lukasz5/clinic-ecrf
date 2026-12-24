<?php

namespace App\Http\Controllers;

use App\Models\RtmsDesign;
use App\Models\RtmsSchedule;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Regulated\RtmsScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class RtmsScheduleController extends Controller
{
    public function design(Request $request, Study $study, RtmsScheduleService $service): JsonResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'min:10', 'max:4000'],
            'strata_codes' => ['required', 'array', 'min:1', 'max:100'],
            'strata_codes.*' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.:-]+$/'],
        ]);

        return response()->json($service->createDesign($study, $request->user(), $data), 201);
    }

    public function approveDesign(Request $request, RtmsDesign $design, RtmsScheduleService $service): JsonResponse
    {
        return response()->json($service->approveDesign($design, $request->user()));
    }

    public function schedule(Request $request, RtmsDesign $design, RtmsScheduleService $service): JsonResponse
    {
        $data = $request->validate([
            'source_name' => ['required', 'string', 'max:255'],
            'statistician_identifier' => ['required', 'string', 'max:255'],
            'signing_key_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'detached_signature' => ['required', 'string', 'max:1000'],
            'schedule_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/i'],
            'rows' => ['required', 'array', 'min:1', 'max:100000'],
            'rows.*.sequence' => ['required', 'integer', 'min:1'],
            'rows.*.stratum_code' => ['required', 'string', 'max:120'],
            'rows.*.allocation_code' => ['required', 'string', 'max:150'],
            'rows.*.treatment_arm' => ['required', 'string', 'max:500'],
        ]);

        return response()->json($service->importSchedule($design, $request->user(), $data), 201);
    }

    public function approveSchedule(Request $request, RtmsSchedule $schedule, RtmsScheduleService $service): JsonResponse
    {
        return response()->json($service->approveSchedule($schedule, $request->user()));
    }

    public function allocate(Request $request, Subject $subject, RtmsScheduleService $service): JsonResponse
    {
        $data = $request->validate([
            'stratum_code' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'witnessed_by' => ['required', 'integer', Rule::exists('users', 'id')],
            'witness_evidence_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/i'],
        ]);

        return response()->json($service->allocate($subject, $request->user(), $data), 201);
    }
}
