<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyCloseoutOverview;
use App\Services\Clinical\StudyCloseoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StudyCloseoutController extends Controller
{
    public function show(Request $request, Study $study, ClinicalAccessService $access, StudyCloseoutOverview $overview): View
    {
        $canManage = $access->allowsStudy($request->user(), $study, 'study.manage');
        if (! $canManage) {
            $access->assertStudy($request->user(), $study, 'data.lock');
        }

        return view('studies.closeout', [
            'study' => $study,
            'canManage' => $canManage,
            'canLock' => $access->allowsStudy($request->user(), $study, 'data.lock'),
            ...$overview->build($study),
        ]);
    }

    public function prepare(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        StudyCloseoutService $closeout,
    ): JsonResponse|RedirectResponse {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $snapshot = $closeout->prepare(
            $study,
            $request->user(),
            $validated['password'],
            $validated['reason'],
            $request,
        );

        if (! $request->expectsJson()) {
            return back()->with('status', 'Podsumowanie jest gotowe. Teraz zatwierdza je druga uprawniona osoba.');
        }

        return response()->json([
            'uuid' => $snapshot->uuid,
            'attempt' => $snapshot->attempt,
            'lock_generation' => $snapshot->lock_generation,
            'snapshot_sha256' => $snapshot->snapshot_sha256,
            'manifest_sha256' => $snapshot->manifest_sha256,
            'reconstruction_sha256' => $snapshot->reconstruction_sha256,
            'made_at' => $snapshot->made_at?->utc()->toIso8601String(),
        ], 201);
    }

    public function approve(
        Request $request,
        StudyCloseoutSnapshot $snapshot,
        ClinicalAccessService $access,
        StudyCloseoutService $closeout,
    ): JsonResponse|RedirectResponse {
        $snapshot->loadMissing('study');
        $access->assertStudy($request->user(), $snapshot->study, 'data.lock');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'attestation' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $approval = $closeout->approve(
            $snapshot,
            $request->user(),
            $validated['password'],
            $validated['attestation'],
            $request,
        );

        if (! $request->expectsJson()) {
            return back()->with('status', 'Podsumowanie zostało zatwierdzone. Można zablokować bazę.');
        }

        return response()->json([
            'uuid' => $approval->uuid,
            'approval_sha256' => $approval->approval_sha256,
            'approved_at' => $approval->approved_at?->utc()->toIso8601String(),
        ], 201);
    }
}
