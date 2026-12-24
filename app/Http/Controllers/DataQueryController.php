<?php

namespace App\Http\Controllers;

use App\Models\CrfFormInstance;
use App\Models\DataQuery;
use App\Models\User;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\DataManagement\DataQueryLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DataQueryController extends Controller
{
    public function store(
        Request $request,
        CrfFormInstance $instance,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'query.manage');
        $gate->assertReviewAllowed($instance->visit->subject);
        $data = $request->validate([
            'field_path' => ['required', 'string', 'max:120'],
            'question' => ['required', 'string', 'min:5', 'max:4000'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'critical'])],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', 'date', 'after:now'],
        ]);

        $query = $queries->open($instance, $data, $request->user(), $request);

        return $request->expectsJson()
            ? response()->json($query, 201)
            : back()->with('status', 'Zapytanie do danych zostało dodane.');
    }

    public function respond(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.respond');
        $data = $request->validate([
            'response' => ['required', 'string', 'min:2', 'max:4000'],
            'expected_version' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $queries->respond(
            $query,
            $data['response'],
            $request->user(),
            $request,
            $data['expected_version'] ?? null,
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Odpowiedź na zapytanie została zapisana.');
    }

    public function resolve(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.manage');
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'expected_version' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $queries->resolve(
            $query,
            $data['reason'],
            $request->user(),
            $request,
            $data['expected_version'] ?? null,
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Zapytanie zostało rozstrzygnięte.');
    }

    public function assign(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.manage');
        $data = $request->validate([
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $assignee = User::query()->findOrFail($data['assigned_to']);
        $query = $queries->assign(
            $query,
            $assignee,
            $data['reason'],
            $request->user(),
            $request,
            $data['expected_version'],
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Zapytanie zostało przypisane.');
    }

    public function escalate(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.manage');
        $data = $request->validate([
            'priority' => ['required', Rule::in(['low', 'normal', 'high', 'critical'])],
            'due_at' => ['nullable', 'date', 'after:now'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $query = $queries->escalate(
            $query,
            $data['priority'],
            isset($data['due_at']) ? CarbonImmutable::parse($data['due_at']) : null,
            $data['reason'],
            $request->user(),
            $request,
            $data['expected_version'],
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Zapytanie zostało eskalowane.');
    }

    public function close(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.manage');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $query = $queries->close(
            $query,
            $data['reason'],
            $request->user(),
            $request,
            $data['expected_version'],
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Zapytanie zostało zamknięte.');
    }

    public function reopen(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        DataQueryLifecycleService $queries,
    ): JsonResponse|RedirectResponse {
        $this->authorizeQuery($request, $query, $access, $gate, 'query.manage');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $query = $queries->reopen(
            $query,
            $data['reason'],
            $request->user(),
            $request,
            $data['expected_version'],
        );

        return $request->expectsJson()
            ? response()->json($query)
            : back()->with('status', 'Zapytanie zostało ponownie otwarte.');
    }

    private function authorizeQuery(
        Request $request,
        DataQuery $query,
        ClinicalAccessService $access,
        OperationalGate $gate,
        string $ability,
    ): void {
        $query->loadMissing('instance.visit.subject');
        $access->assertSubject($request->user(), $query->instance->visit->subject, $ability);
        $gate->assertReviewAllowed($query->instance->visit->subject);
    }
}
