<?php

namespace App\Http\Controllers;

use App\Enums\SubjectStatus;
use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubjectLifecycleController extends Controller
{
    public function transition(Request $request, Subject $subject, ClinicalAccessService $access, OperationalGate $gate, AuditTrailService $audit): RedirectResponse
    {
        $access->assertSubject($request->user(), $subject, 'subject.manage');
        $data = $request->validate([
            'target_status' => ['required', 'in:active,completed'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        if ($data['target_status'] === SubjectStatus::Active->value) {
            $gate->assertCaptureAllowed($subject);
        } else {
            $gate->assertReviewAllowed($subject);
        }

        DB::transaction(function () use ($request, $subject, $audit, $data): void {
            $locked = Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $target = SubjectStatus::from($data['target_status']);
            $allowed = match ($target) {
                SubjectStatus::Active => [SubjectStatus::Enrolled],
                SubjectStatus::Completed => [SubjectStatus::Enrolled, SubjectStatus::Active],
                default => [],
            };
            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages(['target_status' => 'Niedozwolone przejście statusu uczestnika.']);
            }
            if ($target === SubjectStatus::Completed) {
                $incomplete = $locked->visits()->whereHas('formInstances', fn ($query) => $query->awaitingLock())->exists();
                $openQueries = $locked->visits()->whereHas('formInstances.queries', fn ($query) => $query->whereIn('status', ['open', 'answered']))->exists();
                if ($incomplete || $openQueries) {
                    throw ValidationException::withMessages(['target_status' => 'Zakończenie udziału wymaga zablokowania wszystkich wypełnionych formularzy i rozstrzygnięcia zapytań. Formularz, który nie będzie wypełniony, oznacz jako niedotyczący albo pominięty i podaj powód.']);
                }
            }
            $before = $locked->status->value;
            $locked->update(['status' => $target]);
            $locked->loadMissing('study.tenant');
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'subject.status_changed', $locked, [
                'subject_key' => $locked->subject_key,
                'before_status' => $before,
                'after_status' => $target->value,
            ], $data['reason'], $request);
        }, 3);

        return back()->with('status', 'Status uczestnika został zmieniony.');
    }
}
