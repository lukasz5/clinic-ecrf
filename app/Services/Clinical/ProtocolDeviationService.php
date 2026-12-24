<?php

namespace App\Services\Clinical;

use App\Models\ProtocolDeviation;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProtocolDeviationService
{
    private const TRANSITIONS = [
        'open' => ['triaged', 'in_progress', 'closed'],
        'triaged' => ['in_progress', 'closed'],
        'in_progress' => ['awaiting_verification', 'resolved'],
        'awaiting_verification' => ['in_progress', 'resolved'],
        'resolved' => ['in_progress', 'closed'],
        'closed' => [],
    ];

    public function __construct(private readonly AuditTrailService $audit) {}

    public function create(Study $study, array $data, User $actor, Request $request): ProtocolDeviation
    {
        return DB::transaction(function () use ($study, $data, $actor, $request): ProtocolDeviation {
            $study = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $study->loadMissing('tenant');
            [$siteId, $subjectId] = $this->validateScope($study, $data['study_site_id'] ?? null, $data['subject_id'] ?? null);
            $this->validateAssignee($study, $data['assigned_to'] ?? null);
            if ($data['priority'] === 'critical' && empty($data['due_at'])) {
                throw ValidationException::withMessages(['due_at' => 'Odchylenie krytyczne wymaga terminu działania.']);
            }

            $next = ((int) $study->protocolDeviations()->max('id')) + 1;
            $deviation = $study->protocolDeviations()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'study_site_id' => $siteId,
                'subject_id' => $subjectId,
                'deviation_number' => 'DEV-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT),
                'status' => 'open',
                'reported_by' => $actor->id,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'protocol_deviation.reported', $deviation, [
                'deviation_number' => $deviation->deviation_number,
                'priority' => $deviation->priority,
                'category' => $deviation->category,
                'study_site_id' => $siteId,
                'subject_id' => $subjectId,
                'assigned_to' => $deviation->assigned_to,
                'due_at' => $deviation->due_at?->toIso8601String(),
            ], 'Protocol deviation reported', $request);

            return $deviation->fresh();
        }, 3);
    }

    public function update(ProtocolDeviation $deviation, array $data, User $actor, Request $request): ProtocolDeviation
    {
        return DB::transaction(function () use ($deviation, $data, $actor, $request): ProtocolDeviation {
            $locked = ProtocolDeviation::query()->whereKey($deviation->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant');
            if ($locked->status === 'closed') {
                throw ValidationException::withMessages([
                    'status' => 'Zamknięte odchylenie jest niezmienne. Korekta wymaga nowego, powiązanego rekordu.',
                ]);
            }
            $targetStatus = $data['status'] ?? $locked->status;
            if ($targetStatus !== $locked->status && ! in_array($targetStatus, self::TRANSITIONS[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Niedozwolone przejście statusu '.$locked->status.' → '.$targetStatus.'.',
                ]);
            }
            $this->validateAssignee($locked->study, $data['assigned_to'] ?? $locked->assigned_to);
            if (($data['priority'] ?? $locked->priority) === 'critical' && empty($data['due_at']) && $locked->due_at === null) {
                throw ValidationException::withMessages(['due_at' => 'Odchylenie krytyczne wymaga terminu działania.']);
            }
            if (in_array($targetStatus, ['resolved', 'closed'], true) && trim((string) ($data['resolution_notes'] ?? $locked->resolution_notes)) === '') {
                throw ValidationException::withMessages(['resolution_notes' => 'Rozwiązanie lub zamknięcie wymaga opisu weryfikowalnego rezultatu.']);
            }

            $before = [
                'status' => $locked->status,
                'priority' => $locked->priority,
                'assigned_to' => $locked->assigned_to,
                'due_at' => $locked->due_at?->toIso8601String(),
            ];
            $changes = array_filter([
                'priority' => $data['priority'] ?? null,
                'status' => $data['status'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                'assigned_to' => array_key_exists('assigned_to', $data) ? $data['assigned_to'] : null,
                'corrective_action' => $data['corrective_action'] ?? null,
                'resolution_notes' => $data['resolution_notes'] ?? null,
            ], fn ($value, $key) => array_key_exists($key, $data), ARRAY_FILTER_USE_BOTH);
            if ($targetStatus === 'resolved' && $locked->resolved_at === null) {
                $changes['resolved_at'] = now();
            }
            if ($targetStatus === 'closed' && $locked->closed_at === null) {
                $changes['closed_at'] = now();
            }
            if ($targetStatus === 'in_progress' && $locked->status === 'resolved') {
                $changes['resolved_at'] = null;
            }
            $locked->update($changes);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'protocol_deviation.updated', $locked, [
                'deviation_number' => $locked->deviation_number,
                'before' => $before,
                'after' => [
                    'status' => $locked->status,
                    'priority' => $locked->priority,
                    'assigned_to' => $locked->assigned_to,
                    'due_at' => $locked->due_at?->toIso8601String(),
                    'aging_days' => $locked->aging_days,
                ],
            ], $data['resolution_notes'] ?? $data['corrective_action'] ?? 'Deviation triage updated', $request);

            return $locked->fresh();
        }, 3);
    }

    private function validateScope(Study $study, mixed $siteId, mixed $subjectId): array
    {
        $siteId = $siteId ? (int) $siteId : null;
        $subjectId = $subjectId ? (int) $subjectId : null;
        if ($subjectId !== null) {
            $subject = Subject::query()->where('study_id', $study->id)->find($subjectId);
            if (! $subject) {
                throw ValidationException::withMessages(['subject_id' => 'Uczestnik nie należy do tego badania.']);
            }
            if ($siteId !== null && $subject->study_site_id !== $siteId) {
                throw ValidationException::withMessages(['study_site_id' => 'Ośrodek nie odpowiada uczestnikowi.']);
            }
            $siteId = $subject->study_site_id;
        } elseif ($siteId !== null && ! StudySite::query()->where('study_id', $study->id)->whereKey($siteId)->exists()) {
            throw ValidationException::withMessages(['study_site_id' => 'Ośrodek nie należy do tego badania.']);
        }

        return [$siteId, $subjectId];
    }

    private function validateAssignee(Study $study, mixed $userId): void
    {
        if ($userId === null) {
            return;
        }
        if (! StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->exists()) {
            throw ValidationException::withMessages(['assigned_to' => 'Osoba przypisana musi mieć aktywną delegację w badaniu.']);
        }
    }
}
