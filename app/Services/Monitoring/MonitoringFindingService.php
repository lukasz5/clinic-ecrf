<?php

namespace App\Services\Monitoring;

use App\Models\MonitoringCapaAction;
use App\Models\MonitoringFinding;
use App\Models\MonitoringFindingEvent;
use App\Models\MonitoringPlanRelease;
use App\Models\MonitoringRiskSnapshot;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class MonitoringFindingService
{
    public function __construct(
        private readonly ClinicalAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function open(
        Study $study,
        ?StudySite $site,
        User $actor,
        array $data,
        ?Request $request = null,
    ): MonitoringFinding {
        if ($site && $site->study_id !== $study->id) {
            abort(404);
        }
        $this->assertMonitor($actor, $study, $site);
        $owner = isset($data['owner_id']) ? User::query()->findOrFail($data['owner_id']) : null;
        if ($owner) {
            $this->assertEligibleOwner($study, $site, $owner);
        }
        $snapshot = isset($data['risk_snapshot_id'])
            ? MonitoringRiskSnapshot::query()->where('study_id', $study->id)->findOrFail($data['risk_snapshot_id'])
            : null;
        if ($snapshot && $snapshot->study_site_id !== $site?->id) {
            throw ValidationException::withMessages(['risk_snapshot_id' => 'Snapshot ma inny zakres ośrodka.']);
        }

        return DB::transaction(function () use ($study, $site, $actor, $data, $request, $owner, $snapshot): MonitoringFinding {
            $lockedStudy = Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
            $plan = MonitoringPlanRelease::query()->where('study_id', $study->id)
                ->where('status', 'approved')->lockForUpdate()->latest('version')->first();
            if (! $plan || $plan->study_build_release_id !== $lockedStudy->active_study_build_release_id) {
                throw ValidationException::withMessages(['monitoring_plan' => 'Finding wymaga zatwierdzonego planu dla aktywnego builda.']);
            }
            if ($snapshot && $snapshot->monitoring_plan_release_id !== $plan->id) {
                throw ValidationException::withMessages(['risk_snapshot_id' => 'Snapshot nie pochodzi z aktywnego monitoring plan.']);
            }
            // The locked study row serializes finding-number allocation. PostgreSQL
            // does not permit FOR UPDATE on aggregate queries.
            $sequence = ((int) MonitoringFinding::query()->where('study_id', $study->id)->max('id')) + 1;
            $findingNumber = sprintf('MON-%s-%06d', now('UTC')->format('Y'), $sequence);
            $uuid = (string) Str::uuid();
            $occurredAt = CarbonImmutable::now('UTC');
            $event = $this->eventDocument(
                $uuid,
                1,
                'opened',
                null,
                'open',
                1,
                $actor,
                (string) $data['reason'],
                [
                    'category' => $data['category'],
                    'severity' => $data['severity'],
                    'owner_uuid' => $owner?->uuid,
                    'due_at' => isset($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->utc()->toIso8601String() : null,
                    'risk_snapshot_sha256' => $snapshot?->snapshot_sha256,
                ],
                $occurredAt,
                null,
            );
            $finding = MonitoringFinding::query()->create([
                'uuid' => $uuid,
                'study_id' => $study->id,
                'study_site_id' => $site?->id,
                'monitoring_plan_release_id' => $plan->id,
                'risk_snapshot_id' => $snapshot?->id,
                'finding_number' => $findingNumber,
                'category' => $data['category'],
                'severity' => $data['severity'],
                'status' => 'open',
                'title' => trim((string) $data['title']),
                'description' => trim((string) $data['description']),
                'owner_id' => $owner?->id,
                'due_at' => isset($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->utc() : null,
                'lifecycle_version' => 1,
                'opened_by' => $actor->id,
                'opened_at' => $occurredAt,
                'last_event_hash' => $event['event_hash'],
            ]);
            $firstEvent = $this->persistEvent($finding, $event);
            if ($firstEvent->sequence !== 1 || $firstEvent->previous_hash !== null
                || ! hash_equals($finding->last_event_hash, $firstEvent->event_hash)) {
                throw new LogicException('Monitoring finding first event chain is inconsistent.');
            }
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'monitoring.finding_opened', $finding, [
                'finding_number' => $findingNumber,
                'site_uuid' => $site?->uuid,
                'category' => $finding->category,
                'severity' => $finding->severity,
                'event_hash' => $event['event_hash'],
            ], (string) $data['reason'], $request);

            return $finding->fresh('events');
        }, 3);
    }

    public function respond(
        MonitoringFinding $finding,
        User $actor,
        string $response,
        string $reason,
        int $expectedVersion,
        ?Request $request = null,
    ): MonitoringFinding {
        $finding->loadMissing('study.tenant', 'site');
        if (! $this->access->allowsStudy($actor, $finding->study, 'study.manage')) {
            if ($finding->owner_id !== null && $finding->owner_id !== $actor->id) {
                throw ValidationException::withMessages(['owner' => 'Finding jest przypisany do innego ownera.']);
            }
            $this->access->assertStudy($actor, $finding->study, 'query.respond', $finding->site);
        }

        return $this->transition($finding, $actor, $expectedVersion, 'response_submitted', 'response_submitted', $reason, [
            'response' => trim($response),
        ], [
            'responded_by' => $actor->id,
            'responded_at' => now('UTC'),
            'verified_by' => null,
            'verified_at' => null,
        ], $request);
    }

    public function verify(
        MonitoringFinding $finding,
        User $actor,
        bool $accepted,
        string $reason,
        int $expectedVersion,
        ?Request $request = null,
    ): MonitoringFinding {
        $finding->loadMissing('study.tenant', 'site');
        $this->assertMonitor($actor, $finding->study, $finding->site);
        if ($finding->responded_by === $actor->id) {
            throw ValidationException::withMessages(['reviewer' => 'Osoba odpowiadająca nie może zweryfikować własnej odpowiedzi.']);
        }

        return $this->transition(
            $finding,
            $actor,
            $expectedVersion,
            $accepted ? 'verified' : 'open',
            $accepted ? 'verified' : 'reopened',
            $reason,
            ['accepted' => $accepted],
            $accepted
                ? ['verified_by' => $actor->id, 'verified_at' => now('UTC')]
                : ['verified_by' => null, 'verified_at' => null],
            $request,
        );
    }

    public function close(
        MonitoringFinding $finding,
        User $actor,
        string $reason,
        int $expectedVersion,
        ?Request $request = null,
    ): MonitoringFinding {
        $finding->loadMissing('study.tenant', 'site', 'capaActions');
        $this->assertMonitor($actor, $finding->study, $finding->site);
        if ($finding->capaActions->contains(fn (MonitoringCapaAction $action): bool => $action->status !== 'verified')) {
            throw ValidationException::withMessages(['capa' => 'Wszystkie działania CAPA muszą mieć potwierdzoną skuteczność.']);
        }

        return $this->transition($finding, $actor, $expectedVersion, 'closed', 'closed', $reason, [
            'verified_capa_count' => $finding->capaActions->where('status', 'verified')->count(),
        ], ['closed_by' => $actor->id, 'closed_at' => now('UTC')], $request);
    }

    public function createCapa(
        MonitoringFinding $finding,
        User $actor,
        array $data,
        ?Request $request = null,
    ): MonitoringCapaAction {
        $finding->loadMissing('study.tenant', 'site');
        if (! $this->access->allowsStudy($actor, $finding->study, 'study.manage')) {
            $this->access->assertStudy($actor, $finding->study, 'query.respond', $finding->site);
        }
        $owner = User::query()->findOrFail($data['owner_id']);
        $this->assertEligibleOwner($finding->study, $finding->site, $owner);

        return DB::transaction(function () use ($finding, $actor, $data, $request, $owner): MonitoringCapaAction {
            $locked = MonitoringFinding::query()->whereKey($finding->id)->lockForUpdate()->with('study.tenant', 'site')->firstOrFail();
            if ($locked->status === 'closed') {
                throw ValidationException::withMessages(['status' => 'Zamknięty finding nie przyjmuje nowych CAPA.']);
            }
            $sequence = ((int) MonitoringCapaAction::query()->where('monitoring_finding_id', $locked->id)->max('sequence')) + 1;
            $action = MonitoringCapaAction::query()->create([
                'uuid' => (string) Str::uuid(),
                'monitoring_finding_id' => $locked->id,
                'sequence' => $sequence,
                'action_type' => $data['action_type'],
                'description' => trim((string) $data['description']),
                'owner_id' => $owner->id,
                'due_at' => CarbonImmutable::parse($data['due_at'])->utc(),
                'status' => 'planned',
                'lifecycle_version' => 1,
                'created_by' => $actor->id,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'monitoring.capa_created', $action, [
                'finding_number' => $locked->finding_number,
                'sequence' => $sequence,
                'action_type' => $action->action_type,
                'owner_uuid' => $owner->uuid,
                'due_at' => $action->due_at->toIso8601String(),
            ], 'Controlled CAPA action created', $request);

            return $action;
        }, 3);
    }

    public function startCapa(MonitoringCapaAction $action, User $actor, int $expectedVersion, ?Request $request = null): MonitoringCapaAction
    {
        return $this->updateCapa($action, $actor, $expectedVersion, 'in_progress', [], 'CAPA work started', $request);
    }

    public function completeCapa(
        MonitoringCapaAction $action,
        User $actor,
        int $expectedVersion,
        string $evidenceSha256,
        ?Request $request = null,
    ): MonitoringCapaAction {
        return $this->updateCapa($action, $actor, $expectedVersion, 'completed', [
            'completed_by' => $actor->id,
            'completed_at' => now('UTC'),
            'completion_evidence_sha256' => strtolower($evidenceSha256),
            'verified_by' => null,
            'verified_at' => null,
            'effectiveness_confirmed' => null,
            'verification_reason' => null,
        ], 'CAPA completion evidence recorded', $request);
    }

    public function verifyCapa(
        MonitoringCapaAction $action,
        User $actor,
        int $expectedVersion,
        bool $effective,
        string $reason,
        ?Request $request = null,
    ): MonitoringCapaAction {
        $action->loadMissing('finding.study.tenant', 'finding.site');
        $this->assertMonitor($actor, $action->finding->study, $action->finding->site);
        if ($action->completed_by === $actor->id) {
            throw ValidationException::withMessages(['reviewer' => 'Wykonawca CAPA nie może potwierdzić własnej skuteczności.']);
        }

        return $this->updateCapa($action, $actor, $expectedVersion, $effective ? 'verified' : 'rejected', [
            'verified_by' => $actor->id,
            'verified_at' => now('UTC'),
            'effectiveness_confirmed' => $effective,
            'verification_reason' => trim($reason),
        ], $reason, $request, authorizeOwner: false);
    }

    private function transition(
        MonitoringFinding $finding,
        User $actor,
        int $expectedVersion,
        string $status,
        string $action,
        string $reason,
        array $payload,
        array $changes,
        ?Request $request,
    ): MonitoringFinding {
        return DB::transaction(function () use ($finding, $actor, $expectedVersion, $status, $action, $reason, $payload, $changes, $request): MonitoringFinding {
            $locked = MonitoringFinding::query()->whereKey($finding->id)->lockForUpdate()->with('study.tenant')->firstOrFail();
            if ($locked->lifecycle_version !== $expectedVersion) {
                throw ValidationException::withMessages(['expected_version' => 'Finding zmienił się w innej sesji.']);
            }
            $allowed = [
                'open->response_submitted', 'response_submitted->verified',
                'response_submitted->open', 'verified->closed',
            ];
            if (! in_array($locked->status.'->'.$status, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'Niedozwolona zmiana stanu findingu.']);
            }
            $occurredAt = CarbonImmutable::now('UTC');
            $event = $this->eventDocument(
                $locked->uuid,
                $locked->events()->count() + 1,
                $action,
                $locked->status,
                $status,
                $locked->lifecycle_version + 1,
                $actor,
                $reason,
                $payload,
                $occurredAt,
                $locked->last_event_hash,
            );
            $eventBeforeState = DB::getDriverName() === 'sqlite';
            $persistedEvent = $eventBeforeState ? $this->persistEvent($locked, $event) : null;
            $locked->update([
                ...$changes,
                'status' => $status,
                'lifecycle_version' => $locked->lifecycle_version + 1,
                'last_event_hash' => $event['event_hash'],
            ]);
            $persistedEvent ??= $this->persistEvent($locked, $event);
            if ($persistedEvent->sequence !== $locked->lifecycle_version
                || ! hash_equals($locked->last_event_hash, $persistedEvent->event_hash)) {
                throw new LogicException('Monitoring finding lifecycle event chain is inconsistent.');
            }
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'monitoring.finding_'.$action, $locked, [
                'finding_number' => $locked->finding_number,
                'status' => $status,
                'lifecycle_version' => $locked->lifecycle_version,
                'event_hash' => $event['event_hash'],
            ], $reason, $request);

            return $locked->fresh(['events', 'capaActions']);
        }, 3);
    }

    private function updateCapa(
        MonitoringCapaAction $action,
        User $actor,
        int $expectedVersion,
        string $status,
        array $changes,
        string $reason,
        ?Request $request,
        bool $authorizeOwner = true,
    ): MonitoringCapaAction {
        $action->loadMissing('finding.study.tenant', 'finding.site');
        if ($authorizeOwner && ! $this->access->allowsStudy($actor, $action->finding->study, 'study.manage')) {
            if ($action->owner_id !== $actor->id) {
                throw ValidationException::withMessages(['owner' => 'Tylko owner albo uprawniony manager może zmienić CAPA.']);
            }
            $this->access->assertStudy($actor, $action->finding->study, 'query.respond', $action->finding->site);
        }

        return DB::transaction(function () use ($action, $actor, $expectedVersion, $status, $changes, $reason, $request): MonitoringCapaAction {
            $locked = MonitoringCapaAction::query()->whereKey($action->id)->lockForUpdate()
                ->with('finding.study.tenant')->firstOrFail();
            if ($locked->lifecycle_version !== $expectedVersion) {
                throw ValidationException::withMessages(['expected_version' => 'CAPA zmieniła się w innej sesji.']);
            }
            $allowed = [
                'planned->in_progress', 'planned->completed', 'in_progress->completed',
                'completed->verified', 'completed->rejected', 'rejected->in_progress',
            ];
            if (! in_array($locked->status.'->'.$status, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'Niedozwolona zmiana stanu CAPA.']);
            }
            if ($status === 'in_progress' && $locked->status === 'rejected') {
                $changes = [
                    ...$changes,
                    'completed_by' => null,
                    'completed_at' => null,
                    'completion_evidence_sha256' => null,
                    'verified_by' => null,
                    'verified_at' => null,
                    'effectiveness_confirmed' => null,
                    'verification_reason' => null,
                ];
            }
            $before = $locked->status;
            $locked->update([
                ...$changes,
                'status' => $status,
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $this->audit->record($locked->finding->study->tenant, $locked->finding->study, $actor, 'monitoring.capa_'.$status, $locked, [
                'finding_number' => $locked->finding->finding_number,
                'sequence' => $locked->sequence,
                'status_before' => $before,
                'status_after' => $status,
                'completion_evidence_sha256' => $locked->completion_evidence_sha256,
                'effectiveness_confirmed' => $locked->effectiveness_confirmed,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    private function assertMonitor(User $actor, Study $study, ?StudySite $site): void
    {
        if ($this->access->allowsStudy($actor, $study, 'study.manage')) {
            return;
        }
        $this->access->assertStudy($actor, $study, 'monitoring.verify', $site);
        if ($site === null) {
            abort_unless(
                $this->access->visibleSiteIds($actor, $study) === null,
                403,
                'Finding całego badania wymaga globalnego zakresu monitoringu.',
            );
        }
    }

    private function assertEligibleOwner(Study $study, ?StudySite $site, User $owner): void
    {
        if ($owner->tenant_id !== $study->tenant_id || $owner->status !== 'active') {
            throw ValidationException::withMessages(['owner_id' => 'Owner musi być aktywnym użytkownikiem organizacji badania.']);
        }
        $eligible = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $owner->id)
            ->where('is_active', true)
            ->get()
            ->contains(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining()
                && $membership->hasCurrentAccessReview()
                && ($site === null
                    ? $membership->study_site_id === null
                    : ($membership->study_site_id === null || $membership->study_site_id === $site->id)));
        if (! $eligible && ! $owner->canAdministerTenant()) {
            throw ValidationException::withMessages(['owner_id' => 'Owner nie ma aktualnej delegacji, szkolenia lub access review.']);
        }
    }

    private function eventDocument(
        string $findingUuid,
        int $sequence,
        string $action,
        ?string $before,
        string $after,
        int $version,
        User $actor,
        string $reason,
        array $payload,
        CarbonImmutable $occurredAt,
        ?string $previousHash,
    ): array {
        $uuid = (string) Str::uuid();
        $document = [
            'contract' => 'clinic-monitoring-finding-event.v1',
            'uuid' => $uuid,
            'finding_uuid' => $findingUuid,
            'sequence' => $sequence,
            'action' => $action,
            'status_before' => $before,
            'status_after' => $after,
            'lifecycle_version' => $version,
            'actor_uuid' => $actor->uuid,
            'reason' => trim($reason),
            'payload' => $payload,
            'occurred_at' => $occurredAt->toIso8601String(),
            'previous_hash' => $previousHash,
        ];

        return [...$document, 'event_hash' => hash('sha256', CanonicalJson::encode($document))];
    }

    private function persistEvent(MonitoringFinding $finding, array $event): MonitoringFindingEvent
    {
        return MonitoringFindingEvent::query()->create([
            'uuid' => $event['uuid'],
            'monitoring_finding_id' => $finding->id,
            'sequence' => $event['sequence'],
            'action' => $event['action'],
            'status_before' => $event['status_before'],
            'status_after' => $event['status_after'],
            'lifecycle_version' => $event['lifecycle_version'],
            'actor_id' => User::query()->where('uuid', $event['actor_uuid'])->value('id'),
            'reason' => $event['reason'],
            'payload' => $event['payload'],
            'occurred_at' => $event['occurred_at'],
            'previous_hash' => $event['previous_hash'],
            'event_hash' => $event['event_hash'],
        ]);
    }
}
