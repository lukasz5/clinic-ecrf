<?php

namespace App\Http\Controllers;

use App\Enums\SubjectStatus;
use App\Models\SubjectVisit;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Clinical\VisitExpectationService;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubjectVisitLifecycleController extends Controller
{
    public function transition(
        Request $request,
        SubjectVisit $visit,
        ClinicalAccessService $access,
        OperationalGate $gate,
        AuditTrailService $audit,
        ActiveStudyBuildGate $buildGate,
        VisitExpectationService $expectations,
    ): RedirectResponse {
        $visit->loadMissing('subject.study.tenant', 'subject.site');
        $access->assertSubject($request->user(), $visit->subject, 'data.capture');
        $gate->assertRecordClosureAllowed($visit->subject);
        $buildGate->assertVisit($visit);
        $data = $request->validate([
            'target_status' => ['required', 'in:in_progress,completed,missed,not_done'],
            'actual_date' => ['nullable', 'date', 'before_or_equal:'.now(ClinicTime::zone($visit->subject->site))->toDateString()],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $visit, $audit, $data, $expectations): void {
            $locked = SubjectVisit::query()->whereKey($visit->id)->lockForUpdate()->firstOrFail();
            $allowed = match ($locked->status) {
                'planned' => ['in_progress', 'missed', 'not_done'],
                'in_progress' => ['completed', 'missed', 'not_done'],
                default => [],
            };
            if (! in_array($data['target_status'], $allowed, true)) {
                throw ValidationException::withMessages(['target_status' => 'Niedozwolone przejście statusu wizyty.']);
            }
            if (in_array($data['target_status'], ['missed', 'not_done'], true) && trim((string) ($data['reason'] ?? '')) === '') {
                throw ValidationException::withMessages(['reason' => 'Pominięcie wizyty wymaga udokumentowanego powodu.']);
            }
            if ($data['target_status'] === 'in_progress' && $visit->subject->status === SubjectStatus::Withdrawn
                && ! $locked->formInstances()->where('revision', '>', 0)->exists()) {
                throw ValidationException::withMessages([
                    'target_status' => 'Uczestnik wycofał zgodę, więc nie można rozpocząć nowej wizyty. Oznacz ją jako niewykonaną i podaj powód.',
                ]);
            }
            if ($data['target_status'] === 'completed') {
                $expectations->assertVisitCompletable($locked);
                $incomplete = $locked->formInstances()->awaitingLock()->whereIn('status', ['not_started', 'in_progress'])->exists();
                if ($incomplete) {
                    throw ValidationException::withMessages(['target_status' => 'Nieukończone formularze blokują zakończenie wizyty.']);
                }
            }
            if (in_array($data['target_status'], ['missed', 'not_done'], true)) {
                $expectations->markVisitTerminal(
                    $locked,
                    $data['target_status'] === 'missed' ? 'missed' : 'not_applicable',
                    $data['target_status'] === 'missed' ? 'visit_missed' : 'visit_not_done',
                    (string) $data['reason'],
                    $request->user(),
                    $request,
                );
            }

            $before = $locked->status;
            $locked->update([
                'status' => $data['target_status'],
                // A visit that did not take place has no date of performance.
                'actual_date' => in_array($data['target_status'], ['missed', 'not_done'], true)
                    ? null
                    : ($data['actual_date'] ?? $locked->actual_date),
                'status_reason' => $data['reason'] ?? null,
                'started_at' => $data['target_status'] === 'in_progress' ? now() : $locked->started_at,
                'completed_at' => in_array($data['target_status'], ['completed', 'missed', 'not_done'], true) ? now() : null,
            ]);
            $audit->record($visit->subject->study->tenant, $visit->subject->study, $request->user(), 'visit.status_changed', $locked, [
                'subject_key' => $visit->subject->subject_key,
                'visit_code' => $locked->code,
                'before_status' => $before,
                'after_status' => $locked->status,
                'actual_date' => $locked->actual_date?->toDateString(),
            ], $data['reason'] ?? 'Protocol visit workflow transition', $request);
        }, 3);

        return back()->with('status', 'Status wizyty został zmieniony.');
    }
}
