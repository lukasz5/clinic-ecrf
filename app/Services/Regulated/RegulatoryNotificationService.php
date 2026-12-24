<?php

namespace App\Services\Regulated;

use App\Enums\StudyRole;
use App\Models\RegulatoryClockEvent;
use App\Models\RegulatoryNotification;
use App\Models\RegulatorySubmissionReceipt;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegulatoryNotificationService
{
    private const ESCALATION_RANK = ['warning' => 1, 'urgent' => 2, 'critical' => 3];

    public function __construct(
        private readonly CtrRegulatoryDeadlinePolicy $deadlines,
        private readonly AuditTrailService $audit,
        private readonly RegulatedAccessService $access,
    ) {}

    public function create(Study $study, User $actor, array $data): RegulatoryNotification
    {
        $this->assertRegulatoryActor($actor, $study);
        $owner = User::query()->where('tenant_id', $study->tenant_id)->findOrFail($data['owner_id']);
        $this->assertRegulatoryActor($owner, $study);
        $startedAt = CarbonImmutable::parse($data['clock_started_at'])->utc();
        $resolved = $this->deadlines->resolve(
            $data['notification_type'],
            $startedAt,
            $data['deadline_at'] ?? null,
        );

        return DB::transaction(function () use ($study, $actor, $owner, $data, $startedAt, $resolved): RegulatoryNotification {
            $notification = RegulatoryNotification::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'reference_number' => $data['reference_number'],
                'notification_type' => $data['notification_type'],
                'summary' => $data['summary'],
                'clock_started_at' => $startedAt,
                'deadline_at' => $resolved['deadline'],
                'deadline_policy_version' => CtrRegulatoryDeadlinePolicy::VERSION,
                'deadline_policy_snapshot' => $resolved['snapshot'],
                'owner_id' => $owner->id,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'ctr.notification_created', $notification, [
                'reference_number' => $notification->reference_number,
                'notification_type' => $notification->notification_type,
                'owner_id' => $notification->owner_id,
                'deadline_at' => $notification->deadline_at->toIso8601String(),
                'deadline_policy_version' => $notification->deadline_policy_version,
                'automatic_submission' => false,
            ], 'CTIS companion clock created; no external submission');

            return $notification;
        }, 3);
    }

    public function acknowledge(RegulatoryNotification $notification, User $actor, string $notes): RegulatoryClockEvent
    {
        $notification->loadMissing('study.tenant');
        if ($notification->owner_id !== $actor->id) {
            abort(403, 'Tylko przypisany owner może potwierdzić przyjęcie obowiązku.');
        }
        $this->assertRegulatoryActor($actor, $notification->study);

        return DB::transaction(function () use ($notification, $actor, $notes): RegulatoryClockEvent {
            $locked = RegulatoryNotification::query()->lockForUpdate()->findOrFail($notification->id);
            $locked->loadMissing('study.tenant');
            if ($locked->status === 'accepted'
                || $locked->clockEvents()->where('event_type', 'owner_acknowledged')->exists()) {
                throw ValidationException::withMessages(['acknowledgement' => 'Obowiązek został już potwierdzony albo zamknięty.']);
            }
            $event = $this->clockEvent($locked, 'owner_acknowledged', null, $notes, $actor);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ctr.notification_owner_acknowledged', $event, [
                'reference_number' => $locked->reference_number,
                'deadline_at' => $locked->deadline_at->toIso8601String(),
                'clock_event_sha256' => $event->payload_sha256,
            ], 'Assigned owner acknowledged the regulatory work item');

            return $event;
        }, 3);
    }

    public function escalate(RegulatoryNotification $notification, User $actor, string $level, string $notes): RegulatoryClockEvent
    {
        $notification->loadMissing('study.tenant');
        $this->assertRegulatoryActor($actor, $notification->study);

        return DB::transaction(function () use ($notification, $actor, $level, $notes): RegulatoryClockEvent {
            $locked = RegulatoryNotification::query()->lockForUpdate()->findOrFail($notification->id);
            $locked->loadMissing('study.tenant');
            if ($locked->status === 'accepted') {
                throw ValidationException::withMessages(['status' => 'Zaakceptowane zgłoszenie nie może być dalej eskalowane.']);
            }
            $previous = $locked->clockEvents()->where('event_type', 'escalated')->latest('sequence')->first();
            if ($previous && self::ESCALATION_RANK[$level] <= self::ESCALATION_RANK[$previous->escalation_level]) {
                throw ValidationException::withMessages(['escalation_level' => 'Poziom eskalacji musi rosnąć.']);
            }
            $event = $this->clockEvent($locked, 'escalated', $level, $notes, $actor);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ctr.notification_escalated', $event, [
                'reference_number' => $locked->reference_number,
                'escalation_level' => $level,
                'deadline_at' => $locked->deadline_at->toIso8601String(),
                'overdue' => now()->greaterThan($locked->deadline_at),
                'clock_event_sha256' => $event->payload_sha256,
            ], 'Manual escalation recorded in the CTIS companion');

            return $event;
        }, 3);
    }

    public function preparePackage(RegulatoryNotification $notification, User $actor, array $content): RegulatoryNotification
    {
        $notification->loadMissing('study.tenant');
        $this->assertRegulatoryActor($actor, $notification->study);

        return DB::transaction(function () use ($notification, $actor, $content): RegulatoryNotification {
            $locked = RegulatoryNotification::query()->lockForUpdate()->findOrFail($notification->id);
            $locked->loadMissing('study.tenant');
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Pakiet można przygotować wyłącznie dla otwartego obowiązku.']);
            }
            $preparedAt = CarbonImmutable::now('UTC');
            $package = [
                'companion' => 'manual_CTIS_submission_evidence',
                'notification_uuid' => $locked->uuid,
                'reference_number' => $locked->reference_number,
                'notification_type' => $locked->notification_type,
                'deadline_policy_version' => $locked->deadline_policy_version,
                'deadline_policy_snapshot' => $locked->deadline_policy_snapshot,
                'content' => $content,
                'prepared_at' => $preparedAt->toIso8601String(),
                'automatic_submission' => false,
            ];
            $locked->update([
                'status' => 'prepared',
                'package_payload' => $package,
                'package_sha256' => hash('sha256', CanonicalJson::encode($package)),
                'package_prepared_by' => $actor->id,
                'package_prepared_at' => $preparedAt,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ctr.notification_package_prepared', $locked, [
                'reference_number' => $locked->reference_number,
                'package_sha256' => $locked->package_sha256,
                'automatic_submission' => false,
            ], 'Manual CTIS package prepared for independent approval');

            return $locked->fresh();
        }, 3);
    }

    public function approvePackage(RegulatoryNotification $notification, User $actor): RegulatoryNotification
    {
        $notification->loadMissing('study.tenant');
        $this->assertRegulatoryActor($actor, $notification->study);

        return DB::transaction(function () use ($notification, $actor): RegulatoryNotification {
            $locked = RegulatoryNotification::query()->lockForUpdate()->findOrFail($notification->id);
            $locked->loadMissing('study.tenant');
            if ($locked->status !== 'prepared' || $locked->package_prepared_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Pakiet wymaga niezależnego zatwierdzającego.']);
            }
            if (! is_array($locked->package_payload)
                || ! hash_equals($locked->package_sha256, hash('sha256', CanonicalJson::encode($locked->package_payload)))) {
                throw ValidationException::withMessages(['package' => 'Integralność pakietu CTIS jest nieprawidłowa.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ctr.notification_package_approved', $locked, [
                'reference_number' => $locked->reference_number,
                'package_sha256' => $locked->package_sha256,
            ], 'Independent approval; manual CTIS submission remains outstanding');

            return $locked->fresh();
        }, 3);
    }

    public function recordManualReceipt(RegulatoryNotification $notification, User $actor, array $data): RegulatoryNotification
    {
        $notification->loadMissing('study.tenant');
        $this->assertRegulatoryActor($actor, $notification->study);

        return DB::transaction(function () use ($notification, $actor, $data): RegulatoryNotification {
            $locked = RegulatoryNotification::query()->lockForUpdate()->findOrFail($notification->id);
            $locked->loadMissing('study.tenant');
            if ($locked->status !== 'approved' || $locked->receipt()->exists()) {
                throw ValidationException::withMessages(['status' => 'Receipt można zapisać jeden raz po niezależnym zatwierdzeniu pakietu.']);
            }
            $submittedAt = CarbonImmutable::parse($data['submitted_at'])->utc();
            $recordedAt = CarbonImmutable::now('UTC');
            $document = [
                'notification_uuid' => $locked->uuid,
                'reference_number' => $locked->reference_number,
                'submission_channel' => 'ctis_manual',
                'external_reference' => $data['external_reference'],
                'submitted_at' => $submittedAt->toIso8601String(),
                'package_sha256' => $locked->package_sha256,
                'receipt_evidence' => $data['receipt_evidence'],
                'recorded_at' => $recordedAt->toIso8601String(),
            ];
            $receipt = RegulatorySubmissionReceipt::query()->create([
                'uuid' => (string) Str::uuid(),
                'notification_id' => $locked->id,
                'submission_channel' => 'ctis_manual',
                'external_reference' => $data['external_reference'],
                'submitted_at' => $submittedAt,
                'receipt_payload' => $data['receipt_evidence'],
                'receipt_sha256' => hash('sha256', CanonicalJson::encode($document)),
                'recorded_by' => $actor->id,
                'recorded_at' => $recordedAt,
            ]);
            $locked->update(['status' => 'accepted', 'accepted_at' => $recordedAt]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ctr.notification_manual_receipt_recorded', $receipt, [
                'reference_number' => $locked->reference_number,
                'submission_channel' => 'ctis_manual',
                'package_sha256' => $locked->package_sha256,
                'receipt_sha256' => $receipt->receipt_sha256,
                'accepted_at' => $recordedAt->toIso8601String(),
            ], 'Manual CTIS submission receipt recorded; no API transmission claimed');

            return $locked->fresh();
        }, 3);
    }

    private function clockEvent(
        RegulatoryNotification $notification,
        string $type,
        ?string $level,
        string $notes,
        User $actor,
    ): RegulatoryClockEvent {
        $sequence = ((int) $notification->clockEvents()->max('sequence')) + 1;
        $occurredAt = CarbonImmutable::now('UTC');
        $payload = [
            'notification_uuid' => $notification->uuid,
            'sequence' => $sequence,
            'event_type' => $type,
            'escalation_level' => $level,
            'notes' => $notes,
            'actor_id' => $actor->id,
            'occurred_at' => $occurredAt->toIso8601String(),
        ];

        return RegulatoryClockEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'notification_id' => $notification->id,
            'sequence' => $sequence,
            'event_type' => $type,
            'escalation_level' => $level,
            'notes' => $notes,
            'actor_id' => $actor->id,
            'occurred_at' => $occurredAt,
            'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
        ]);
    }

    private function assertRegulatoryActor(User $actor, Study $study): StudyMembership
    {
        $this->access->assertFeature($study, 'ctr_pv');
        abort_unless($actor->tenant_id === $study->tenant_id, 403, 'Użytkownik nie należy do sponsora badania.');
        $membership = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $actor->id)
            ->whereNull('study_site_id')
            ->where('is_active', true)
            ->whereIn('role', [StudyRole::SponsorAdmin->value, StudyRole::SafetyOfficer->value])
            ->first();
        abort_unless(
            $membership && $membership->hasCurrentTraining() && $membership->hasCurrentAccessReview(),
            403,
            'CTIS companion wymaga globalnej roli Sponsor Admin lub Safety Officer, szkolenia i aktualnego access review.',
        );

        return $membership;
    }
}
