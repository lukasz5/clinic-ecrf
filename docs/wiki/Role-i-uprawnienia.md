# Role i uprawnienia

Clinic eCRF łączy rolę w organizacji, rolę w badaniu, zakres ośrodka, szkolenie i dodatkowe uprawnienia. Dostęp jest obliczany dla każdej operacji.

## Role w organizacji

| Rola | Główny zakres |
| --- | --- |
| Administrator platformy | Administracja całej instancji i organizacjami |
| Administrator organizacji | Konta organizacji, badania i członkostwa |
| Członek organizacji | Funkcje wynikające z członkostw w badaniach |

Administrator organizacji zarządza kontami w `Użytkownicy`. Każda zmiana statusu lub roli wymaga podania powodu.

Rola organizacyjna i rola w badaniu są niezależne. Administrator organizacji nie otrzymuje automatycznie prawa do przeglądania danych wszystkich badań. Do pracy klinicznej potrzebne jest aktywne członkostwo w konkretnym badaniu.

## Role w badaniu

| Rola | Typowe zadania |
| --- | --- |
| Administrator sponsora | Konfiguracja i nadzór badania, blokada danych, eksporty |
| Data Manager | Projekt CRF, wprowadzanie i kontrola danych, query, blokady, eksporty |
| Monitor | Odczyt danych, query, SDV, SDR i audyt |
| Badacz | Kwalifikacja, enrolment, dane kliniczne, podpis, zgody i bezpieczeństwo |
| Koordynator badania | Uczestnicy, wizyty, dane, odpowiedzi na query, zgody i bezpieczeństwo |
| Medical Coder | Kodowanie medyczne w zatwierdzonym zakresie |
| Safety Officer | Zdarzenia bezpieczeństwa, PV i audyt |
| Audytor | Odczyt danych i historii działań |
| Tylko odczyt | Przegląd danych bez operacji zmieniających |

Na ekranie role Data Manager, Monitor, Medical Coder i Safety Officer nazywają się: `Menedżer danych`, `Monitor badania`, `Koder medyczny` i `Specjalista ds. bezpieczeństwa`. Konkretny plan delegacji organizacji może dodatkowo zawęzić zadania każdej roli.

## Zakres ośrodka

Członkostwo może obejmować całe badanie albo wskazany ośrodek. Użytkownik z zakresem ośrodka widzi uczestników, wizyty i zadania tego ośrodka. Rolę przypisuj zgodnie z aktualnym rejestrem delegacji.

## Szkolenia

Aktywacja ośrodka i wybrane procesy wymagają aktualnego szkolenia. Dowód szkolenia powinien wskazywać kurs, wersję materiału, datę ukończenia i osobę. Po wygaśnięciu szkolenia administrator aktualizuje zakres zgodnie z SOP.

## Funkcje regulowane

PV, E2B, RTSM, procesy MDR i IVDR wymagają dodatkowego uprawnienia. Wniosek zawiera użytkownika, zakres, ośrodek, referencję dowodu szkolenia i opcjonalny termin ważności. Niezależna osoba weryfikuje i zatwierdza wniosek.

## Zasada dwóch par oczu

Niezależne zatwierdzenie obejmuje między innymi:

- dokument zgody,
- mapowanie integracyjne,
- politykę retencji,
- odblokowanie formularza lub bazy,
- wybrane podpisy i pakiety regulowane,
- dodatkowe uprawnienie regulowane.

Wnioskodawca przygotowuje operację, a druga uprawniona osoba sprawdza dowody i podejmuje decyzję.

## Okresowy przegląd dostępu

Na ekranie `Zmiany protokołu i nadzór` administrator uruchamia okresowy przegląd uprawnień. Każde członkostwo otrzymuje decyzję `pozostaw`, `zmień` albo `odbierz`. Decyzję o własnym dostępie podejmuje inna osoba. Wynik i uzasadnienie trafiają do historii działań.

## Macierz typowych operacji

| Operacja | Sponsor Admin | Data Manager | Monitor | Badacz | Koordynator | Safety Officer | Audytor / odczyt |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Konfiguracja badania | Tak | Tak | Nie | Nie | Nie | Nie | Nie |
| Projektowanie i publikacja CRF | Tak | Tak | Nie | Nie | Nie | Nie | Nie |
| Screening i zarządzanie uczestnikiem | Nie | Tak | Nie | Tak | Tak | Nie | Nie |
| Wprowadzanie danych | Nie | Tak | Nie | Tak | Tak | Nie | Nie |
| Odpowiedź na query | Nie | Tak | Nie | Tak | Tak | Nie | Nie |
| Tworzenie i ocena query | Tak | Tak | Tak | Nie | Nie | Nie | Nie |
| SDV/SDR | Nie | Nie | Tak | Nie | Nie | Nie | Nie |
| Podpis badacza | Nie | Nie | Nie | Tak | Nie | Nie | Nie |
| Blokowanie danych i eksport | Tak | Tak | Nie | Nie | Nie | Nie | Nie |
| Obsługa zdarzeń bezpieczeństwa | Nie | Nie | Nie | Tak | Tak | Tak | Odczyt zależny od roli |
| Audit trail | Tak | Tak | Tak | Nie | Nie | Tak | Audytor: tak |

Tabela pokazuje bazowe możliwości aplikacji. Bieżący status rekordu, zakres ośrodka, szkolenie, okresowy przegląd dostępu, ograniczenie przetwarzania i dodatkowe granty mogą je zawęzić.

## Przypisz rolę w interfejsie

**Warunki wstępne:** konto użytkownika jest aktywne, badanie istnieje, a administrator ma możliwość zarządzania badaniem.

1. Otwórz kartę badania.
2. W sekcji `Użytkownicy, role i szkolenia` wybierz użytkownika.
3. Wskaż rolę.
4. Wybierz `Całe badanie` albo konkretny ośrodek.
5. Zaznacz `Szkolenie potwierdzone` wyłącznie na podstawie dowodu i, jeżeli dotyczy, wpisz `Szkolenie delegacji ważne do`. Własnego szkolenia nie potwierdzisz, robi to inna uprawniona osoba.
6. Wybierz `Przypisz rolę`.

**Rezultat:** członkostwo pojawia się w tabeli i obowiązuje wyłącznie w zapisanym zakresie.

Zmiana istniejącego członkostwa jest wykonywana w tej samej tabeli przez `Zapisz`. Dezaktywacja członkostwa odbiera dostęp bez usuwania jego historii. System nie pozwala pozostawić badania bez aktywnego administratora sponsora z zakresem całego badania.

Brak potwierdzenia szkolenia lub upływ jego terminu działa fail-closed dla operacji klinicznych. Nie przedłużaj szkolenia wyłącznie po to, aby usunąć komunikat; najpierw potwierdź rzeczywisty dowód ukończenia właściwej wersji materiału.

## Wykonaj recertyfikację

1. W `Zmiany protokołu i nadzór` utwórz kampanię, podając okres, termin decyzji i datę kolejnego przeglądu.
2. Dla każdego zapisanego członkostwa wybierz `Pozostaw dostęp`, `Zmień dostęp` albo `Odbierz dostęp`.
3. Przy zmianie wskaż zatwierdzoną rolę, a przy każdej decyzji wpisz uzasadnienie.
4. Pozycję własnego członkostwa pozostaw do decyzji innej osoby.
5. Sprawdź, czy kampania nie zawiera nierozstrzygniętych pozycji.

Po terminie nierozstrzygnięta pozycja może zablokować operacje kliniczne danej roli. To kontrola zamierzona: najpierw zakończ przegląd albo odbierz dostęp zgodnie z decyzją właściciela procesu.

## Diagnozowanie odmowy dostępu

Sprawdź kolejno:

1. status konta w `Użytkownicy`;
2. aktywność członkostwa w badaniu;
3. właściwą rolę i operację w macierzy;
4. zakres całego badania lub właściwego ośrodka;
5. potwierdzenie i ważność szkolenia;
6. status kampanii recertyfikacji;
7. wymagany profil i dodatkowy grant;
8. status badania, uczestnika lub formularza.

Kod HTTP `403` oznacza odmowę autoryzacji, a komunikat walidacyjny zwykle wskazuje niespełniony warunek procesu. Dodatkowy grant funkcji regulowanej nie zastępuje bazowej roli, zakresu i szkolenia. Nie zmieniaj roli na szerszą bez zatwierdzonej potrzeby biznesowej.

Powiązane strony: [Użytkownicy, MFA i dostęp](Uzytkownicy-MFA-i-dostep), [Bezpieczeństwo i prywatność](Bezpieczenstwo-i-prywatnosc), [Podręcznik użytkownika](Podrecznik-uzytkownika).
