<?php

namespace App\Services\Regulated;

use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyFollowup;
use App\Models\SafetyEvent;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\OperationalGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SafetyCaseService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly OperationalGate $operationalGate,
        private readonly RegulatedDeadlinePolicy $deadlines,
    ) {}

    public function create(SafetyEvent $event, User $actor, array $data): RegulatedSafetyCase
    {
        $event->loadMissing('subject.study.tenant', 'subject.site');
        $study = $event->subject->study;
        $this->access->assertScope($actor, $study, 'ctr_pv', RegulatedAccessService::PV_CASE, $event->subject->site);
        $this->operationalGate->assertSafetyAllowed($event->subject);
        $this->assertConsistent($event, $data);

        $awareness = CarbonImmutable::parse($data['sponsor_awareness_at'])->utc();
        $initialHours = $this->deadlines->safetyInitialHours(
            $data['classification'],
            (bool) $event->serious,
            $data['expectedness'],
        );
        $followUpHours = $this->deadlines->safetyFollowUpHours($data['classification']);
        $payload = [
            'event_id' => $event->id,
            'case_number' => $data['case_number'],
            'subject_key' => $event->subject->subject_key,
            'classification' => $data['classification'],
            'causality' => $data['causality'],
            'expectedness' => $data['expectedness'],
            'outcome' => $data['outcome'],
            'seriousness_criteria' => $data['seriousness_criteria'] ?? [],
            'sponsor_awareness_at' => $awareness->toIso8601String(),
            'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
            'initial_clock_hours' => $initialHours,
        ];

        return DB::transaction(function () use ($event, $actor, $data, $study, $awareness, $payload, $initialHours, $followUpHours): RegulatedSafetyCase {
            $case = RegulatedSafetyCase::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'safety_event_id' => $event->id,
                'subject_id' => $event->subject_id,
                'case_number' => $data['case_number'],
                'classification' => $data['classification'],
                'causality' => $data['causality'],
                'expectedness' => $data['expectedness'],
                'outcome' => $data['outcome'],
                'seriousness_criteria' => $data['seriousness_criteria'] ?? [],
                'sponsor_awareness_at' => $awareness,
                'initial_due_at' => $awareness->copy()->addHours($initialHours),
                'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
                'next_follow_up_due_at' => $awareness->copy()->addHours($followUpHours),
                'status' => 'open',
                'version' => 1,
                'initial_snapshot' => $payload,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'created_by' => $actor->id,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'pv.case_created', $case, [
                'case_number' => $case->case_number,
                'classification' => $case->classification,
                'initial_due_at' => $case->initial_due_at->toIso8601String(),
                'deadline_policy_version' => $case->deadline_policy_version,
            ], 'Sponsor safety workflow clock started');

            return $case;
        }, 3);
    }

    public function finalizeInitial(RegulatedSafetyCase $case, User $actor): RegulatedSafetyCase
    {
        $case->loadMissing('study.tenant', 'event.subject.site');
        $this->access->assertScope($actor, $case->study, 'ctr_pv', RegulatedAccessService::PV_CASE, $case->event->subject->site);
        $this->operationalGate->assertSafetyAllowed($case->event->subject);
        if ($case->initial_finalized_at !== null) {
            throw ValidationException::withMessages(['status' => 'Raport initial został już sfinalizowany.']);
        }

        $case->update(['initial_finalized_at' => now(), 'finalized_by' => $actor->id, 'status' => 'follow_up']);
        $this->audit->record($case->study->tenant, $case->study, $actor, 'pv.initial_finalized', $case, [
            'due_at' => $case->initial_due_at->toIso8601String(),
            'finalized_at' => $case->initial_finalized_at->toIso8601String(),
            'overdue' => $case->initial_finalized_at->gt($case->initial_due_at),
        ], 'Initial report finalized; transmission remains a separate controlled action');

        return $case;
    }

    public function followUp(RegulatedSafetyCase $case, User $actor, array $data): RegulatedSafetyFollowup
    {
        $case->loadMissing('study.tenant', 'event.subject.site');
        $this->access->assertScope($actor, $case->study, 'ctr_pv', RegulatedAccessService::PV_CASE, $case->event->subject->site);
        $this->operationalGate->assertSafetyAllowed($case->event->subject);
        if ($case->initial_finalized_at === null || $case->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'Follow-up wymaga sfinalizowanego initial i otwartej sprawy.']);
        }

        return DB::transaction(function () use ($case, $actor, $data): RegulatedSafetyFollowup {
            $locked = RegulatedSafetyCase::query()->lockForUpdate()->findOrFail($case->id);
            $sequence = ((int) $locked->followups()->max('sequence')) + 1;
            $received = CarbonImmutable::parse($data['information_received_at'])->utc();
            $followUpHours = $this->deadlines->safetyFollowUpHours($locked->classification);
            $payload = [
                'case_number' => $locked->case_number, 'sequence' => $sequence,
                'information_received_at' => $received->toIso8601String(), 'narrative' => $data['narrative'],
                'causality' => $data['causality'], 'expectedness' => $data['expectedness'], 'outcome' => $data['outcome'],
                'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
                'follow_up_clock_hours' => $followUpHours,
            ];
            $followup = $locked->followups()->create([
                'uuid' => (string) Str::uuid(), 'sequence' => $sequence,
                'information_received_at' => $received, 'narrative' => $data['narrative'],
                'causality' => $data['causality'], 'expectedness' => $data['expectedness'],
                'outcome' => $data['outcome'], 'source_references' => $data['source_references'] ?? [],
                'due_at' => $received->copy()->addHours($followUpHours),
                'deadline_policy_version' => RegulatedDeadlinePolicy::VERSION,
                'finalized_at' => now(), 'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'entered_by' => $actor->id, 'finalized_by' => $actor->id,
            ]);
            $locked->update([
                'causality' => $data['causality'], 'expectedness' => $data['expectedness'],
                'outcome' => $data['outcome'], 'last_follow_up_at' => now(),
                'next_follow_up_due_at' => $received->copy()->addHours($followUpHours),
                'version' => $locked->version + 1,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'pv.follow_up_finalized', $followup, [
                'case_number' => $locked->case_number, 'sequence' => $sequence,
                'due_at' => $followup->due_at->toIso8601String(),
                'deadline_policy_version' => $followup->deadline_policy_version,
            ], 'Safety follow-up finalized');

            return $followup;
        }, 3);
    }

    private function assertConsistent(SafetyEvent $event, array $data): void
    {
        if ($data['classification'] === 'sae' && ! $event->serious) {
            throw ValidationException::withMessages(['classification' => 'SAE wymaga zdarzenia oznaczonego jako serious.']);
        }
        if ($event->serious && empty($data['seriousness_criteria'])) {
            throw ValidationException::withMessages(['seriousness_criteria' => 'Poważna sprawa wymaga kryteriów powagi.']);
        }
    }
}
