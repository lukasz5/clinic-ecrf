# Wizyty i wprowadzanie danych

## Utwórz wizytę

Po włączeniu uczestnika system tworzy wizyty i formularze z aktywnego harmonogramu. Tych wizyt nie dodajesz ręcznie.

Wizytę nieplanowaną dodaj na karcie uczestnika w sekcji `Wizyta poza harmonogramem`. Podaj kod, kolejność, nazwę, planowaną datę i powód, a potem wybierz `Dodaj wizytę`. Używaj jej dla zdarzenia dozwolonego protokołem albo udokumentowanego procesu.

Status wizyty prowadź zgodnie z faktycznym przebiegiem: `Zaplanowana`, `Rozpoczęta`, `Zakończona`, `Pominięta` albo `Niewykonana`. Przy odstępstwie od okna wizyty zarejestruj odchylenie zgodnie z SOP.

### Zmień status wizyty

1. Otwórz kartę uczestnika i właściwą wizytę.
2. W `Status wizyty` wybierz dostępne przejście: rozpoczęta, zakończona, pominięta albo niewykonana.
3. Dla wizyty wykonanej podaj rzeczywistą datę.
4. Dla pominiętej lub niewykonanej podaj powód.
5. Wybierz `Zmień status`.

`Pominięta` oznacza, że uczestnik nie przyszedł. `Niewykonana` oznacza, że wizytę odwołano albo nie była potrzebna. W obu przypadkach puste formularze tej wizyty dostają podany powód, nie wymagają podpisu i nie wstrzymują zamknięcia badania.

Wizyty z zapisanymi danymi nie można oznaczyć jako pominiętej ani niewykonanej, bo się odbyła. Oznacz wtedy osobno formularze, które pozostaną puste, i zakończ wizytę.

System nie pozwala cofnąć statusu dowolnie. Jeżeli zmiana wynika z błędu, zastosuj proces korekty i odchylenia opisany w SOP, zamiast tworzyć drugi rekord bez wyjaśnienia.

## Dodaj formularz do wizyty

Na liście `Przypisz CRF` wybierz opublikowaną wersję formularza i użyj `Dodaj`. Instancja formularza zostaje powiązana z uczestnikiem, wizytą, wersją CRF i bieżącą rewizją danych.

Jeżeli formularz został utworzony automatycznie, nie dodawaj duplikatu. Lista zawiera opublikowane wersje dostępne w badaniu, lecz wybór wersji powinien wynikać z aktywnego zestawu konfiguracji i harmonogramu.

## Wprowadź dane

1. Otwórz formularz w karcie wizyty.
2. Przepisz dane ze wskazanego źródła.
3. Używaj jednostek widocznych przy polach.
4. Dla wartości brakującej wybierz właściwą przyczynę.
5. Popraw komunikaty reguł walidacji.
6. Wybierz `Zapisz dane`.
7. Sprawdź komunikat potwierdzający i numer rewizji.

**Warunki wstępne:** badanie i uczestnik pozwalają na zbieranie danych, nie ma aktywnego soft freeze dla danego zakresu, użytkownik ma prawo zapisu i aktualne szkolenie, a formularz nie jest podpisany ani zablokowany.

**Rezultat:** zapis tworzy nową rewizję albo aktualizuje pierwszy stan formularza, uruchamia reguły serwerowe i aktualizuje listę błędów walidacyjnych. Nie opuszczaj strony przed komunikatem potwierdzającym.

## Tabele z powtarzalnymi wierszami

Formularz w wersji `clinic-crf.v3` może zawierać tabele, na przykład leki towarzyszące, zdarzenia albo serię pomiarów. Tabela jest pod polami formularza, a obok jej nazwy widać liczbę wierszy i dozwolone granice.

### Dodaj wiersz

1. Jeżeli zmieniasz też zwykłe pola formularza, najpierw wybierz `Zapisz dane`. Zapis wiersza odświeża stronę, a program ostrzeże o niezapisanych zmianach.
2. Rozwiń `Dodaj wiersz` i wypełnij pola.
3. Podaj `Powód dopisania wiersza`. Program pyta o niego, gdy formularz ma już zapisane dane.
4. Wybierz `Dodaj wiersz`. Strona wróci do tej samej tabeli.

Wiersz dostaje stały numer. Po usunięciu innego wiersza numery się nie przesuwają, więc zapytania i wydruki zawsze wskazują ten sam wpis.

### Popraw lub usuń wiersz

Rozwiń `Popraw lub usuń wiersz` pod właściwym wpisem. Obie czynności wymagają powodu. Usuniętego wiersza nie można przywrócić: jego treść, powód, osoba i czas pozostają na liście `Usunięte wiersze` i w historii działań. Jeżeli wiersz usunięto omyłkowo, dodaj nowy.

### Kontrola tabeli

- Błędy pokazują się przy wierszu i na liście `Do poprawy przed zakończeniem formularza`. Zapisany wiersz z błędem nie znika, ale formularza nie da się zakończyć.
- Za mała albo za duża liczba wierszy także wstrzymuje zakończenie formularza.
- Sumy i inne obliczenia z wierszy program aktualizuje przy każdym zapisie. Takich pól nie wpisujesz ręcznie. Gdy pole wchodzące do sumy ma kod braku danych, wynik pozostaje pusty, bo suma bez jednego składnika wyglądałaby na pełną. Tak samo działają minimum, maksimum i średnia. Pusty z tego powodu wynik nie wstrzymuje zakończenia formularza.
- Zmiana wiersza zwiększa rewizję całego formularza, więc wcześniejsze SDV i SDR wymagają ponowienia.

## Popraw zapisaną wartość

Zmiana istniejącej wartości wymaga powodu. Wpisz krótki, rzeczowy opis, na przykład `Korekta na podstawie wyniku źródłowego z 2026-07-10`. Historia zachowuje wcześniejszą i nową wartość, użytkownika, czas, źródło operacji i powód.

Jeżeli podczas pracy inna osoba zapisze nowszą rewizję, mechanizm optimistic locking odrzuci Twój starszy formularz. Odśwież stronę, porównaj aktualne dane ze źródłem i ponownie wykonaj wyłącznie nadal potrzebną korektę. Nie kopiuj automatycznie całego starego formularza.

## Reguły walidacji

System może sprawdzać zakresy, typy, wymagane pola, jednostki, zależności między polami i spójność dat. Komunikat opisuje warunek, który wymaga oceny. Wartość klinicznie poprawną, która wykracza poza typowy zakres, obsłuż zgodnie z konfiguracją formularza i planem zarządzania danymi.

Reguły mogą odrzucić nieprawidłową strukturę, zapisać błąd wymagający korekty lub wyjaśnienia, wyliczyć pole pochodne, wymagać danych zależnie od innego pola albo oceniać agregat grupy. Nie poprawiaj prawdziwej wartości źródłowej tylko po to, aby mieściła się w typowym zakresie.

## Ukończ formularz

Po uzupełnieniu danych wybierz `Zakończ po sprawdzeniu poprawności`. Wcześniej sprawdź:

- kompletność pól wymaganych,
- komunikaty walidacji,
- jednostki i daty,
- zgodność z dokumentacją źródłową,
- aktywne query przypisane do pól.

Ukończenie przygotowuje formularz do przeglądu, podpisu i blokady.

Program odmówi ukończenia, jeżeli formularz nie przechodzi wymaganych walidacji. Ukończenie nie jest podpisem i nie blokuje danych; są to osobne działania z osobnymi rolami.

## Oznacz formularz, który nie będzie wypełniony

1. Przy pustym formularzu rozwiń `Ten formularz nie będzie wypełniony`.
2. Wybierz `Nie dotyczy tego uczestnika` albo `Danych nie zebrano`.
3. Wpisz powód i wybierz `Zapisz powód`.

Decyzji nie można cofnąć. Powód trafia do historii zmian i do sekcji `Wyjaśnione braki w danych` na ekranie `Zamknięcie badania`, gdzie sprawdza go osoba zatwierdzająca podsumowanie. Formularza z zapisanymi danymi nie można tak oznaczyć.

## Stan po zmianie danych

Korekta po przeglądzie może unieważnić wcześniejsze SDV, SDR lub podpisy zgodnie z regułami procesu. Ekran `Kontrola i eksport danych` pokaże zadanie wymagające ponownego działania.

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
