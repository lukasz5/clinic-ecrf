<?php

namespace App\Http\Controllers;

use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubjectVisitController extends Controller
{
    public function store(
        Request $request,
        Subject $subject,
        ClinicalAccessService $access,
        OperationalGate $gate,
        AuditTrailService $audit,
        ActiveStudyBuildGate $buildGate,
    ): RedirectResponse {
        $access->assertSubject($request->user(), $subject, 'data.capture');
        $gate->assertCaptureAllowed($subject);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:50', Rule::unique('subject_visits')->where('subject_id', $subject->id)],
            'name' => ['required', 'string', 'max:255'],
            'sequence' => ['required', 'integer', 'min:1', Rule::unique('subject_visits')->where('subject_id', $subject->id)],
            'visit_type' => ['nullable', 'in:scheduled,repeating,unscheduled'],
            'occurrence_number' => ['nullable', 'integer', 'min:1'],
            'window_opens_at' => ['nullable', 'date'],
            'target_date' => ['nullable', 'date', 'after_or_equal:window_opens_at'],
            'window_closes_at' => ['nullable', 'date', 'after_or_equal:target_date'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['visit_type'] ??= 'unscheduled';
        $data['occurrence_number'] ??= 1;
        if ($data['visit_type'] === 'unscheduled' && trim((string) ($data['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => 'Wizyta poza harmonogramem wymaga podania powodu.']);
        }
        DB::transaction(function () use ($subject, $data, $audit, $request, $buildGate): void {
            $locked = Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            if (! $locked->allowsClinicalDataCollection()) {
                throw ValidationException::withMessages([
                    'consent' => 'Nowe dane kliniczne wymagają aktywnej zgody głównej i aktywnego statusu uczestnika.',
                ]);
            }
            $locked->loadMissing('study');
            $build = $buildGate->assertActive($locked->study);
            $definition = [
                'subject_uuid' => $locked->uuid,
                'build_uuid' => $build?->uuid,
                'code' => $data['code'],
                'sequence' => (int) $data['sequence'],
                'visit_type' => $data['visit_type'],
                'occurrence_number' => (int) $data['occurrence_number'],
                'window_opens_at' => $data['window_opens_at'] ?? null,
                'target_date' => $data['target_date'] ?? null,
                'window_closes_at' => $data['window_closes_at'] ?? null,
            ];
            $visit = $locked->visits()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'study_id' => $locked->study_id,
                'study_build_release_id' => $build?->id,
                'schedule_source' => 'manual',
                'materialization_key' => hash('sha256', CanonicalJson::encode($definition)),
                'schedule_definition_sha256' => hash('sha256', CanonicalJson::encode($definition)),
            ]);
            $locked->loadMissing('study.tenant');
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'visit.created', $visit, [
                'subject_key' => $locked->subject_key,
                'code' => $visit->code,
                'sequence' => $visit->sequence,
                'visit_type' => $visit->visit_type,
                'occurrence_number' => $visit->occurrence_number,
                'study_build_uuid' => $build?->uuid,
                'schedule_definition_sha256' => $visit->schedule_definition_sha256,
            ], $data['reason'] ?? 'Protocol visit scheduled', $request);
        }, 3);

        return back()->with('status', 'Wizyta została dodana.');
    }
}
