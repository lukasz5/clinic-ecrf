<?php

namespace App\Http\Controllers;

use App\Models\RegulatedDevice;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Regulated\MdrWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MdrWorkflowController extends Controller
{
    public function registerDevice(Request $request, Study $study, MdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['required', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'device_identifier' => ['required', 'string', 'max:150', Rule::unique('regulated_devices')->where('study_id', $study->id)],
            'udi_di' => ['nullable', 'string', 'max:200'], 'name' => ['required', 'string', 'max:300'],
            'model' => ['nullable', 'string', 'max:200'], 'version' => ['nullable', 'string', 'max:100'],
            'manufacturer' => ['required', 'string', 'max:300'],
            'risk_class' => ['nullable', Rule::in(['I', 'IIa', 'IIb', 'III'])],
        ]);

        return response()->json($service->registerDevice($study, $request->user(), $data), 201);
    }

    public function reportIncident(Request $request, RegulatedDevice $device, MdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')->where('study_id', $device->study_id)],
            'incident_number' => ['required', 'string', 'max:100', Rule::unique('regulated_device_incidents')->where('study_id', $device->study_id)],
            'type' => ['required', Rule::in(['device_deficiency', 'adverse_device_effect', 'serious_adverse_device_effect', 'malfunction', 'use_error'])],
            'description' => ['required', 'string', 'max:30000'], 'severity' => ['required', Rule::in(['mild', 'moderate', 'severe', 'fatal'])],
            'serious' => ['required', 'boolean'], 'causality' => ['nullable', Rule::in(['not_related', 'possible', 'probable', 'causal'])],
            'reportability' => ['required', Rule::in(['pending_assessment', 'not_reportable', 'reportable'])],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'], 'awareness_at' => ['required', 'date', 'before_or_equal:now'],
        ]);
        $subject = isset($data['subject_id']) ? Subject::query()->findOrFail($data['subject_id']) : null;

        return response()->json($service->reportIncident($device, $subject, $request->user(), $data), 201);
    }

    public function accountability(Request $request, RegulatedDevice $device, MdrWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'study_site_id' => ['required', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $device->study_id)],
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')->where('study_id', $device->study_id)],
            'unit_identifier' => ['required', 'string', 'max:200'],
            'action' => ['required', Rule::in(['received', 'assigned', 'used', 'explanted', 'quarantined', 'released', 'returned', 'destroyed'])],
            'reason' => ['nullable', 'string', 'max:4000'],
            'condition_notes' => ['nullable', 'string', 'max:4000'],
            'witnessed_by' => ['nullable', 'integer', Rule::exists('users', 'id')->whereNot('id', $request->user()->id)],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        return response()->json($service->recordAccountability($device, $request->user(), $data), 201);
    }
}
