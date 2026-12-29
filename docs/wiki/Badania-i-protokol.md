# Badania i protokół

## Utwórz badanie

**Rola:** administrator organizacji, administrator sponsora albo osoba z przyznanym prawem zarządzania badaniem zgodnie z lokalnym procesem.

**Przed rozpoczęciem:** uzgodnij kod, numer i wersję protokołu, sponsora, profil badania, zakres krajów oraz osobę odpowiedzialną za konfigurację. Kod badania powinien być trwały, ponieważ jest używany w widokach, eksporcie i historii działań.

Administrator organizacji otwiera `Badania` i uzupełnia formularz `Nowe badanie`:

1. Podaj unikalny kod badania.
2. Wpisz numer protokołu i pełny tytuł.
3. Dodaj nazwę skróconą, fazę i obszar terapeutyczny.
4. Wskaż sponsora.
5. Dodaj numer CTIS, gdy dotyczy badania.
6. Uzupełnij planowane daty rozpoczęcia i zakończenia.
7. Wybierz `Utwórz badanie`.

Nowe badanie rozpoczyna pracę jako wersja robocza. Zespół może przygotować ośrodki, zgody, CRF, harmonogram i członkostwa.

**Rezultat:** na liście `Badania` pojawia się rekord ze statusem `Wersja robocza`, a twórca otrzymuje bazowe członkostwo administratora sponsora dla całego badania.

## Statusy badania

| Status | Znaczenie operacyjne |
| --- | --- |
| Wersja robocza | Konfiguracja protokołu i metadanych |
| Przygotowanie | Przygotowanie gotowości badania i ośrodków |
| Rekrutacja | Screening i włączanie uczestników |
| Aktywny | Realizacja wizyt i zbieranie danych |
| Wstrzymany | Kontrolowana przerwa operacyjna |
| Baza zablokowana | Uzgodnione dane zabezpieczone przed zmianą |
| Zamknięty | Zakończona praca operacyjna |
| Zarchiwizowany | Dane objęte procesem archiwizacji |

Każda zmiana statusu powinna odpowiadać decyzji opisanej w planie prowadzenia badania.

Status jest kontrolą, nie etykietą informacyjną. Na przykład wstrzymanie blokuje nowe zbieranie danych, a zamknięcie pozostawia badanie w trybie tylko do odczytu. Zmiany statusu zapisują użytkownika, czas, powód i stan przed oraz po operacji.

## Przygotuj konfigurację protokołu

Przed uruchomieniem badania zespół przygotowuje:

- zatwierdzony główny dokument świadomej zgody,
- opublikowane formularze eCRF,
- harmonogram wizyt z oknami czasowymi,
- ośrodki i ich strefy czasowe,
- członkostwa oraz szkolenia,
- zasady prywatności i bezpieczeństwa,
- plan zarządzania danymi i kontroli jakości.

### Minimalna kontrola systemowa

System niezależnie sprawdza, czy istnieją:

- co najmniej jedna opublikowana wersja eCRF;
- zatwierdzony główny dokument zgody `main_icf`;
- aktywna pozycja harmonogramu powiązana z opublikowanym eCRF;
- przeszkolony administrator sponsora albo Data Manager z zakresem całego badania;
- aktywny i integralny zestaw konfiguracji badania wymagany w danym środowisku.

Zaznaczenie checklisty nie omija tych kontroli.

## Utwórz i zatwierdź pakiet konfiguracji

Pakiet utrwala protokół, ośrodki, formularze, wizyty, zgody i aktywny profil. W ustawieniach domyślnych program wymaga zatwierdzonego pakietu przed uruchomieniem badania.

1. Na karcie badania otwórz `Wersje konfiguracji badania`.
2. W sekcji `Co obejmie nowy pakiet` sprawdź liczbę zatwierdzonych elementów i listę wersji roboczych.
3. Wybierz `Utwórz pakiet konfiguracji`.
4. Druga uprawniona osoba otwiera `Przejrzyj utrwaloną konfigurację`, porównuje ją z protokołem, wpisuje hasło i wybiera `Zatwierdź niezależnie`.

**Rezultat:** pakiet ma status zatwierdzony i sumę kontrolną. Autor nie zatwierdzi własnego pakietu. Ekran nie ma przycisku odrzucenia, dlatego uwagi zbierz przed utworzeniem pakietu.

## Uruchom badanie krok po kroku

1. Otwórz kartę badania i sekcję `Gotowość badania`.
2. Wybierz etap po uruchomieniu: `Rekrutacja` albo `Aktywne badanie`.
3. Potwierdź osobno: protokół, zgody etyczne i regulacyjne, metadane i CRF, dostęp i szkolenia oraz prywatność i bezpieczeństwo.
4. Wybierz `Uruchom badanie`.
5. Sprawdź status i czas uruchomienia na karcie.

**Rezultat:** pierwsze uruchomienie zapisuje checklistę i pozwala aktywować ośrodki. Z `Rekrutacja` można później wykonać kontrolowane przejście do `Aktywne badanie`.

**System odmówi**, jeżeli badanie ma niedozwolony status, brakuje elementu minimalnego albo integralność aktywnej konfiguracji nie została potwierdzona. Usuń wskazany brak; nie zmieniaj danych bez analizy wpływu.

## Wstrzymaj i wznów badanie

Uprawniona osoba podaje uzasadnienie oraz ponownie wpisuje hasło. Wstrzymanie tworzy kontrolowany etap, w którym zespół wykonuje działania wskazane w SOP. Wznowienie wymaga kolejnego uzasadnienia i potwierdzenia.

Po zatwierdzonym odblokowaniu bazy badanie pozostaje wstrzymane. Wznowienie jest odrębną operacją i wymaga własnego powodu oraz ponownego uwierzytelnienia.

## Zablokuj bazę

> W wersji 0.5.2 blokady bazy nie da się dokończyć z samych ekranów. Program wymaga aktualnego podsumowania zamknięcia (closeout), które przygotowuje jedna osoba, a zatwierdza druga, i nie ma dla niego formularza. Bez zatwierdzonego podsumowania przycisk `Zablokuj bazę` kończy się odmową. Sposób jego przygotowania ustal z administratorem środowiska przed startem badania.

Blokadę wykonaj po zakończeniu uzgodnień, zamknięciu wymaganych query, przeglądach i podpisach. Badanie musi mieć status `Aktywny` albo `Wstrzymany`, każdy uczestnik status `Ukończony`, `Wycofany` albo `Niezakwalifikowany`, a każdy formularz status `Zablokowany`. Operacja wymaga hasła i uzasadnienia. Odblokowanie rozpoczyna się wnioskiem, a decyzję podejmuje druga uprawniona osoba.

### Checklista operacyjna przed blokadą

1. Otwórz `Kontrola i eksport danych` i rozstrzygnij wymagane zadania.
2. Zamknij query objęte planem lock.
3. Potwierdź wymagane SDV/SDR i podpisy dla aktualnych rewizji.
4. Uzgodnij dane Safety i źródła zewnętrzne.
5. Rozstrzygnij otwarte odchylenia, re-consent i wnioski o odblokowanie.
6. Utwórz kontrolowany eksport i sprawdź manifest.
7. Potwierdź, że podsumowanie zamknięcia jest aktualne i zatwierdzone przez drugą osobę.
8. W karcie badania wpisz uzasadnienie i hasło, a następnie wybierz `Zablokuj bazę`.

**Rezultat:** badanie ma status `Baza zablokowana`, rośnie numer generacji blokady, a operacje modyfikujące są odrzucane.

Jeżeli korekta jest konieczna, uprawniona osoba składa wniosek, a inna osoba wybiera `Zatwierdź` albo `Odrzuć` z własnym hasłem i uzasadnieniem. Po zatwierdzeniu należy wykonać korektę oraz ponowić kontrole unieważnione przez zmianę.

## Zamknij badanie

Badanie można zamknąć dopiero po blokadzie bazy, więc ten etap także zależy od zatwierdzonego podsumowania zamknięcia. Przed zamknięciem potwierdź wykonanie eksportu, przekazanie wymaganych kopii, ustawienie retencji i zabezpieczenie archiwum.

**Rezultat:** zamknięte badanie jest dostępne do kontrolowanego odczytu, audytu i procesów archiwalnych. Zamknięcie nie usuwa danych ani historii.

## Najczęstsze blokady ochronne

| Komunikat lub sytuacja | Co sprawdzić |
| --- | --- |
| Brak opublikowanego eCRF | Utwórz draft, wykonaj przegląd i opublikuj niezależnie |
| Brak zatwierdzonego ICF | Zarejestruj SHA-256 dokumentu i poproś drugą osobę o zatwierdzenie |
| Brak aktywnego harmonogramu | Dodaj pozycję harmonogramu z opublikowanym formularzem |
| Brak przeszkolonego właściciela | Członkostwo całego badania, właściwa rola i aktualne szkolenie |
| Badanie wstrzymane lub zablokowane | Użyj kontrolowanego wznowienia lub workflow odblokowania |
| Brak podsumowania zamknięcia przy `Zablokuj bazę` | W wersji 0.5.2 nie ma ekranu do jego przygotowania; skontaktuj się z administratorem środowiska |
| Niezgodny zestaw konfiguracji | Wycofaj zmianę albo opublikuj nowy, integralny zestaw zgodnie z procesem |

Zmiany wersji protokołu opisuje strona [Zmiany protokołu i odchylenia](Zmiany-protokolu-i-odchylenia). Pełna kolejność pracy: [Podręcznik użytkownika](Podrecznik-uzytkownika).
