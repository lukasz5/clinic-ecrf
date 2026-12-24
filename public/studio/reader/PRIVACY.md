# Prywatność

StrefaBadań eCRF Studio zaprojektowano jako statyczne, lokalne narzędzie bez
konta i bez backendu. Domyślna dystrybucja OSS nie zawiera telemetrii,
analityki, reklam, trackerów ani automatycznego przesyłania definicji.

## Najważniejsza zasada

Nie używaj Studia do rzeczywistych danych uczestników, pacjentów ani innych osób.
Dotyczy to również danych pseudonimizowanych, identyfikatorów, dat wizyt, opisów
zdarzeń, plików i metadanych. Używaj wyłącznie danych syntetycznych/testowych.

Studio jest narzędziem do projektowania definicji i testowania zachowania, a nie
systemem gromadzenia danych klinicznych.

## Co dzieje się w przeglądarce

| Element | Domyślne zachowanie |
| --- | --- |
| Definicja w Makerze | przetwarzana lokalnie w bieżącej przeglądarce; eksport następuje wyłącznie na polecenie użytkownika |
| Importowany plik | odczytywany lokalnie; nie jest automatycznie wysyłany do operatora projektu |
| Odpowiedzi w Readerze | przechowywane tylko w pamięci strony do resetu, odświeżenia lub zamknięcia |
| Browser storage Readera | odpowiedzi nie są zapisywane w `localStorage`, `sessionStorage`, `IndexedDB` ani cookies |
| Telemetria | brak w domyślnej dystrybucji OSS |
| Zewnętrzne zasoby | aplikacja powinna działać bez fontów, skryptów i pikseli stron trzecich |

Jeżeli wersja Makera oferuje jawnie oznaczony lokalny autosave definicji, zapis
pozostaje na urządzeniu i musi mieć widoczną funkcję usunięcia. Definicja może
zawierać poufne informacje o projekcie badania, dlatego na urządzeniu
współdzielonym lepiej użyć eksportu do kontrolowanej lokalizacji i usunąć draft.

## Pobierane pliki

Eksport definicji tworzy plik na urządzeniu zgodnie z ustawieniami pobierania
przeglądarki. Projekt nie kontroluje kopii w folderze Downloads, synchronizacji
chmurowej, kopii zapasowej ani historii systemu. Użytkownik odpowiada za miejsce
przechowywania, uprawnienia i bezpieczne usunięcie pliku.

Nie umieszczaj w definicji sekretów, tokenów, danych logowania ani informacji,
które nie powinny trafić do wszystkich recenzentów formularza.

## Link do pełnej platformy

Kliknięcie CTA do [clinic.strefaankiet.pl](https://clinic.strefaankiet.pl)
opuszcza aplikację OSS. Witryna docelowa może przetwarzać standardowe dane HTTP
i stosuje własną informację o prywatności. Samo wyświetlenie lokalnego Studia nie
powinno wywoływać tego połączenia ani przesyłać treści definicji.

## Referencyjny hosting

Serwer hostujący statyczne pliki może standardowo rejestrować adres IP, czas,
żądany URL, user-agent i zdarzenia bezpieczeństwa. Zakres, cel, podstawa prawna,
retencja i odbiorcy tych danych zależą od operatora hostingu i muszą być opisane
w jego informacji o prywatności.

Repozytorium nie gwarantuje, że każdy publiczny fork zachowuje model bez
telemetrii. Przed użyciem cudzej instancji sprawdź jej kod, politykę i połączenia
sieciowe.

## Self-hosting i modyfikacje

Podmiot dodający konto, backend, logowanie zdarzeń, analitykę, CDN, formularz
kontaktu lub integrację staje się odpowiedzialny za ten dodatkowy proces
przetwarzania. Powinien co najmniej:

- zaktualizować informację o prywatności przed wdrożeniem;
- określić role administratora/podmiotu przetwarzającego i podstawy prawne;
- minimalizować dane, retencję i dostęp;
- zapewnić realizację praw osób oraz procedurę incydentową;
- wykonać ocenę ryzyka/DPIA, jeżeli wymaga tego zastosowanie;
- nie przedstawiać zmienionego Readera jako bezpiecznego dla danych klinicznych
  bez pełnej oceny i właściwych kontroli.

## Pytania i incydenty

Podatność albo nieoczekiwany transfer danych zgłoś zgodnie z
[`SECURITY.md`](SECURITY.md). Ogólne pytania o operatora oficjalnej witryny i
przetwarzanie na niej kieruj przez
[clinic.strefaankiet.pl](https://clinic.strefaankiet.pl).
