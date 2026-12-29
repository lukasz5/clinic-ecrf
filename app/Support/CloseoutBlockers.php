<?php

namespace App\Support;

/**
 * Names, in the words of the people who settle them, for everything that keeps
 * a study from being summarised and locked, with the screen that deals with it.
 */
final class CloseoutBlockers
{
    private const FORMS = 'Lista formularzy z następnym krokiem jest niżej na tej stronie.';

    private const REGULATED = 'Rekordy są widoczne na listach funkcji regulowanych. Zmienia się je przez interfejs programistyczny (API), bo nie mają jeszcze formularzy.';

    private const MONITORING = 'Monitorowanie oparte na ryzyku działa przez interfejs programistyczny (API) i nie ma jeszcze ekranu.';

    /** @var array<string, array{0: string, 1: string, 2: string|null}> label, hint and route name */
    private const CATALOG = [
        'outstanding_required_expectations' => ['Wymagane formularze niezakończone', 'Zakończ formularz albo zapisz, dlaczego nie będzie wypełniony. '.self::FORMS, null],
        'overdue_expectations' => ['Formularze po terminie', 'Wypełnij formularz albo zapisz, dlaczego nie będzie wypełniony. '.self::FORMS, null],
        'unlocked_forms' => ['Niezablokowane formularze', self::FORMS, null],
        'missing_signature_sets' => ['Brakujące podpisy pod formularzami', 'Każdy formularz podpisuje badacz, a potem zatwierdza menedżer danych. '.self::FORMS, null],
        'open_queries' => ['Nierozstrzygnięte zapytania do danych', 'Ośrodek odpowiada, a monitor lub menedżer danych rozstrzyga.', 'studies.data-management'],
        'pending_form_unlocks' => ['Wnioski o odblokowanie formularza bez decyzji', 'Decyzję podejmuje inna osoba niż wnioskodawca, na stronie uczestnika.', 'studies.data-management'],
        'pending_study_unlocks' => ['Wniosek o odblokowanie bazy bez decyzji', 'Decyzję podejmuje inna osoba niż wnioskodawca.', null],
        'blocking_reconsent' => ['Uczestnicy bez decyzji o ponownej zgodzie', 'Na stronie uczestnika zapisz zgodę, odmowę albo wycofanie zgody.', 'profile-a.index'],
        'open_critical_deviations' => ['Niezamknięte krytyczne odstępstwa od protokołu', 'Opisz działania i zamknij odstępstwo.', 'profile-a.index'],
        'integration_reconciliation_pending_or_exception' => ['Dane z innych systemów bez decyzji', 'Zastosuj albo odrzuć każdą pozycję.', 'studies.interoperability'],
        'participant_evidence_staged_or_quarantined' => ['Dane przesłane przez uczestników bez decyzji', 'Przegląd odbywa się przez interfejs programistyczny (API) i nie ma jeszcze ekranu.', null],
        'medical_coding_proposed' => ['Kodowanie medyczne bez decyzji', 'Propozycje kodów zatwierdza się lub odrzuca przez interfejs programistyczny (API). Nie mają jeszcze ekranu.', null],
        'safety_cases_initial_not_finalized' => ['Sprawy bezpieczeństwa bez zakończonego zgłoszenia początkowego', self::REGULATED, 'regulated.workbench'],
        'safety_cases_missing_canonical_version' => ['Sprawy bezpieczeństwa bez zatwierdzonej wersji', self::REGULATED, 'regulated.workbench'],
        'safety_followups_missing_canonical_version' => ['Uzupełnienia spraw bezpieczeństwa bez zatwierdzonej wersji', self::REGULATED, 'regulated.workbench'],
        'safety_versions_missing_assessment_pair' => ['Sprawy bezpieczeństwa bez oceny badacza lub sponsora', self::REGULATED, 'regulated.workbench'],
        'safety_versions_missing_approved_medical_review' => ['Sprawy bezpieczeństwa bez zatwierdzonej oceny lekarskiej', self::REGULATED, 'regulated.workbench'],
        'safety_versions_missing_susar_decision' => ['Sprawy bezpieczeństwa bez decyzji, czy to SUSAR', self::REGULATED, 'regulated.workbench'],
        'susar_decisions_missing_acknowledged_e2b' => ['Zgłoszenia SUSAR bez potwierdzenia odbioru', self::REGULATED, 'regulated.workbench'],
        'e2b_transmissions_not_acknowledged' => ['Wysłane zgłoszenia E2B bez potwierdzenia odbioru', self::REGULATED, 'regulated.workbench'],
        'e2b_outbox_not_delivered' => ['Zgłoszenia E2B czekające na wysłanie', self::REGULATED, 'regulated.workbench'],
        'pv_reconciliations_unapproved' => ['Niezatwierdzone uzgodnienia danych o bezpieczeństwie', self::REGULATED, 'regulated.workbench'],
        'pv_v2_open_items' => ['Otwarte różnice w uzgodnieniach danych o bezpieczeństwie', self::REGULATED, 'regulated.workbench'],
        'imp_shipments_quarantined' => ['Dostawy produktu badanego w kwarantannie', self::REGULATED, 'regulated.workbench'],
        'imp_reconciliations_unapproved' => ['Niezatwierdzone rozliczenia produktu badanego', self::REGULATED, 'regulated.workbench'],
        'blind_break_retrospective_reviews_pending' => ['Pilne odślepienia bez późniejszego przeglądu', self::REGULATED, 'regulated.workbench'],
        'mdr_reportability_pending' => ['Incydenty z wyrobem bez decyzji o zgłoszeniu', self::REGULATED, 'regulated.workbench'],
        'mdr_capas_open' => ['Otwarte działania naprawcze dotyczące wyrobu', self::REGULATED, 'regulated.workbench'],
        'ivdr_result_sources_pending' => ['Wyniki badań IVD bez decyzji', self::REGULATED, 'regulated.workbench'],
        'ivdr_analysis_snapshots_draft' => ['Niezatwierdzone analizy IVD', self::REGULATED, 'regulated.workbench'],
        'monitoring_findings_not_closed' => ['Niezamknięte ustalenia z monitorowania', self::MONITORING, null],
        'monitoring_capas_not_verified' => ['Niezweryfikowane działania naprawcze z monitorowania', self::MONITORING, null],
    ];

    public static function label(string $key): string
    {
        return self::CATALOG[$key][0] ?? $key;
    }

    public static function hint(string $key): string
    {
        return self::CATALOG[$key][1] ?? '';
    }

    public static function routeName(string $key): ?string
    {
        return self::CATALOG[$key][2] ?? null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CATALOG);
    }
}
