# Mapa dokumentacji Clinic eCRF

Wiki jest wspólnym punktem wejścia do instrukcji użytkowych, dokumentacji technicznej i materiałów zgodności. Każda warstwa ma innego odbiorcę i inny sposób zatwierdzania. Samo opublikowanie strony nie zastępuje szkolenia, SOP, walidacji ani decyzji sponsora dotyczącej konkretnego badania.

## Trzy warstwy dokumentacji

| Warstwa | Główni odbiorcy | Odpowiada na pytanie | Punkt wejścia |
| --- | --- | --- | --- |
| Użytkowa | badacz, koordynator, monitor, Data Management, Safety, sponsor | Jak wykonać kontrolowany proces w systemie? | [Podręcznik użytkownika](Podrecznik-uzytkownika) |
| Techniczna | administrator, DevOps, bezpieczeństwo, właściciel systemu, walidacja IT | Jak system jest zbudowany, konfigurowany, wdrażany i nadzorowany? | [Architektura techniczna](Architektura-techniczna) |
| Normatywna | QA, CSV, IOD, audytor, sponsor, regulatory affairs | Jakie wymagania mają zastosowanie i jakiego dowodu nadal potrzeba? | [Normy i regulacje](Normy-i-regulacje) |

## Ścieżki według odpowiedzialności

### Użytkownik ośrodka

1. [Pierwsze kroki](Pierwsze-kroki)
2. [Role i uprawnienia](Role-i-uprawnienia)
3. [Uczestnicy i zgody](Uczestnicy-i-zgody)
4. [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych)
5. [Zapytania do danych](Zapytania-do-danych)

### Sponsor, CRO i Data Management

1. [Badania i protokół](Badania-i-protokol)
2. [Ośrodki i uruchomienie](Osrodki-i-uruchomienie)
3. [Formularze eCRF i wersje](Formularze-eCRF-i-wersje)
4. [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady)
5. [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty)
6. [Retencja, legal hold i archiwizacja](Retencja-legal-hold-i-archiwizacja)

### Administrator techniczny

1. [Instalacja i konfiguracja](Instalacja-i-konfiguracja)
2. [Wdrożenie i utrzymanie](Wdrozenie-i-utrzymanie)
3. [Bezpieczeństwo techniczne](Bezpieczenstwo-techniczne)
4. [Monitoring, readiness i obserwowalność](Monitoring-readiness-i-obserwowalnosc)
5. [Runbook operacyjny](Runbook-operacyjny)

### QA, walidacja i audyt

1. [CSV, GAMP 5, IQ, OQ i PQ](CSV-GAMP5-IQ-OQ-PQ)
2. [Macierz wymagań i dowodów](Macierz-wymagan-i-dowodow)
3. [Testy i walidacja techniczna](Testy-i-walidacja-techniczna)
4. [Model danych i audit trail](Model-danych-i-audit-trail)
5. [Zarządzanie dokumentacją i wersjami](Zarzadzanie-dokumentacja-i-wersjami)

## Profile badań

Zakres funkcji zależy od aktywnego profilu A, B, C, D albo MIXED. Różnice i granice integracji z systemami urzędowymi opisuje strona [Profile badań A, B, C i D](Profile-badan-A-B-C-D).

## Status informacji

| Oznaczenie | Znaczenie |
| --- | --- |
| Funkcja systemowa | mechanizm istnieje w kodzie i ma testy techniczne |
| Konfiguracja badania | wartość albo workflow musi zatwierdzić sponsor dla protokołu |
| Bramka środowiskowa | potrzebny jest dostawca, sekret, kwalifikowane środowisko albo test zewnętrzny |
| Dowód organizacyjny | wymagany jest SOP, zapis szkolenia, decyzja, umowa lub protokół wykonania |
| Projekt dokumentu | materiał wymaga zatwierdzenia wskazanego właściciela przed użyciem jako dokument kontrolowany |

## Źródło i publikacja

Źródłem prawdy są pliki `docs/wiki` w repozytorium eCRF. Walidator sprawdza kompletność, nagłówki, odnośniki oraz obecność każdej strony w menu. Po zatwierdzeniu zmiany workflow synchronizuje zawartość do osobnego repozytorium Forgejo Wiki. Szczegóły zawiera dokument [Zarządzanie dokumentacją i wersjami](Zarzadzanie-dokumentacja-i-wersjami).
