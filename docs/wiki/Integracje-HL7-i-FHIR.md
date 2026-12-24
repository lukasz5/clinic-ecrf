# Integracje HL7 i FHIR

## Zasada działania

Clinic eCRF przyjmuje dane integracyjne do kontrolowanego stagingu. Zespół przegląda payload, mapowanie, wynik walidacji i rozbieżności, a następnie podejmuje udokumentowaną decyzję o zastosowaniu danych w CRF.

Obsługiwane ścieżki obejmują FHIR R4 JSON, HL7 v2 ER7 `ORU^R01` oraz gateway dowodów uczestnika, gdy został skonfigurowany.

## Przygotuj integrację

1. Określ system źródłowy, właściciela i zakres ośrodka.
2. Zdefiniuj typ integracji i dopuszczone wiadomości.
3. Utwórz mapowanie pól, jednostek, słowników i stref czasowych.
4. Przygotuj zestaw testów pozytywnych, negatywnych i granicznych.
5. Zatwierdź mapowanie w zasadzie dwóch par oczu.
6. Skonfiguruj monitoring, retry, kwarantannę i uzgodnienia.
7. Wykonaj UAT przed uruchomieniem produkcyjnym.

## Uwierzytelnienie

Integracja korzysta z klucza, znacznika czasu, nonce i podpisu HMAC. Sekret jest przekazywany kontrolowanym kanałem i przechowywany w systemie zarządzania sekretami. Rotację wykonuj zgodnie z planem bezpieczeństwa.

## Przegląd stagingu

W `Interoperacyjność i uzgadnianie danych` sprawdź:

- źródło i ośrodek,
- czas odbioru,
- typ i wersję wiadomości,
- wynik walidacji strukturalnej,
- użyte mapowanie,
- wartości i jednostki,
- ostrzeżenia oraz status kwarantanny.

## Zastosuj albo odrzuć

Uprawniona osoba porównuje dane z zatwierdzonym mapowaniem. Zastosowanie tworzy kontrolowaną zmianę danych z odniesieniem do rekordu integracyjnego. Odrzucenie zawiera uzasadnienie. Obie decyzje trafiają do historii działań.

## Uzgodnienie

Okresowo porównuj liczbę wiadomości, rekordów zaakceptowanych, odrzuconych, oczekujących i ponowionych. Wynik uzgodnienia zapisz wraz z sumą kontrolną dowodu.

## Dowody uczestnika

Gateway eConsent lub ePRO przyjmuje podpisany envelope do przeglądu przez człowieka. Zespół potwierdza tożsamość procesu, dokument, wersję, integralność i decyzję. Dopiero zatwierdzony proces organizacji aktualizuje właściwy rekord zgody albo danych.

Szczegóły techniczne dla zespołu integracyjnego znajdują się w dokumentacji repozytorium `docs/HL7_FHIR_GATE.md`.
