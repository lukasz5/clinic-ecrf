<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyCloseoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudyCloseoutController extends Controller
{
    public function prepare(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        StudyCloseoutService $closeout,
    ): JsonResponse {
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

        return response()->json([
            'uuid' => $snapshot->uuid,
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
    ): JsonResponse {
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

        return response()->json([
            'uuid' => $approval->uuid,
            'approval_sha256' => $approval->approval_sha256,
            'approved_at' => $approval->approved_at?->utc()->toIso8601String(),
        ], 201);
    }
}
