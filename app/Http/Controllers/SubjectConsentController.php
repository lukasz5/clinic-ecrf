<?php

namespace App\Http\Controllers;

use App\Enums\SubjectStatus;
use App\Models\ConsentDocument;
use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Clinical\ReconsentService;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubjectConsentController extends Controller
{
    public function store(
        Request $request,
        Subject $subject,
        ClinicalAccessService $access,
        OperationalGate $gate,
        AuditTrailService $audit,
        ReconsentService $reconsent,
        ActiveConsentGate $consentGate,
    ): RedirectResponse {
        $access->assertSubject($request->user(), $subject, 'consent.manage');
        $gate->assertConsentAllowed($subject);
        $subject->loadMissing('study', 'site');
        $zone = ClinicTime::zoneFor($request, $subject->site);
        $data = $request->validate([
            'consent_document_id' => ['nullable', 'integer'],
            'consent_type' => ['nullable', 'alpha_dash:ascii', 'max:80'],
            'language_code' => ['nullable', 'regex:/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/', 'max:12'],
            'document_version' => ['nullable', 'string', 'max:80'],
            'document_sha256' => ['nullable', 'regex:/^[a-f0-9]{64}$/i'],
            'status' => ['required', 'in:given,declined,withdrawn'],
            'method' => ['required', 'in:paper,electronic,witnessed'],
            'authentication_method' => ['nullable', 'in:documented_observation,identity_verified,eidas,qualified_electronic_signature'],
            'decision_at' => ['required', 'date', ClinicTime::notInFuture($zone)],
            'effective_at' => ['required', 'date', 'after_or_equal:decision_at'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $data = ClinicTime::normalize($data, ['decision_at', 'effective_at'], $zone);

        $languageCode = strtolower((string) ($data['language_code'] ?? $subject->consentLanguage()));
        $requiresBuildConsent = (bool) config('clinic.release.require_active_study_build', true)
            && $subject->study->active_study_build_release_id !== null;

        $document = isset($data['consent_document_id'])
            ? ConsentDocument::query()
                ->where('study_id', $subject->study_id)
                ->where('status', 'approved')
                ->findOrFail($data['consent_document_id'])
            : null;
        if ((config('clinic.release.require_registered_consent_document') || $requiresBuildConsent) && ! $document) {
            if ($requiresBuildConsent) {
                $requirement = $consentGate->currentRequirement(
                    $subject,
                    (string) ($data['consent_type'] ?? 'main_icf'),
                    $languageCode,
                    $data['decision_at'],
                    $request->user(),
                );
                $document = ConsentDocument::query()->findOrFail($requirement->consent_document_id);
            }
        }
        if ((config('clinic.release.require_registered_consent_document') || $requiresBuildConsent) && ! $document) {
            throw ValidationException::withMessages([
                'consent_document_id' => 'Wybierz zatwierdzoną wersję dokumentu zgody.',
            ]);
        }
        if (! $document && (! isset($data['consent_type'], $data['document_version'], $data['document_sha256']))) {
            throw ValidationException::withMessages([
                'document_version' => 'Wymagane są dane wersji dokumentu zgody.',
            ]);
        }
        $requirement = null;
        if ($document) {
            if ($document->effective_from?->gt(Carbon::parse($data['decision_at']))) {
                throw ValidationException::withMessages([
                    'consent_document_id' => 'Wybrana wersja dokumentu nie obowiązywała w chwili decyzji.',
                ]);
            }
            $data['consent_type'] = $document->consent_type;
            $data['document_version'] = $document->version;
            $data['document_sha256'] = $document->document_sha256;
            if ($requiresBuildConsent) {
                $requirement = $consentGate->assertDocumentCurrent(
                    $subject,
                    $document,
                    $languageCode,
                    $data['decision_at'],
                    $request->user(),
                );
            }
        }
        $consentDocumentId = $document?->id;
        unset($data['consent_document_id']);

        DB::transaction(function () use (
            $request,
            $subject,
            $data,
            $audit,
            $reconsent,
            $consentDocumentId,
            $requirement,
            $languageCode,
            $consentGate,
        ): void {
            $locked = Subject::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $supersedes = $locked->consents()
                ->where('consent_type', $data['consent_type'])
                ->orderByDesc('decision_at')->orderByDesc('id')
                ->first();
            $evidence = $requirement
                ? $consentGate->decisionEvidence(
                    $locked,
                    $requirement,
                    $data['status'],
                    $data['method'],
                    $data['decision_at'],
                    $supersedes,
                )
                : null;
            $consent = $locked->consents()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'study_build_release_id' => $requirement?->study_build_release_id,
                'study_build_consent_requirement_id' => $requirement?->id,
                'consent_document_id' => $consentDocumentId,
                'study_site_id' => $locked->study_site_id,
                'country_code' => $locked->site()->value('country_code'),
                'language_code' => $languageCode,
                'authentication_method' => $data['authentication_method'] ?? 'documented_observation',
                'authenticated_at' => now(),
                'recorded_by' => $request->user()->id,
                'withdrawn_at' => $data['status'] === 'withdrawn' ? Carbon::parse($data['decision_at']) : null,
                'supersedes_subject_consent_id' => $supersedes?->id,
                'decision_evidence' => $evidence,
                'decision_evidence_sha256' => $evidence
                    ? hash('sha256', CanonicalJson::encode($evidence))
                    : null,
            ]);
            if ($data['consent_type'] === 'main_icf'
                && $data['status'] === 'withdrawn'
                && in_array($locked->status, [SubjectStatus::Enrolled, SubjectStatus::Active, SubjectStatus::Randomized], true)) {
                $locked->update(['status' => SubjectStatus::Withdrawn, 'withdrawn_at' => Carbon::parse($data['decision_at'])]);
            }
            $locked->loadMissing('study.tenant');
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'consent.'.$data['status'], $consent, [
                'subject_key' => $locked->subject_key,
                'consent_type' => $data['consent_type'],
                'document_version' => $data['document_version'],
                'document_sha256' => strtolower($data['document_sha256']),
                'method' => $data['method'],
                'decision_at' => $data['decision_at'],
                'study_build_uuid' => $requirement?->build?->uuid,
                'consent_requirement_uuid' => $requirement?->uuid,
                'decision_evidence_sha256' => $consent->decision_evidence_sha256,
            ], 'Consent decision recorded', $request);
            $reconsent->recordDecision($consent, $request->user(), $request);
        }, 3);

        return back()->with('status', 'Decyzja dotycząca zgody została zapisana.');
    }
}
