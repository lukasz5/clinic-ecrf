# SLA i wsparcie

Wersja wzoru: 1.0 z 13 lipca 2026 r.

Status: katalog operacyjny. Wiążące godziny, czasy, dostępność, RTO, RPO i rekompensaty określa Zamówienie.

## Kanały

| Kanał | Zastosowanie |
| --- | --- |
| `info@strefabadan.pl` | Zgłoszenia wsparcia, bezpieczeństwa i sprawy umowne |
| +48 512 303 100 | Pilna koordynacja telefoniczna |
| [WhatsApp +48 512 303 100](https://wa.me/48512303100) | Szybki kontakt organizacyjny i potwierdzenie zgłoszenia |

Treść kliniczną, hasła, kody MFA, sekrety, pełne eksporty i dane uczestników przekazuj wyłącznie kanałem zatwierdzonym dla wdrożenia. WhatsApp służy do koordynacji i wskazania identyfikatora zgłoszenia.

## Dane dobrego zgłoszenia

- nazwa organizacji i środowiska,
- kod badania i ośrodka,
- czas z uwzględnieniem strefy,
- rola użytkownika,
- opis działania i oczekiwany rezultat,
- wpływ na uczestników, dane i terminy,
- komunikat błędu,
- zanonimizowany zrzut albo identyfikator rekordu.

## Priorytety

| Priorytet | Kryterium | Rekomendowany czas potwierdzenia w godzinach obsługi |
| --- | --- | --- |
| P1 Krytyczny | Utrata dostępności produkcji, potwierdzone naruszenie, ryzyko integralności lub pilny proces Safety | 1 godzina |
| P2 Wysoki | Istotna funkcja wielu użytkowników jest niedostępna, a termin procesu jest zagrożony | 4 godziny |
| P3 Standardowy | Problem pojedynczego użytkownika lub funkcji z dostępnym obejściem | 1 dzień roboczy |
| P4 Planowy | Pytanie, konfiguracja, dokumentacja albo propozycja zmiany | 2 dni robocze |

Obsługa P1 poza godzinami pracy działa, gdy Zamówienie obejmuje dyżur. Kontakt awaryjny i kolejność eskalacji są testowane przed go-live.

## Przebieg zgłoszenia

1. Zespół potwierdza przyjęcie i priorytet.
2. Właściciel zgłoszenia zbiera bezpieczne dane diagnostyczne.
3. Klient otrzymuje plan, obejście albo termin kolejnej aktualizacji.
4. Zmiana przechodzi właściwe testy i proces wydania.
5. Po przywróceniu zespół potwierdza rezultat z klientem.
6. Dla P1 przygotowywane jest podsumowanie przyczyny i działań zapobiegawczych.

## Dostępność

Wiążący cel miesięczny znajduje się w Zamówieniu. Pomiar obejmuje możliwość zalogowania i wykonania krytycznego zapisu w produkcyjnym środowisku. Planowane okna, działania klienta, uzgodnione testy oraz zdarzenia wskazane w umowie są klasyfikowane według zapisów Zamówienia.

Raport dostępności powinien pokazywać okres, minuty objęte pomiarem, incydenty, okna serwisowe i wynik procentowy.

## Prace planowane

Informacja zawiera zakres, wpływ, początek, planowany koniec, wymagane działania klienta i procedurę powrotu. Rekomendowany termin powiadomienia wynosi 5 dni roboczych. Pilna poprawka bezpieczeństwa może mieć krótsze okno wraz z uzasadnieniem.

## Kopie i odtwarzanie

Zamówienie określa:

- częstotliwość i retencję backupu,
- lokalizację podstawową i zapasową,
- RPO i RTO,
- częstotliwość testu odtworzenia,
- właściciela decyzji o DR,
- sposób przekazania dowodów.

## Eskalacja

Poziom operacyjny prowadzi zespół wsparcia. Poziom techniczny obejmuje właściciela usługi i bezpieczeństwa. Poziom biznesowy obejmuje osoby wskazane w Zamówieniu. Incydent danych angażuje kontakt prywatności obu stron.

## Przegląd usługi

Dla wdrożeń regulowanych rekomendowany jest cykliczny przegląd obejmujący dostępność, incydenty, zmiany, backup, testy odtworzenia, pojemność, ryzyka, dostęp i otwarte działania.
