<?php

namespace App\Http\Controllers;

use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Support\ClinicTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SafetyEventController extends Controller
{
    public function store(
        Request $request,
        Subject $subject,
        ClinicalAccessService $access,
        OperationalGate $gate,
        AuditTrailService $audit,
    ): JsonResponse|RedirectResponse {
        $access->assertSubject($request->user(), $subject, 'safety.manage');
        $gate->assertSafetyAllowed($subject);
        $subject->loadMissing('site');
        $zone = ClinicTime::zoneFor($request, $subject->site);
        $data = $request->validate([
            'event_number' => ['required', 'string', 'max:80', Rule::unique('safety_events')->where('subject_id', $subject->id)],
            'type' => ['required', 'in:ae,sae,aesi,pregnancy,device_deficiency'],
            'term' => ['required', 'string', 'max:500'],
            'narrative' => ['nullable', 'string', 'max:20000'],
            'severity' => ['required', 'in:mild,moderate,severe'],
            'serious' => ['required', 'boolean'],
            'seriousness_criteria' => ['nullable', 'array'],
            'seriousness_criteria.*' => ['in:death,life_threatening,hospitalization,disability,congenital_anomaly,other_medically_important'],
            'causality' => ['nullable', 'in:not_related,unlikely,possible,probable,definite'],
            'expectedness' => ['nullable', 'in:expected,unexpected,unknown'],
            'outcome' => ['nullable', 'in:recovered,recovering,not_recovered,sequelae,fatal,unknown'],
            'onset_at' => ['required', 'date', ClinicTime::notInFuture($zone)],
        ]);
        $data = ClinicTime::normalize($data, ['onset_at'], $zone);
        if ($data['serious'] && empty($data['seriousness_criteria'])) {
            throw ValidationException::withMessages(['seriousness_criteria' => 'Zdarzenie poważne wymaga co najmniej jednego kryterium powagi.']);
        }

        $event = DB::transaction(function () use ($subject, $data, $request, $audit) {
            $event = $subject->safetyEvents()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'reported_by' => $request->user()->id,
                'reported_at' => now(),
                'status' => 'open',
            ]);
            $subject->loadMissing('study.tenant');
            $audit->record($subject->study->tenant, $subject->study, $request->user(), 'safety.event_reported', $event, [
                'subject_key' => $subject->subject_key,
                'event_number' => $event->event_number,
                'type' => $event->type,
                'serious' => $event->serious,
                'onset_at' => $event->onset_at?->toIso8601String(),
                'reporting_clock_started_at' => $event->reported_at?->toIso8601String(),
            ], 'Initial safety report', $request);

            return $event;
        }, 3);

        return $request->expectsJson() ? response()->json($event, 201) : back()->with('status', 'Zdarzenie bezpieczeństwa zostało zarejestrowane.');
    }
}
