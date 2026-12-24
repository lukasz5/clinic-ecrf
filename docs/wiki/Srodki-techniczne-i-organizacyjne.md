# Środki techniczne i organizacyjne

Wersja projektu TOM: 1.0 z 13 lipca 2026 r.

Status: katalog kontroli produktu. Podpisywany załącznik wskazuje, które środki są aktywne w konkretnym środowisku oraz zawiera parametry infrastruktury i dowody kwalifikacji.

## 1. Zarządzanie bezpieczeństwem

- przypisani właściciele usługi, bezpieczeństwa, prywatności i ciągłości,
- polityki dostępu, zmian, incydentów, backupu, retencji i dostawców,
- rejestr ryzyk oraz cykliczne przeglądy,
- szkolenia personelu i zobowiązania poufności,
- kontrolowany cykl wytwarzania oraz przegląd zmian.

## 2. Tożsamość i dostęp

- indywidualne konta,
- role organizacyjne i role badania,
- zakres ośrodka,
- MFA konfigurowane dla logowania i operacji krytycznych,
- ponowne uwierzytelnienie przy podpisach i decyzjach,
- dodatkowe granty regulowane z dowodem szkolenia,
- okresowe przeglądy oraz udokumentowany offboarding.

## 3. Ochrona danych

- logiczna izolacja danych organizacji,
- pseudonimowe identyfikatory uczestników,
- szyfrowanie danych klinicznych w bazie,
- TLS dla ruchu aplikacyjnego i integracyjnego,
- zarządzanie sekretami poza repozytorium,
- kontrolowane eksporty i sumy SHA-256,
- ograniczenie danych w logach, zgłoszeniach i komunikacji.

Model KMS, rotacja kluczy, odpowiedzialność za klucz i procedura awaryjna są wpisywane do załącznika wdrożeniowego.

## 4. Integralność i rozliczalność

- niezmienne wersje opublikowanych CRF,
- optimistic locking przy równoległym zapisie,
- reason for change dla korekt,
- audit trail z wcześniejszą i nową wartością,
- łańcuch hashy i kontrola integralności,
- podpisy związane z hashem danych i wersji formularza,
- zasada dwóch par oczu,
- manifesty eksportu i receipts WORM.

## 5. Dostępność i odporność

- monitoring zdrowia aplikacji, bazy, kolejek i storage,
- alerty oraz eskalacja,
- backup bazy, plików, konfiguracji i kluczy zgodnie z architekturą,
- odseparowana lokalizacja kopii,
- testy odtworzenia i ćwiczenia DR,
- plan pojemności i aktualizacji zależności.

Wiążące RPO, RTO, częstotliwość backupu, retencję i terminy testów określa Zamówienie.

## 6. Bezpieczeństwo aplikacji

- walidacja danych wejściowych i autoryzacja po stronie serwera,
- ochrona CSRF, sesji i logowania,
- ograniczanie prób dla logowania oraz operacji podpisu,
- aktualizacje komponentów i analiza zależności,
- testy automatyczne procesów krytycznych,
- przeglądy podatności i kontrolowane testy penetracyjne,
- bezpieczne nagłówki i cookies środowiska produkcyjnego.

## 7. Integracje

- indywidualne credentiale integracji,
- HMAC, timestamp i nonce,
- ograniczenie zakresu do badania i ośrodka,
- staging, kwarantanna i przegląd przez człowieka,
- wersjonowane mapowania oraz niezależne zatwierdzenie,
- retry, uzgodnienia i receipts,
- kontrolowana rotacja oraz unieważnienie sekretu.

## 8. Retencja i usuwanie

- wersjonowane polityki według klas rekordów,
- niezależne zatwierdzenie polityki,
- legal hold nadrzędny wobec usuwania,
- archiwum z manifestem i WORM,
- plan wyjścia, eksport i potwierdzenie odbioru,
- kontrolowane usuwanie kopii roboczych i wygaszanie backupu.

## 9. Incydenty

- całodobowe kontakty dla wdrożeń wymagających dyżuru,
- klasyfikacja i triage,
- zabezpieczenie dowodów oraz osi czasu,
- ograniczenie skutków, usunięcie przyczyny i odtworzenie,
- powiadomienie klienta zgodnie z DPA,
- analiza przyczyny i działania zapobiegawcze,
- ćwiczenia scenariuszowe.

## 10. Dostawcy

- due diligence przed powierzeniem,
- umowa i zobowiązania ochrony danych,
- lokalizacja oraz mechanizm transferu,
- weryfikacja dowodów bezpieczeństwa,
- aktywne informowanie o zmianie podprocesora,
- plan wyjścia od dostawcy.

## 11. Dowody dla wdrożenia

Do zatwierdzonego załącznika dołącza się:

- diagram przepływu danych i granice odpowiedzialności,
- listę podprocesorów i regionów,
- konfigurację szyfrowania i kluczy,
- macierz ról,
- raport backupu i ostatniego odtworzenia,
- wyniki testów bezpieczeństwa,
- plan incydentowy i kontakty,
- RTO, RPO i SLA,
- wersję aplikacji oraz pakiet walidacyjny.
