# Zmiany protokołu i odchylenia

## Przygotuj poprawkę protokołu

Na karcie badania otwórz `Zmiany protokołu i nadzór`. Poprawka zawiera:

- tytuł i docelową wersję protokołu,
- podsumowanie oraz uzasadnienie,
- docelowy zapis protokołu,
- analizę wpływu na zgodę, zbieranie danych, bezpieczeństwo, działania operacyjne i integracje,
- poziom ryzyka,
- decyzję o ponownej zgodzie.

System tworzy porównanie zmian i prowadzi poprawkę przez wersję roboczą, testy, UAT oraz publikację.

**Warunki wstępne:** badanie zostało uruchomione, nie jest zablokowane ani zamknięte, ma aktywny integralny zestaw konfiguracji i nie ma innej poprawki w toku. Kolejna wersja musi być dokładnie o jeden większa od bieżącej wersji produkcyjnej.

### Utwórz poprawkę

1. Otwórz kartę badania i przejdź do `Zmiany protokołu i nadzór`.
2. W sekcji `Nowa poprawka` wpisz tytuł i nową wersję.
3. Wprowadź podsumowanie oraz docelowy zapis protokołu jako obiekt JSON.
4. Opisz wpływ na zgodę, zbieranie danych, bezpieczeństwo, działania operacyjne i integracje.
5. Wybierz poziom ryzyka.
6. Jeżeli potrzebna jest ponowna zgoda, wskaż zatwierdzony dokument oznaczony jako wymagający re-consent i termin w dniach.
7. Wybierz `Utwórz poprawkę i porównanie zmian`.

**Rezultat:** powstaje poprawka ze statusem `Wersja robocza`, automatycznym porównaniem względem aktywnej wersji i zapisaną analizą wpływu. Pusty diff, błędny numer protokołu albo nieciągła wersja są odrzucane.

## Zatwierdź nową wersję ICF

Gdy poprawka wymaga ponownej zgody:

1. Zarejestruj nową wersję dokumentu zgody i jej SHA-256.
2. Poproś niezależną osobę o zatwierdzenie dokumentu.
3. Powiąż dokument z poprawką.
4. Określ termin ponownej zgody.
5. Przypisz zadania uczestnikom.

W bieżącym interfejsie zadania ponownej zgody są tworzone automatycznie przy publikacji poprawki produkcyjnej dla uczestników włączonych, aktywnych lub zrandomizowanych. System próbuje przypisać zadanie aktywnemu, przeszkolonemu koordynatorowi właściwego ośrodka.

## Zarządzaj zadaniami ponownej zgody

Lista pokazuje uczestnika, poprawkę, dokument, termin, status i właściciela. Koordynator prowadzi rozmowę, a następnie zapisuje decyzję uczestnika w karcie. Status zadania steruje dalszym procesem zgodnie z zatwierdzoną poprawką.

Otwarte, przeterminowane albo odrzucone zadanie może zatrzymać dalsze zbieranie danych tego uczestnika. Nie zmieniaj zadania ręcznie; zarejestruj właściwe zdarzenie zgody na karcie uczestnika.

## Przeprowadź poprawkę przez etapy

1. Na stronie szczegółów sprawdź automatyczne `Porównanie zmian` i pełną `Analizę wpływu`.
2. W `Wersje konfiguracji badania` utwórz pakiet, wskazując tę poprawkę, i poproś drugą osobę o jego zatwierdzenie.
3. Na stronie poprawki udokumentuj testy i użyj `Przejdź dalej`, aby ustawić etap `Testy`.
4. Osoba inna niż autor sprawdza wynik i w ten sam sposób ustawia `Testy akceptacyjne`.
5. Osoba inna niż autor wpisuje uzasadnienie oraz własne hasło i ustawia `Opublikowana`. Hasło jest potrzebne tylko na tym etapie.

Dozwolona jest wyłącznie kolejność `Wersja robocza` → `Testy` → `Testy akceptacyjne` → `Opublikowana`. Autor nie może zatwierdzić dwóch ostatnich etapów. Jeśli produkcyjna wersja lub bazowy zestaw konfiguracji zmieniły się w międzyczasie, system wymaga nowej analizy wpływu.

**Rezultat publikacji:** numer i dane protokołu zostają zaktualizowane, aktywowany jest docelowy zestaw konfiguracji, a wymagane zadania re-consent trafiają na listę pracy.

## Zgłoś odchylenie

Podaj zakres badania, ośrodka albo uczestnika, kategorię, tytuł, opis, priorytet, czas wykrycia, termin i osobę odpowiedzialną. Kategorie obejmują między innymi kwalifikację, zgodę, okno wizyty, leczenie, zbieranie danych i bezpieczeństwo.

1. W `Zmiany protokołu i nadzór` przejdź do `Zgłoś odchylenie`.
2. Wybierz uczestnika lub ośrodek; pozostaw oba puste tylko dla zakresu całego badania.
3. Wskaż kategorię i priorytet.
4. Wpisz opis faktów oraz czas wykrycia.
5. Dla priorytetu krytycznego zawsze ustaw termin.
6. Wybierz aktywnego członka badania jako właściciela, jeśli jest znany.
7. Wybierz `Zarejestruj odchylenie`.

**Rezultat:** powstaje numer `DEV-…`, status `Otwarte`, wiek zdarzenia i pełna historia zmian. Ośrodek wskazany razem z uczestnikiem musi odpowiadać jego rzeczywistemu ośrodkowi.

## Obsłuż odchylenie

Proces może obejmować:

1. wstępną ocenę,
2. pracę nad działaniem,
3. oczekiwanie na weryfikację,
4. rozwiązanie,
5. zamknięcie.

Każda zmiana statusu powinna zawierać działanie lub rezultat. Odchylenia krytyczne eskaluj zgodnie z protokołem i SOP.

Dozwolone przejścia są kontrolowane. Rozwiązanie i zamknięcie wymagają weryfikowalnej notatki rezultatu. Zamknięty rekord jest niezmienny; późniejszą korektę dokumentuje się nowym, powiązanym odchyleniem zamiast edycji historii.

## Kontrolowane blokady danych

Soft freeze można zastosować dla całego badania, uczestnika albo formularza. Podaj zakres i powód. Zwolnienie blokady wymaga kolejnego uzasadnienia i odpowiedniego uprawnienia.

### Zastosuj soft freeze

1. W `Zmiany protokołu i nadzór` wybierz zakres: badanie, uczestnik albo formularz eCRF.
2. Wskaż obiekt odpowiadający zakresowi.
3. Podaj powód o długości co najmniej 10 znaków.
4. Wybierz `Aktywuj blokadę danych`.
5. Po ustaniu przesłanki wpisz nowy powód i wybierz `Zwolnij blokadę`.

Blokada nie usuwa danych i nie zastępuje formalnego database lock. Odrzuca modyfikacje w wybranym zakresie, pozostawiając kontrolowany odczyt i przegląd.

## Przegląd uprawnień

Po istotnej zmianie protokołu rozważ nową kampanię recertyfikacji dostępu. Sprawdź role, ośrodki, szkolenia i dodatkowe uprawnienia regulowane.

## Blokady ochronne

| Sytuacja | Co zrobić |
| --- | --- |
| Inna poprawka jest w toku | Zakończ ją albo formalnie rozstrzygnij przed utworzeniem kolejnej |
| Brak rzeczywistej zmiany w snapshot | Popraw docelowy zapis; nie twórz pustej poprawki |
| Brak zatwierdzonego dokumentu re-consent | Zarejestruj i niezależnie zatwierdź właściwy dokument |
| Autor próbuje zatwierdzić UAT lub produkcję | Przekaż etap innej uprawnionej osobie |
| Zmieniła się wersja bazowa | Utwórz nową analizę wpływu względem aktualnej produkcji |
| Odchylenie krytyczne bez terminu | Ustaw termin działania przed zapisem |
| Zamknięte odchylenie wymaga korekty | Utwórz nowy powiązany rekord; nie edytuj zamkniętego |

Powiązane strony: [Uczestnicy i zgody](Uczestnicy-i-zgody), [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).
