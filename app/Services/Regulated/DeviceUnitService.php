<?php

namespace App\Services\Regulated;

use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedDeviceUnitEvent;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeviceUnitService
{
    private const TRANSITIONS = [
        'received' => ['assigned', 'quarantined', 'returned', 'destroyed', 'reconciled'],
        'assigned' => ['used', 'implanted', 'quarantined', 'returned'],
        'used' => ['implanted', 'explanted', 'quarantined', 'returned'],
        'implanted' => ['explanted'],
        'explanted' => ['quarantined', 'returned', 'destroyed'],
        'quarantined' => ['released', 'returned', 'destroyed'],
        'released' => ['assigned', 'used', 'returned'],
        'returned' => ['destroyed', 'reconciled'],
        'destroyed' => [],
        'reconciled' => [],
    ];

    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly RegulatedExecutionGate $executionGate,
        private readonly AuditTrailService $audit,
    ) {}

    public function register(RegulatedDevice $device, User $actor, array $data, ?Request $request = null): RegulatedDeviceUnit
    {
        $study = Study::query()->with('tenant')->findOrFail($device->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($device->study_site_id);
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $release = $this->executionGate->active($study, 'cip');
        if (! collect(['udi_pi', 'serial_number', 'lot_number', 'batch_number'])
            ->contains(fn (string $field): bool => filled($data[$field] ?? null))) {
            throw ValidationException::withMessages(['identity' => 'Jednostka wymaga UDI-PI, numeru seryjnego, lotu albo batchu.']);
        }

        return DB::transaction(function () use ($device, $actor, $data, $request, $study, $site, $release): RegulatedDeviceUnit {
            RegulatedDevice::query()->lockForUpdate()->findOrFail($device->id);
            $unit = RegulatedDeviceUnit::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'device_id' => $device->id,
                'study_site_id' => $site->id,
                'execution_release_id' => $release->id,
                'unit_identifier' => $data['unit_identifier'],
                'udi_pi' => $data['udi_pi'] ?? null,
                'serial_number' => $data['serial_number'] ?? null,
                'lot_number' => $data['lot_number'] ?? null,
                'batch_number' => $data['batch_number'] ?? null,
                'role' => $data['role'],
                'status' => 'received',
                'event_sequence' => 0,
                'ledger_hash' => str_repeat('0', 64),
                'registered_by' => $actor->id,
                'registered_at' => $data['received_at'],
            ]);
            $event = $this->appendEvent($unit, $release->id, $actor, [
                'action' => 'received',
                'subject_id' => null,
                'reason' => $data['reason'] ?? null,
                'condition_notes' => $data['condition_notes'] ?? null,
                'occurred_at' => $data['received_at'],
                'witnessed_by' => null,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.device_unit_registered', $unit, [
                'unit_uuid' => $unit->uuid,
                'device_identifier' => $device->device_identifier,
                'role' => $unit->role,
                'execution_release_uuid' => $release->uuid,
                'event_hash' => $event->event_hash,
            ], 'Physical device unit received under active CIP execution release', $request);

            return $unit->fresh();
        }, 3);
    }

    public function record(RegulatedDeviceUnit $unit, User $actor, array $data, ?Request $request = null): RegulatedDeviceUnitEvent
    {
        $study = Study::query()->with('tenant')->findOrFail($unit->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($unit->study_site_id);
        $this->access->assertScope($actor, $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE, $site);
        $release = $this->executionGate->active($study, 'cip');
        $subject = isset($data['subject_id'])
            ? Subject::query()->where('study_id', $study->id)->where('study_site_id', $site->id)->findOrFail($data['subject_id'])
            : null;

        return DB::transaction(function () use ($unit, $actor, $data, $request, $study, $release, $subject): RegulatedDeviceUnitEvent {
            $locked = RegulatedDeviceUnit::query()->lockForUpdate()->findOrFail($unit->id);
            $target = $data['action'];
            if (! in_array($target, self::TRANSITIONS[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages(['action' => "Niedozwolony lifecycle jednostki: {$locked->status} -> {$target}."]);
            }
            $last = $locked->events()->latest('sequence')->lockForUpdate()->firstOrFail();
            $occurredAt = CarbonImmutable::parse($data['occurred_at'])->utc();
            if ($occurredAt->lt($last->occurred_at)) {
                throw ValidationException::withMessages(['occurred_at' => 'Czas device accountability musi być monotoniczny.']);
            }
            if (in_array($target, ['assigned', 'used', 'implanted', 'explanted'], true) && $subject === null) {
                throw ValidationException::withMessages(['subject_id' => 'Ta czynność wymaga uczestnika z ośrodka jednostki.']);
            }
            if ($locked->current_subject_id !== null
                && in_array($target, ['used', 'implanted', 'explanted'], true)
                && $locked->current_subject_id !== $subject?->id) {
                throw ValidationException::withMessages(['subject_id' => 'Jednostka pozostaje związana z tym samym uczestnikiem.']);
            }
            if (in_array($target, ['quarantined', 'released', 'destroyed', 'reconciled'], true)
                && blank($data['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'Ta czynność wymaga uzasadnienia.']);
            }
            if ($target === 'destroyed' && empty($data['witnessed_by'])) {
                throw ValidationException::withMessages(['witnessed_by' => 'Zniszczenie wymaga świadka.']);
            }
            if (! empty($data['witnessed_by']) && (int) $data['witnessed_by'] === $actor->id) {
                throw ValidationException::withMessages(['witnessed_by' => 'Świadek musi być inną osobą.']);
            }

            $event = $this->appendEvent($locked, $release->id, $actor, [
                ...$data,
                'subject_id' => $subject?->id,
            ], $last);
            $clearSubject = in_array($target, ['returned', 'destroyed', 'reconciled'], true);
            $locked->update([
                'status' => $target,
                'current_subject_id' => $clearSubject ? null : ($subject?->id ?? $locked->current_subject_id),
                'event_sequence' => $event->sequence,
                'ledger_hash' => $event->event_hash,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'mdr.device_unit_transition', $event, [
                'unit_uuid' => $locked->uuid,
                'from' => $last->action,
                'to' => $target,
                'sequence' => $event->sequence,
                'event_hash' => $event->event_hash,
                'execution_release_uuid' => $release->uuid,
            ], $data['reason'] ?? 'Controlled physical device lifecycle transition', $request);

            return $event;
        }, 3);
    }

    private function appendEvent(
        RegulatedDeviceUnit $unit,
        int $executionReleaseId,
        User $actor,
        array $data,
        ?RegulatedDeviceUnitEvent $previous = null,
    ): RegulatedDeviceUnitEvent {
        $uuid = (string) Str::uuid();
        $document = [
            'uuid' => $uuid,
            'device_unit_id' => $unit->id,
            'study_id' => $unit->study_id,
            'study_site_id' => $unit->study_site_id,
            'execution_release_id' => $executionReleaseId,
            'subject_id' => $data['subject_id'] ?? null,
            'sequence' => ($previous?->sequence ?? 0) + 1,
            'action' => $data['action'],
            'reason_sha256' => hash('sha256', (string) ($data['reason'] ?? '')),
            'condition_notes_sha256' => hash('sha256', (string) ($data['condition_notes'] ?? '')),
            'occurred_at' => CarbonImmutable::parse($data['occurred_at'])->utc()->toIso8601String(),
            'recorded_by' => $actor->id,
            'witnessed_by' => isset($data['witnessed_by']) ? (int) $data['witnessed_by'] : null,
            'previous_hash' => $previous?->event_hash,
        ];
        $event = RegulatedDeviceUnitEvent::query()->create([
            ...$document,
            'reason' => $data['reason'] ?? null,
            'condition_notes' => $data['condition_notes'] ?? null,
            'event_hash' => hash('sha256', CanonicalJson::encode($document)),
        ]);
        if ($previous === null) {
            $unit->update([
                'event_sequence' => $event->sequence,
                'ledger_hash' => $event->event_hash,
            ]);
        }

        return $event;
    }
}
