# Clinic eCRF: pełna dokumentacja

Wiki opisuje Clinic eCRF 0.5.1 jako technicznego kandydata dla profili badań A, B, C, D i MIXED. Zawiera instrukcje codziennej pracy, architekturę i utrzymanie oraz mapowanie norm i regulacji na kontrolki systemowe i dowody pozostające po stronie organizacji.

> Funkcje aplikacji i testy techniczne nie są równoznaczne z walidacją konkretnego użycia, certyfikacją ISO ani dopuszczeniem badania. Przed pracą z danymi rzeczywistymi sponsor zatwierdza intended use, konfigurację, analizę ryzyka, SOP, kwalifikację środowiska i pakiet CSV/UAT.

Ostatni przegląd źródeł i treści: 13 lipca 2026 r.

## Wybierz swoją ścieżkę

| Jestem | Zacznij od | Następny krok |
| --- | --- | --- |
| Badaczem, koordynatorem lub monitorem | [Podręcznik użytkownika](Podrecznik-uzytkownika) | [Pierwsze kroki](Pierwsze-kroki) |
| Sponsorem, CRO albo Data Managerem | [Badania i protokół](Badania-i-protokol) | [Profile badań A, B, C i D](Profile-badan-A-B-C-D) |
| Administratorem albo DevOps | [Architektura techniczna](Architektura-techniczna) | [Instalacja i konfiguracja](Instalacja-i-konfiguracja) |
| Osobą on-call | [Runbook operacyjny](Runbook-operacyjny) | [Monitoring i readiness](Monitoring-readiness-i-obserwowalnosc) |
| QA, CSV albo audytorem | [Normy i regulacje](Normy-i-regulacje) | [Macierz wymagań i dowodów](Macierz-wymagan-i-dowodow) |
| IOD albo osobą ds. bezpieczeństwa | [GDPR i ochrona danych](GDPR-i-ochrona-danych) | [Bezpieczeństwo techniczne](Bezpieczenstwo-techniczne) |

Pełny układ materiałów i odpowiedzialności przedstawia [Mapa dokumentacji](Mapa-dokumentacji).

## Typowy przebieg badania

1. Administrator organizacji zaprasza użytkowników, wymusza MFA i przydziela minimalne role.
2. Sponsor tworzy badanie, wybiera profil regulowany i rejestruje wersję protokołu.
3. Zespół przygotowuje study build: formularze, reguły, zgody, harmonogramy i integracje.
4. Niezależna osoba zatwierdza wymagane release i decyzje objęte zasadą dwóch par oczu.
5. Readiness potwierdza kompletność konfiguracji oraz brak krytycznych zaległości.
6. Sponsor uruchamia badanie, a uprawniona osoba aktywuje zakwalifikowane ośrodki.
7. Ośrodek prowadzi zgodę, kwalifikację, wizyty, eCRF i obsługę zdarzeń bezpieczeństwa.
8. Monitor i Data Management prowadzą SDR, SDV, queries, reconciliation i freeze.
9. Badacz i menedżer danych podpisują formularze, a zespół tworzy eksport badania.
10. Sponsor zatwierdza podsumowanie zamknięcia, blokuje bazę, zamyka badanie i tworzy archiwum z dowodem WORM. Podsumowanie nie ma ekranu w wersji 0.5.1, opisuje to [Funkcje bez ekranu](Podrecznik-uzytkownika#funkcje-bez-ekranu).

Szczegóły użytkowe prowadzi [Podręcznik użytkownika](Podrecznik-uzytkownika), a zależności profili opisuje [Profile badań A, B, C i D](Profile-badan-A-B-C-D).

## Zasady wspólne

- Każda osoba korzysta z indywidualnego konta, MFA i zakresu dostępu ograniczonego do potrzeb.
- Każda zmiana danych klinicznych zachowuje autora, czas, poprzednią wartość, nową wartość i powód.
- Opublikowana definicja nie jest edytowana w miejscu. Zmiana powstaje jako nowa wersja.
- Krytyczne zatwierdzenie nie może być wykonane przez autora, jeżeli proces wymaga niezależności.
- Integracja HL7, FHIR albo E2B nie zapisuje automatycznie niezweryfikowanych danych do zatwierdzonego rekordu klinicznego.
- Awaria kontroli integralności, konfiguracji zaufania lub krytyczna zaległość blokuje release w trybie fail-closed.
- AI przygotowuje wyłącznie kontrolowany draft i nigdy nie podejmuje samodzielnej decyzji klinicznej lub regulacyjnej.

## Dokumentacja techniczna

Administratorzy powinni czytać w kolejności:

1. [Architektura techniczna](Architektura-techniczna)
2. [Instalacja i konfiguracja](Instalacja-i-konfiguracja)
3. [Wdrożenie i utrzymanie](Wdrozenie-i-utrzymanie)
4. [Bezpieczeństwo techniczne](Bezpieczenstwo-techniczne)
5. [Kopie zapasowe, DR i WORM](Kopie-zapasowe-DR-i-WORM)
6. [Testy i walidacja techniczna](Testy-i-walidacja-techniczna)

Referencje uzupełniają [API i integracje](API-i-integracje), [Model danych i audit trail](Model-danych-i-audit-trail) oraz [AI: architektura i governance](AI-architektura-i-governance).

## Normy i wymagania

Punktem wejścia jest [Normy i regulacje](Normy-i-regulacje). Materiały rozdzielają cztery elementy:

1. wymaganie albo oczekiwanie źródłowe,
2. kontrolę techniczną wspieraną przez Clinic eCRF,
3. dowód organizacyjny lub walidacyjny,
4. właściciela i aktualny status.

Najważniejszym dokumentem roboczym dla audytu jest [Macierz wymagań i dowodów](Macierz-wymagan-i-dowodow). Procedurę kwalifikacji opisuje [CSV, GAMP 5, IQ, OQ i PQ](CSV-GAMP5-IQ-OQ-PQ).

## Status i wsparcie

Wiki jest dokumentacją produktu i materiałem szkoleniowym. Wiążące zasady konkretnego badania określają protokół, umowy, zatwierdzone SOP, plan walidacji, plan zarządzania danymi, plan bezpieczeństwa i decyzje sponsora.

Problemy użytkowe prowadzi [FAQ i rozwiązywanie problemów](FAQ-i-rozwiazywanie-problemow). Zasady aktualizacji opisuje [Zarządzanie dokumentacją i wersjami](Zarzadzanie-dokumentacja-i-wersjami).
