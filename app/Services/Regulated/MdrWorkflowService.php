<?php

namespace App\Services\Regulated;

use App\Models\DeviceIncident;
use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedDeviceUnitEvent;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MdrWorkflowService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly RegulatedDeadlinePolicy $deadlines,
        private readonly RegulatedExecutionGate $executionGate,
        private readonly DeviceUnitService $deviceUnits,
    ) {}

    public function registerDevice(Study $study, User $actor, array $data): RegulatedDevice
    {
        $site = isset($data['study_site_id'])
            ? StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id'])
            : null;
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $device = RegulatedDevice::query()->create([
            ...$data, 'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'status' => 'active', 'registered_by' => $actor->id,
        ]);
        $study->loadMissing('tenant');
        $this->audit->record($study->tenant, $study, $actor, 'mdr.device_registered', $device, [
            'device_identifier' => $device->device_identifier, 'udi_di' => $device->udi_di, 'site_id' => $device->study_site_id,
            'manufacturer' => $device->manufacturer, 'risk_class' => $device->risk_class,
        ], 'Controlled study device registry');

        return $device;
    }

    public function reportIncident(RegulatedDevice $device, ?Subject $subject, User $actor, array $data): DeviceIncident
    {
        $study = Study::query()->with('tenant')->findOrFail($device->study_id);
        if ($subject && ($subject->study_id !== $study->id
            || ($device->study_site_id !== null && $device->study_site_id !== $subject->study_site_id))) {
            abort(404);
        }
        $site = $subject?->site;
        if (! $site && $device->study_site_id !== null) {
            $site = StudySite::query()->where('study_id', $study->id)->findOrFail($device->study_site_id);
        }
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $release = $this->executionGate->active($study, 'cip');
        $awareness = CarbonImmutable::parse($data['awareness_at'])->utc();
        if ($awareness->lt(CarbonImmutable::parse($data['occurred_at'])->utc())) {
            throw ValidationException::withMessages(['awareness_at' => 'Czas świadomości sponsora nie może poprzedzać zdarzenia.']);
        }
        $vigilanceHours = $this->deadlines->mdrVigilanceHours(
            $data['reportability'],
            $data['type'],
            (bool) $data['serious'],
            $data['severity'],
        );

        $incident = DeviceIncident::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'device_id' => $device->id,
            'study_site_id' => $device->study_site_id,
            'execution_release_id' => $release->id,
            'subject_id' => $subject?->id, 'incident_number' => $data['incident_number'],
            'type' => $data['type'], 'description' => $data['description'], 'severity' => $data['severity'],
            'serious' => $data['serious'], 'causality' => $data['causality'] ?? null,
            'reportability' => $data['reportability'], 'occurred_at' => $data['occurred_at'],
            'awareness_at' => $awareness,
            'vigilance_due_at' => $vigilanceHours === null ? null : $awareness->copy()->addHours($vigilanceHours),
            'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
            'status' => 'open', 'reported_by' => $actor->id,
        ]);
        $this->audit->record($study->tenant, $study, $actor, 'mdr.incident_reported', $incident, [
            'incident_number' => $incident->incident_number, 'device_identifier' => $device->device_identifier,
            'type' => $incident->type, 'serious' => $incident->serious,
            'reportability' => $incident->reportability, 'vigilance_due_at' => $incident->vigilance_due_at?->toIso8601String(),
            'deadline_policy_version' => $incident->deadline_policy_version,
            'execution_release_uuid' => $release->uuid,
        ], 'MDR vigilance assessment recorded; no autonomous authority submission');

        return $incident;
    }

    public function recordAccountability(RegulatedDevice $device, User $actor, array $data): RegulatedDeviceUnitEvent
    {
        $study = Study::query()->with('tenant')->findOrFail($device->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id']);
        if ($device->study_site_id !== null && $device->study_site_id !== $site->id) {
            throw ValidationException::withMessages(['study_site_id' => 'Ośrodek urządzenia, jednostki i uczestnika musi być zgodny.']);
        }
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $this->executionGate->active($study, 'cip');
        if ($data['action'] === 'received') {
            throw ValidationException::withMessages([
                'action' => 'Odbiór jednostki wymaga jej rejestracji w fizycznym ledgerze endpointem /devices/{device}/units.',
            ]);
        }
        $unit = RegulatedDeviceUnit::query()
            ->where('device_id', $device->id)
            ->where('study_id', $study->id)
            ->where('study_site_id', $site->id)
            ->where('unit_identifier', $data['unit_identifier'])
            ->first();
        if (! $unit) {
            throw ValidationException::withMessages([
                'unit_identifier' => 'Nieznana jednostka. Legacy accountability nie może ominąć fizycznego device-unit ledger.',
            ]);
        }

        return $this->deviceUnits->record($unit, $actor, [
            'action' => $data['action'],
            'subject_id' => $data['subject_id'] ?? null,
            'reason' => $data['reason'] ?? $data['condition_notes'] ?? null,
            'condition_notes' => $data['condition_notes'] ?? null,
            'occurred_at' => $data['occurred_at'],
            'witnessed_by' => $data['witnessed_by'] ?? null,
        ]);
    }
}
