<?php

namespace App\Http\Controllers;

use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\CrfForm;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Integrations\ClinicalMappingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;

class ClinicalMappingController extends Controller
{
    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        ClinicalMappingService $service,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'form.manage');
        $validated = $request->validate([
            'clinical_integration_id' => ['required', 'integer'],
            'crf_form_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'source_standard' => ['required', 'in:fhir_r4,hl7_v2,cdisc_odm_1_3_2,cdisc_odm_2_0'],
            'source_profile' => ['nullable', 'url', 'max:500'],
            'source_expression' => ['required', 'string', 'max:1000'],
            'target_field_path' => ['required', 'string', 'max:500'],
            'transform_definition' => ['nullable'],
        ]);
        $integration = ClinicalIntegration::query()->where('study_id', $study->id)->findOrFail($validated['clinical_integration_id']);
        $form = CrfForm::query()->where('study_id', $study->id)->where('status', 'published')->findOrFail($validated['crf_form_id']);
        $validated['transform_definition'] = $this->decodeTransform($validated['transform_definition'] ?? []);
        $service->create($integration, $form, $validated, $request->user(), $request);

        return back()->with('status', 'Wersja mapowania została utworzona i oczekuje na niezależne zatwierdzenie.');
    }

    public function approve(
        Request $request,
        ClinicalMappingVersion $mapping,
        ClinicalAccessService $access,
        ClinicalMappingService $service,
    ): RedirectResponse {
        $mapping->loadMissing('study');
        $access->assertStudy($request->user(), $mapping->study, 'form.manage');
        $validated = $request->validate(['password' => ['required', 'string']]);
        $service->approve($mapping, $request->user(), $validated['password'], $request);

        return back()->with('status', 'Mapowanie zostało niezależnie zatwierdzone.');
    }

    private function decodeTransform(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value === null || trim((string) $value) === '') {
            return [];
        }

        try {
            $decoded = json_decode((string) $value, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ValidationException::withMessages(['transform_definition' => 'Nieprawidłowy JSON transformacji: '.$exception->getMessage()]);
        }
        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['transform_definition' => 'Transformacja musi być obiektem JSON.']);
        }

        return $decoded;
    }
}
