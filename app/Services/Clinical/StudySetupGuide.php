<?php

namespace App\Services\Clinical;

use App\Enums\SiteStatus;
use App\Enums\StudyRole;
use App\Models\Study;
use App\Models\StudyMembership;

/**
 * The order in which a new study is configured, for the people who set it up.
 * It only describes progress; every operation keeps its own server-side gate.
 */
class StudySetupGuide
{
    public function __construct(private readonly ActiveStudyBuildGate $builds) {}

    /** @return list<array{title: string, hint: string, url: string, done: bool}> */
    public function steps(Study $study): array
    {
        $study->loadMissing(['sites', 'forms', 'consentDocuments', 'visitTemplates', 'memberships']);
        $trained = $study->memberships->filter(
            fn (StudyMembership $membership): bool => $membership->is_active && $membership->hasCurrentTraining(),
        );
        $managers = $trained
            ->filter(fn (StudyMembership $membership): bool => $membership->study_site_id === null
                && in_array($membership->role, [StudyRole::SponsorAdmin, StudyRole::DataManager], true))
            ->unique('user_id');
        $page = route('studies.show', $study);

        $steps = [
            [
                'title' => 'Dodaj ośrodek',
                'hint' => 'Podaj kod, kraj i strefę czasową ośrodka.',
                'url' => $page.'#osrodki',
                'done' => $study->sites->isNotEmpty(),
            ],
            [
                'title' => 'Zaproś zespół i potwierdź szkolenia',
                'hint' => 'Potrzebne są co najmniej dwie przeszkolone osoby w roli administratora sponsora lub menedżera danych z zakresem całego badania oraz przeszkolony badacz. Nikt nie potwierdza szkolenia samemu sobie: Twoje szkolenie potwierdza inny administrator sponsora lub menedżer danych.',
                'url' => $page.'#zespol',
                'done' => $managers->count() >= 2 && $trained->contains('role', StudyRole::Investigator),
            ],
            [
                'title' => 'Opublikuj formularz CRF',
                'hint' => 'Jedna osoba tworzy wersję roboczą, a druga ją publikuje.',
                'url' => $page.'#formularze',
                'done' => $study->forms->contains('status', 'published'),
            ],
            [
                'title' => 'Zatwierdź główny dokument świadomej zgody',
                'hint' => 'Jedna osoba rejestruje dokument typu main_icf, a druga go zatwierdza.',
                'url' => $page.'#zgody-i-wizyty',
                'done' => $study->consentDocuments->contains(
                    fn ($document): bool => $document->consent_type === 'main_icf' && $document->status === 'approved',
                ),
            ],
            [
                'title' => 'Dodaj harmonogram wizyt',
                'hint' => 'Każda wizyta wskazuje opublikowane formularze CRF.',
                'url' => $page.'#zgody-i-wizyty',
                'done' => $study->visitTemplates->contains('active', true),
            ],
        ];
        if ($this->builds->required()) {
            $steps[] = [
                'title' => 'Utwórz i zatwierdź pakiet konfiguracji',
                'hint' => 'Pakiet utrwala formularze, zgody i harmonogram. Tworzy go jedna przeszkolona osoba, a zatwierdza druga.',
                'url' => route('clinical-extensions.study-builds.console', $study),
                'done' => $study->active_study_build_release_id !== null,
            ];
        }
        $steps[] = [
            'title' => 'Uruchom badanie',
            'hint' => 'Potwierdź listę gotowości i wybierz etap po uruchomieniu.',
            'url' => $page.'#uruchomienie',
            'done' => $study->released_at !== null,
        ];
        $steps[] = [
            'title' => 'Aktywuj ośrodek',
            'hint' => 'Wskaż przeszkolonego głównego badacza i potwierdź gotowość ośrodka. Po aktywacji można rejestrować uczestników.',
            'url' => $page.'#aktywacja',
            'done' => $study->sites->contains(
                fn ($site): bool => $site->status !== SiteStatus::Startup && $site->activated_at !== null,
            ),
        ];

        return $steps;
    }
}
