<?php

namespace App\Services\Clinical;

use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\SubjectVisit;
use App\Services\Audit\CanonicalJson;
use Illuminate\Validation\ValidationException;

class ActiveStudyBuildGate
{
    public function required(): bool
    {
        return (bool) config('clinic.release.require_active_study_build', true);
    }

    public function assertActive(Study $study): ?StudyBuildRelease
    {
        if (! $this->required()) {
            return null;
        }

        $release = $study->active_study_build_release_id
            ? StudyBuildRelease::query()->find($study->active_study_build_release_id)
            : null;
        if (! $release
            || $release->study_id !== $study->id
            || $release->status !== 'approved'
            || $release->protocol_version !== $study->protocol_version) {
            throw ValidationException::withMessages([
                'study_build' => 'Operacja wymaga zatwierdzonego pakietu konfiguracji zgodnego z wersją protokołu. Pakiet tworzy się i zatwierdza na stronie „Wersje konfiguracji badania”.',
            ]);
        }
        $this->assertManifestIntegrity($release);

        return $release;
    }

    public function assertVisit(SubjectVisit $visit, bool $mustUseActiveBuild = false): ?StudyBuildRelease
    {
        if (! $this->required()) {
            return null;
        }

        $visit->loadMissing('subject.study.activeBuildRelease', 'studyBuildRelease', 'template');
        $active = $this->assertActive($visit->subject->study);
        $release = $visit->studyBuildRelease;
        if (! $release
            || $release->study_id !== $visit->study_id
            || ! in_array($release->status, ['approved', 'superseded'], true)
            || ($mustUseActiveBuild && $release->id !== $active?->id)) {
            throw ValidationException::withMessages([
                'study_build' => 'Wizyta nie jest związana z właściwym pakietem konfiguracji.',
            ]);
        }
        $this->assertManifestIntegrity($release);
        if ($visit->visit_template_id !== null
            && (! $visit->template || ! $this->containsVisit($release, $visit->template->uuid))) {
            throw ValidationException::withMessages([
                'study_build' => 'Szablon wizyty nie należy do pakietu konfiguracji przypisanego do wizyty.',
            ]);
        }

        return $release;
    }

    public function assertInstance(CrfFormInstance $instance, bool $mustUseActiveBuild = false): ?StudyBuildRelease
    {
        if (! $this->required()) {
            return null;
        }

        $instance->loadMissing('visit.subject.study.activeBuildRelease', 'visit.studyBuildRelease', 'studyBuildRelease', 'form');
        $release = $this->assertVisit($instance->visit, $mustUseActiveBuild);
        if (! $release
            || $instance->study_build_release_id !== $release->id
            || ! $this->containsFormForVisit($release, $instance->visit, $instance->form)) {
            throw ValidationException::withMessages([
                'study_build' => 'Formularz CRF nie należy do pakietu konfiguracji przypisanego do wizyty.',
            ]);
        }

        return $release;
    }

    public function containsForm(StudyBuildRelease $release, CrfForm $form): bool
    {
        return collect($release->manifest['forms'] ?? [])->contains(
            fn ($item): bool => is_array($item)
                && ($item['uuid'] ?? null) === $form->uuid
                && (int) ($item['version'] ?? 0) === $form->version
                && ($item['schema_sha256'] ?? null) === $form->schema_sha256,
        );
    }

    public function containsVisit(StudyBuildRelease $release, string $visitTemplateUuid): bool
    {
        return collect($release->manifest['visits'] ?? [])->contains(
            fn ($item): bool => is_array($item) && ($item['uuid'] ?? null) === $visitTemplateUuid,
        );
    }

    public function containsFormForVisit(
        StudyBuildRelease $release,
        SubjectVisit $visit,
        CrfForm $form,
    ): bool {
        if (! $this->containsForm($release, $form)) {
            return false;
        }
        $visit->loadMissing('template');
        if ($visit->visit_template_id === null) {
            return true;
        }
        if (! $visit->template) {
            return false;
        }
        $definition = collect($release->manifest['visits'] ?? [])->first(
            fn ($item): bool => is_array($item) && ($item['uuid'] ?? null) === $visit->template->uuid,
        );

        return is_array($definition) && collect($definition['forms'] ?? [])->contains(
            fn ($item): bool => is_array($item)
                && ($item['uuid'] ?? null) === $form->uuid
                && (int) ($item['version'] ?? 0) === $form->version,
        );
    }

    public function assertManifestIntegrity(StudyBuildRelease $release): void
    {
        $actual = hash('sha256', CanonicalJson::encode($release->manifest));
        if (! hash_equals($release->manifest_sha256, $actual)) {
            throw ValidationException::withMessages([
                'study_build' => 'Integralność aktywnego pakietu konfiguracji jest naruszona.',
            ]);
        }
    }
}
