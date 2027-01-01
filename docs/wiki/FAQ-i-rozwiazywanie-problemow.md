# FAQ i rozwiązywanie problemów

## Nie mogę się zalogować

Sprawdź adres środowiska, pisownię e-maila i hasło. Użyj `Nie pamiętam hasła`, jeżeli potrzebujesz nowego hasła. Po czasowym ograniczeniu prób odczekaj czas wskazany w komunikacie. Administrator może sprawdzić status konta bez poznawania Twojego hasła.

## Kod MFA wygasł

Kod jest ważny przez 10 minut. Zaloguj się ponownie, aby otrzymać nowy, i użyj najnowszej wiadomości. Sprawdź czas urządzenia oraz folder wiadomości niechcianych. Kodu i linku nie przekazuj innej osobie.

## Link zaproszenia wygasł

Zaproszenie jest ważne przez 72 godziny. Administrator wysyła nowe z ekranu `Użytkownicy`.

## Nie widzę badania

Administrator sprawdza aktywność konta, członkostwo, rolę, zakres ośrodka i szkolenie. Lista badań pokazuje zakres przypisany użytkownikowi.

## Nie widzę przycisku opisanego w instrukcji

Przycisk zależy od roli, stanu rekordu i etapu procesu. Sprawdź [Role i uprawnienia](Role-i-uprawnienia). Dla funkcji regulowanej potrzebny jest także aktywny profil i dodatkowy grant. Część funkcji nie ma jeszcze ekranu, wymienia je [Funkcje bez ekranu](Podrecznik-uzytkownika#funkcje-bez-ekranu).

## Nie mogę uruchomić badania

Sprawdź zatwierdzony pakiet w `Wersje konfiguracji badania`, zatwierdzony główny ICF, opublikowane CRF, aktywny harmonogram, checklistę gotowości, członkostwa, szkolenia oraz status badania. Komunikat walidacji wskazuje brakujący element.

## Nie mogę aktywować ośrodka

Badanie powinno być uruchomione. Wskaż aktywnego i przeszkolonego badacza głównego oraz potwierdź wszystkie pozycje checklisty ośrodka.

## Nie mogę włączyć uczestnika

Potwierdź aktywny ośrodek, aktualną zgodę główną, kompletną ocenę kwalifikacji i rolę z uprawnieniem do enrolmentu.

## Formularz odrzuca zapis

Przeczytaj podsumowanie błędów na górze strony. Sprawdź typ wartości, format daty, jednostkę, pola wymagane, zakres i reguły między polami. Dla wartości brakującej wybierz dopuszczoną przyczynę.

## Dane zmieniły się podczas mojej pracy

Optimistic locking chroni nowszą rewizję. Odśwież formularz, porównaj aktualne dane, ponownie wprowadź potrzebną korektę i podaj jej powód.

## SDV lub podpis wymaga ponowienia

Zmiana danych po przeglądzie może unieważnić dowód związany z wcześniejszą rewizją. Otwórz aktualną rewizję, wykonaj wymagany przegląd i złóż nowy podpis zgodnie z zadaniem.

## Query pozostaje otwarte

Sprawdź, czy ośrodek zapisał odpowiedź albo korektę. Monitor lub Data Manager ocenia odpowiedź, wybiera `Rozstrzygnij`, a następnie `Zamknij zapytanie`. Potem ośrodek ponownie kończy formularz, bo query przywróciło mu status `W toku`.

## Nie mogę zablokować formularza

Sprawdź status ukończenia, otwarte query, wymagane podpisy, SDV i SDR oraz aktywny soft freeze. Panel kontroli danych pokaże zadanie blokujące.

## Nie mogę zablokować bazy

Otwórz ekran `Zamknięcie badania` z karty badania. Lista `Co wstrzymuje zamknięcie` pokazuje każdą przeszkodę i podpowiada, co zrobić. Gdy lista jest pusta, jedna osoba przygotowuje podsumowanie, a druga je zatwierdza. Dopiero wtedy pojawia się przycisk `Zablokuj bazę`.

Podsumowanie z oznaczeniem `Nieaktualne` nie wystarczy. Po jego przygotowaniu coś się zmieniło, więc trzeba przygotować i zatwierdzić nowe.

## Uczestnik nie przyszedł na wizytę albo wycofał zgodę, a formularze są puste

Puste formularze nie wstrzymują zamknięcia, jeżeli mają podany powód. Oznacz wizytę jako `Pominięta` albo `Niewykonana` i wpisz powód. Pojedynczy formularz oznaczysz przyciskiem `Ten formularz nie będzie wypełniony`. Postępowanie po wycofaniu zgody opisuje strona [Uczestnicy i zgody](Uczestnicy-i-zgody).

## Potrzebuję poprawić zablokowany formularz

Uprawniona osoba składa wniosek o odblokowanie z uzasadnieniem. Druga osoba podejmuje decyzję po ponownym uwierzytelnieniu. Po korekcie wykonaj ponownie kontrole wymagane dla nowej rewizji.

## Eksport jest w trakcie przygotowania

Eksport może być wykonywany przez kolejkę. Odśwież panel kontroli danych po kilku minutach. Dłuższy brak postępu zgłoś administratorowi z identyfikatorem eksportu i czasem utworzenia.

## Integracja zwróciła błąd podpisu

Zespół integracyjny sprawdza klucz, timestamp, nonce, dokładny payload i podpis HMAC. Sekretu nie dołączaj do zgłoszenia. Po wielu błędach zweryfikuj rotację credentialu i synchronizację czasu.

## Zauważyłem zdarzenie bezpieczeństwa

Zabezpiecz urządzenie i konto, zachowaj czas oraz komunikat, a następnie użyj kanału incydentowego organizacji. W pilnej koordynacji skontaktuj się telefonicznie pod +48 512 303 100. Dane kliniczne przekazuj zatwierdzonym kanałem.

## Dodatkowe problemy procesowe

### Nie mogę zapisać zgody

Sprawdź, czy dokument jest zatwierdzony, obowiązywał w chwili decyzji oraz odpowiada krajowi, językowi, ośrodkowi i aktywnej konfiguracji. Data decyzji nie może być w przyszłości, a moment obowiązywania nie może być wcześniejszy niż decyzja. Nie wybieraj innej wersji tylko po to, aby usunąć komunikat.

### Re-consent blokuje wprowadzanie danych

Otwórz `Zmiany protokołu i nadzór` i sprawdź dokument, termin oraz status zadania uczestnika. Przeprowadź proces zgodnie z SOP, a następnie na karcie uczestnika zapisz rzeczywistą decyzję dla wskazanej wersji. Otwarte, przeterminowane albo odrzucone zadanie może celowo blokować dalsze zbieranie danych.

### Nie mogę zmienić statusu wizyty

Dozwolone przejścia zależą od bieżącego statusu. Dla pominięcia lub niewykonania wpisz powód, a dla wykonanej wizyty podaj faktyczną datę. Jeżeli wizyta wypada poza oknem protokołu, nie koryguj daty; zarejestruj odchylenie.

### Nie mogę dodać wiersza do tabeli

Przycisk `Dodaj wiersz` znika, gdy tabela ma największą dozwoloną liczbę wierszy, formularz jest podpisany albo zablokowany, uczestnik wycofał zgodę lub Twoja rola nie pozwala na zapis danych. Komunikat o zmianie w innej sesji oznacza, że ktoś zapisał formularz po otwarciu strony. Sprawdź aktualne dane i zapisz ponownie. Cały opis: [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych).

### Nie mogę utworzyć query

Pole wybierasz z listy pól bieżącej wersji formularza. Dla pola może istnieć tylko jeden aktywny wątek. Podpisany albo zablokowany formularz wymaga kontrolowanego odblokowania. Osoba odpowiadająca nie może zaakceptować własnej odpowiedzi.

### Nie widzę przycisku eksportu badania

Eksport całego badania wymaga odpowiedniej roli i członkostwa bez ograniczenia do jednego ośrodka. Poświadczoną kopię uczestnika tworzy się na jego karcie. Eksport realizujący prawa osoby ma odrębny workflow prywatności.

### Link do eksportu wygasł albo suma się nie zgadza

Gotowy pakiet jest dostępny czasowo. Po wygaśnięciu utwórz nowy kontrolowany eksport, jeżeli cel nadal obowiązuje. Niezgodność SHA-256 traktuj jako problem integralności: nie używaj pakietu, zachowaj dane diagnostyczne i zgłoś incydent.

### Operację blokuje przegląd dostępu

Administrator otwiera `Zmiany protokołu i nadzór` i kończy nierozstrzygniętą pozycję kampanii. Użytkownik nie zatwierdza własnego dostępu. Decyzja musi wynikać z aktualnej delegacji, szkolenia i potrzeby biznesowej.

### Badanie jest wstrzymane po odblokowaniu bazy

To prawidłowe zachowanie. Zatwierdzenie database unlock nie uruchamia zbierania danych. Uprawniona osoba musi osobno wykonać `Wznów`, podając własne hasło i uzasadnienie.

### Co oznacza kod błędu

| Kod | Znaczenie użytkowe |
| --- | --- |
| `403` | Brak wymaganej roli, zakresu lub prawa do obiektu |
| `409` | Stan obiektu nie pozwala na operację, np. eksport nie jest gotowy |
| `410` | Czasowa możliwość pobrania wygasła |
| `422` | Dane lub przejście procesu nie spełniają walidacji |

Zapisz pełny komunikat. Nie zgaduj kolejnego statusu i nie rozszerzaj roli bez zatwierdzenia.

Jeżeli system odmawia zapisu z powodu niedostępności mechanizmu integralności, klucza, repozytorium WORM albo krytycznej kolejki, jest to działanie fail-closed. Nie przenoś danych do prywatnego arkusza lub wiadomości e-mail. Skorzystaj z procedury ciągłości działania organizacji.

## Jak zgłosić problem

Wyślij wiadomość na `info@strefabadan.pl`. Podaj organizację, środowisko, kod badania, ośrodek, rolę, czas, wpływ i zanonimizowany materiał diagnostyczny. Priorytety opisuje [SLA i wsparcie](SLA-i-wsparcie).

Dołącz nazwę ekranu i operacji, pełny komunikat, pseudonim lub techniczny UUID obiektu, czas ze strefą oraz kroki prowadzące do błędu. Nigdy nie dołączaj hasła, kodu MFA, linku resetującego, sekretu API, klucza podpisu, pełnej dokumentacji źródłowej ani niezredagowanego zrzutu z danymi uczestnika.

Pełny przewodnik: [Podręcznik użytkownika](Podrecznik-uzytkownika).
