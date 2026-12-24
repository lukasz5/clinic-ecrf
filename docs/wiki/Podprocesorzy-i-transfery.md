# Podprocesorzy i transfery

Wersja rejestru: projekt z 13 lipca 2026 r.

Status: struktura rejestru jest gotowa. Nazwy dostawców, spółki kontraktowe, regiony i mechanizmy transferu muszą zostać uzupełnione z produkcyjnej architektury przed podpisaniem DPA.

## Zasada rejestru

Rejestr obejmuje każdy podmiot, który przetwarza dane osobowe w imieniu Strefabadań.pl przy świadczeniu Clinic eCRF. Dla każdego wdrożenia zapisuje się dokładną spółkę, usługę, cel, kategorie danych, region, lokalizację backupu i mechanizm transferu.

## Wykaz do uzupełnienia

| Kategoria | Dostawca i spółka | Cel | Dane | Region podstawowy | Backup | Transfer i zabezpieczenia |
| --- | --- | --- | --- | --- | --- | --- |
| Hosting aplikacji i bazy | `[uzupełnić]` | Uruchomienie środowiska i przechowywanie | Dane kont, kliniczne, audyt i konfiguracja | `[uzupełnić]` | `[uzupełnić]` | `[uzupełnić]` |
| Obiektowy storage i WORM | `[uzupełnić]` | Eksporty, archiwum i receipts | Pakiety eksportowe i dowody | `[uzupełnić]` | `[uzupełnić]` | `[uzupełnić]` |
| Backup i DR | `[uzupełnić]` | Kopie zapasowe i odtworzenie | Zakres zgodny z kopią środowiska | `[uzupełnić]` | `[uzupełnić]` | `[uzupełnić]` |
| Poczta transakcyjna | `[uzupełnić]` | Zaproszenia, MFA i powiadomienia | E-mail, imię, treść techniczna | `[uzupełnić]` | Nie dotyczy lub `[uzupełnić]` | `[uzupełnić]` |
| Monitoring i logi | `[uzupełnić]` | Dostępność, diagnostyka i bezpieczeństwo | Identyfikatory techniczne, IP, zdarzenia | `[uzupełnić]` | `[uzupełnić]` | `[uzupełnić]` |
| Wsparcie lub ticketing | `[uzupełnić]` | Obsługa zgłoszeń | Dane kontaktowe i materiały diagnostyczne | `[uzupełnić]` | `[uzupełnić]` | `[uzupełnić]` |

Kategorie, które nie występują w architekturze produkcyjnej, usuwa się z podpisywanej wersji. Dostawców bez dostępu do danych osobowych opisuje się w rejestrze dostawców, a nie w wykazie podprocesorów.

## Procedura zmiany

1. Właściciel usługi ocenia dostawcę, umowę, bezpieczeństwo, lokalizację i transfer.
2. IOD lub osoba odpowiedzialna za prywatność zatwierdza kwalifikację roli.
3. Strefabadań.pl aktywnie informuje klientów co najmniej 14 dni przed planowaną zmianą.
4. Informacja wskazuje dostawcę, usługę, region, cel, dane i datę zmiany.
5. Klient może zgłosić uzasadniony sprzeciw według DPA.
6. Rejestr zachowuje poprzednią wersję, datę i dowód komunikacji.

## Ocena transferu

Dla dostępu lub przechowywania poza EOG rejestr zawiera:

- państwo i podmiot importera,
- podstawę z art. 45, 46 albo 49 RODO,
- moduł standardowych klauzul, gdy jest używany,
- Transfer Impact Assessment,
- opis szyfrowania, kontroli kluczy i dostępu,
- ocenę żądań organów oraz procedurę informowania,
- termin kolejnego przeglądu.

## Historia wersji

| Wersja | Data | Zmiana | Powiadomiono klientów |
| --- | --- | --- | --- |
| 0.1 | 2026-07-13 | Utworzenie struktury rejestru | Nie dotyczy, etap projektu |
