# Zdarzenia bezpieczeństwa

## Zarejestruj zdarzenie

Na karcie uczestnika w sekcji `Zdarzenia bezpieczeństwa` podaj:

- numer zdarzenia,
- typ: AE, SAE, AESI, ciąża albo problem z wyrobem,
- nazwę i opis,
- nasilenie,
- informację o powadze,
- kryteria powagi,
- datę i godzinę początku.

Wybierz `Zarejestruj zdarzenie`. Formularz nie ma osobnych pól na związek przyczynowy, wynik ani datę powzięcia wiadomości, więc prowadź je w systemie Safety sponsora. Opis jest przechowywany w szyfrowanej postaci. Stosuj kod uczestnika i zakres informacji wymagany procedurą.

## Sprawdź kryteria powagi

Dla zdarzenia poważnego wybierz odpowiednie kryteria, na przykład zgon, zagrożenie życia, hospitalizację, niepełnosprawność, wadę wrodzoną albo inne zdarzenie istotne medycznie. Ocena medyczna, związek przyczynowy i oczekiwalność powinny wynikać z zatwierdzonego procesu sponsora.

## Sprawy Safety, PV i E2B(R3) w wersji 0.6.2

Program przechowuje sprawy, ich klasyfikację, terminy i uzupełnienia, ale ekrany pokazują je tylko do odczytu. Nie ma formularzy do założenia sprawy, przygotowania komunikatu E2B(R3) ani zapisania uzgodnienia PV. Opisane niżej procesy obsługuje strona serwera i wymagają one wdrożenia. Bez niego prowadź sprawy w zatwierdzonym systemie zewnętrznym.

## Terminy

Strona serwera wylicza operacyjne terminy według wersjonowanej polityki. Sponsor zatwierdza politykę względem protokołu, Safety Management Plan i wymagań właściwych organów. Osoba odpowiedzialna monitoruje czas pierwszego zgłoszenia oraz uzupełnień.

## E2B(R3)

Strona serwera może przygotować lokalny draft, niezależne zatwierdzenie, kolejkę transportową oraz receipt ACK lub NACK. Oficjalny transport prowadzi skonfigurowany i zwalidowany adapter. Każdy etap powinien mieć właściciela, dowód walidacji i plan obsługi błędów.

## Uzgadnianie danych PV

Uzgodnienie porównuje sprawy w eCRF ze źródłem zewnętrznym dla określonego okresu. Zapisz liczbę spraw, rozbieżności, wynik, dowód i sumę SHA-256. Niezależna osoba zatwierdza wynik zgodnie z planem PV.

## Działanie pilne

Pilne zdarzenie zgłoś kanałem określonym w protokole i procedurach Safety. Rejestr w Clinic eCRF wspiera udokumentowanie procesu, a osoby odpowiedzialne realizują wymagane zgłoszenia i decyzje medyczne.
