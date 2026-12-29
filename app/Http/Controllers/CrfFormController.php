<?php

namespace App\Http\Controllers;

use App\Models\CrfForm;
use App\Models\Study;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyConfigurationGate;
use App\Services\Crf\ClinicCrfCanonicalJson;
use App\Services\Crf\CrfPackageImportService;
use App\Services\Crf\CrfSchemaValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

class CrfFormController extends Controller
{
    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        CrfSchemaValidator $validator,
        AuditTrailService $audit,
        StudyConfigurationGate $configuration,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'form.manage');
        $request->merge([
            'code' => strtoupper((string) $request->input('code')),
            '_crf_draft_study_id' => $study->id,
        ]);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:60'],
            'name' => ['required', 'string', 'max:255'],
            'version' => [
                'required', 'integer', 'min:1',
                Rule::unique('crf_forms')->where(fn ($query) => $query->where('study_id', $study->id)->where('code', $request->string('code'))),
            ],
            'schema_definition' => ['required'],
        ]);
        $decoded = $this->decodeDefinition($data['schema_definition']);
        $validator->validateDefinition($decoded['definition']);
        $canonical = ClinicCrfCanonicalJson::encode($decoded['definition_for_storage']);
        DB::transaction(function () use ($study, $data, $decoded, $canonical, $request, $audit, $configuration): void {
            $configuration->assertOpen($study);
            $form = $study->forms()->create([
                'uuid' => (string) Str::uuid(),
                'code' => $data['code'],
                'name' => $data['name'],
                'version' => $data['version'],
                'status' => 'draft',
                'schema_definition' => $decoded['definition_for_storage'],
                'schema_sha256' => hash('sha256', $canonical),
                'created_by' => $request->user()->id,
            ]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'crf.definition_created', $form, [
                'code' => $form->code, 'version' => $form->version, 'schema_sha256' => $form->schema_sha256,
            ], 'Draft CRF definition created', $request);
        }, 3);

        return back()->with('status', 'Wersja robocza formularza została utworzona.');
    }

    public function importPackage(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        CrfPackageImportService $packages,
        AuditTrailService $audit,
        StudyConfigurationGate $configuration,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'form.manage');
        $request->validate([
            'package_file' => ['required', 'file', 'max:2048'],
            'code' => ['nullable', 'string', 'max:60'],
            'name' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'integer', 'min:1'],
        ]);
        $uploaded = $request->file('package_file');
        $path = $uploaded?->getRealPath();
        $source = is_string($path) ? file_get_contents($path) : false;
        if (! is_string($source)) {
            throw ValidationException::withMessages(['package_file' => 'Nie udało się bezpiecznie odczytać przesłanego pliku.']);
        }
        $decoded = $packages->decode($source);
        $packageForm = $decoded['form'] ?? [];
        $requestedCode = trim((string) $request->input('code', ''));
        $requestedName = trim((string) $request->input('name', ''));
        $requestedVersion = $request->input('version');
        $metadata = [
            'code' => strtoupper($requestedCode !== '' ? $requestedCode : (string) ($packageForm['code'] ?? '')),
            'name' => $requestedName !== '' ? $requestedName : (string) ($packageForm['name'] ?? ''),
            'version' => $requestedVersion !== null && $requestedVersion !== ''
                ? (int) $requestedVersion
                : ($packageForm['version'] ?? null),
        ];
        $metadata = Validator::make($metadata, [
            'code' => ['required', 'alpha_dash:ascii', 'max:60'],
            'name' => ['required', 'string', 'max:255'],
            'version' => [
                'required', 'integer', 'min:1',
                Rule::unique('crf_forms')->where(fn ($query) => $query
                    ->where('study_id', $study->id)
                    ->where('code', $metadata['code'])),
            ],
        ])->validate();

        DB::transaction(function () use ($study, $metadata, $decoded, $request, $audit, $configuration): void {
            $configuration->assertOpen($study);
            $form = $study->forms()->create([
                'uuid' => (string) Str::uuid(),
                'code' => $metadata['code'],
                'name' => $metadata['name'],
                'version' => $metadata['version'],
                'status' => 'draft',
                'schema_definition' => $decoded['definition_for_storage'],
                'schema_sha256' => $decoded['definition_sha256'],
                'created_by' => $request->user()->id,
            ]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'crf.definition_imported', $form, [
                'code' => $form->code,
                'version' => $form->version,
                'format' => $decoded['format'],
                'schema_sha256' => $decoded['definition_sha256'],
                'transport_definition_sha256' => $decoded['transport_definition_sha256'],
                'package_sha256' => $decoded['package_sha256'],
                'presentation_sha256' => $decoded['presentation_sha256'],
                'presentation_retained_in_studio_only' => $decoded['has_presentation'],
                'generator' => $decoded['provenance']['generator'] ?? null,
                'generator_version' => $decoded['provenance']['generator_version'] ?? null,
            ], 'OSS CRF package imported as a controlled draft', $request);
        }, 3);

        $message = 'Pakiet został ponownie zwalidowany na serwerze i zapisany jako wersja robocza.';
        if ($decoded['has_presentation']) {
            $message .= ' Sekcje i teksty pomocnicze pozostają w pliku Studio; walidowany rdzeń clinic-crf.v2 został zachowany bez zmian.';
        }

        return back()->with('status', $message);
    }

    public function publish(
        Request $request,
        CrfForm $form,
        ClinicalAccessService $access,
        AuditTrailService $audit,
        CrfSchemaValidator $validator,
        StudyConfigurationGate $configuration,
    ): RedirectResponse {
        $form->loadMissing('study.tenant');
        $access->assertStudy($request->user(), $form->study, 'form.manage');

        DB::transaction(function () use ($form, $audit, $request, $validator, $configuration): void {
            $configuration->assertOpen($form->study);
            $locked = CrfForm::query()->whereKey($form->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant');
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Tylko wersja robocza może zostać opublikowana.']);
            }
            if (config('clinic.release.require_independent_approval') && $locked->created_by === $request->user()->id) {
                throw ValidationException::withMessages(['approval' => 'Publikacja wymaga niezależnej drugiej osoby.']);
            }
            $validator->validateDefinition($locked->schema_definition);
            $document = $locked->schemaDefinitionDocument();
            $calculatedHash = hash('sha256', ClinicCrfCanonicalJson::encode($document));
            $legacyDefinition = json_decode(
                json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                true,
                128,
                JSON_THROW_ON_ERROR,
            );
            $legacyHash = hash('sha256', CanonicalJson::encode($legacyDefinition));
            if (! hash_equals($locked->schema_sha256, $calculatedHash)
                && ! hash_equals($locked->schema_sha256, $legacyHash)) {
                throw ValidationException::withMessages([
                    'schema_definition' => 'Integralność definicji CRF nie została potwierdzona. Utwórz nową wersję i ponów przegląd.',
                ]);
            }
            $locked->update(['status' => 'published', 'published_by' => $request->user()->id, 'published_at' => now()]);
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'crf.definition_published', $locked, [
                'code' => $locked->code,
                'version' => $locked->version,
                'schema_sha256' => $locked->schema_sha256,
                'created_by' => $locked->created_by,
                'published_by' => $request->user()->id,
            ], 'Independent metadata release approval', $request);
        }, 3);

        return back()->with('status', 'Formularz został opublikowany jako niezmienna wersja.');
    }

    /**
     * @return array{definition: array<string, mixed>, definition_for_storage: stdClass}
     */
    private function decodeDefinition(mixed $definition): array
    {
        if (is_array($definition)) {
            if (array_is_list($definition)) {
                throw ValidationException::withMessages(['schema_definition' => 'Definicja musi być obiektem JSON.']);
            }

            $definition = json_encode(
                $definition,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        }

        try {
            $decoded = json_decode((string) $definition, true, 128, JSON_THROW_ON_ERROR);
            $shape = json_decode((string) $definition, false, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ValidationException::withMessages(['schema_definition' => 'Nieprawidłowy JSON: '.$exception->getMessage()]);
        }

        if (! is_array($decoded) || array_is_list($decoded) || ! $shape instanceof stdClass) {
            throw ValidationException::withMessages(['schema_definition' => 'Definicja musi być obiektem JSON.']);
        }

        return ['definition' => $decoded, 'definition_for_storage' => $shape];
    }
}
