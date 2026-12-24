# Wizyty i wprowadzanie danych

## Utwórz wizytę

W karcie uczestnika wybierz `Nowa wizyta` i podaj kod, nazwę, kolejność oraz planowaną datę. Gdy wizyta wynika z harmonogramu protokołu, użyj zgodnego kodu i okna czasowego.

Po włączeniu uczestnika system może automatycznie utworzyć oczekiwane wizyty i formularze z aktywnego harmonogramu. Przed dodaniem ręcznej wizyty sprawdź, czy pozycja już nie istnieje. Ręcznej wizyty używaj dla zdarzenia dozwolonego protokołem albo udokumentowanego procesu poza harmonogramem.

Status wizyty prowadź zgodnie z faktycznym przebiegiem, na przykład planowana, rozpoczęta, zakończona albo pominięta. Przy odstępstwie od okna wizyty zarejestruj odchylenie zgodnie z SOP.

### Zmień status wizyty

1. Otwórz kartę uczestnika i właściwą wizytę.
2. W `Status wizyty` wybierz dostępne przejście: rozpoczęta, zakończona, pominięta albo niewykonana.
3. Dla wizyty wykonanej podaj rzeczywistą datę.
4. Dla pominiętej lub niewykonanej podaj powód.
5. Wybierz `Zmień status`.

System nie pozwala cofnąć statusu dowolnie. Jeżeli zmiana wynika z błędu, zastosuj proces korekty i odchylenia opisany w SOP, zamiast tworzyć drugi rekord bez wyjaśnienia.

## Dodaj formularz do wizyty

Wybierz opublikowaną wersję formularza przypisaną do harmonogramu. Instancja formularza zostaje powiązana z uczestnikiem, wizytą, wersją CRF i bieżącą rewizją danych.

Jeżeli formularz został utworzony automatycznie, nie dodawaj duplikatu. Lista `Przypisz CRF` zawiera opublikowane wersje dostępne w badaniu, lecz wybór wersji powinien wynikać z aktywnego zestawu konfiguracji i harmonogramu.

## Wprowadź dane

1. Otwórz formularz w karcie wizyty.
2. Przepisz dane ze wskazanego źródła.
3. Używaj jednostek widocznych przy polach.
4. Dla wartości brakującej wybierz właściwą przyczynę.
5. Popraw komunikaty reguł walidacji.
6. Zapisz formularz.
7. Sprawdź komunikat potwierdzający i numer rewizji.

**Warunki wstępne:** badanie i uczestnik pozwalają na zbieranie danych, nie ma aktywnego soft freeze dla danego zakresu, użytkownik ma prawo zapisu i aktualne szkolenie, a formularz nie jest podpisany ani zablokowany.

**Rezultat:** zapis tworzy nową rewizję albo aktualizuje pierwszy stan formularza, uruchamia reguły serwerowe i aktualizuje listę błędów walidacyjnych. Nie opuszczaj strony przed komunikatem potwierdzającym.

## Grupy powtarzalne

Jeżeli formularz `clinic-crf.v3` zawiera grupę powtarzalną, na przykład leki, zdarzenia albo pomiary:

1. Dodaj wiersz przyciskiem dostępnym przy grupie.
2. Uzupełnij wszystkie wymagane pola wiersza.
3. Zapisz i sprawdź numer rewizji oraz identyfikator wiersza.
4. Korektę istniejącego wiersza wykonaj z powodem zmiany.
5. Usunięcie jest logiczne: wiersz pozostaje w historii jako wycofany, a nie znika z audit trail.

Limity minimalnej i maksymalnej liczby wierszy są częścią opublikowanej definicji. System odrzuca wiersz poza schematem, duplikat identyfikatora, przekroczenie limitu lub zmianę danych niezgodną z oczekiwaną rewizją.

## Popraw zapisaną wartość

Zmiana istniejącej wartości wymaga powodu. Wpisz krótki, rzeczowy opis, na przykład `Korekta na podstawie wyniku źródłowego z 2026-07-10`. Historia zachowuje wcześniejszą i nową wartość, użytkownika, czas, źródło operacji i powód.

Jeżeli podczas pracy inna osoba zapisze nowszą rewizję, mechanizm optimistic locking odrzuci Twój starszy formularz. Odśwież stronę, porównaj aktualne dane ze źródłem i ponownie wykonaj wyłącznie nadal potrzebną korektę. Nie kopiuj automatycznie całego starego formularza.

## Reguły walidacji

System może sprawdzać zakresy, typy, wymagane pola, jednostki, zależności między polami i spójność dat. Komunikat opisuje warunek, który wymaga oceny. Wartość klinicznie poprawną, która wykracza poza typowy zakres, obsłuż zgodnie z konfiguracją formularza i planem zarządzania danymi.

Reguły mogą odrzucić nieprawidłową strukturę, zapisać błąd wymagający korekty lub wyjaśnienia, wyliczyć pole pochodne, wymagać danych zależnie od innego pola albo oceniać agregat grupy. Nie poprawiaj prawdziwej wartości źródłowej tylko po to, aby mieściła się w typowym zakresie.

## Ukończ formularz

Po uzupełnieniu danych wybierz `Ukończ`. Przed zakończeniem sprawdź:

- kompletność pól wymaganych,
- komunikaty walidacji,
- jednostki i daty,
- zgodność z dokumentacją źródłową,
- aktywne query przypisane do pól.

Ukończenie przygotowuje formularz do przeglądu, podpisu i blokady.

Wybranie `Zakończ po sprawdzeniu poprawności` jest możliwe dopiero po przejściu wymaganych walidacji. Ukończenie nie jest podpisem i nie blokuje danych; są to osobne działania z osobnymi rolami.

## Stan po zmianie danych

Korekta po przeglądzie może unieważnić wcześniejsze SDV, SDR lub podpisy zgodnie z regułami procesu. Panel `Kontrola danych` pokaże zadanie wymagające ponownego działania.

## Blokady ochronne

| Sytuacja | Oczekiwane działanie |
| --- | --- |
| Badanie wstrzymane lub baza zablokowana | Nie zapisuj poza procesem; skontaktuj się z właścicielem lock/unlock |
| Otwarte zadanie re-consent | Najpierw przeprowadź i zarejestruj wymaganą decyzję |
| Soft freeze | Poczekaj na kontrolowane zwolnienie albo wniosek właściciela danych |
| Ograniczenie przetwarzania | Dozwolone są tylko jawnie dopuszczone cele; zwykły zapis pozostaje zablokowany |
| Formularz podpisany lub zablokowany | Użyj kontrolowanego odblokowania, jeśli korekta jest konieczna |
| Nieaktualna rewizja | Odśwież, porównaj i zapisz korektę na aktualnym stanie |
| Błąd schematu lub reguły | Przekaż kod formularza, wersję, pole i komunikat Data Managerowi |

Następny krok: [Zapytania do danych](Zapytania-do-danych). Podpis i blokada: [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).
