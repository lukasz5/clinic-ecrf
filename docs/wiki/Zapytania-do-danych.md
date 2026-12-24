# Zapytania do danych

Query dokumentuje pytanie dotyczące konkretnego pola lub zestawu danych. Cykl obejmuje utworzenie, odpowiedź, ocenę, rozwiązanie i zamknięcie.

**Role:** Monitor, Data Manager lub Administrator sponsora może tworzyć i oceniać query. Badacz, koordynator lub Data Manager może odpowiadać w swoim zakresie. Osoba odpowiadająca nie może zaakceptować własnej odpowiedzi.

## Utwórz query

Monitor albo Data Manager otwiera formularz uczestnika i podaje:

- ścieżkę pola, na przykład `vitals.systolic`,
- jasne pytanie,
- priorytet i termin, gdy są dostępne,
- osobę odpowiedzialną, gdy wymaga tego proces.

Pytanie powinno wskazywać oczekiwane wyjaśnienie bez sugerowania wartości klinicznej. Przykład: `Proszę potwierdzić wartość i jednostkę na podstawie dokumentacji źródłowej.`

**Warunki wstępne:** pole istnieje w konkretnej opublikowanej wersji formularza, formularz nie jest podpisany ani zablokowany i dla tego pola nie ma innego aktywnego wątku query.

1. Na karcie uczestnika odszukaj właściwą wizytę i formularz.
2. W sekcji query wpisz dokładną `Ścieżkę pola` widoczną w definicji formularza.
3. Wpisz jednoznaczne `Pytanie do danych`.
4. Wybierz `Dodaj zapytanie`.
5. Sprawdź status `Otwarte` przy tym samym formularzu.

Utworzenie query dla ukończonego formularza przywraca formularz do pracy, aby umożliwić korektę lub odpowiedź. Podpisany albo zablokowany formularz trzeba najpierw kontrolowanie odblokować.

## Statusy query

| Status | Działanie |
| --- | --- |
| Otwarte | Ośrodek przygotowuje odpowiedź lub korektę |
| Odpowiedziane | Monitor lub Data Management ocenia odpowiedź |
| Rozwiązane | Wyjaśnienie zostało zaakceptowane |
| Zamknięte | Cykl został formalnie zakończony |

Rozszerzony proces umożliwia także przypisanie, eskalację, ponowne otwarcie i rejestr terminów.

Każda zmiana query zwiększa jego wersję cyklu życia. Jeżeli inna osoba zmieniła wątek w międzyczasie, system odrzuca operację wykonaną na nieaktualnej wersji i wymaga odświeżenia danych.

## Odpowiedz na query

1. Sprawdź pole i pełną treść pytania.
2. Zweryfikuj właściwe źródło.
3. Popraw wartość z podaniem powodu albo wyjaśnij, dlaczego zapis jest prawidłowy.
4. Wpisz odpowiedź rzeczową i możliwą do audytu.
5. Wybierz `Odpowiedz`.

Odpowiedź nie powinna zawierać danych identyfikujących uczestnika poza zakresem przewidzianym w eCRF.

Jeżeli query jest przypisane do konkretnej osoby, inny użytkownik nie może odpowiedzieć za nią. Zmiana wartości i odpowiedź to dwa odrębne zdarzenia: korekta wymaga własnego powodu, a odpowiedź powinna wyjaśnić rezultat weryfikacji.

## Rozwiąż i zamknij

Monitor lub Data Manager porównuje odpowiedź z pytaniem oraz rewizją danych. Po akceptacji wybiera `Rozwiąż` i podaje uzasadnienie. Formalne `Zamknięcie` kończy cykl zgodnie z planem zarządzania danymi.

Dozwolona kolejność to:

1. `Otwarte` → odpowiedź ośrodka → `Odpowiedziane`;
2. `Otwarte` lub `Odpowiedziane` → ocena niezależnej osoby → `Rozwiązane`;
3. `Rozwiązane` → formalne zamknięcie → `Zamknięte`.

Zamknąć można wyłącznie query rozwiązane. Jeżeli nowe informacje podważają rezultat, query rozwiązane lub zamknięte można ponownie otworzyć z uzasadnieniem.

## Eskaluj

Eskalację zastosuj, gdy termin minął, odpowiedź wymaga wsparcia medycznego albo query dotyczy danych krytycznych. Przypisz właściciela, termin i uzasadnienie. Panel kontroli danych pokazuje wiek otwartych query.

Eskalacja może podnieść priorytet albo skrócić termin; nie może obniżyć priorytetu ani wydłużyć terminu. Właścicielem może być tylko aktywny, przeszkolony użytkownik z bieżącym przeglądem dostępu i właściwym zakresem ośrodka.

## Otwórz ponownie

Ponowne otwarcie służy udokumentowaniu nowej rozbieżności lub niewystarczającego wyjaśnienia. Podaj powód i wskaż oczekiwane działanie. Historia query jest append-only i zachowuje kolejne zdarzenia.

Po ponownym otwarciu poprzednia odpowiedź i decyzje pozostają w historii zdarzeń, a bieżący wątek wraca do statusu `Otwarte`. Wpisz powód opisujący nową rozbieżność, nie tylko „do poprawy”.

## Dobre praktyki

- Jedno query opisuje jeden konkretny problem.
- Pytanie i odpowiedź pozostają neutralne oraz rzeczowe.
- Terminy odpowiadają priorytetowi danych.
- Query zamykaj po sprawdzeniu właściwej rewizji formularza.
- Trendy query omawiaj w ramach kontroli jakości badania.

## Blokady ochronne i błędy

| Sytuacja | Znaczenie i działanie |
| --- | --- |
| Pole nie istnieje | Sprawdź kod i wersję formularza oraz dokładną ścieżkę pola |
| Aktywny wątek już istnieje | Kontynuuj istniejące query zamiast tworzyć duplikat |
| Formularz podpisany lub zablokowany | Zastosuj kontrolowane odblokowanie, jeżeli query wymaga korekty |
| Odpowiedź innego użytkownika odrzucona | Query ma przypisanego właściciela; przekaż je zgodnie z procesem |
| Nie można rozwiązać własnej odpowiedzi | Poproś niezależnego Monitora lub Data Managera o ocenę |
| Query zmienione w innej sesji | Odśwież wątek i oceń aktualną wersję przed kolejnym działaniem |
| Badanie lub uczestnik nie pozwala na przegląd | Sprawdź status, zakres, soft freeze, lock, re-consent i ograniczenie przetwarzania |

Zestawienie zadań znajduje się w [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty).
