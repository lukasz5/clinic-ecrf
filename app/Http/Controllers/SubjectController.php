<?php

namespace App\Http\Controllers;

use App\Enums\SubjectStatus;
use App\Models\ConsentDocument;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Clinical\SubjectEnrollmentService;
use App\Services\Clinical\SubjectWorkflowGuide;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SubjectController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, OperationalGate $gate, AuditTrailService $audit): RedirectResponse
    {
        $siteInput = $request->validate(['study_site_id' => ['required', 'integer']]);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($siteInput['study_site_id']);
        $access->assertStudy($request->user(), $study, 'subject.manage', $site);
        $gate->assertScreeningAllowed($study, $site);

        $data = $request->validate([
            'study_site_id' => ['required', 'integer'],
            'subject_key' => ['nullable', 'alpha_dash:ascii', 'max:80', Rule::unique('subjects')->where('study_id', $study->id)],
            'screening_number' => ['nullable', 'string', 'max:80', Rule::unique('subjects')->where('study_id', $study->id)],
            'identity_vault_reference' => ['nullable', 'string', 'max:2048'],
            'year_month_of_birth' => ['nullable', 'date_format:Y-m'],
            'sex_at_birth' => ['nullable', 'in:female,male,intersex,unknown,not_reported'],
            'consent_language' => ['nullable', Rule::in($study->consentLanguages($site))],
        ]);
        $consentLanguage = $data['consent_language'] ?? $study->consentLanguages($site)->first();
        unset($data['consent_language']);

        $subject = DB::transaction(function () use ($request, $study, $site, $data, $consentLanguage, $audit): Subject {
            StudySite::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();
            $key = $data['subject_key'] ?? $this->nextSubjectKey($study, $site);
            $subject = $study->subjects()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'study_site_id' => $site->id,
                'subject_key' => $key,
                'year_month_of_birth' => isset($data['year_month_of_birth']) ? $data['year_month_of_birth'].'-01' : null,
                'status' => SubjectStatus::Screened,
                'screened_at' => now(),
                'attributes' => $consentLanguage === null ? null : ['consent_language' => $consentLanguage],
                'created_by' => $request->user()->id,
            ]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'subject.screened', $subject, [
                'subject_key' => $subject->subject_key,
                'site_code' => $site->code,
                'direct_identifiers_stored' => false,
            ], 'Screening record created', $request);

            return $subject;
        }, 3);

        return redirect()->route('subjects.show', $subject)->with('status', 'Uczestnik został zarejestrowany pseudonimowo.');
    }

    public function show(Request $request, Subject $subject, ClinicalAccessService $access, SubjectWorkflowGuide $guide): View
    {
        $access->assertSubject($request->user(), $subject);
        $subject->load([
            'study.forms' => fn ($query) => $query->where('status', 'published')->orderBy('code'),
            'study.consentDocuments' => fn ($query) => $query->where('status', 'approved')->orderByDesc('effective_from'),
            'site', 'consents' => fn ($query) => $query->latest('decision_at'),
            'eligibilityAssessments' => fn ($query) => $query->latest('assessed_at'),
            'visits.formInstances.form', 'visits.formInstances.queries', 'visits.formInstances.expectation',
            'visits.formInstances.repeatingGroupRows.tombstonedBy',
            'visits.formInstances.signatures.invalidation',
            'visits.formInstances.reviews.reviewer',
            'visits.formInstances.unlockRequests.requester',
            'safetyEvents' => fn ($query) => $query->latest('onset_at'),
        ]);

        $allows = fn (string $ability): bool => $access->allowsStudy($request->user(), $subject->study, $ability, $subject->site);

        return view('subjects.show', [
            'subject' => $subject,
            'consentDocuments' => $subject->study->consentDocuments->filter(
                fn (ConsentDocument $document): bool => $document->coversSite($subject->site)
                    && $document->languageCode() === $subject->consentLanguage(),
            )->values(),
            'nextStep' => $guide->nextStep($subject),
            'formHints' => $subject->visits->flatMap->formInstances
                ->mapWithKeys(fn (CrfFormInstance $instance): array => [$instance->id => $guide->formHint($instance, $subject->status === SubjectStatus::Withdrawn)])->all(),
            'canEnrollSubject' => $allows('subject.enroll'),
            'canManageConsent' => $allows('consent.manage'),
            'canManageQueries' => $allows('query.manage'),
            'canRespondQueries' => $allows('query.respond'),
            'canManageSafety' => $allows('safety.manage'),
            'canCreateCertifiedCopy' => $allows('data.read'),
            'canSignData' => $allows('data.sign'),
            'canLockData' => $allows('data.lock'),
            'canReviewData' => $allows('monitoring.verify'),
            'canCaptureData' => $allows('data.capture'),
            'canManageSubject' => $allows('subject.manage'),
        ]);
    }

    public function enroll(Request $request, Subject $subject, ClinicalAccessService $access, OperationalGate $gate, SubjectEnrollmentService $service): RedirectResponse
    {
        $access->assertSubject($request->user(), $subject, 'subject.enroll');
        $gate->assertEnrollmentAllowed($subject);
        $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $service->enroll($subject, $request->user(), $request);

        return back()->with('status', 'Uczestnik został włączony do badania.');
    }

    /** First free number at the site; the caller holds the lock on the site row. */
    private function nextSubjectKey(Study $study, StudySite $site): string
    {
        $number = $site->subjects()->count();
        do {
            $key = sprintf('%s-%04d', strtoupper($site->code), ++$number);
        } while ($study->subjects()->where('subject_key', $key)->exists());

        return $key;
    }
}
