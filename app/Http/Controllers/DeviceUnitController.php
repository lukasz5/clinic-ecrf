<?php

namespace App\Http\Controllers;

use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Services\Regulated\DeviceUnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceUnitController extends Controller
{
    public function store(Request $request, RegulatedDevice $device, DeviceUnitService $service): JsonResponse
    {
        $data = $request->validate([
            'unit_identifier' => ['required', 'string', 'max:200', Rule::unique('regulated_device_units')->where('study_id', $device->study_id)],
            'udi_pi' => ['nullable', 'string', 'max:300'],
            'serial_number' => ['nullable', 'string', 'max:200'],
            'lot_number' => ['nullable', 'string', 'max:200'],
            'batch_number' => ['nullable', 'string', 'max:200'],
            'role' => ['required', Rule::in(['investigational', 'comparator'])],
            'received_at' => ['required', 'date', 'before_or_equal:now'],
            'reason' => ['nullable', 'string', 'max:4000'],
            'condition_notes' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json($service->register($device, $request->user(), $data, $request), 201);
    }

    public function event(Request $request, RegulatedDeviceUnit $unit, DeviceUnitService $service): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in([
                'assigned', 'used', 'implanted', 'explanted', 'quarantined',
                'released', 'returned', 'destroyed', 'reconciled',
            ])],
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')
                ->where('study_id', $unit->study_id)->where('study_site_id', $unit->study_site_id)],
            'reason' => ['nullable', 'string', 'max:10000'],
            'condition_notes' => ['nullable', 'string', 'max:4000'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
            'witnessed_by' => ['nullable', 'integer', Rule::exists('study_memberships', 'user_id')
                ->where('study_id', $unit->study_id)->where('is_active', true)],
        ]);

        return response()->json($service->record($unit, $request->user(), $data, $request), 201);
    }
}
