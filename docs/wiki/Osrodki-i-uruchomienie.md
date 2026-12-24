# Ośrodki i uruchomienie

## Dodaj ośrodek

**Warunki wstępne:** badanie istnieje, użytkownik ma prawo zarządzać badaniem, a kod ośrodka, kraj i strefa czasowa zostały uzgodnione w dokumentacji badania.

W karcie badania wybierz sekcję `Ośrodki` i podaj:

- kod ośrodka, na przykład `PL01`,
- kod kraju ISO,
- pełną nazwę,
- strefę czasową.

Strefa czasowa wpływa na interpretację dat i terminów. Użyj nazwy zgodnej z bazą IANA, na przykład `Europe/Warsaw`.

Po wybraniu `Dodaj ośrodek` rekord otrzymuje status przygotowania. Kod ośrodka musi być unikalny w badaniu. Nie zmieniaj kodu po rozpoczęciu screeningu; jest częścią pseudonimów, zadań, eksportów i ścieżki audytowej.

## Statusy ośrodka

| Status | Znaczenie |
| --- | --- |
| Przygotowanie | Konfiguracja zespołu i checklisty; screening jest zablokowany |
| Aktywny | Dozwolony screening i praca w zakresie ośrodka |
| Wstrzymany | Nowe działania operacyjne są ograniczone zgodnie z procesem |
| Zamknięty | Ośrodek nie prowadzi dalszego zbierania danych |

## Przygotuj zespół ośrodka

Przed aktywacją:

1. Zaproś użytkowników do organizacji.
2. Dodaj członkostwa w badaniu.
3. Przypisz role i zakres ośrodka.
4. Wskaż badacza głównego.
5. Zarejestruj dowody aktualnych szkoleń.
6. Sprawdź rejestr delegacji.

Na karcie badania w sekcji `Użytkownicy, role i szkolenia` przypisz badaczowi rolę `Badacz` z zakresem tego ośrodka albo całego badania. Członkostwo musi być aktywne i posiadać aktualnie potwierdzone szkolenie. Wybór użytkownika jako PI bez takiej delegacji zostanie odrzucony.

## Uruchom badanie

W sekcji `Gotowość badania` potwierdź pięć obszarów:

- protokół został zatwierdzony,
- zgody etyczne i regulacyjne są gotowe,
- metadane i CRF zostały zatwierdzone,
- dostęp i szkolenia są gotowe,
- prywatność i bezpieczeństwo zostały potwierdzone.

Wybierz etap `Rekrutacja` albo `Aktywne badanie`, a następnie `Uruchom badanie`. Lista potwierdzeń i osoba wykonująca operację pozostają w historii działań.

**Rezultat:** badanie ma status `Rekrutacja` albo `Aktywne`, lecz screening nadal wymaga osobnej aktywacji danego ośrodka.

## Aktywuj ośrodek

Aktywacja ośrodka obejmuje:

1. Wybór przeszkolonego badacza głównego.
2. Potwierdzenie zgód lokalnych.
3. Potwierdzenie umowy i budżetu.
4. Potwierdzenie rejestru upoważnień.
5. Potwierdzenie szkoleń personelu.
6. Potwierdzenie gotowości zaplecza.
7. Wybór `Aktywuj ośrodek`.

Aktywacja jest dostępna po uruchomieniu badania. Uczestnika przypisz do ośrodka aktywnego w bieżącym zakresie użytkownika.

**Rezultat:** ośrodek ma status `Aktywny`, zapisane są PI, pełna checklista, osoba i czas aktywacji.

### Gdy aktywacja jest odrzucona

Sprawdź kolejno:

1. czy badanie zostało uruchomione do `Rekrutacja` albo `Aktywne`;
2. czy ośrodek nadal ma status przygotowania i nie był wcześniej aktywowany;
3. czy wybrany PI ma aktywne konto w tej samej organizacji;
4. czy ma rolę `Badacz` dla tego ośrodka lub całego badania;
5. czy szkolenie PI jest potwierdzone i nie wygasło;
6. czy zaznaczono wszystkie pięć pozycji checklisty.

System nie pozwala aktywować ośrodka częściowo. Nie zaznaczaj pozycji, dla której nie istnieje wymagany dowód.

## Kontrola przed pierwszym screeningiem

- Wykonaj scenariusz testowy na danych syntetycznych.
- Sprawdź aktualną wersję ICF i CRF.
- Zweryfikuj okna wizyt oraz jednostki.
- Potwierdź ścieżkę query, SAE i wsparcia.
- Sprawdź możliwość logowania z urządzeń ośrodka.
- Udokumentuj zatwierdzenie gotowości zgodnie z SOP.

## Pierwszy screening

1. Otwórz kartę badania i potwierdź status badania oraz ośrodka.
2. W sekcji uczestników wybierz właściwy ośrodek.
3. Użyj zatwierdzonego sposobu tworzenia pseudonimu albo pozostaw identyfikator pusty, aby system wygenerował go zgodnie z kodem ośrodka.
4. Nie wpisuj identyfikatorów bezpośrednich w polu referencji lokalnego rejestru.
5. Wybierz `Zarejestruj uczestnika` i sprawdź przekierowanie do karty uczestnika.

Jeżeli screening jest zablokowany mimo aktywnego ośrodka, sprawdź status badania, własny zakres, szkolenie, soft freeze, database lock i ograniczenia przetwarzania.

Następny krok: [Formularze eCRF i wersje](Formularze-eCRF-i-wersje). Praca uczestnika: [Uczestnicy i zgody](Uczestnicy-i-zgody).
