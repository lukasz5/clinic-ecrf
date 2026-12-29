<?php

namespace App\Services\Clinical;

use App\Models\ClinicalMappingVersion;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\ProtocolAmendment;
use App\Models\RecordRetentionPolicy;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudyBuildActivation;
use App\Models\StudyBuildRelease;
use App\Models\User;
use App\Models\VisitTemplate;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Support\RegulatedTrustPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudyBuildReleaseService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly StudyConfigurationGate $configuration,
    ) {}

    public function generate(
        Study $study,
        User $actor,
        ?Request $request = null,
        ?ProtocolAmendment $amendment = null,
    ): StudyBuildRelease {
        return DB::transaction(function () use ($study, $actor, $request, $amendment): StudyBuildRelease {
            $study = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $this->configuration->assertOpen($study);
            if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $study->id)) {
                throw ValidationException::withMessages(['approval' => 'Przygotowanie konfiguracji wymaga aktualnie przeszkolonego administratora badania.']);
            }
            $releases = StudyBuildRelease::query()
                ->where('study_id', $study->id)
                ->lockForUpdate()
                ->get();
            if ($releases->contains('status', 'draft')) {
                throw ValidationException::withMessages([
                    'study_build' => 'Istnieje już pakiet konfiguracji oczekujący na niezależne zatwierdzenie.',
                ]);
            }

            $amendment = $amendment
                ? ProtocolAmendment::query()->whereKey($amendment->id)->lockForUpdate()->firstOrFail()
                : null;
            if ($study->active_study_build_release_id && ! $amendment) {
                throw ValidationException::withMessages([
                    'protocol_amendment_id' => 'Kolejny pakiet konfiguracji musi wynikać z poprawki protokołu. Wskaż poprawkę.',
                ]);
            }
            if ($amendment && ($amendment->study_id !== $study->id
                || ! in_array($amendment->status, ['draft', 'test', 'uat'], true)
                || $amendment->target_study_build_release_id !== null
                || $amendment->base_study_build_release_id !== $study->active_study_build_release_id)) {
                throw ValidationException::withMessages([
                    'protocol_amendment_id' => 'Ta poprawka nie może otrzymać pakietu konfiguracji albo już go ma.',
                ]);
            }

            $manifest = $this->manifest($study, $amendment);
            $hash = hash('sha256', CanonicalJson::encode($manifest));
            if ($releases->contains(fn (StudyBuildRelease $release): bool => hash_equals($release->manifest_sha256, $hash))) {
                throw ValidationException::withMessages([
                    'study_build' => 'Taki sam stan metadanych został już utrwalony. Zmień kontrolowaną konfigurację przed nowym wydaniem.',
                ]);
            }
            $profile = RegulatedStudyProfile::query()
                ->where('study_id', $study->id)
                ->where('status', 'active')
                ->latest('version')
                ->first();
            $release = StudyBuildRelease::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'regulated_profile_id' => $profile?->id,
                'protocol_amendment_id' => $amendment?->id,
                'version' => ((int) $releases->max('version')) + 1,
                'protocol_version' => $amendment?->to_version ?? $study->protocol_version,
                'status' => 'draft',
                'manifest' => $manifest,
                'manifest_canonical' => CanonicalJson::encode($manifest),
                'manifest_sha256' => $hash,
                'generated_by' => $actor->id,
            ]);
            if ($amendment) {
                $amendment->update(['target_study_build_release_id' => $release->id]);
            }
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'study_build.generated', $release, [
                'version' => $release->version,
                'protocol_version' => $release->protocol_version,
                'profile_id' => $release->regulated_profile_id,
                'protocol_amendment_uuid' => $amendment?->uuid,
                'manifest_sha256' => $hash,
                'counts' => $manifest['counts'],
            ], 'Immutable server-generated study metadata package', $request);

            return $release;
        }, 3);
    }

    public function approve(StudyBuildRelease $release, User $actor, string $password, ?Request $request = null): StudyBuildRelease
    {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Nieprawidłowe hasło podpisu elektronicznego.']);
        }
        if ($release->generated_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Pakiet konfiguracji musi zatwierdzić inna osoba niż generująca.']);
        }
        if (! RegulatedTrustPolicy::actorCanManageStudy($actor->id, $release->study_id)) {
            throw ValidationException::withMessages(['approval' => 'Zatwierdzenie wymaga aktualnie przeszkolonego administratora badania.']);
        }

        return DB::transaction(function () use ($release, $actor, $request): StudyBuildRelease {
            $this->configuration->assertOpen($release->study);
            $releases = StudyBuildRelease::query()
                ->where('study_id', $release->study_id)
                ->lockForUpdate()
                ->get();
            /** @var StudyBuildRelease|null $locked */
            $locked = $releases->firstWhere('id', $release->id);
            if (! $locked || $locked->status !== 'draft' || $locked->generated_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Pakiet nie oczekuje na niezależne zatwierdzenie.']);
            }
            $storedHash = hash('sha256', CanonicalJson::encode($locked->manifest));
            if (! hash_equals($locked->manifest_sha256, $storedHash)) {
                throw ValidationException::withMessages(['manifest' => 'Integralność pakietu konfiguracji jest naruszona.']);
            }
            $locked->loadMissing('study.tenant', 'protocolAmendment');
            if ($locked->protocol_amendment_id
                && $locked->protocolAmendment?->target_study_build_release_id !== $locked->id) {
                throw ValidationException::withMessages([
                    'manifest' => 'Pakiet nie jest już docelową konfiguracją wskazanej poprawki.',
                ]);
            }
            $currentHash = hash('sha256', CanonicalJson::encode($this->manifest($locked->study, $locked->protocolAmendment)));
            if (! hash_equals($locked->manifest_sha256, $currentHash)) {
                throw ValidationException::withMessages([
                    'manifest' => 'Metadane badania zmieniły się po wygenerowaniu pakietu. Wygeneruj nową wersję.',
                ]);
            }

            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'study_build.approved', $locked, [
                'version' => $locked->version,
                'manifest_sha256' => $locked->manifest_sha256,
                'activation_pending' => $locked->study->active_study_build_release_id !== null,
            ], 'Independent approval of immutable study metadata', $request);

            if ($locked->study->active_study_build_release_id === null && $locked->protocol_amendment_id === null) {
                $this->activate($locked, $actor, 'Initial approved study build activated', $request);
            }

            return $locked->fresh();
        }, 3);
    }

    public function activate(
        StudyBuildRelease $release,
        User $actor,
        string $reason,
        ?Request $request = null,
        ?ProtocolAmendment $amendment = null,
    ): StudyBuildActivation {
        return DB::transaction(function () use ($release, $actor, $reason, $request, $amendment): StudyBuildActivation {
            $study = Study::query()->whereKey($release->study_id)->lockForUpdate()->firstOrFail();
            $release = StudyBuildRelease::query()->whereKey($release->id)->lockForUpdate()->firstOrFail();
            $this->assertReleaseCanActivate($release, $study, $amendment);

            if ($study->active_study_build_release_id === $release->id) {
                return StudyBuildActivation::query()->where('study_build_release_id', $release->id)->firstOrFail();
            }

            $previous = $study->active_study_build_release_id
                ? StudyBuildRelease::query()->whereKey($study->active_study_build_release_id)->lockForUpdate()->firstOrFail()
                : null;
            $activation = StudyBuildActivation::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'study_build_release_id' => $release->id,
                'previous_study_build_release_id' => $previous?->id,
                'protocol_amendment_id' => $amendment?->id ?? $release->protocol_amendment_id,
                'sequence' => ((int) StudyBuildActivation::query()->where('study_id', $study->id)->max('sequence')) + 1,
                'build_manifest_sha256' => $release->manifest_sha256,
                'previous_manifest_sha256' => $previous?->manifest_sha256,
                'reason' => trim($reason),
                'activated_by' => $actor->id,
                'activated_at' => now(),
            ]);
            $study->update(['active_study_build_release_id' => $release->id]);
            if ($previous && $previous->status === 'approved') {
                $previous->update(['status' => 'superseded', 'superseded_at' => now()]);
            }

            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'study_build.activated', $activation, [
                'build_uuid' => $release->uuid,
                'build_version' => $release->version,
                'build_manifest_sha256' => $release->manifest_sha256,
                'previous_build_uuid' => $previous?->uuid,
                'protocol_amendment_uuid' => $amendment?->uuid,
            ], $reason, $request);

            return $activation;
        }, 3);
    }

    public function hasPending(Study $study): bool
    {
        return StudyBuildRelease::query()->where('study_id', $study->id)->where('status', 'draft')->exists();
    }

    /**
     * What a package generated now would contain, for the people who prepare
     * and review it. Generation recomputes the manifest under a lock.
     *
     * @return array{counts: ?array<string, int>, profile: ?array<string, mixed>, errors: array<string, list<string>>, drafts: array<string, int>}
     */
    public function preparationPreview(Study $study): array
    {
        $preview = [
            'counts' => null, 'profile' => null, 'errors' => [],
            'drafts' => [
                'forms' => CrfForm::query()->where('study_id', $study->id)->where('status', 'draft')->count(),
                'consent_documents' => ConsentDocument::query()->where('study_id', $study->id)->where('status', 'draft')->count(),
            ],
        ];
        try {
            $manifest = $this->manifest($study);
            $preview['counts'] = $manifest['counts'];
            $preview['profile'] = $manifest['regulated_profile'];
        } catch (ValidationException $error) {
            $preview['errors'] = $error->errors();
        }

        return $preview;
    }

    public function manifest(Study $study, ?ProtocolAmendment $amendment = null): array
    {
        $profile = RegulatedStudyProfile::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->latest('version')
            ->first();
        $forms = CrfForm::query()
            ->where('study_id', $study->id)
            ->where('status', 'published')
            ->orderBy('code')->orderBy('version')
            ->get()
            ->map(fn (CrfForm $form): array => [
                'uuid' => $form->uuid,
                'code' => $form->code,
                'name' => $form->name,
                'version' => $form->version,
                'schema_sha256' => $form->schema_sha256,
                'schema' => $form->schema_definition,
            ])->all();
        $visits = VisitTemplate::query()
            ->where('study_id', $study->id)
            ->where('active', true)
            ->with(['forms' => fn ($query) => $query->orderBy('visit_template_forms.display_order')])
            ->orderBy('sequence')->orderBy('code')
            ->get()
            ->map(fn (VisitTemplate $visit): array => [
                'uuid' => $visit->uuid,
                'code' => $visit->code,
                'name' => $visit->name,
                'sequence' => $visit->sequence,
                'day_offset' => $visit->day_offset,
                'window_before_days' => $visit->window_before_days,
                'window_after_days' => $visit->window_after_days,
                'required' => $visit->required,
                'repeating' => $visit->repeating,
                'forms' => $visit->forms->map(fn (CrfForm $form): array => [
                    'uuid' => $form->uuid,
                    'code' => $form->code,
                    'version' => $form->version,
                    'required' => (bool) $form->pivot->required,
                    'display_order' => (int) $form->pivot->display_order,
                ])->all(),
            ])->all();
        $consents = ConsentDocument::query()
            ->where('study_id', $study->id)
            ->where('status', 'approved')
            ->orderBy('consent_type')->orderBy('version')
            ->get()
            ->map(fn (ConsentDocument $document): array => [
                'uuid' => $document->uuid,
                'type' => $document->consent_type,
                'version' => $document->version,
                'document_sha256' => $document->document_sha256,
                'study_site_id' => $document->study_site_id,
                'country_code' => $document->country_code,
                'language_code' => $document->language_code,
                'requires_reconsent' => $document->requires_reconsent,
                'effective_from' => $document->effective_from?->utc()->toIso8601String(),
                'effective_to' => $document->effective_to?->utc()->toIso8601String(),
            ])->all();
        $mappings = ClinicalMappingVersion::query()
            ->where('study_id', $study->id)
            ->where('status', 'approved')
            ->orderBy('name')->orderBy('version')
            ->get()
            ->map(fn (ClinicalMappingVersion $mapping): array => [
                'uuid' => $mapping->uuid,
                'name' => $mapping->name,
                'version' => $mapping->version,
                'source_standard' => $mapping->source_standard,
                'source_profile' => $mapping->source_profile,
                'definition_sha256' => $mapping->definition_sha256,
            ])->all();
        $retention = RecordRetentionPolicy::query()
            ->where('tenant_id', $study->tenant_id)
            ->where(fn ($query) => $query->whereNull('study_id')->orWhere('study_id', $study->id))
            ->where('status', 'approved')
            ->orderBy('record_class')->orderBy('study_id')
            ->get()
            ->map(fn (RecordRetentionPolicy $policy): array => [
                'uuid' => $policy->uuid,
                'record_class' => $policy->record_class,
                'scope' => $policy->study_id === null ? 'tenant_default' : 'study',
                'retention_years' => $policy->retention_years,
                'disposition_action' => $policy->disposition_action,
                'worm_required' => $policy->worm_required,
                'effective_from' => $policy->effective_from?->utc()->toIso8601String(),
            ])->all();

        $proposed = $amendment?->proposed_snapshot ?? [];

        return [
            'contract' => 'clinic-study-build.v1',
            'study' => [
                'uuid' => $study->uuid,
                'code' => $study->code,
                'protocol_number' => $proposed['protocol_number'] ?? $study->protocol_number,
                'protocol_version' => $proposed['protocol_version'] ?? $study->protocol_version,
                'title' => $proposed['title'] ?? $study->title,
                'phase' => array_key_exists('phase', $proposed) ? $proposed['phase'] : $study->phase,
                'therapeutic_area' => array_key_exists('therapeutic_area', $proposed)
                    ? $proposed['therapeutic_area'] : $study->therapeutic_area,
                'ctis_number' => $study->ctis_number,
                'eudract_number' => $study->eudract_number,
                'settings' => $proposed['settings'] ?? $study->settings ?? [],
            ],
            'regulated_profile' => $profile ? [
                'uuid' => $profile->uuid,
                'version' => $profile->version,
                'code' => $profile->profile_code,
                'features' => $profile->features,
                'activated_at' => $profile->activated_at?->utc()->toIso8601String(),
            ] : null,
            'forms' => $forms,
            'visits' => $visits,
            'consent_documents' => $consents,
            'clinical_mappings' => $mappings,
            'retention_policies' => $retention,
            'counts' => [
                'forms' => count($forms),
                'visits' => count($visits),
                'consent_documents' => count($consents),
                'clinical_mappings' => count($mappings),
                'retention_policies' => count($retention),
            ],
        ];
    }

    private function assertReleaseCanActivate(
        StudyBuildRelease $release,
        Study $study,
        ?ProtocolAmendment $amendment,
    ): void {
        if ($release->study_id !== $study->id
            || $release->status !== 'approved'
            || $release->protocol_version !== $study->protocol_version
            || ! hash_equals(
                $release->manifest_sha256,
                hash('sha256', CanonicalJson::encode($release->manifest)),
            )) {
            throw ValidationException::withMessages([
                'study_build' => 'Aktywacja wymaga zatwierdzonego, niezmienionego pakietu konfiguracji zgodnego z produkcyjną wersją protokołu.',
            ]);
        }
        if ($amendment && ($amendment->study_id !== $study->id
            || $release->protocol_amendment_id !== $amendment->id
            || $amendment->target_study_build_release_id !== $release->id)) {
            throw ValidationException::withMessages([
                'study_build' => 'Pakiet konfiguracji nie jest zatwierdzonym celem tej poprawki protokołu.',
            ]);
        }
    }
}
