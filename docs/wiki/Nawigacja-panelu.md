# Nawigacja panelu

## Główne menu

Nagłówek aplikacji zawiera trzy podstawowe obszary:

| Pozycja | Zawartość |
| --- | --- |
| `Pulpit` | Wskaźniki badań, uczestników, query i zdarzeń wymagających uwagi |
| `Badania` | Lista badań, konfiguracja protokołu, ośrodki, uczestnicy i narzędzia zarządzania danymi |
| `Użytkownicy` | Konta organizacji i role administracyjne, dostępne administratorom |

Na mniejszym ekranie pozycje znajdują się pod przyciskiem `Menu`.

## Pulpit

Pulpit pokazuje podsumowanie zgodne z zakresem użytkownika. Najczęściej obejmuje:

- liczbę dostępnych badań,
- liczbę uczestników,
- otwarte zapytania do danych,
- otwarte zdarzenia bezpieczeństwa,
- badania i zadania wymagające przejścia do szczegółów.

Wskaźnik prowadzi do danych dostępnych dla bieżącej roli i zakresu ośrodków.

## Lista badań

W `Badaniach` każdy wiersz pokazuje kod, tytuł, numer i wersję protokołu, sponsora, status oraz skalę badania. Wybierz kod badania, aby otworzyć kartę.

Administrator organizacji może w tym miejscu utworzyć nowe badanie. Uruchomienie zbierania danych jest osobnym etapem opisanym na stronie [Ośrodki i uruchomienie](Osrodki-i-uruchomienie).

## Karta badania

Karta badania i dedykowane ekrany badania łącznie obejmują informacje i działania dotyczące:

- gotowości badania,
- zgód i harmonogramu wizyt,
- ośrodków,
- członków zespołu i szkoleń,
- formularzy eCRF,
- uczestników,
- kontroli danych,
- integracji,
- retencji i archiwizacji,
- procesów regulowanych.

Podczas konfiguracji karta pokazuje sekcję `Przygotowanie badania`. Wymienia ona kolejne kroki, oznacza gotowe i prowadzi do tego, który trzeba wykonać teraz.

Widoczne przyciski wynikają z uprawnień. System zachowuje zakres ośrodka także po przejściu do karty uczestnika i kontroli danych.

## Ekrany specjalistyczne

Odnośniki do ekranów specjalistycznych znajdują się u góry karty badania. Zestaw zależy od uprawnień:

| Odnośnik | Do czego służy |
| --- | --- |
| `Wersje konfiguracji badania` | Utworzenie i niezależne zatwierdzenie pakietu konfiguracji |
| `Konfiguracja funkcji regulowanych` | Wybór profilu badania i dodatkowe uprawnienia |
| `Zamknięcie badania` | Lista przeszkód, podsumowanie, blokada bazy i zamknięcie badania. Odnośnik pojawia się po uruchomieniu badania |
| `Zmiany protokołu i nadzór` | Poprawki, ponowne zgody, odchylenia, blokady danych, przegląd uprawnień |
| `Kontrola i eksport danych` | Lista zadań, wskaźniki i eksporty |
| `Mapowania i uzgadnianie danych` | Mapowania FHIR i HL7 oraz decyzje o odebranych danych |
| `Przechowywanie i archiwizacja` | Retencja, blokady usunięcia i kopie archiwalne |

Każde otwarcie ekranu podlega kontroli członkostwa, roli, zakresu ośrodka i szkolenia, a przy części funkcji także dodatkowego uprawnienia. Jeżeli nie widzisz odnośnika, sprawdź swoją rolę w badaniu.

## Karta uczestnika

Karta uczestnika porządkuje proces od screeningu do zakończenia udziału. Znajdziesz w niej kwalifikację, zgody, wizyty, formularze, query, przeglądy danych, podpisy, kopie poświadczone i zdarzenia bezpieczeństwa. Kartę otworzysz z listy uczestników na karcie badania.

## Komunikaty

- Zielony komunikat potwierdza wykonanie operacji.
- Bursztynowy status wskazuje etap oczekujący na decyzję lub wymagający uwagi.
- Czerwony komunikat opisuje błąd walidacji albo blokadę procesu.
- Podsumowanie błędów na górze strony zawiera wszystkie pola wymagające poprawy.

Po operacji krytycznej sprawdź status obiektu i wpis w historii działań.
