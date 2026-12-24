<?php

namespace App\Http\Controllers;

use App\Models\ProtocolDeviation;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\ProtocolDeviationService;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ProtocolDeviationController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, ProtocolDeviationService $service): RedirectResponse
    {
        $site = $request->filled('subject_id')
            ? Subject::query()->where('study_id', $study->id)->find($request->integer('subject_id'))?->site
            : ($request->filled('study_site_id') ? $study->sites()->find($request->integer('study_site_id')) : null);
        $zone = ClinicTime::zoneFor($request, $site);
        $data = $request->validate([
            'study_site_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'category' => ['required', 'in:eligibility,consent,visit_window,treatment,data_collection,safety,other'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'priority' => ['required', 'in:low,medium,high,critical'],
            'detected_at' => ['required', 'date', ClinicTime::notInFuture($zone)],
            'due_at' => ['nullable', 'date', 'after:detected_at'],
            'assigned_to' => ['nullable', 'integer'],
        ]);
        if (! empty($data['subject_id'])) {
            $subject = Subject::query()->where('study_id', $study->id)->findOrFail($data['subject_id']);
            $access->assertSubject($request->user(), $subject, 'subject.manage');
        } else {
            $access->assertStudy($request->user(), $study, 'study.manage');
        }
        $service->create($study, ClinicTime::normalize($data, ['detected_at', 'due_at'], $zone), $request->user(), $request);

        return back()->with('status', 'Odchylenie protokołowe zostało zarejestrowane.');
    }

    public function update(Request $request, ProtocolDeviation $deviation, ClinicalAccessService $access, ProtocolDeviationService $service): RedirectResponse
    {
        $deviation->loadMissing('study');
        $access->assertStudy($request->user(), $deviation->study, 'study.manage');
        $data = $request->validate([
            'priority' => ['sometimes', 'in:low,medium,high,critical'],
            'status' => ['sometimes', 'in:open,triaged,in_progress,awaiting_verification,resolved,closed'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'assigned_to' => ['sometimes', 'nullable', 'integer'],
            'corrective_action' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'resolution_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);
        $service->update($deviation, $data, $request->user(), $request);

        return back()->with('status', 'Odchylenie zostało zaktualizowane.');
    }
}
