<?php

namespace App\Services\DataManagement;

use App\Enums\FormStatus;
use App\Enums\QueryStatus;
use App\Models\CrfFormInstance;
use App\Models\DataQuery;
use App\Models\QueryEvent;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DataQueryLifecycleService
{
    private const PRIORITY_RANK = [
        'low' => 0,
        'normal' => 1,
        'high' => 2,
        'critical' => 3,
    ];

    public function __construct(private readonly AuditTrailService $audit) {}

    public function open(CrfFormInstance $instance, array $data, User $actor, Request $request): DataQuery
    {
        return DB::transaction(function () use ($instance, $data, $actor, $request): DataQuery {
            $lockedInstance = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $lockedInstance->loadMissing('form', 'visit.subject.study.tenant');
            if (in_array($lockedInstance->status, [FormStatus::Signed, FormStatus::Locked], true)) {
                $this->invalid('status', 'Podpisany lub zablokowany formularz wymaga kontrolowanego odblokowania.');
            }

            $fieldPath = (string) $data['field_path'];
            $knownPaths = collect($lockedInstance->form->schema_definition['fields'] ?? [])->pluck('path');
            if (! $knownPaths->contains($fieldPath)) {
                $this->invalid('field_path', 'Pole nie istnieje w wersji formularza.');
            }

            if ($lockedInstance->queries()
                ->where('field_path', $fieldPath)
                ->whereIn('status', ['open', 'answered', 'resolved'])
                ->exists()) {
                $this->invalid('field_path', 'To pole ma już zapytanie, które nie zostało zamknięte. Zamknij je albo otwórz ponownie.');
            }

            $assignee = isset($data['assigned_to'])
                ? User::query()->whereKey($data['assigned_to'])->lockForUpdate()->firstOrFail()
                : null;
            if ($assignee) {
                $this->assertEligibleAssignee($lockedInstance, $assignee);
            }

            $query = DataQuery::query()->create([
                'uuid' => (string) Str::uuid(),
                'crf_form_instance_id' => $lockedInstance->id,
                'field_path' => $fieldPath,
                'question' => (string) $data['question'],
                'status' => QueryStatus::Open,
                'priority' => $data['priority'] ?? 'normal',
                'assigned_to' => $assignee?->id,
                'due_at' => isset($data['due_at']) ? CarbonImmutable::parse($data['due_at']) : null,
                'opened_by' => $actor->id,
                'opened_at' => now(),
                'lifecycle_version' => 1,
            ]);

            if ($lockedInstance->status === FormStatus::Completed) {
                $lockedInstance->update(['status' => FormStatus::InProgress, 'completed_at' => null]);
            }

            $event = $this->appendEvent($query, 'opened', null, QueryStatus::Open, $actor, 'Data clarification requested', [
                'field_path' => $query->field_path,
                'question' => $query->question,
                'priority' => $query->priority,
                'assigned_to_uuid' => $assignee?->uuid,
                'due_at' => $query->due_at?->toIso8601String(),
                'current_value' => Arr::get($lockedInstance->data ?? [], $query->field_path),
            ]);
            $this->recordAudit($query, $event, $actor, $request);

            return $query->fresh(['assignee', 'events']);
        }, 3);
    }

    public function respond(DataQuery $query, string $response, User $actor, Request $request, ?int $expectedVersion = null): DataQuery
    {
        return DB::transaction(function () use ($query, $response, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if ($locked->status !== QueryStatus::Open) {
                $this->invalid('status', 'Odpowiedzieć można tylko na otwarte zapytanie do danych.');
            }
            if ($locked->assigned_to !== null && $locked->assigned_to !== $actor->id) {
                $this->invalid('assignee', 'Zapytanie jest przypisane do innego użytkownika.');
            }

            $before = $locked->status;
            $locked->update([
                'status' => QueryStatus::Answered,
                'response' => $response,
                'answered_by' => $actor->id,
                'answered_at' => now(),
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'answered', $before, QueryStatus::Answered, $actor, 'Site response to data query', [
                'response' => $response,
            ]);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    public function resolve(DataQuery $query, string $reason, User $actor, Request $request, ?int $expectedVersion = null): DataQuery
    {
        return DB::transaction(function () use ($query, $reason, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if (! in_array($locked->status, [QueryStatus::Open, QueryStatus::Answered], true)) {
                $this->invalid('status', 'Rozstrzygnąć można tylko zapytanie otwarte lub z odpowiedzią.');
            }
            if ($locked->answered_by !== null && $locked->answered_by === $actor->id) {
                $this->invalid('reviewer', 'Osoba odpowiadająca nie może zaakceptować własnej odpowiedzi.');
            }

            $before = $locked->status;
            $locked->update([
                'status' => QueryStatus::Resolved,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'resolved', $before, QueryStatus::Resolved, $actor, $reason);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    public function assign(DataQuery $query, User $assignee, string $reason, User $actor, Request $request, int $expectedVersion): DataQuery
    {
        return DB::transaction(function () use ($query, $assignee, $reason, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if ($locked->status === QueryStatus::Closed) {
                $this->invalid('status', 'Zamknięte zapytanie należy najpierw ponownie otworzyć.');
            }
            $lockedAssignee = User::query()->whereKey($assignee->id)->lockForUpdate()->firstOrFail();
            $this->assertEligibleAssignee($locked->instance, $lockedAssignee);
            if ($locked->assigned_to === $lockedAssignee->id) {
                $this->invalid('assigned_to', 'Zapytanie jest już przypisane do tej osoby.');
            }

            $beforeAssignee = $locked->assignee?->uuid;
            $locked->update([
                'assigned_to' => $lockedAssignee->id,
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'assigned', $locked->status, $locked->status, $actor, $reason, [
                'assigned_from_uuid' => $beforeAssignee,
                'assigned_to_uuid' => $lockedAssignee->uuid,
            ]);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    public function escalate(
        DataQuery $query,
        string $priority,
        ?CarbonInterface $dueAt,
        string $reason,
        User $actor,
        Request $request,
        int $expectedVersion,
    ): DataQuery {
        return DB::transaction(function () use ($query, $priority, $dueAt, $reason, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if ($locked->status === QueryStatus::Closed) {
                $this->invalid('status', 'Zamknięte zapytanie należy najpierw ponownie otworzyć.');
            }
            if (! isset(self::PRIORITY_RANK[$priority])) {
                $this->invalid('priority', 'Nieobsługiwany priorytet query.');
            }
            if (self::PRIORITY_RANK[$priority] < self::PRIORITY_RANK[$locked->priority]) {
                $this->invalid('priority', 'Eskalacja nie może obniżyć priorytetu.');
            }
            if ($dueAt !== null && $locked->due_at !== null && $dueAt->greaterThan($locked->due_at)) {
                $this->invalid('due_at', 'Eskalacja nie może wydłużyć terminu query.');
            }
            $priorityRaised = self::PRIORITY_RANK[$priority] > self::PRIORITY_RANK[$locked->priority];
            $deadlineShortened = $dueAt !== null && ($locked->due_at === null || $dueAt->lessThan($locked->due_at));
            if (! $priorityRaised && ! $deadlineShortened) {
                $this->invalid('escalation', 'Eskalacja musi podnieść priorytet albo skrócić termin.');
            }

            $before = [
                'priority' => $locked->priority,
                'due_at' => $locked->due_at?->toIso8601String(),
                'escalation_level' => $locked->escalation_level,
            ];
            $locked->update([
                'priority' => $priority,
                'due_at' => $dueAt ?? $locked->due_at,
                'escalation_level' => $locked->escalation_level + 1,
                'escalated_by' => $actor->id,
                'escalated_at' => now(),
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'escalated', $locked->status, $locked->status, $actor, $reason, [
                'before' => $before,
                'after' => [
                    'priority' => $locked->priority,
                    'due_at' => $locked->due_at?->toIso8601String(),
                    'escalation_level' => $locked->escalation_level,
                ],
            ]);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    public function close(DataQuery $query, string $reason, User $actor, Request $request, int $expectedVersion): DataQuery
    {
        return DB::transaction(function () use ($query, $reason, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if ($locked->status !== QueryStatus::Resolved) {
                $this->invalid('status', 'Zamknąć można tylko rozstrzygnięte zapytanie.');
            }

            $before = $locked->status;
            $locked->update([
                'status' => QueryStatus::Closed,
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'closed', $before, QueryStatus::Closed, $actor, $reason);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    public function reopen(DataQuery $query, string $reason, User $actor, Request $request, int $expectedVersion): DataQuery
    {
        return DB::transaction(function () use ($query, $reason, $actor, $request, $expectedVersion): DataQuery {
            $locked = $this->locked($query);
            $this->assertExpectedVersion($locked, $expectedVersion);
            if (! in_array($locked->status, [QueryStatus::Resolved, QueryStatus::Closed], true)) {
                $this->invalid('status', 'Ponownie otworzyć można wyłącznie rozstrzygnięte lub zamknięte zapytanie.');
            }

            $before = $locked->status;
            $locked->update([
                'status' => QueryStatus::Open,
                'response' => null,
                'answered_by' => null,
                'answered_at' => null,
                'resolved_by' => null,
                'resolved_at' => null,
                'closed_by' => null,
                'closed_at' => null,
                'reopened_count' => $locked->reopened_count + 1,
                'reopened_by' => $actor->id,
                'reopened_at' => now(),
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $event = $this->appendEvent($locked, 'reopened', $before, QueryStatus::Open, $actor, $reason, [
                'reopened_count' => $locked->reopened_count,
            ]);
            $this->recordAudit($locked, $event, $actor, $request);

            return $locked->fresh(['assignee', 'events']);
        }, 3);
    }

    private function locked(DataQuery $query): DataQuery
    {
        return DataQuery::query()
            ->whereKey($query->id)
            ->lockForUpdate()
            ->with(['assignee', 'instance.form', 'instance.visit.subject.study.tenant'])
            ->firstOrFail();
    }

    private function assertExpectedVersion(DataQuery $query, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $query->lifecycle_version !== $expectedVersion) {
            $this->invalid('expected_version', 'Zapytanie zostało zmienione w innej sesji. Odśwież stronę i sprawdź aktualny stan.');
        }
    }

    private function assertEligibleAssignee(CrfFormInstance $instance, User $assignee): void
    {
        $instance->loadMissing('visit.subject.study');
        $subject = $instance->visit->subject;
        if ($assignee->tenant_id !== $subject->study->tenant_id || $assignee->status !== 'active') {
            $this->invalid('assigned_to', 'Wybrany użytkownik nie jest aktywnym członkiem organizacji badania.');
        }

        $eligible = StudyMembership::query()
            ->where('study_id', $subject->study_id)
            ->where('user_id', $assignee->id)
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->whereNull('study_site_id')
                ->orWhere('study_site_id', $subject->study_site_id))
            ->get()
            ->contains(fn (StudyMembership $membership): bool => ($membership->role->allows('query.respond') || $membership->role->allows('query.manage'))
                && $membership->hasCurrentTraining()
                && $membership->hasCurrentAccessReview());

        if (! $eligible) {
            $this->invalid('assigned_to', 'Przypisać można tylko osobę z aktywną rolą i aktualnym szkoleniem do obsługi zapytań w tym ośrodku.');
        }
    }

    private function appendEvent(
        DataQuery $query,
        string $eventType,
        QueryStatus|string|null $before,
        QueryStatus|string $after,
        User $actor,
        ?string $reason = null,
        array $details = [],
    ): QueryEvent {
        $previous = QueryEvent::query()
            ->where('data_query_id', $query->id)
            ->latest('lifecycle_version')
            ->first();
        $occurredAt = CarbonImmutable::now('UTC');
        $uuid = (string) Str::uuid();
        $beforeValue = $before instanceof QueryStatus ? $before->value : $before;
        $afterValue = $after instanceof QueryStatus ? $after->value : $after;
        $document = [
            'uuid' => $uuid,
            'data_query_id' => $query->id,
            'event_type' => $eventType,
            'status_before' => $beforeValue,
            'status_after' => $afterValue,
            'lifecycle_version' => $query->lifecycle_version,
            'actor_id' => $actor->id,
            'reason' => $reason,
            'details' => $details,
            'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            'previous_event_hash' => $previous?->event_hash,
        ];

        return QueryEvent::query()->create([
            ...$document,
            'details' => $details,
            'event_hash' => hash('sha256', CanonicalJson::encode($document)),
        ]);
    }

    private function recordAudit(DataQuery $query, QueryEvent $event, User $actor, Request $request): void
    {
        $query->loadMissing('instance.visit.subject.study.tenant');
        $study = $query->instance->visit->subject->study;
        $this->audit->record(
            $study->tenant,
            $study,
            $actor,
            'query.'.$event->event_type,
            $query,
            [
                'query_uuid' => $query->uuid,
                'query_event_uuid' => $event->uuid,
                'form_instance_uuid' => $query->instance->uuid,
                'field_path' => $query->field_path,
                'status_before' => $event->status_before,
                'status_after' => $event->status_after,
                'lifecycle_version' => $event->lifecycle_version,
                'event_hash' => $event->event_hash,
            ],
            $event->reason,
            $request,
        );
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
