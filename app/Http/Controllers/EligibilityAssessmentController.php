<?php

namespace App\Http\Controllers;

use App\Enums\SubjectStatus;
use App\Models\EligibilityAssessment;
use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EligibilityAssessmentController extends Controller
{
    public function store(Request $request, Subject $subject, ClinicalAccessService $access, OperationalGate $gate, AuditTrailService $audit): RedirectResponse
    {
        $access->assertSubject($request->user(), $subject, 'subject.enroll');
        $gate->assertScreeningAllowed($subject->study, $subject->site);
        $data = $request->validate([
            'criteria_version' => ['required', 'string', 'max:80'],
            'eligible' => ['required', 'boolean'],
            'attestation' => ['required', 'string', 'min:10', 'max:2000'],
            'responses' => ['nullable', 'array'],
        ]);

        DB::transaction(function () use ($request, $subject, $audit, $data): void {
            $locked = Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === SubjectStatus::Screened, 422, 'Ocenę kwalifikacji zapisuje się dla uczestnika w screeningu.');
            $assessment = EligibilityAssessment::query()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'subject_id' => $locked->id,
                'assessed_by' => $request->user()->id,
                'assessed_at' => now(),
            ]);
            if (! $assessment->eligible) {
                $locked->update(['status' => SubjectStatus::ScreenFailed]);
            }
            $locked->loadMissing('study.tenant');
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'subject.eligibility_assessed', $assessment, [
                'subject_key' => $locked->subject_key,
                'criteria_version' => $assessment->criteria_version,
                'eligible' => $assessment->eligible,
                'after_status' => $locked->status->value,
            ], $assessment->attestation, $request);
        }, 3);

        return back()->with('status', 'Ocena kryteriów kwalifikacji została zapisana.');
    }
}
