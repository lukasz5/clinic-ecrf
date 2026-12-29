<?php

namespace App\Http\Controllers;

use App\Enums\FormStatus;
use App\Enums\StudyRole;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\StudyMembership;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Clinical\VisitExpectationService;
use App\Services\Crf\CrfDataService;
use App\Services\Crf\CrfInputNormalizer;
use App\Services\Crf\CrfSignatureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class CrfFormInstanceController extends Controller
{
    public function store(
        Request $request,
        SubjectVisit $visit,
        ClinicalAccessService $access,
        OperationalGate $gate,
        AuditTrailService $audit,
        ActiveStudyBuildGate $buildGate,
        VisitExpectationService $expectations,
    ): RedirectResponse {
        $visit->loadMissing('subject.study.tenant');
        $access->assertSubject($request->user(), $visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($visit->subject);
        $data = $request->validate(['crf_form_id' => ['required', 'integer']]);
        $form = CrfForm::query()->where('study_id', $visit->subject->study_id)->where('status', 'published')->findOrFail($data['crf_form_id']);
        $build = $buildGate->assertVisit($visit, true);
        if ($build && ! $buildGate->containsFormForVisit($build, $visit, $form)) {
            throw ValidationException::withMessages([
                'crf_form_id' => 'Formularz nie należy do aktywnego pakietu konfiguracji.',
            ]);
        }
        DB::transaction(function () use ($visit, $form, $audit, $request, $build, $buildGate, $expectations): void {
            $subject = Subject::query()->whereKey($visit->subject_id)->lockForUpdate()->firstOrFail();
            if (! $subject->allowsClinicalDataCollection()) {
                throw ValidationException::withMessages([
                    'consent' => 'Przypisanie CRF wymaga aktywnej zgody głównej i aktywnego statusu uczestnika.',
                ]);
            }
            $instance = CrfFormInstance::query()->firstOrCreate(
                ['subject_visit_id' => $visit->id, 'crf_form_id' => $form->id],
                [
                    'uuid' => (string) Str::uuid(),
                    'study_id' => $subject->study_id,
                    'study_build_release_id' => $build?->id,
                    'status' => FormStatus::NotStarted,
                    'source' => 'manual',
                ],
            );
            $buildGate->assertInstance($instance, true);
            if ($build) {
                $expectations->expectInstance($instance, null, $request->user(), $request);
            }
            if ($instance->wasRecentlyCreated) {
                $subject->loadMissing('study.tenant');
                $audit->record($subject->study->tenant, $subject->study, $request->user(), 'crf.instance_created', $instance, [
                    'subject_key' => $subject->subject_key,
                    'visit_code' => $visit->code,
                    'form_code' => $form->code,
                    'form_version' => $form->version,
                    'schema_sha256' => $form->schema_sha256,
                ], 'CRF assigned to visit', $request);
            }
        }, 3);

        return back()->with('status', 'Formularz został przypisany do wizyty.');
    }

    public function update(
        Request $request,
        CrfFormInstance $instance,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfDataService $service,
        CrfInputNormalizer $normalizer,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing(['visit.subject.site', 'form']);
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($instance->visit->subject);
        $validated = $request->validate([
            'data' => ['required_without:fields'],
            'fields' => ['required_without:data', 'array'],
            'fields.*' => ['array'],
            'fields.*.path' => ['required_with:fields', 'string'],
            'fields.*.value' => ['sometimes', 'nullable'],
            'fields.*.values' => ['sometimes', 'array'],
            'fields.*.values.*' => ['string', 'max:500'],
            'fields.*.missing_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fields.*.missing_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'fields.*.partial_year' => ['sometimes', 'nullable', 'string', 'max:4'],
            'fields.*.partial_month' => ['sometimes', 'nullable', 'string', 'max:2'],
            'fields.*.partial_day' => ['sometimes', 'nullable', 'string', 'max:2'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $data = array_key_exists('fields', $validated)
            ? $normalizer->normalize(
                $instance->form->schema_definition,
                $validated['fields'],
                $instance->visit->subject->site->timezone,
            )
            : $this->decodeData($validated['data']);
        $updated = $service->save($instance, $data, $validated['expected_revision'], $validated['reason'] ?? null, $request->user(), $request);

        if ($request->expectsJson()) {
            return response()->json($updated);
        }

        return back()->with('status', 'Dane formularza zostały zapisane.');
    }

    public function complete(Request $request, CrfFormInstance $instance, ClinicalAccessService $access, OperationalGate $gate, CrfDataService $service): JsonResponse|RedirectResponse
    {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.capture');
        $gate->assertRecordClosureAllowed($instance->visit->subject);
        $validated = $request->validate(['incomplete_reason' => ['nullable', 'string', 'min:10', 'max:2000']]);
        $completed = $service->complete($instance, $request->user(), $request, $validated['incomplete_reason'] ?? null);

        return $request->expectsJson() ? response()->json($completed) : back()->with('status', 'Formularz został ukończony.');
    }

    public function sign(Request $request, CrfFormInstance $instance, ClinicalAccessService $access, OperationalGate $gate, CrfSignatureService $service): JsonResponse|RedirectResponse
    {
        $instance->loadMissing('visit.subject.study');
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'meaning' => ['required', 'in:investigator_approval,data_management_approval'],
            'reason' => ['nullable', 'string', 'min:10', 'max:2000'],
        ]);
        $ability = $validated['meaning'] === 'investigator_approval' ? 'data.sign' : 'data.lock';
        $access->assertSubject($request->user(), $instance->visit->subject, $ability);
        $gate->assertRecordClosureAllowed($instance->visit->subject);
        $allowedRoles = $validated['meaning'] === 'investigator_approval'
            ? [StudyRole::Investigator->value]
            : [StudyRole::SponsorAdmin->value, StudyRole::DataManager->value];
        $hasSigningDelegation = StudyMembership::query()
            ->where('study_id', $instance->visit->subject->study_id)
            ->where('user_id', $request->user()->id)
            ->where('is_active', true)
            ->whereIn('role', $allowedRoles)
            ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $instance->visit->subject->study_site_id))
            ->exists();
        abort_unless($hasSigningDelegation, 403, 'Podpis wymaga aktywnej delegacji właściwej roli w badaniu.');

        $signature = $service->sign($instance, $request->user(), $validated['password'], $validated['meaning'], $request);

        return $request->expectsJson() ? response()->json($signature, 201) : back()->with('status', 'Podpis elektroniczny został złożony.');
    }

    public function lock(Request $request, CrfFormInstance $instance, ClinicalAccessService $access, OperationalGate $gate, CrfDataService $service): JsonResponse|RedirectResponse
    {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.lock');
        $gate->assertReviewAllowed($instance->visit->subject);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $locked = $service->lock($instance, $request->user(), $validated['reason'], $request);

        return $request->expectsJson() ? response()->json($locked) : back()->with('status', 'Formularz został zablokowany.');
    }

    private function decodeData(mixed $data): array
    {
        if (is_array($data)) {
            return $data;
        }

        try {
            $decoded = json_decode((string) $data, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ValidationException::withMessages(['data' => 'Nieprawidłowy JSON: '.$exception->getMessage()]);
        }

        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['data' => 'Dane formularza muszą być obiektem JSON.']);
        }

        return $decoded;
    }
}
