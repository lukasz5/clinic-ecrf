# Uczestnicy i zgody

## Utwórz uczestnika

W karcie badania wybierz aktywny ośrodek i utwórz rekord uczestnika. Użyj kodu zgodnego z planem identyfikacji, na przykład `PL01-0001`. Dane bezpośrednio identyfikujące przechowuj w systemie wskazanym przez sponsora, a w eCRF korzystaj z ustalonego klucza pseudonimowego.

**Warunki wstępne:** badanie jest uruchomione, ośrodek jest aktywny, użytkownik ma prawo zarządzania uczestnikiem w tym ośrodku i aktualne szkolenie.

1. W sekcji `Zarejestruj uczestnika do screeningu` wybierz ośrodek.
2. Wpisz pseudonim albo pozostaw go pusty, aby system utworzył kolejny identyfikator na podstawie kodu ośrodka.
3. Opcjonalnie wpisz numer screeningu.
4. W `Identyfikator w lokalnym rejestrze` podaj tylko referencję zgodną z planem pseudonimizacji.
5. Uzupełnij miesiąc i rok urodzenia oraz płeć przy urodzeniu wyłącznie wtedy, gdy przewiduje to zatwierdzony model danych.
6. Wybierz `Zarejestruj uczestnika`.

**Rezultat:** system otwiera kartę pseudonimowego uczestnika ze statusem `Po screeningu` i zapisuje czas, ośrodek oraz twórcę rekordu.

## Przeprowadź screening

Nowy uczestnik otrzymuje status `Po screeningu`. Zespół rejestruje ocenę kryteriów kwalifikacji i dowody wymagane protokołem. Każda ocena wskazuje wersję kryteriów, wynik, osobę oraz czas.

Możliwe dalsze statusy obejmują:

- `Niezakwalifikowany`,
- `Włączony`,
- `Aktywny`,
- `Wycofany`,
- `Ukończony`.

Status `Po randomizacji` istnieje w programie, ale wersja 0.6.0 nie ma ekranu randomizacji.

### Zapisz ocenę kwalifikacji

1. Na karcie uczestnika w sekcji `Ocena kryteriów kwalifikacji` sprawdź wersję kryteriów.
2. Wybierz `Kwalifikuje się` albo `Nie kwalifikuje się`.
3. Wpisz poświadczenie opisujące podstawę oceny bez kopiowania nadmiarowych danych źródłowych.
4. Wybierz `Zapisz ocenę`.

Ocena jest zdarzeniem append-only i nie jest nadpisywana. Wynik negatywny przenosi uczestnika do statusu niespełnienia kryteriów. Ocenę można zapisać wyłącznie podczas screeningu.

## Zarejestruj dokument zgody

W karcie badania przygotuj wersję dokumentu:

1. Wskaż typ, zwykle `main_icf` dla głównego ICF.
2. Podaj wersję i tytuł.
3. Wpisz sumę SHA-256 zatwierdzonego pliku.
4. Określ datę obowiązywania.
5. Zaznacz wymóg ponownej zgody, gdy dotyczy.
6. Zapisz wersję roboczą.
7. Poproś niezależną osobę o zatwierdzenie.

Suma kontrolna pozwala powiązać decyzję uczestnika z właściwą wersją dokumentu.

Dokument może być przypisany do kraju, języka lub ośrodka. Nowa obowiązująca wersja powinna jawnie wskazywać dokument zastępowany. Autor rejestruje draft, a inna uprawniona osoba wybiera `Zatwierdź niezależnie`. System odmówi zatwierdzenia własnego dokumentu, nieaktualnego draftu albo wersji, która nie wskazuje wymaganego poprzednika.

## Zapisz decyzję uczestnika

Na karcie uczestnika wybierz zatwierdzony dokument i zarejestruj decyzję zgodnie z procesem organizacji. Rekord zawiera wersję dokumentu, wynik, czas, osobę rejestrującą i dowód procesu.

Aktywna zgoda główna jest warunkiem włączenia uczestnika. Wycofanie zgody uruchamia działania określone w protokole, informacji dla uczestnika i SOP.

### Zapisz decyzję w aplikacji

1. Na karcie uczestnika przejdź do `Świadoma zgoda` → `Zapisz decyzję`.
2. Wybierz zatwierdzoną wersję dokumentu właściwą dla uczestnika.
3. Wskaż decyzję: `Zgoda udzielona`, `Odmowa` albo `Wycofanie`.
4. Wskaż metodę: papier, elektroniczna albo w obecności świadka.
5. Uzupełnij datę decyzji i moment obowiązywania.
6. Uwagi wpisuj tylko wtedy, gdy są potrzebne; pole jest szyfrowane, ale nadal podlega zasadzie minimalizacji.
7. Wybierz `Zapisz zdarzenie zgody`.

**Rezultat:** powstaje nowe zdarzenie powiązane z wersją, SHA-256 dokumentu, metodą, czasem i osobą rejestrującą. Poprzednia decyzja pozostaje w historii. Wycofanie głównej zgody uczestnika aktywnego lub włączonego zmienia jego status na wycofany.

System odmówi zapisu dokumentu, który nie był jeszcze zatwierdzony lub nie obowiązywał w chwili decyzji albo nie jest bieżący dla kraju, języka, ośrodka i aktywnego zestawu konfiguracji.

### Dokończ dokumentację po wycofaniu zgody

Po wycofaniu głównej zgody program nie przyjmuje nowych danych ani zmian w danych już zapisanych. Pozwala natomiast dokończyć dokumentację, bez czego nie można zamknąć badania:

1. Wizyty, które się nie odbędą, oznacz jako `Niewykonana` i podaj powód.
2. Formularze z danymi zebranymi przed wycofaniem zakończ. Jeżeli brakuje wymaganych odpowiedzi, wpisz powód braków. Lista braków zostanie przy formularzu.
3. Badacz podpisuje te formularze, a menedżer danych je zatwierdza i blokuje.

Zadania ponownej zgody uczestnika, który wycofał zgodę, nie wstrzymują zamknięcia badania.

O tym, czy dane zebrane przed wycofaniem wolno wykorzystać, decydują protokół, informacja dla uczestnika i przepisy, a nie ustawienie w programie.

## Potwierdź kwalifikację i włączenie

Przed wyborem `Włącz do badania` sprawdź:

- aktywną wersję głównej zgody,
- komplet ocen kryteriów,
- wynik kwalifikacji,
- status ośrodka,
- uprawnienie i szkolenie osoby wykonującej operację.

System zapisuje decyzję i osobę wykonującą operację w historii działań.

Wybierz `Włącz do badania` dopiero po rzeczywistym spełnieniu warunków. Przy włączeniu system materializuje zaplanowane wizyty i formularze z aktywnego harmonogramu. Późniejsza publikacja nowej wersji CRF nie zmienia automatycznie utworzonych instancji.

Po włączeniu wybór `Rozpocznij udział` przenosi uczestnika do statusu aktywnego. `Zakończ udział` jest dozwolone dopiero wtedy, gdy każdy formularz jest zablokowany albo ma podany powód, dla którego pozostanie pusty, a query otwarte lub odpowiedziane zostały rozstrzygnięte.

## Ponowna zgoda

Poprawka protokołu może utworzyć zadanie ponownej zgody. Zadanie wskazuje uczestnika, nową wersję dokumentu, termin i osobę odpowiedzialną. Po rozmowie z uczestnikiem zapisz decyzję na karcie uczestnika. Dalsze zbieranie danych jest prowadzone zgodnie ze statusem zadania i zasadami poprawki.

Otwarte, przeterminowane albo odrzucone zadanie ponownej zgody może działać fail-closed i zablokować dalsze zbieranie danych. Aby zakończyć zadanie:

1. Otwórz uczestnika z listy `Ponowne zgody uczestników` na ekranie `Zmiany protokołu i nadzór`.
2. Przeprowadź proces zgody poza systemem zgodnie z zatwierdzonym ICF i SOP.
3. Na karcie uczestnika zapisz nową decyzję, wybierając dokument wskazany w zadaniu.
4. Sprawdź, czy status zadania został zaktualizowany.

Odmowa lub wycofanie nie powinny być „naprawiane” przez ponowny zapis zgody bez nowej, rzeczywistej decyzji uczestnika.

## Najczęstsze blokady ochronne

| Sytuacja | Co sprawdzić |
| --- | --- |
| Nie można utworzyć uczestnika | Status badania, aktywność ośrodka, rolę, zakres i szkolenie |
| Dokumentu nie ma na liście | Status zatwierdzenia, okres obowiązywania, kraj, język i ośrodek |
| Nie można włączyć uczestnika | Aktualną pozytywną ocenę i aktywną główną zgodę |
| Dane uczestnika są zablokowane | Re-consent, soft freeze, status badania, database lock lub ograniczenie przetwarzania |
| Nie można zakończyć uczestnika | Niezablokowane formularze oraz query otwarte lub odpowiedziane |

Powiązane strony: [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych), [Zmiany protokołu i odchylenia](Zmiany-protokolu-i-odchylenia), [Podręcznik użytkownika](Podrecznik-uzytkownika).
