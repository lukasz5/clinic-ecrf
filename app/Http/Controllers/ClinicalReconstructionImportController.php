<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\DataManagement\ClinicalReconstructionPackageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicalReconstructionImportController extends Controller
{
    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        ClinicalReconstructionPackageService $packages,
    ): JsonResponse {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $validated = $request->validate(['package' => ['required', 'array']]);
        $study->loadMissing('tenant');
        $import = $packages->stage($study->tenant, $study, $validated['package'], $request->user());

        return response()->json([
            'uuid' => $import->uuid,
            'status' => $import->status,
            'package_sha256' => $import->package_sha256,
            'manifest_sha256' => $import->manifest_sha256,
            'verification_result' => $import->verification_result,
            'clinical_writes_performed' => false,
        ], $import->status === 'verified' ? 201 : 422);
    }
}
