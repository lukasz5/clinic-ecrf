# Integracje HL7 i FHIR

## Zasada działania

Clinic eCRF przyjmuje dane integracyjne do kontrolowanego stagingu. Zespół przegląda payload, mapowanie, wynik walidacji i rozbieżności, a następnie podejmuje udokumentowaną decyzję o zastosowaniu danych w CRF.

Obsługiwane ścieżki obejmują FHIR R4 JSON, HL7 v2 ER7 `ORU^R01` oraz gateway dowodów uczestnika, gdy został skonfigurowany.

## Przygotuj integrację

1. Określ system źródłowy, właściciela i zakres ośrodka.
2. Zdefiniuj typ integracji i dopuszczone wiadomości. Połączenie zakłada administrator poleceniem `clinic:integration-create` na serwerze, program nie ma do tego ekranu.
3. Utwórz mapowanie pól, jednostek, słowników i stref czasowych.
4. Przygotuj zestaw testów pozytywnych, negatywnych i granicznych.
5. Zatwierdź mapowanie w zasadzie dwóch par oczu.
6. Skonfiguruj monitoring, retry, kwarantannę i uzgodnienia.
7. Wykonaj UAT przed uruchomieniem produkcyjnym.

## Uwierzytelnienie

Integracja korzysta z klucza, znacznika czasu, nonce i podpisu HMAC. Sekret jest przekazywany kontrolowanym kanałem i przechowywany w systemie zarządzania sekretami. Rotację wykonuj zgodnie z planem bezpieczeństwa.

## Przegląd stagingu

Na karcie badania otwórz `Mapowania i uzgadnianie danych` i sprawdź:

- czas odbioru i sposób transportu,
- typ i profil wiadomości,
- wynik walidacji strukturalnej,
- użyte mapowanie i pole docelowe,
- status, w tym kwarantannę.

Ekran celowo nie pokazuje treści klinicznej wiadomości. Wartości porównaj ze źródłem zgodnie z planem integracji.

## Zastosuj albo odrzuć

Uprawniona osoba dodaje wiadomość do listy zadań, wskazując mapowanie, uczestnika i formularz, a potem wybiera `Zastosuj do eCRF` albo `Odrzuć` i podaje powód. Zastosowanie tworzy kontrolowaną zmianę danych z odniesieniem do rekordu integracyjnego. Odrzucenie zawiera uzasadnienie. Obie decyzje trafiają do historii działań.

## Uzgodnienie

Okresowo porównuj liczbę wiadomości, rekordów zaakceptowanych, odrzuconych, oczekujących i ponowionych. Wynik uzgodnienia zapisz wraz z sumą kontrolną dowodu.

## Dowody uczestnika

Gateway eConsent lub ePRO przyjmuje podpisany envelope do przeglądu przez człowieka. W wersji 0.5.1 nie ma ekranu tego przeglądu, więc przed użyciem trzeba go przygotować we wdrożeniu. Zespół potwierdza tożsamość procesu, dokument, wersję, integralność i decyzję. Dopiero zatwierdzony proces organizacji aktualizuje właściwy rekord zgody albo danych.

Szczegóły techniczne dla zespołu integracyjnego znajdują się w dokumentacji repozytorium `docs/HL7_FHIR_GATE.md`.
