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

Status jest kontrolą, nie etykietą informacyjną. Na przykład wstrzymanie blokuje nowe zbieranie danych, a zamknięcie pozostawia badanie w trybie tylko do odczytu. Od zablokowania bazy nie można też dodawać ośrodków ani zmieniać formularzy, dokumentów zgody i protokołu. Zmiany statusu zapisują użytkownika, czas, powód i stan przed oraz po operacji.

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

## Zamknij badanie

Cały proces prowadzi ekran `Zamknięcie badania`. Otworzysz go z karty badania przyciskiem `Przejdź do zamknięcia badania`. Widzą go administrator sponsora, menedżer danych i administrator organizacji. Na górze ekranu są kolejne kroki, a obok pierwszego niewykonanego widać oznaczenie `Teraz`.

Potrzebne są dwie osoby: administrator sponsora lub menedżer danych, obie z zakresem całego badania, aktualnym szkoleniem i aktualnym przeglądem dostępu. Ekran ostrzega, gdy ich brakuje.

### 1. Rozwiąż sprawy, które wstrzymują zamknięcie

Lista `Co wstrzymuje zamknięcie` pokazuje każdą przeszkodę, liczbę pozycji i sposób postępowania. Znika, gdy wszystko jest rozwiązane. Najczęściej chodzi o to, że:

- trwa rekrutacja; zmień etap na `Aktywne badanie`,
- uczestnik nie ma statusu `Ukończony`, `Wycofany` albo `Niezakwalifikowany`,
- wypełniony formularz nie jest zablokowany albo nie ma obu podpisów,
- pusty formularz nie ma podanego powodu,
- zapytanie do danych, wniosek o odblokowanie albo ponowna zgoda czeka na decyzję,
- krytyczne odchylenie od protokołu jest otwarte.

Formularz, który nigdy nie będzie wypełniony, nie wymaga podpisu ani blokady, jeżeli ma podany powód. Zasady opisuje strona [Wizyty i wprowadzanie danych](Wizyty-i-wprowadzanie-danych).

Program nie sprawdzi punktów spoza systemu. Przed kolejnym krokiem potwierdź wymagane SDV i SDR, uzgodnienie danych Safety i źródeł zewnętrznych oraz pozostałe punkty własnej listy z SOP.

### 2. Przygotuj i zatwierdź podsumowanie

1. Pierwsza osoba wpisuje uzasadnienie i hasło, a potem wybiera `Przygotuj podsumowanie`. Program zapisuje stan formularzy, podpisów i zgód wraz z sumami kontrolnymi.
2. Druga osoba sprawdza badanie i sekcję `Wyjaśnione braki w danych`, wpisuje oświadczenie i hasło, a potem wybiera `Zatwierdź podsumowanie`.

Autor nie zatwierdza własnego podsumowania. Jeżeli po jego przygotowaniu zmienią się dane, konfiguracja albo uprawnienia osób, które je podpisały, podsumowanie dostaje oznaczenie `Nieaktualne`. Trzeba wtedy przygotować i zatwierdzić nowe. Poprzednie zostają w historii.

### 3. Zablokuj bazę

Wpisz uzasadnienie i hasło, a następnie wybierz `Zablokuj bazę`. Badanie musi mieć status `Aktywny` albo `Wstrzymany`.

**Rezultat:** badanie ma status `Baza zablokowana`, rośnie numer blokady, a operacje modyfikujące są odrzucane.

Jeżeli korekta jest konieczna, uprawniona osoba składa wniosek o odblokowanie, a inna osoba go zatwierdza albo odrzuca, z własnym hasłem i uzasadnieniem. Po zatwierdzeniu badanie jest wstrzymane. Wznów je, odblokuj właściwy formularz, wprowadź korektę i ponów kontrole. Ponowna blokada wymaga nowego podsumowania.

### 4. Zamknij badanie

Przed zamknięciem potwierdź przekazanie wymaganych kopii i ustawienie retencji. Wpisz powód i hasło, a następnie wybierz `Zamknij badanie`. Zamknięcia nie można cofnąć.

**Rezultat:** zamknięte badanie jest dostępne do kontrolowanego odczytu, audytu i procesów archiwalnych. Zamknięcie nie usuwa danych ani historii. Teraz wybierz `Przejdź do archiwizacji`. Następny ekran prowadzi przez eksport, zapis w archiwum i zatwierdzenie, a opisuje je strona [Retencja, legal hold i archiwizacja](Retencja-legal-hold-i-archiwizacja).

## Najczęstsze blokady ochronne

| Komunikat lub sytuacja | Co sprawdzić |
| --- | --- |
| Brak opublikowanego eCRF | Utwórz draft, wykonaj przegląd i opublikuj niezależnie |
| Brak zatwierdzonego ICF | Zarejestruj SHA-256 dokumentu i poproś drugą osobę o zatwierdzenie |
| Brak aktywnego harmonogramu | Dodaj pozycję harmonogramu z opublikowanym formularzem |
| Brak przeszkolonego właściciela | Członkostwo całego badania, właściwa rola i aktualne szkolenie |
| Badanie wstrzymane lub zablokowane | Użyj kontrolowanego wznowienia lub workflow odblokowania |
| Nie widać przycisku `Zablokuj bazę` | Na ekranie `Zamknięcie badania` sprawdź listę przeszkód oraz to, czy podsumowanie jest aktualne i zatwierdzone przez drugą osobę |
| Niezgodny zestaw konfiguracji | Wycofaj zmianę albo opublikuj nowy, integralny zestaw zgodnie z procesem |

Zmiany wersji protokołu opisuje strona [Zmiany protokołu i odchylenia](Zmiany-protokolu-i-odchylenia). Pełna kolejność pracy: [Podręcznik użytkownika](Podrecznik-uzytkownika).
