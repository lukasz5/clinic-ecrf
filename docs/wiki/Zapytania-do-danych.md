# Zapytania do danych

Query dokumentuje pytanie dotyczące konkretnego pola lub zestawu danych. Cykl obejmuje utworzenie, odpowiedź, ocenę, rozwiązanie i zamknięcie.

**Role:** Monitor, Data Manager lub Administrator sponsora może tworzyć i oceniać query. Badacz, koordynator lub Data Manager może odpowiadać w swoim zakresie. Osoba odpowiadająca nie może zaakceptować własnej odpowiedzi.

## Utwórz query

Monitor albo Data Manager otwiera formularz uczestnika i podaje:

- pole wybrane z listy; w formularzu z tabelą lista zawiera też całą tabelę i pola poszczególnych wierszy,
- jasne pytanie.

Ekran nie ma pól na priorytet, termin ani osobę odpowiedzialną. Jeżeli plan zarządzania danymi ich wymaga, prowadź je poza programem.

Pytanie powinno wskazywać oczekiwane wyjaśnienie bez sugerowania wartości klinicznej. Przykład: `Proszę potwierdzić wartość i jednostkę na podstawie dokumentacji źródłowej.`

**Warunki wstępne:** pole istnieje w konkretnej opublikowanej wersji formularza, formularz nie jest podpisany ani zablokowany i dla tego pola nie ma innego aktywnego wątku query.

1. Na karcie uczestnika odszukaj właściwą wizytę i formularz.
2. W sekcji `Zapytania do danych` wybierz `Pole formularza`.
3. Wpisz jednoznaczne `Pytanie do danych`.
4. Wybierz `Dodaj zapytanie`.
5. Sprawdź status `Otwarte` przy tym samym formularzu.

Utworzenie query dla ukończonego formularza przywraca mu status `W toku`, aby umożliwić korektę lub odpowiedź. Rozstrzygnięcie query nie ukończy formularza ponownie, trzeba jeszcze raz wybrać `Zakończ po sprawdzeniu poprawności`. Podpisany albo zablokowany formularz trzeba najpierw kontrolowanie odblokować.

## Statusy query

| Status | Działanie |
| --- | --- |
| Otwarte | Ośrodek przygotowuje odpowiedź lub korektę |
| Z odpowiedzią | Monitor lub Data Management ocenia odpowiedź |
| Rozwiązane | Wyjaśnienie zostało zaakceptowane |
| Zamknięte | Cykl został formalnie zakończony |

Każda zmiana query zwiększa jego wersję cyklu życia. Jeżeli inna osoba zmieniła wątek w międzyczasie, system odrzuca operację wykonaną na nieaktualnej wersji i wymaga odświeżenia danych.

## Odpowiedz na query

1. Sprawdź pole i pełną treść pytania.
2. Zweryfikuj właściwe źródło.
3. Popraw wartość z podaniem powodu albo wyjaśnij, dlaczego zapis jest prawidłowy.
4. Wpisz odpowiedź rzeczową i możliwą do audytu.
5. Wybierz `Odpowiedz`.

Odpowiedź nie powinna zawierać danych identyfikujących uczestnika poza zakresem przewidzianym w eCRF.

Zmiana wartości i odpowiedź to dwa odrębne zdarzenia: korekta wymaga własnego powodu, a odpowiedź powinna wyjaśnić rezultat weryfikacji.

## Rozwiąż i zamknij

Monitor lub Data Manager porównuje odpowiedź z pytaniem oraz rewizją danych. Po akceptacji podaje uzasadnienie i wybiera `Rozstrzygnij`. Następnie `Zamknij zapytanie` kończy cykl zgodnie z planem zarządzania danymi.

Dozwolona kolejność to:

1. `Otwarte` → odpowiedź ośrodka → `Z odpowiedzią`;
2. `Otwarte` lub `Z odpowiedzią` → ocena niezależnej osoby → `Rozwiązane`;
3. `Rozwiązane` → formalne zamknięcie → `Zamknięte`.

Zamknąć można wyłącznie query rozwiązane. Jeżeli nowe informacje podważają rezultat, query rozwiązane lub zamknięte można ponownie otworzyć przyciskiem `Otwórz ponownie`, podając powód.

## Eskaluj

Wersja 0.7.0 nie ma ekranu do eskalacji, zmiany priorytetu ani wskazania właściciela query. Ekran `Kontrola i eksport danych` pokazuje wiek otwartych query i na tej podstawie zdecydujesz, które wymagają pilnego kontaktu z ośrodkiem. Decyzję o eskalacji zapisz zgodnie z planem zarządzania danymi.

## Otwórz ponownie

Ponowne otwarcie służy udokumentowaniu nowej rozbieżności lub niewystarczającego wyjaśnienia. Podaj powód i wskaż oczekiwane działanie. Historia query jest append-only i zachowuje kolejne zdarzenia.

Po ponownym otwarciu poprzednia odpowiedź i decyzje pozostają w historii zdarzeń, a bieżący wątek wraca do statusu `Otwarte`. Wpisz powód opisujący nową rozbieżność, nie tylko „do poprawy”.

## Dobre praktyki

- Jedno query opisuje jeden konkretny problem.
- Pytanie i odpowiedź pozostają neutralne oraz rzeczowe.
- Terminy odpowiedzi ustala plan zarządzania danymi, bo program ich nie pilnuje.
- Query zamykaj po sprawdzeniu właściwej rewizji formularza.
- Trendy query omawiaj w ramach kontroli jakości badania.

## Blokady ochronne i błędy

| Sytuacja | Znaczenie i działanie |
| --- | --- |
| Pola nie ma na liście | Sprawdź kod i wersję formularza. Pola usuniętego wiersza nie przyjmują nowych zapytań |
| Aktywny wątek już istnieje | Kontynuuj istniejące query zamiast tworzyć duplikat |
| Formularz podpisany lub zablokowany | Zastosuj kontrolowane odblokowanie, jeżeli query wymaga korekty |
| Komunikat `Odpowiedź rozstrzyga inna osoba niż jej autor.` | Poproś niezależnego Monitora lub Data Managera o ocenę |
| Query zmienione w innej sesji | Odśwież wątek i oceń aktualną wersję przed kolejnym działaniem |
| Badanie lub uczestnik nie pozwala na przegląd | Sprawdź status, zakres, soft freeze, lock, re-consent i ograniczenie przetwarzania |

Zestawienie zadań znajduje się w [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty).
