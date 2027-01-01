# Formularze eCRF i wersje

## Zaplanuj formularz

Przed konfiguracją uzgodnij kod formularza, cel, wizytę, pola krytyczne, jednostki, słowniki, reguły walidacji oraz osoby odpowiedzialne za przegląd. Kody powinny być trwałe i czytelne, na przykład `VITALS`, `AE` albo `LAB_HEM`.

**Rola:** Administrator sponsora lub Data Manager z możliwością zarządzania formularzami. Formularz publikuje inna osoba niż jego autor.

Przygotuj specyfikację przed wejściem do aplikacji:

- trwałą ścieżkę każdego pola, etykietę i typ;
- informację, czy pole jest wymagane i kto jest jego źródłem;
- jednostkę, dopuszczalny zakres oraz listę wartości;
- zasady wartości brakującej i dat częściowych;
- reguły pojedynczego pola i bezpieczne reguły między polami;
- dla `clinic-crf.v3`: tabele z powtarzalnymi wierszami (grupy), dozwoloną liczbę wierszy i obliczenia serwerowe;
- przypadki testowe prawidłowe, graniczne i odrzucane.

## Utwórz wersję roboczą

W karcie badania dodaj formularz i jego schemat. Clinic eCRF obsługuje między innymi:

- pola tekstowe i liczbowe,
- daty pełne i częściowe,
- wartości brakujące z podaniem przyczyny,
- listy wyboru i słowniki,
- jednostki,
- reguły zakresu,
- warunki widoczności,
- bezpieczne reguły między polami.

Sprawdź schemat w kontrolowanym środowisku testowym. Reguły powinny odpowiadać protokołowi i planowi zarządzania danymi.

### Utwórz draft ręcznie

1. Na karcie badania przejdź do `Nowa wersja CRF`.
2. Wpisz trwały kod, nazwę i numer wersji.
3. Wprowadź definicję JSON zgodną z obsługiwaną wersją `clinic-crf`.
4. Wybierz `Utwórz wersję roboczą`.
5. Sprawdź nową pozycję w `Wersje formularzy CRF` oraz skrót integralności.

Definicja jest walidowana po stronie serwera. Nieprawidłowa ścieżka, typ, zakres, reguła, grupa albo kalkulacja powoduje odrzucenie całego draftu.

### Dodaj tabelę z powtarzalnymi wierszami

Wizualny Maker nie projektuje tabel, więc definicję `clinic-crf.v3` wpisujesz jako JSON. Przykład listy leków, do której ośrodek dopisuje najwyżej 50 wierszy:

```json
{
  "version": "clinic-crf.v3",
  "fields": [
    {"path": "any_medication", "label": "Czy uczestnik przyjmuje leki", "type": "choice", "options": ["tak", "nie"], "required": true}
  ],
  "groups": [
    {
      "path": "medications",
      "label": "Leki towarzyszące",
      "min_rows": 0,
      "max_rows": 50,
      "fields": [
        {"path": "name", "label": "Nazwa leku", "type": "string", "required": true},
        {"path": "dose", "label": "Dawka", "type": "number", "min": 0},
        {"path": "unit", "label": "Jednostka", "type": "choice", "options": ["mg", "g", "ml", "j.m."]},
        {"path": "started", "label": "Data rozpoczęcia", "type": "partial_date", "missing_codes": ["unknown"]},
        {"path": "ongoing", "label": "Nadal przyjmuje", "type": "boolean"}
      ]
    }
  ]
}
```

- Ścieżka tabeli nie może być początkiem ścieżki zwykłego pola. Razem ze ścieżką kolumny albo kodem reguły może mieć najwyżej 122 znaki.
- `min_rows` większe od zera blokuje zakończenie formularza bez wiersza. Gdy lista może być pusta, dodaj zwykłe pytanie, tak jak w przykładzie. Wtedy wiadomo, że ośrodek zapytał.
- Wiersze wpisuje się w formularzu uczestnika, co opisuje strona [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych).

### Importuj pakiet Studio

Jeżeli organizacja korzysta z eCRF Studio:

1. W Studio projektuj wyłącznie na danych syntetycznych.
2. Wyeksportuj pakiet `clinic-crf-package.v1` albo surową definicję JSON.
3. Na karcie badania wybierz plik w sekcji `Import z bezpłatnego eCRF Studio`.
4. Opcjonalnie uzupełnij kod, nazwę i wersję, gdy nie wynikają z pakietu.
5. Wybierz `Importuj wersję roboczą`.

Plik może mieć maksymalnie 2 MB. Import zawsze tworzy draft: serwer ponownie waliduje definicję i oblicza własne SHA-256. Import nie publikuje formularza i nie jest kanałem do przesyłania rzeczywistych danych uczestników.

## Opublikuj formularz

Publikacja tworzy niezmienną wersję definicji. Po publikacji:

- wersja może być przypisana do harmonogramu wizyt,
- instancje formularza wskazują konkretną wersję,
- suma kontrolna wiąże definicję z danymi i podpisami,
- kolejna zmiana wymaga nowej wersji.

Zatwierdzenie metadanych powinno być niezależne od osoby przygotowującej wersję.

### Kontrola przed publikacją

1. Porównaj kod, nazwę i numer wersji ze specyfikacją.
2. Sprawdź wszystkie pola, jednostki, wartości brakujące i słowniki.
3. Uruchom przypadki testowe w eCRF Studio Reader, w tym wartości graniczne i niepoprawne. Clinic eCRF nie ma osobnego ekranu do testowania reguł, a Reader nie otwiera definicji `clinic-crf.v3`.
4. Dla reguł między polami przetestuj oba wyniki warunku.
5. Definicję `clinic-crf.v3` opublikuj najpierw w osobnym badaniu testowym z uczestnikami syntetycznymi. Sprawdź tam dodanie, poprawę i usunięcie wiersza, obie granice liczby wierszy oraz wyniki reguł. Dopiero potem publikuj ją we właściwym badaniu.
6. Dla pól pochodnych sprawdź wynik obliczenia serwerowego i zaokrąglenie.
7. Potwierdź zgodność z harmonogramem, eksportem i mapowaniami integracyjnymi.
8. Druga osoba otwiera `Przejrzyj definicję` i wybiera `Opublikuj`.

**Rezultat:** formularz ma status `Opublikowany`, definicja staje się niezmienna, a jej SHA-256 jest używane w instancjach, podpisach i eksporcie.

Autor nie opublikuje własnej wersji. Program odpowiada wtedy: `Publikacja wymaga niezależnej drugiej osoby.` Niezgodność ponownie obliczonego SHA-256 blokuje publikację.

## Dodaj formularz do harmonogramu

W `Zgody i harmonogram wizyt` utwórz pozycję harmonogramu. Podaj kod, nazwę, kolejność, dzień względem początku oraz okno przed i po dacie docelowej. Wybierz opublikowane formularze wymagane dla wizyty.

Do harmonogramu można przypisać tylko wersję opublikowaną. Dzień odniesienia i okna są używane do oczekiwań wizyt; nie traktuj ich jako prostego opisu tekstowego.

## Stan instancji formularza

| Status | Znaczenie |
| --- | --- |
| Nierozpoczęty | Formularz oczekuje na dane |
| W toku | Dane zostały zapisane częściowo |
| Ukończony | Użytkownik zakończył wprowadzanie |
| Podpisany | Wymagany podpis został złożony |
| Zablokowany | Dane zostały zabezpieczone przed zmianą |

Status dotyczy instancji konkretnej wersji formularza u konkretnego uczestnika. Opublikowanie nowszej wersji nie przepisuje automatycznie istniejących instancji.

## Zmiana po rozpoczęciu badania

Nową wersję przygotuj jako kontrolowaną zmianę. Oceń wpływ na istniejące dane, wizyty, edit checks, eksporty, mapowania i szkolenia. Dla zmiany protokołu użyj procesu opisanego na stronie [Zmiany protokołu i odchylenia](Zmiany-protokolu-i-odchylenia).

Nie edytuj opublikowanej definicji. Utwórz kolejny numer wersji i udokumentuj:

- powód zmiany i powiązanie z poprawką albo decyzją Data Management;
- pola dodane, usunięte i zmienione;
- wpływ na już zapisane dane i oczekiwane wizyty;
- zasady wyboru wersji dla nowych instancji;
- potrzebę ponownego szkolenia;
- aktualizację mapowań, reguł, eksportów i testów.

## Blokady ochronne i rozwiązywanie błędów

| Problem | Działanie |
| --- | --- |
| `Nieprawidłowy JSON` | Popraw składnię; korzeń definicji musi być obiektem |
| Nieznana lub powtórzona ścieżka | Użyj unikalnej ścieżki zgodnej z konwencją badania |
| Reguła wskazuje brakujące pole | Dodaj pole albo popraw odwołanie i utwórz poprawny draft |
| Pole `derived` bez kalkulacji | Zdefiniuj dokładnie jedną dozwoloną kalkulację serwerową |
| Publikacja niedostępna | Sprawdź rolę, status draftu i niezależność zatwierdzającego |
| Formularza nie ma w harmonogramie | Upewnij się, że jest opublikowany, a następnie przypisz go do pozycji wizyty |
| Integralność nie została potwierdzona | Nie publikuj; odtwórz wersję ze sprawdzonego źródła i ponów przegląd |

Wprowadzanie danych opisuje strona [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych).
