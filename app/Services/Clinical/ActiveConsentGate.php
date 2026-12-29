<?php

namespace App\Services\Clinical;

use App\Enums\SubjectStatus;
use App\Models\ConsentDocument;
use App\Models\StudyBuildConsentRequirement;
use App\Models\StudyBuildRelease;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ActiveConsentGate
{
    public function __construct(private readonly ActiveStudyBuildGate $builds) {}

    /** @return Collection<int, StudyBuildConsentRequirement> */
    public function materializeRequirements(StudyBuildRelease $build, ?User $actor = null): Collection
    {
        $requirements = collect();
        foreach ($build->manifest['consent_documents'] ?? [] as $definition) {
            if (! is_array($definition) || ! isset($definition['uuid'], $definition['document_sha256'])) {
                continue;
            }
            $document = ConsentDocument::query()
                ->where('study_id', $build->study_id)
                ->where('uuid', $definition['uuid'])
                ->where('document_sha256', $definition['document_sha256'])
                ->first();
            if (! $document || ! in_array($document->status, ['approved', 'retired'], true)) {
                throw ValidationException::withMessages([
                    'consent' => 'Pakiet konfiguracji odwołuje się do niedostępnej lub niezatwierdzonej wersji dokumentu zgody.',
                ]);
            }
            $scope = [
                'consent_type' => $document->consent_type,
                'study_site_id' => $document->study_site_id,
                'country_code' => $document->country_code ? strtoupper($document->country_code) : null,
                'language_code' => strtolower($document->language_code ?: 'pl'),
            ];
            $scopeKey = hash('sha256', CanonicalJson::encode($scope));
            $payload = [
                ...$scope,
                'build_uuid' => $build->uuid,
                'document_uuid' => $document->uuid,
                'document_version' => $document->version,
                'document_sha256' => $document->document_sha256,
                'effective_from' => $document->effective_from?->utc()->toIso8601String(),
                'effective_to' => $definition['effective_to'] ?? null,
            ];
            $requirement = StudyBuildConsentRequirement::query()->where([
                'study_build_release_id' => $build->id,
                'scope_key' => $scopeKey,
            ])->first();
            if ($requirement && ($requirement->consent_document_id !== $document->id
                || $requirement->document_sha256 !== $document->document_sha256)) {
                throw ValidationException::withMessages([
                    'consent' => 'Pakiet konfiguracji zawiera więcej niż jedną wersję dokumentu zgody dla tego samego zakresu.',
                ]);
            }
            $requirement ??= StudyBuildConsentRequirement::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $build->study_id,
                'study_build_release_id' => $build->id,
                'consent_document_id' => $document->id,
                'study_site_id' => $document->study_site_id,
                'country_code' => $scope['country_code'],
                'language_code' => $scope['language_code'],
                'consent_type' => $document->consent_type,
                'required' => true,
                'effective_from' => $document->effective_from ?? $document->approved_at ?? now(),
                'effective_to' => $definition['effective_to'] ?? null,
                'document_version' => $document->version,
                'document_sha256' => $document->document_sha256,
                'scope_key' => $scopeKey,
                'definition_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                'materialized_by' => $actor?->id,
                'materialized_at' => now(),
            ]);
            $requirements->push($requirement);
        }

        return $requirements;
    }

    public function currentRequirement(
        Subject $subject,
        string $consentType = 'main_icf',
        string $languageCode = 'pl',
        mixed $at = null,
        ?User $actor = null,
    ): StudyBuildConsentRequirement {
        $subject->loadMissing('study', 'site');
        $build = $this->builds->assertActive($subject->study);
        if ($build === null) {
            throw ValidationException::withMessages(['consent' => 'Ustalenie obowiązującego dokumentu zgody wymaga aktywnego pakietu konfiguracji.']);
        }
        $this->materializeRequirements($build, $actor);
        $at = $at ? Carbon::parse($at) : now();
        $languageCode = strtolower($languageCode);
        $country = strtoupper((string) $subject->site->country_code);

        $candidates = StudyBuildConsentRequirement::query()
            ->where('study_build_release_id', $build->id)
            ->where('consent_type', $consentType)
            ->where('language_code', $languageCode)
            ->where('required', true)
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $subject->study_site_id))
            ->where(fn ($query) => $query->whereNull('country_code')->orWhere('country_code', $country))
            ->get()
            ->map(fn (StudyBuildConsentRequirement $requirement): array => [
                'requirement' => $requirement,
                'specificity' => ($requirement->study_site_id ? 2 : 0) + ($requirement->country_code ? 1 : 0),
            ])
            ->sortByDesc('specificity')
            ->values();
        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'consent' => "Brak obowiązującego w tym czasie dokumentu zgody typu {$consentType} dla ośrodka, kraju i języka {$languageCode}.",
            ]);
        }
        $best = (int) $candidates->first()['specificity'];
        $bestCandidates = $candidates->where('specificity', $best);
        if ($bestCandidates->count() !== 1) {
            throw ValidationException::withMessages([
                'consent' => 'Dla uczestnika obowiązuje więcej niż jeden dokument zgody; operacja została zablokowana.',
            ]);
        }

        return $bestCandidates->first()['requirement'];
    }

    public function assertDocumentCurrent(
        Subject $subject,
        ConsentDocument $document,
        string $languageCode,
        mixed $at,
        ?User $actor = null,
    ): StudyBuildConsentRequirement {
        $requirement = $this->currentRequirement(
            $subject,
            $document->consent_type,
            $languageCode,
            $at,
            $actor,
        );
        if ($requirement->consent_document_id !== $document->id) {
            throw ValidationException::withMessages([
                'consent_document_id' => 'Wybrany dokument zgody nie obowiązuje tego uczestnika w chwili decyzji.',
            ]);
        }

        return $requirement;
    }

    public function assertActive(
        Subject $subject,
        string $consentType = 'main_icf',
        string $languageCode = 'pl',
    ): SubjectConsent {
        $requirement = $this->currentRequirement($subject, $consentType, $languageCode);
        $consent = SubjectConsent::query()
            ->where('subject_id', $subject->id)
            ->where('study_build_release_id', $requirement->study_build_release_id)
            ->where('study_build_consent_requirement_id', $requirement->id)
            ->where('consent_type', $consentType)
            ->orderByDesc('decision_at')
            ->orderByDesc('id')
            ->first();
        if (! $consent || $consent->status !== 'given' || $consent->withdrawn_at !== null
            || $consent->effective_at?->isFuture()) {
            throw ValidationException::withMessages([
                'consent' => 'Brak aktywnej zgody uczestnika na obowiązującą wersję dokumentu. Zapisz decyzję w sekcji „Świadoma zgoda”.',
            ]);
        }
        if ($subject->hasBlockingReconsent()) {
            throw ValidationException::withMessages([
                'consent' => 'Oczekiwana ponowna zgoda blokuje dalsze zbieranie i podpisywanie danych.',
            ]);
        }

        return $consent;
    }

    /**
     * Finishing and approving a record that already exists. After withdrawal
     * nothing new may be saved, but data collected under the earlier consent
     * stay in the study and still have to be completed, signed and locked.
     */
    public function assertCoversExistingRecord(Subject $subject): void
    {
        if ($subject->status !== SubjectStatus::Withdrawn) {
            $this->assertActive($subject, 'main_icf', $subject->consentLanguage());
        }
    }

    /** @return array<string, mixed> */
    public function decisionEvidence(
        Subject $subject,
        StudyBuildConsentRequirement $requirement,
        string $status,
        string $method,
        mixed $decisionAt,
        ?SubjectConsent $supersedes,
    ): array {
        $subject->loadMissing('site');

        return [
            'contract' => 'clinic-consent-decision.v2',
            'subject_uuid' => $subject->uuid,
            'site_uuid' => $subject->site->uuid,
            'country_code' => strtoupper((string) $subject->site->country_code),
            'study_build_release_id' => $requirement->study_build_release_id,
            'requirement_uuid' => $requirement->uuid,
            'requirement_definition_sha256' => $requirement->definition_sha256,
            'consent_type' => $requirement->consent_type,
            'language_code' => $requirement->language_code,
            'document_version' => $requirement->document_version,
            'document_sha256' => $requirement->document_sha256,
            'status' => $status,
            'method' => $method,
            'decision_at' => Carbon::parse($decisionAt)->utc()->toIso8601String(),
            'supersedes_consent_uuid' => $supersedes?->uuid,
        ];
    }
}
