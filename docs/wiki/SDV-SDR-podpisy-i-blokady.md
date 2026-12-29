# SDV, SDR, podpisy i blokady

## SDV i SDR

SDV potwierdza zgodność danych eCRF ze źródłem. SDR ocenia sposób prowadzenia i kompletność dokumentacji źródłowej. Zakres przeglądu wynika z planu monitorowania i podejścia opartego na ryzyku.

Monitor otwiera formularz uczestnika, wybiera typ przeglądu, zapisuje wynik i ewentualną notatkę. Rekord przeglądu wskazuje rewizję danych. Kolejna zmiana danych może oznaczyć przegląd jako wymagający ponowienia.

### Zapisz przegląd

**Warunki wstępne:** formularz ma co najmniej jedną zapisaną rewizję, użytkownik ma rolę Monitora i zakres właściwego ośrodka, a badanie pozwala na przegląd danych.

1. Otwórz formularz na karcie uczestnika.
2. W `Weryfikacja danych źródłowych` wybierz `SDV` albo `SDR`.
3. Pozostaw `Ścieżka pola` pustą dla całego eCRF albo wpisz dokładną ścieżkę pola, na przykład `vitals.systolic`.
4. Dodaj rzeczową uwagę, jeżeli wymaga tego plan monitorowania.
5. Wybierz przycisk zapisu weryfikacji. Jego nazwa zawiera numer bieżącej rewizji.

**Rezultat:** historia SDV/SDR pokazuje typ, zakres, numer rewizji i aktywny status dowodu. Przegląd nie zmienia wartości klinicznych. Jeżeli dane zostaną później zmienione, dowód pozostaje w historii, lecz otrzymuje status `Do ponownej weryfikacji`.

## Przygotuj formularz do podpisu

Przed podpisem sprawdź:

- status `Ukończony`,
- wynik wymaganych kontroli walidacyjnych,
- status query,
- wymagane SDV i SDR,
- aktualną wersję formularza,
- zgodność z zakresem odpowiedzialności podpisującego.

## Złóż podpis

Podpis elektroniczny wymaga ponownego uwierzytelnienia. System wiąże podpis z użytkownikiem, rolą, znaczeniem podpisu, czasem, wersją formularza oraz hashem danych.

Proces może wymagać dwóch odrębnych podpisów:

1. podpisu badacza,
2. podpisu Data Management.

Każda osoba składa własny podpis po samodzielnym przeglądzie.

### Podpis badacza

1. Otwórz formularz ze statusem `Ukończony`.
2. Sprawdź aktualną rewizję, dane, query oraz wymagane kontrole.
3. W sekcji `Podpis badacza` wpisz własne aktualne hasło.
4. Wybierz `Zatwierdź jako badacz`.

### Niezależne zatwierdzenie Data Management

1. Data Manager otwiera podpisany przez badacza formularz.
2. Weryfikuje aktualną rewizję i dowody procesu.
3. Wpisuje własne hasło.
4. Wybiera `Zatwierdź jako menedżer danych`.

**Rezultat:** podpisy wskazują odrębne osoby, znaczenia, czas, generację podpisu oraz hash danych. Hasło służy wyłącznie do ponownego uwierzytelnienia i nie jest zapisywane w podpisie.

Nie podpisuj formularza „w imieniu” innej osoby. Współdzielenie konta niszczy znaczenie dowodu elektronicznego i jest zabronione.

## Zablokuj formularz

Uprawniona osoba blokuje formularz po spełnieniu reguł podpisów i zamknięciu wymaganych query. Blokada zabezpiecza konkretną rewizję danych. Status `Zablokowany` jest widoczny na karcie uczestnika i w panelu kontroli danych.

1. Sprawdź, czy istnieją oba wymagane podpisy bieżącej generacji.
2. Potwierdź brak query blokujących i zadań unieważnionych przez korektę.
3. Wpisz rzeczowy `Powód blokady`.
4. Wybierz `Zablokuj formularz`.

Blokada dotyczy konkretnej rewizji i generacji. Po jej wykonaniu zwykły zapis, query wymagające modyfikacji i kolejny podpis są odrzucane.

## Kontrolowane odblokowanie

1. Data Manager składa wniosek z uzasadnieniem korekty.
2. Druga uprawniona osoba przegląda wniosek.
3. Decydent ponownie podaje hasło.
4. Decydent wybiera `Zatwierdź` albo `Odrzuć` i podaje uzasadnienie.
5. Po zatwierdzeniu zespół wykonuje korektę i ponawia wymagane kontrole.

Wnioskodawca nie zatwierdza własnego wniosku. Numer generacji blokady łączy decyzję z właściwym stanem formularza.

**Rezultat zatwierdzenia:** formularz wraca do kontrolowanego stanu umożliwiającego korektę, a wcześniejsze podpisy i dowody pozostają w historii jako odnoszące się do poprzedniej generacji. Po korekcie ponów walidację, query, SDV/SDR, oba podpisy i blokadę zgodnie z planem.

**System odmówi**, jeżeli decyzję próbuje podjąć wnioskodawca, hasło jest nieprawidłowe, wniosek nie oczekuje już na decyzję albo zakres danych jest objęty inną aktywną blokadą.

## Soft freeze i blokada bazy

Soft freeze zatrzymuje modyfikacje w zakresie badania, uczestnika lub formularza i pozostawia dane dostępne do przeglądu. Zastosujesz go na ekranie `Zmiany protokołu i nadzór`. Database lock zabezpiecza całe badanie po zakończeniu uzgodnień. Obie operacje wymagają uzasadnienia oraz procesu zgodnego z SOP.

Database lock wymaga podsumowania zamknięcia, które przygotowuje jedna osoba, a zatwierdza druga. Robi się to na ekranie `Zamknięcie badania`, który opisuje strona [Badania i protokół](Badania-i-protokol).

Po zakończeniu udziału uczestnika korekta jest możliwa tylko w formularzu odblokowanym decyzją drugiej osoby i tylko wtedy, gdy główna zgoda uczestnika nadal obowiązuje.

## Różnice między kontrolami

| Kontrola | Zakres | Cel | Jak ją usunąć |
| --- | --- | --- | --- |
| Ukończenie CRF | Jedna instancja | Koniec wprowadzania przed przeglądem | Query lub kontrolowane wznowienie procesu |
| Podpis | Rewizja i generacja | Poświadczenie osoby i znaczenia | Korekta unieważnia dowód; wymagany nowy podpis |
| Lock formularza | Jedna instancja | Zabezpieczenie uzgodnionych danych | Wniosek i niezależna decyzja |
| Soft freeze | Badanie, uczestnik albo formularz | Tymczasowe zatrzymanie modyfikacji | `Zwolnij blokadę` z uzasadnieniem |
| Database lock | Całe badanie | Formalny stan po uzgodnieniu | Wniosek, druga osoba i późniejsze wznowienie |

Soft freeze nie zastępuje podpisu ani lock formularza. Database lock nie powinien być używany jako wygodny sposób zamrożenia części danych.

## Blokady ochronne

- Brak aktywnej rewizji uniemożliwia SDV/SDR.
- Otwarte query lub brak wymaganych podpisów blokują lock formularza.
- Zmiana danych unieważnia dowody powiązane z poprzednią rewizją lub generacją.
- Wnioskodawca nie zatwierdzi własnego odblokowania.
- Zawężenie ośrodkowe obowiązuje również Monitora i Data Managera.
- Status badania, re-consent, ograniczenie przetwarzania i okresowy access review mogą odmówić operacji mimo właściwej roli.

Powiązane strony: [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty), [Audit trail i historia zmian](Audit-trail-i-historia-zmian), [Podręcznik użytkownika](Podrecznik-uzytkownika).
