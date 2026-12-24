<?php

namespace App\Http\Controllers;

use App\Models\MedicalCodingAssignment;
use App\Models\Study;
use App\Models\TerminologyRelease;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\MedicalCodingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MedicalCodingController extends Controller
{
    public function importRelease(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        MedicalCodingService $service,
    ): JsonResponse {
        $access->assertStudy($request->user(), $study, 'coding.manage');
        $data = $request->validate([
            'standard' => ['required', 'in:meddra,whodrug,loinc,snomed_ct,icd_10,ucum,custom'],
            'version' => ['required', 'string', 'max:100'],
            'language' => ['sometimes', 'string', 'regex:/^[a-z]{2}(?:-[A-Z]{2})?$/', 'max:20'],
            'publisher' => ['required', 'string', 'max:255'],
            'source_uri' => ['nullable', 'url', 'max:1000'],
            'content_sha256' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'license_evidence_reference' => ['required', 'string', 'min:8', 'max:4000'],
        ]);

        return response()->json($service->importRelease($study, $request->user(), $data, $request), 201);
    }

    public function approveRelease(
        Request $request,
        TerminologyRelease $release,
        ClinicalAccessService $access,
        MedicalCodingService $service,
    ): JsonResponse {
        $release->loadMissing('study');
        $access->assertStudy($request->user(), $release->study, 'coding.manage');
        $data = $request->validate(['password' => ['required', 'string', 'max:1000']]);

        return response()->json($service->approveRelease($release, $request->user(), $data['password'], $request));
    }

    public function propose(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        MedicalCodingService $service,
    ): JsonResponse {
        $access->assertStudy($request->user(), $study, 'coding.manage');
        $data = $request->validate([
            'terminology_release_id' => ['required', 'integer'],
            'source_type' => ['required', 'in:safety_event,device_incident,protocol_deviation'],
            'source_id' => ['required', 'integer', 'min:1'],
            'source_field' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:200'],
            'preferred_term' => ['required', 'string', 'min:1', 'max:1000'],
            'code_metadata' => ['sometimes', 'array'],
            'code_metadata.lookup_evidence_sha256' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'code_metadata.level' => ['nullable', 'string', 'max:100'],
            'code_metadata.adapter_version' => ['nullable', 'string', 'max:100'],
            'rationale' => ['nullable', 'string', 'max:4000'],
        ]);
        $release = TerminologyRelease::query()->where('study_id', $study->id)->findOrFail($data['terminology_release_id']);

        return response()->json($service->propose($study, $release, $request->user(), $data, $request), 201);
    }

    public function review(
        Request $request,
        MedicalCodingAssignment $assignment,
        ClinicalAccessService $access,
        MedicalCodingService $service,
    ): JsonResponse {
        $assignment->loadMissing('study');
        $access->assertStudy($request->user(), $assignment->study, 'coding.manage');
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'password' => ['required', 'string', 'max:1000'],
        ]);

        return response()->json($service->review(
            $assignment,
            $request->user(),
            $data['decision'],
            $data['password'],
            $request,
        ));
    }
}
