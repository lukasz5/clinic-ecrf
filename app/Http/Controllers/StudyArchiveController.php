<?php

namespace App\Http\Controllers;

use App\Models\ArchiveCheckpoint;
use App\Models\Study;
use App\Models\StudyArchiveRequest;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyArchiveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StudyArchiveController extends Controller
{
    public function prepare(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        StudyArchiveService $archives,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $validated = $request->validate([
            'archive_checkpoint_id' => ['required', 'integer'],
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $checkpoint = ArchiveCheckpoint::query()
            ->where('study_id', $study->id)
            ->findOrFail($validated['archive_checkpoint_id']);
        $archives->prepare(
            $study,
            $checkpoint,
            $request->user(),
            $validated['password'],
            $validated['reason'],
            $request,
        );

        return back()->with('status', 'Wniosek o archiwizację zapisano. Teraz zatwierdza go druga osoba.');
    }

    public function approve(
        Request $request,
        StudyArchiveRequest $archiveRequest,
        ClinicalAccessService $access,
        StudyArchiveService $archives,
    ): RedirectResponse {
        $archiveRequest->loadMissing('study');
        $access->assertStudy($request->user(), $archiveRequest->study, 'study.manage');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'attestation' => ['required', 'string', 'min:20', 'max:4000'],
        ]);
        $archives->approve(
            $archiveRequest,
            $request->user(),
            $validated['password'],
            $validated['attestation'],
            $request,
        );

        return back()->with('status', 'Badanie zostało zarchiwizowane.');
    }

    public function reject(
        Request $request,
        StudyArchiveRequest $archiveRequest,
        ClinicalAccessService $access,
        StudyArchiveService $archives,
    ): RedirectResponse {
        $archiveRequest->loadMissing('study');
        $access->assertStudy($request->user(), $archiveRequest->study, 'study.manage');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $archives->reject(
            $archiveRequest,
            $request->user(),
            $validated['password'],
            $validated['reason'],
            $request,
        );

        return back()->with('status', 'Wniosek o archiwizację odrzucono. Możesz przygotować nowy.');
    }
}
