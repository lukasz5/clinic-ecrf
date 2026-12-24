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

Opis jest przechowywany w szyfrowanej postaci. Stosuj kod uczestnika i zakres informacji wymagany procedurą.

## Sprawdź kryteria powagi

Dla zdarzenia poważnego wybierz odpowiednie kryteria, na przykład zgon, zagrożenie życia, hospitalizację, niepełnosprawność, wadę wrodzoną albo inne zdarzenie istotne medycznie. Ocena medyczna, związek przyczynowy i oczekiwalność powinny wynikać z zatwierdzonego procesu sponsora.

## Utwórz sprawę Safety lub PV

Gdy profil regulowany jest aktywny, uprawniona osoba tworzy sprawę na podstawie zdarzenia. System prowadzi klasyfikację, terminy, status, uzupełnienia i uzgodnienie z zewnętrznym systemem PV.

## Pracuj z terminem

Panel może wyliczać operacyjne terminy według wersjonowanej polityki. Sponsor zatwierdza politykę względem protokołu, Safety Management Plan i wymagań właściwych organów. Osoba odpowiedzialna monitoruje czas pierwszego zgłoszenia oraz uzupełnień.

## E2B(R3)

Moduł może przygotować lokalny draft, niezależne zatwierdzenie, kolejkę transportową oraz receipt ACK lub NACK. Oficjalny transport prowadzi skonfigurowany i zwalidowany adapter. Każdy etap powinien mieć właściciela, dowód walidacji i plan obsługi błędów.

## Uzgadnianie danych PV

Uzgodnienie porównuje sprawy w eCRF ze źródłem zewnętrznym dla określonego okresu. Zapisz liczbę spraw, rozbieżności, wynik, dowód i sumę SHA-256. Niezależna osoba zatwierdza wynik zgodnie z planem PV.

## Działanie pilne

Pilne zdarzenie zgłoś kanałem określonym w protokole i procedurach Safety. Rejestr w Clinic eCRF wspiera udokumentowanie procesu, a osoby odpowiedzialne realizują wymagane zgłoszenia i decyzje medyczne.
