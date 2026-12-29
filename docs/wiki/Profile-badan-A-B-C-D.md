# Profile badań A, B, C i D

Profil badania włącza właściwy zestaw procesów regulowanych i kontroli operacyjnych. Profil nie nadaje automatycznie statusu zgodności. Sponsor wybiera go na podstawie przeznaczenia, protokołu, jurysdykcji i analizy ryzyka, a następnie zatwierdza release wykonawczy.

## Porównanie profili

| Profil | Typowy zakres | Główne mechanizmy systemowe | Zewnętrzne zależności |
| --- | --- | --- | --- |
| A | podstawowe badanie kliniczne lub obserwacyjne | eCRF, wizyty, zgody, amendments, re-consent, deviations, queries, podpisy, freeze, closeout, eksport i archiwum | decyzje sponsora, SOP, walidacja i kwalifikacja środowiska |
| B | badanie produktu leczniczego pod CTR | Safety, SUSAR, E2B(R3), PV reconciliation, RTSM, blinding, IMP supply i accountability | CTIS, EudraVigilance QAT, kwalifikowany gateway i proces farmakowigilancji |
| C | badanie kliniczne wyrobu medycznego pod MDR | identyfikowalność urządzeń, wersje bezpieczeństwa, incydenty, reportability, CAPA i pakiety zgłoszeniowe | organ właściwy, komisja etyczna i proces producenta |
| D | badanie wydajnościowe IVD pod IVDR | próbki, custody, aliquots, laboratorium, QC, kontrolowane wyniki i migawki analizy | laboratorium, system jakości IVD i kanał zgłoszeniowy |
| MIXED | protokół łączący więcej niż jeden zakres | suma aktywowanych modułów z rozdzieleniem odpowiedzialności i dowodów | uzgodniona klasyfikacja oraz plan współdziałania właściwych procesów |

W wersji 0.5.2 codzienną pracę z ekranu obejmuje profil A, poza podsumowaniem zamknięcia badania. Moduły profili B, C, D i MIXED mają na ekranach tylko podgląd, a ich pełna obsługa wymaga wdrożenia. Listę braków zawiera [Funkcje bez ekranu](Podrecznik-uzytkownika#funkcje-bez-ekranu).

## Aktywacja profilu

1. Sponsor dokumentuje przeznaczenie badania i proponowany profil.
2. Uprawniona osoba zapisuje wersję roboczą profilu na ekranie `Konfiguracja funkcji regulowanych`.
3. Zespół uzupełnia wymagane role, plany, wersje protokołu i zależności integracyjne.
4. Niezależna osoba zatwierdza profil i release wykonawczy.
5. Readiness sprawdza brakujące kontrolki, zaległości krytyczne i konfigurację zaufania.
6. Procesy profilu pozostają zablokowane, jeżeli brakuje aktywnego release albo wymaganej kwalifikacji.

## Wspólny rdzeń

Każdy profil korzysta z tych samych mechanizmów bazowych:

- izolacji organizacji, badania i ośrodka,
- ról, delegacji, MFA oraz okresowego przeglądu dostępów,
- wersjonowanych definicji i zatwierdzeń z zasadą dwóch par oczu,
- audit trail z kontrolą ciągłości łańcucha,
- podpisów i ponownego uwierzytelnienia dla decyzji krytycznych,
- ograniczeń przetwarzania, retencji, legal hold i archiwizacji,
- produkcyjnego readiness oraz fail-closed release gate.

## Granica integracji

FHIR i Integrator Gate są kontrolowanymi kanałami przyjęcia danych. Dane przychodzące przechodzą mapowanie, walidację, reconciliation i akceptację przed użyciem w rekordzie klinicznym. E2B(R3), CTIS, MDR i IVDR mają lokalne paczki, kolejki i ewidencję potwierdzeń, ale oficjalny transport wymaga skonfigurowanego i zakwalifikowanego kanału zewnętrznego.

## Zmiana profilu

Zmiana po rozpoczęciu badania wymaga oceny wpływu. Nie należy zastępować aktywnego profilu bez planu migracji, aktualizacji ryzyka, przeglądu uprawnień i potwierdzenia, że istniejące dane zachowują kontekst. Bezpieczną ścieżką jest nowy release z udokumentowaną datą aktywacji oraz zachowaniem poprzedniej konfiguracji w historii.

Szczegółowe procesy opisuje [Procesy regulowane](Procesy-regulowane), a wymagane dowody zewnętrzne [Macierz wymagań i dowodów](Macierz-wymagan-i-dowodow).
