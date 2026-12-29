<?php

namespace App\Http\Controllers;

use App\Models\CrfFormExpectation;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Clinical\VisitExpectationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VisitExpectationController extends Controller
{
    public function index(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        VisitExpectationService $expectations,
    ): JsonResponse {
        $access->assertStudy($request->user(), $study, 'data.capture');
        $validated = $request->validate([
            'status' => ['nullable', 'array'],
            'status.*' => ['in:expected,not_due,due,overdue,missed,not_applicable'],
            'subject_id' => ['nullable', 'integer'],
            'required' => ['nullable', 'boolean'],
            'outstanding' => ['nullable', 'boolean'],
            'refresh' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('refresh')) {
            $expectations->refreshDueStatuses($study, $request->user(), $request);
        }
        $items = $expectations->worklistQuery($study, $validated)->paginate(100)->through(
            fn (CrfFormExpectation $expectation): array => [
                'uuid' => $expectation->uuid,
                'subject_uuid' => $expectation->subject->uuid,
                'subject_key' => $expectation->subject->subject_key,
                'site_code' => $expectation->subject->site->code,
                'visit_uuid' => $expectation->visit->uuid,
                'visit_code' => $expectation->visit->code,
                'visit_type' => $expectation->visit->visit_type,
                'occurrence_number' => $expectation->visit->occurrence_number,
                'form_uuid' => $expectation->form->uuid,
                'form_code' => $expectation->form->code,
                'required' => $expectation->required,
                'status' => $expectation->status,
                'window_opens_at' => $expectation->window_opens_at?->toDateString(),
                'target_date' => $expectation->target_date?->toDateString(),
                'window_closes_at' => $expectation->window_closes_at?->toDateString(),
                'fulfilled_at' => $expectation->fulfilled_at?->utc()->toIso8601String(),
                'reason_code' => $expectation->reason_code,
                'reason_text' => $expectation->reason_text,
            ],
        );

        return response()->json($items);
    }

    public function transition(
        Request $request,
        CrfFormExpectation $expectation,
        ClinicalAccessService $access,
        OperationalGate $gate,
        VisitExpectationService $expectations,
    ): JsonResponse|RedirectResponse {
        $expectation->loadMissing('subject');
        $access->assertSubject($request->user(), $expectation->subject, 'data.capture');
        $gate->assertRecordClosureAllowed($expectation->subject);
        $validated = $request->validate([
            'status' => ['required', 'in:missed,not_applicable'],
            'reason_code' => [$request->expectsJson() ? 'required' : 'nullable', 'alpha_dash:ascii', 'max:80'],
            'reason_text' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $updated = $expectations->transition(
            $expectation,
            $validated['status'],
            $validated['reason_code'] ?? 'form_'.$validated['status'],
            $validated['reason_text'],
            $request->user(),
            $request,
        );

        return $request->expectsJson()
            ? response()->json($updated)
            : back()->with('status', 'Zapisano, dlaczego formularz nie będzie wypełniony.');
    }
}
