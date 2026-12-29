# Podręcznik użytkownika

Ten podręcznik opisuje codzienną pracę w Clinic eCRF: od otrzymania dostępu i przygotowania badania, przez screening, zgody i wprowadzanie danych, po kontrolę jakości, blokadę i eksport. Opisuje funkcje dostępne w aplikacji. Nie zastępuje protokołu, planu zarządzania danymi, planu monitorowania ani procedur organizacji.

## Jak korzystać z podręcznika

Każdy proces ma cztery elementy:

- **warunki wstępne**: co musi być gotowe, zanim zaczniesz;
- **wykonanie**: kolejność czynności w interfejsie;
- **rezultat**: stan, który powinien być widoczny po poprawnym zapisie;
- **blokady ochronne**: sytuacje, w których system celowo odmawia operacji.

Nazwy ekranów i przycisków zapisano tak, jak są widoczne w aplikacji. Podręcznik używa też skrótów z codziennej pracy: query to `Zapytania do danych`, a Data Manager to rola `Menedżer danych`. Jeżeli element nie jest widoczny, najpierw sprawdź rolę, zakres ośrodka, ważność szkolenia i bieżący status rekordu. Nie próbuj omijać komunikatu przez użycie innego konta albo przesyłanie danych poza zatwierdzonym kanałem.

## Ścieżki według roli

### Administrator sponsora lub menedżer danych

1. [Pierwsze kroki](Pierwsze-kroki) i [Role i uprawnienia](Role-i-uprawnienia).
2. [Badania i protokół](Badania-i-protokol).
3. [Ośrodki i uruchomienie](Osrodki-i-uruchomienie).
4. [Formularze eCRF i wersje](Formularze-eCRF-i-wersje).
5. [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty).
6. [Zmiany protokołu i odchylenia](Zmiany-protokolu-i-odchylenia).
7. [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).

### Badacz i koordynator badania

1. [Pierwsze kroki](Pierwsze-kroki).
2. [Uczestnicy i zgody](Uczestnicy-i-zgody).
3. [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych).
4. [Zapytania do danych](Zapytania-do-danych).
5. [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).

### Monitor

1. [Role i uprawnienia](Role-i-uprawnienia).
2. [Zapytania do danych](Zapytania-do-danych).
3. [SDV, SDR, podpisy i blokady](SDV-SDR-podpisy-i-blokady).
4. [Audit trail i historia zmian](Audit-trail-i-historia-zmian).

### Audytor i użytkownik tylko do odczytu

Rozpocznij od [Role i uprawnienia](Role-i-uprawnienia), a następnie przejdź do [Audit trail i historia zmian](Audit-trail-i-historia-zmian) oraz [Zarządzanie danymi i eksporty](Zarzadzanie-danymi-i-eksporty). Dostęp do eksportu zależy od odrębnego uprawnienia i nie wynika automatycznie z prawa do odczytu.

## Pełny przebieg badania

| Etap | Główne działanie | Oczekiwany rezultat |
| --- | --- | --- |
| Dostęp | Konto, MFA, członkostwo, szkolenie | Użytkownik widzi właściwe badanie i ośrodek |
| Konfiguracja | Protokół, ICF, CRF, harmonogram, role | Badanie ma kompletny zestaw kontrolowany |
| Uruchomienie | Checklista badania i aktywacja ośrodka | Dozwolony screening w aktywnym ośrodku |
| Screening | Rekord pseudonimowy i ocena kwalifikacji | Udokumentowana decyzja kwalifikacyjna |
| Zgoda i enrolment | Zatwierdzony dokument, decyzja uczestnika | Uczestnik może zostać włączony |
| Zbieranie danych | Wizyty, CRF, korekty z powodem | Rewizje danych i historia zmian |
| Kontrola jakości | Reguły, query, SDV/SDR, podpisy | Dane gotowe do blokady |
| Zmiana kontrolowana | Poprawka, re-consent, odchylenie | Udokumentowana analiza wpływu i działania |
| Zamknięcie | Wstrzymanie zmian, blokada formularzy, eksport, blokada bazy | Kontrolowany, sprawdzalny stan końcowy. Blokada bazy wymaga podsumowania, które nie ma ekranu w wersji 0.5.1 |

## Funkcje bez ekranu

W wersji 0.5.1 program ma te funkcje po stronie serwera, ale nie ma dla nich formularzy ani przycisków. Zanim uwzględnisz je w planie badania, uzgodnij z administratorem środowiska, kto i w jaki sposób je obsłuży.

| Funkcja | Co działa na ekranach | Czego brakuje |
| --- | --- | --- |
| Grupy powtarzalne `clinic-crf.v3` | Zapis i publikacja definicji | Dodawanie i korekta wierszy w formularzu uczestnika |
| Podsumowanie zamknięcia badania | Przycisk `Zablokuj bazę` i jego kontrole | Przygotowanie i zatwierdzenie podsumowania. Bez niego program odmawia blokady bazy, a dalsze etapy, czyli zamknięcie i archiwizacja badania, od niej zależą |
| Query | Pytanie, odpowiedź, rozstrzygnięcie, zamknięcie, ponowne otwarcie | Priorytet, termin, osoba odpowiedzialna i eskalacja |
| PV, E2B(R3), produkt badany, wyroby i IVD | Wybór profilu, dodatkowe uprawnienia, listy tylko do odczytu | Zakładanie i prowadzenie spraw, wydania, odślepienie, rejestracja wyrobów i próbek |
| Dowody eConsent i ePRO | Decyzje o zgodzie zapisywane przez ośrodek | Przegląd dowodów przesłanych z zewnętrznej aplikacji |
| Połączenia z laboratorium lub szpitalem | Mapowania, lista wiadomości, zastosowanie albo odrzucenie | Założenie połączenia, które administrator tworzy poleceniem na serwerze |
| Historia działań | Pobranie pliku JSON i sprawdzenie integralności | Przeglądanie i filtrowanie wpisów |

## Zasady obowiązujące każdego użytkownika

- Używaj wyłącznie własnego konta; podpis i audit trail są przypisane do konkretnej osoby.
- W eCRF stosuj pseudonim uczestnika. Nie wpisuj imienia, nazwiska, PESEL, adresu ani danych kontaktowych w polach, query lub zgłoszeniach, jeżeli nie są częścią zatwierdzonego modelu danych.
- Dane przepisuj z właściwego źródła. Korekta istniejącej wartości wymaga rzeczowego powodu.
- Nie potwierdzaj checklisty, której faktycznie nie zweryfikowałeś.
- Komunikat odmowy jest elementem kontroli jakości. Zachowaj jego treść, czas i identyfikator obiektu; nie przesyłaj haseł, kodów MFA ani sekretów integracyjnych.
- Pilne zdarzenia bezpieczeństwa i incydenty danych zgłaszaj kanałem określonym w SOP; wpis w eCRF nie zastępuje wymaganych powiadomień.

## Co oznacza działanie fail-closed

Clinic eCRF odmawia zapisu, gdy nie można potwierdzić wymaganej roli, szkolenia, zgody, aktywnego ośrodka, właściwej wersji formularza albo integralności danych. Może także zablokować działanie po wstrzymaniu badania, soft freeze, database lock, ograniczeniu przetwarzania lub wygaśnięciu okresowego przeglądu dostępu.

W takiej sytuacji:

1. Nie powtarzaj operacji wielokrotnie.
2. Przeczytaj komunikat i sprawdź stan badania, ośrodka, uczestnika i formularza.
3. Jeżeli masz uprawnienie, usuń wskazany brak w kontrolowanym procesie.
4. W przeciwnym razie przekaż administratorowi kod badania, pseudonim uczestnika, nazwę ekranu, czas i pełną treść komunikatu.
5. Nie dołączaj bezpośrednich identyfikatorów ani danych źródłowych do zwykłego zgłoszenia wsparcia.

Pomoc operacyjna: [FAQ i rozwiązywanie problemów](FAQ-i-rozwiazywanie-problemow). Pojęcia systemowe: [Słownik](Slownik).
