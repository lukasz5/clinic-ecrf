# Zarządzanie danymi i eksporty

## Panel kontroli danych

W karcie badania wybierz `Kontrola i eksport danych`. Panel pokazuje wskaźniki i zadania w zakresie ośrodków użytkownika:

- wszystkie zadania,
- otwarte query,
- SDV i SDR wymagające ponowienia,
- wnioski o odblokowanie,
- formularze w toku,
- formularze oczekujące na podpis.

Każde zadanie wskazuje ośrodek, uczestnika, wizytę, formularz i szczegóły wymaganej czynności.

Widok jest zawsze ograniczony do delegacji użytkownika. Brak zadania spoza własnego ośrodka nie oznacza jego braku w całym badaniu. Administrator sponsora albo Data Manager z zakresem całego badania ocenia kompletność globalną.

### Pracuj z listą zadań

1. Otwórz kartę badania i wybierz `Kontrola i eksport danych`.
2. Zacznij od danych krytycznych, najstarszych query i spraw oczekujących na decyzję drugiej osoby. Panel nie pokazuje terminu ani priorytetu query.
3. Zanotuj kod ośrodka, pseudonim, wizytę, formularz, rewizję i typ zadania.
4. Otwórz kartę uczestnika, wybierając jego pseudonim na liście zadań, i wykonaj działanie na właściwym formularzu.
5. Wróć do `Kontrola i eksport danych` i sprawdź, czy metryka oraz zadanie zostały zaktualizowane.

Panel nie służy do zbiorczego omijania kontroli. Każde query, podpis, przegląd i odblokowanie zachowuje własny kontekst oraz historię.

## Codzienny przegląd Data Management

1. Sprawdź najstarsze query oraz te, które czekają na ocenę odpowiedzi.
2. Przejrzyj błędy walidacji oraz formularze w toku.
3. Oceń przeglądy unieważnione przez zmianę danych.
4. Obsłuż wnioski o odblokowanie w zasadzie dwóch par oczu.
5. Monitoruj formularze do podpisu i blokady.
6. Udokumentuj decyzje jakościowe zgodnie z planem zarządzania danymi.

Przed końcem dnia sprawdź także kolejkę eksportów, ponowne zgody i odchylenia na ekranie `Zmiany protokołu i nadzór` oraz stan uzgodnień danych zewnętrznych, jeżeli są w zakresie badania.

## Utwórz eksport badania

Uprawniona osoba bez ograniczenia do jednego ośrodka wybiera `Utwórz eksport badania`. Eksport jest przygotowywany jako kontrolowane archiwum ZIP. Zawiera manifest oraz sumy SHA-256 plików z danymi, query, podpisami i historią działań.

**Warunki wstępne:** użytkownik ma uprawnienie do eksportu i zakres całego badania, polityka prywatności dopuszcza cel eksportu, a żaden uczestnik nie ma ograniczenia przetwarzania blokującego zwykły eksport kliniczny.

1. W `Kontrola i eksport danych` wybierz `Utwórz eksport badania`.
2. Sprawdź nową pozycję ze statusem kolejki.
3. Poczekaj na status `Ukończony`; nie twórz duplikatu tylko dlatego, że zadanie pracuje w tle.
4. Porównaj czas żądania i identyfikator z własnym działaniem.

Pakiet obejmuje między innymi dane JSON i CSV (jeden wiersz na odpowiedź), CDISC ODM 1.3.2 XML, paczkę rekonstrukcyjną, widok offline, audit events, podpisy, query, indeks hashy i `manifest.json`. Konkretna zawartość oraz cutoff są zapisane w manifeście.

Wiersze tabel są we wszystkich plikach z danymi. W CSV pole wiersza ma ścieżkę `groups.tabela.identyfikator-wiersza.pole`, a w ODM każdy wiersz to osobny `ItemGroupData` z numerem wiersza w `ItemGroupRepeatKey`. CSV i ODM zawierają tylko aktualne wiersze. Usunięte, razem z powodem, są w JSON, w kopii HTML i w historii działań.

## Pobierz eksport

Po statusie `Ukończony` wybierz `Pobierz`. Link jest dostępny w okresie ważności eksportu. Po pobraniu:

- sprawdź nazwę i identyfikator badania,
- zweryfikuj sumę kontrolną,
- zachowaj manifest,
- zapisz osobę, cel i miejsce przekazania,
- przenieś pakiet do zatwierdzonego repozytorium.

Link do pobrania jest czasowy; bieżąca implementacja udostępnia gotowy pakiet przez 7 dni. Pobranie po wygaśnięciu jest odrzucane, a samo pobranie trafia do audit trail.

### Zweryfikuj pakiet

1. Zachowaj wartość SHA-256 widoczną w panelu i nagłówku pobrania.
2. Oblicz SHA-256 pobranego ZIP narzędziem zatwierdzonym przez organizację.
3. Porównaj wartości znak po znaku.
4. Rozpakuj kopię roboczą i otwórz `manifest.json`.
5. Oblicz SHA-256 każdego używanego pliku. Program nie dostarcza osobnego weryfikatora. Porównaj wynik z wpisem w `files`.
6. Sprawdź `study_uuid`, typ eksportu, czas UTC, cutoff audit trail, liczniki i zakres danych.

Jeżeli suma nie pasuje, nie używaj pakietu i nie ponawiaj transferu tym samym kanałem bez analizy. Zachowaj plik jako dowód techniczny zgodnie z SOP i zgłoś incydent integralności.

## Poświadczona kopia uczestnika

Na karcie uczestnika uprawniona osoba może utworzyć poświadczoną kopię. Pakiet powinien obejmować właściwy cutoff danych i dowody integralności. Przekazanie prowadź według procedury sponsora oraz wymagań praw osoby otrzymującej kopię.

1. Otwórz kartę właściwego uczestnika i wybierz `Utwórz poświadczoną kopię`.
2. Odszukaj zadanie w tabeli eksportów w `Kontrola i eksport danych`.
3. Po zakończeniu pobierz, zweryfikuj ZIP oraz manifest tak samo jak eksport badania.
4. Przekaż pakiet wyłącznie zatwierdzonemu odbiorcy i kanałem wynikającym z procesu.

Poświadczona kopia kliniczna nie jest eksportem realizującym prawa osoby. Eksport praw osoby ma osobny workflow prywatności i nie może być pobrany zwykłym uprawnieniem `data.read`.

## Przygotowanie do blokady bazy

Przed database lock potwierdź:

- zamknięcie wymaganych query,
- wykonanie SDV i SDR,
- kompletność i podpisy formularzy,
- uzgodnienie Safety oraz danych zewnętrznych,
- rozstrzygnięcie odchyleń i zmian protokołu,
- gotowość eksportu i archiwum,
- zatwierdzenie podsumowania zamknięcia przez drugą osobę.

Podsumowanie i blokadę obsługuje ekran `Zamknięcie badania`. Pokazuje też, co jeszcze wstrzymuje zamknięcie. Szczegóły: [Badania i protokół](Badania-i-protokol).

## Odmowy fail-closed

| Sytuacja | Znaczenie |
| --- | --- |
| Brak przycisku eksportu całego badania | Członkostwo jest ograniczone do ośrodka albo rola nie ma `export.manage` |
| Status inny niż `Ukończony` | Pakiet jeszcze nie istnieje; sprawdź kolejkę i worker |
| Pobranie zwraca konflikt | Eksport nie został ukończony |
| Pobranie wygasło | Utwórz nowy kontrolowany eksport, jeśli cel nadal jest ważny |
| Ograniczenie przetwarzania | Zwykły eksport kliniczny jest zabroniony dla objętego uczestnika |
| Brak pliku w repozytorium | Nie używaj rekordu jako dowodu; zgłoś administratorowi identyfikator eksportu |
| SHA-256 się nie zgadza | Wstrzymaj użycie i uruchom proces incydentu integralności |

Eksport nie jest kopią zapasową ani automatycznym archiwum WORM. Retencja i niezmienność wymagają odrębnego procesu oraz potwierdzenia repozytorium.

Archiwizację opisuje strona [Retencja, legal hold i archiwizacja](Retencja-legal-hold-i-archiwizacja). Kontrole danych: [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).
