# Retencja, legal hold i archiwizacja

Wszystkie czynności z tej strony wykonasz na ekranie `Przechowywanie i archiwizacja`, który otworzysz z karty badania. U góry ekranu jest lista kroków archiwizacji z zaznaczonym następnym krokiem.

Do archiwizacji potrzebne są dwie uprawnione osoby. Każdą decyzję zatwierdza ktoś inny niż jej autor.

## Ustal okres przechowywania

W sekcji `Okres przechowywania` wybierz rodzaj danych, wpisz liczbę lat i zdecyduj, co ma się stać po jej upływie. Druga osoba wpisuje hasło i wybiera `Zatwierdź`. Osobny okres możesz ustalić dla każdego rodzaju:

- dane kliniczne i archiwum,
- historia zmian i operacji,
- dokumenty istotne,
- dowody działania integracji,
- dane dotyczące bezpieczeństwa.

Do archiwizacji badania potrzebny jest zatwierdzony okres dla rodzaju `Dane kliniczne i archiwum`. Możesz go ustalić przed zamknięciem badania. Zatwierdzonego okresu nie można zmienić, dlatego najpierw sprawdź go z protokołem, umową, przepisami i decyzją sponsora.

## Włącz blokadę usunięcia danych

Blokada (legal hold) zabezpiecza dane objęte postępowaniem, kontrolą, incydentem lub innym obowiązkiem prawnym. Rozwiń `Włącz blokadę usunięcia`, wskaż całe badanie, uczestnika albo rekord, w uzasadnieniu podaj podstawę i numer sprawy, a potem wybierz `Włącz blokadę`.

Aktywna blokada ma pierwszeństwo przed planowym usuwaniem. Zwalnia ją inna osoba niż ta, która ją włączyła. Podaje przy tym powód i hasło.

## Zarchiwizuj zamknięte badanie

> Archiwizacja wymaga zamkniętego badania, a zamknięcie wymaga blokady bazy z zatwierdzonym podsumowaniem. Opisuje to strona [Badania i protokół](Badania-i-protokol).

1. Po zamknięciu badania wybierz `Utwórz eksport badania`. Eksport sprzed zamknięcia nie wystarczy, bo nie jest powiązany z podsumowaniem zamknięcia.
2. Wybierz `Zapisz w archiwum`. Program skopiuje plik i porówna sumy kontrolne.
3. Druga osoba potwierdza, że kopii nie można zmienić. Opis jest w następnej części.
4. Administrator sponsora albo menedżer danych podaje powód i hasło, a potem wybiera `Przygotuj wniosek`.
5. Druga uprawniona osoba sprawdza eksport i potwierdzenie, wpisuje oświadczenie i hasło, a potem wybiera `Zarchiwizuj badanie`. Błędny wniosek odrzuca.

**Rezultat:** badanie ma status `Zarchiwizowany`. Ekran pokazuje osoby, daty, sumę kontrolną, plik w archiwum i dzień, do którego kopia jest zablokowana. Archiwizacji nie można cofnąć.

### Odrzuć błędny wniosek

Wniosku nie można poprawić. Jeżeli zawiera błąd, druga uprawniona osoba rozwija `Wniosek jest błędny? Odrzuć go`, podaje powód i hasło, a potem wybiera `Odrzuć wniosek`. Autor nie może odrzucić własnego wniosku.

Odrzucony wniosek zostaje w historii badania razem z powodem, osobą i datą. Dalszy krok zależy od powodu:

- eksport i kopia są prawidłowe: przygotuj nowy wniosek, użyjesz w nim tej samej kopii,
- powód dotyczy eksportu albo kopii: wybierz `Utwórz nowy eksport`, zapisz go w archiwum i potwierdź kopię od nowa.

Nowy wniosek jest potrzebny także wtedy, gdy autor poprzedniego stracił rolę, szkolenie albo konto. Program nie pozwoli zatwierdzić takiego wniosku, ale pozwoli go odrzucić.

Jeżeli po zatwierdzeniu podsumowania dane się zmieniły i zatwierdzono nowe, eksport wiąże się z tym nowym. Wersja 0.6.0 wiązała go z pierwszym zatwierdzonym. Jeżeli w tej wersji program odrzucił taki eksport, po aktualizacji utwórz nowy.

## Potwierdź, że kopii nie można zmienić

Suma kontrolna dowodzi, że kopia jest taka sama jak eksport. Blokadę zmian (WORM) zapewnia archiwum, na przykład repozytorium zgodne z S3 z włączonym Object Lock. Takie repozytorium samo nie wystawia podpisanych potwierdzeń. Podpis składa osoba, która prowadzi archiwum, po sprawdzeniu pliku. Nie powinna to być osoba prowadząca badanie.

1. Osoba, która prowadzi archiwum, odszukuje plik po ścieżce pokazanej na ekranie i sprawdza jego sumę kontrolną, wersję, tryb blokady `COMPLIANCE` i datę końca blokady.
2. Uprawniona osoba w programie wpisuje wersję pliku, numer potwierdzenia nadany w rejestrze archiwum i ostatni dzień blokady. Potem wybiera `Pobierz plik do podpisu`.
3. Osoba prowadząca archiwum podpisuje pobrany plik swoim kluczem. Treści pliku nie wolno zmieniać ani formatować.
4. Uprawniona osoba wkleja podpis, podaje swoje hasło i wybiera `Potwierdź kopię`.

Dane repozytorium zgodnego z S3 pokazuje na przykład polecenie:

```bash
aws s3api head-object --bucket NAZWA-REPOZYTORIUM --key ŚCIEŻKA-PLIKU
```

W wyniku sprawdź `VersionId`, `ObjectLockMode` i `ObjectLockRetainUntilDate`.

Podpis pliku tworzy OpenSSL 3 lub nowszy:

```bash
openssl pkeyutl -sign -rawin -inkey archiwum.pem -in potwierdzenie-archiwum.json | base64
```

## Ustaw archiwum w programie

Robi to administrator serwera, raz dla całej instalacji. Bez tych ustawień program zapisze kopię, ale nie pozwoli jej potwierdzić.

1. Przygotuj repozytorium zgodne z S3, oddzielne od dysku programu, z wersjonowaniem i domyślną blokadą Object Lock w trybie `COMPLIANCE`. Program nie włącza blokady, tylko wymaga jej potwierdzenia. Ustaw ją o kilka dni dłuższą niż najdłuższy okres przechowywania, bo potwierdzenie podaje pełny ostatni dzień.
2. Osoba, która prowadzi archiwum, tworzy parę kluczy Ed25519. Klucz prywatny zostaje u niej, poza serwerem programu.

```bash
openssl genpkey -algorithm ED25519 -out archiwum.pem
openssl pkey -in archiwum.pem -pubout -outform DER | tail -c 32 | base64
```

3. Wynik drugiego polecenia to klucz publiczny. Wpisz go do ustawień programu razem z nazwą archiwum:

```dotenv
ECRF_ARCHIVE_DISK=archive
ECRF_ARCHIVE_PROVIDER_ID=nazwa-archiwum
ECRF_ARCHIVE_RECEIPT_PUBLIC_KEY=klucz-publiczny-base64
```

Dane dostępu do repozytorium podajesz w pozostałych zmiennych `ECRF_ARCHIVE_*`. Po zmianie nazwy archiwum albo klucza wcześniejsze potwierdzenia przestają pasować, dlatego najpierw dokończ rozpoczęte archiwizacje.

Sprawdzenie podpisu jest kontrolą techniczną. Nie zastępuje oceny dostawcy, umowy, procedury przekazania danych ani próby odtworzenia.

## Przeglądy okresowe

- Sprawdzaj okresy przechowywania i aktywne blokady usunięcia.
- Weryfikuj dostępność archiwum oraz czytelność manifestu.
- Wykonuj próbne odtworzenie według planu walidacji.
- Sprawdzaj, czy blokada pliku w archiwum nadal trwa i czy podpis da się zweryfikować.
- Dokumentuj migrację archiwum do nowej technologii.

## Zakończenie umowy

Plan wyjścia powinien określać format eksportu, odbiorcę, termin przekazania, okres przejściowy, potwierdzenie kompletności, usunięcie kopii roboczych oraz zakres danych zachowanych na podstawie prawa lub legal hold. Powiązane postanowienia zawiera [DPA](DPA-umowa-powierzenia).
