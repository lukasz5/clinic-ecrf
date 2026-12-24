<?php

namespace App\Services\Clinical;

use App\Enums\SubjectStatus;
use App\Models\CrfFormInstance;
use App\Models\Subject;

/**
 * Tells the reader of the participant screen what happens next and who does
 * it. It only describes progress; every operation keeps its server-side gate.
 */
class SubjectWorkflowGuide
{
    /** @return array{title: string, description: string}|null */
    public function nextStep(Subject $subject): ?array
    {
        if ($subject->status === SubjectStatus::Screened) {
            return $this->screeningStep($subject);
        }
        if (! in_array($subject->status, [SubjectStatus::Enrolled, SubjectStatus::Randomized, SubjectStatus::Active], true)) {
            return null;
        }
        if ($subject->hasBlockingReconsent()) {
            return [
                'title' => 'uzyskaj ponowną zgodę',
                'description' => 'Obowiązuje nowa wersja dokumentu zgody. Do czasu zapisania decyzji uczestnika nie można zbierać ani podpisywać danych.',
            ];
        }
        $visit = $subject->visits->contains('status', 'in_progress')
            ? null
            : $subject->visits->sortBy('sequence')->firstWhere('status', 'planned');

        return $visit === null ? null : [
            'title' => "rozpocznij wizytę {$visit->code}",
            'description' => 'Zmień status wizyty na „Rozpoczęta”, a następnie wypełnij przypisane do niej formularze.',
        ];
    }

    public function formHint(CrfFormInstance $instance): string
    {
        if ($instance->queries->contains(fn ($query): bool => in_array($query->status->value, ['open', 'answered'], true))) {
            return 'rozstrzygnij zapytania do danych. Do tego czasu formularza nie można zakończyć, podpisać ani zablokować.';
        }

        return match ($instance->status->value) {
            'completed' => 'formularz czeka na podpis badacza.',
            'signed' => $this->approvedByDataManagement($instance)
                ? 'formularz czeka na blokadę przez menedżera danych.'
                : 'formularz czeka na zatwierdzenie przez menedżera danych, innego niż podpisujący badacz.',
            'locked' => 'dane są zablokowane. Korekta wymaga wniosku o odblokowanie i decyzji drugiej osoby.',
            default => match (true) {
                $instance->revision === 0 => 'ośrodek wypełnia pola i zapisuje dane.',
                (bool) $instance->validation_errors => 'popraw wskazane pola, zapisz dane i ponownie zakończ formularz.',
                default => 'sprawdź zapisane dane i zakończ formularz.',
            },
        };
    }

    /** @return array{title: string, description: string} */
    private function screeningStep(Subject $subject): array
    {
        if (! $subject->hasActiveMainConsent()) {
            return [
                'title' => 'zapisz decyzję o świadomej zgodzie',
                'description' => 'Uczestnika można włączyć dopiero po zapisaniu udzielonej zgody na obowiązującą wersję dokumentu. Robi to badacz lub koordynator w sekcji „Zapisz decyzję”.',
            ];
        }
        if (! $subject->eligibilityAssessments->first()?->eligible) {
            return [
                'title' => 'oceń kryteria kwalifikacji',
                'description' => 'Ocenę zapisuje badacz lub koordynator. Wynik „Nie kwalifikuje się” kończy udział i nie można go cofnąć.',
            ];
        }

        return [
            'title' => 'włącz uczestnika do badania',
            'description' => 'Zgoda i kwalifikacja są zapisane. Badacz lub koordynator wybiera „Włącz do badania”; system utworzy wtedy wizyty z harmonogramu.',
        ];
    }

    private function approvedByDataManagement(CrfFormInstance $instance): bool
    {
        return $instance->signatures->contains(
            fn ($signature): bool => $signature->generation === $instance->signature_generation
                && $signature->meaning === 'data_management_approval',
        );
    }
}
