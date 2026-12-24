# Zarządzanie dokumentacją i wersjami

Dokumentacja Clinic eCRF jest wersjonowana razem z kodem. Pozwala to powiązać instrukcję, konfigurację, testy i wydanie z jednym identyfikatorem Git. Wiki jest kanałem publikacji, natomiast repozytorium pozostaje źródłem prawdy i historii zmian.

## Klasy dokumentów

| Klasa | Właściciel treści | Wymagany przegląd |
| --- | --- | --- |
| Instrukcja użytkowa | Product Owner lub właściciel procesu klinicznego | użytkownik procesu i QA |
| Dokumentacja techniczna | właściciel systemu lub DevOps | bezpieczeństwo i osoba utrzymująca usługę |
| Materiał normatywny | QA, CSV albo Regulatory Affairs | właściciel wymagania i, gdy potrzeba, prawnik lub IOD |
| Dokument prawny | wskazany właściciel prawny | formalna akceptacja prawna przed publikacją jako obowiązujący |
| Runbook operacyjny | Operations | właściciel usługi i osoba pełniąca on-call |

## Cykl zmiany

1. Autor określa powód zmiany, odbiorców i strony, których dotyczy aktualizacja.
2. Treść jest porównywana z aktualnym interfejsem, routingiem, konfiguracją i obowiązującymi źródłami normatywnymi.
3. Recenzent merytoryczny potwierdza, że instrukcja nie obiecuje funkcji ani kwalifikacji, których system nie posiada.
4. Walidator wiki sprawdza strukturę, kompletność menu i odnośniki lokalne.
5. Zmiana otrzymuje commit, identyfikator wydania oraz, jeśli jest kontrolowana, zapis akceptacji.
6. Workflow publikuje zatwierdzony stan do Forgejo Wiki.
7. Wpływ istotnej zmiany na szkolenia, SOP, analizę ryzyka i walidację jest oceniany przed wdrożeniem.

## Częstotliwość przeglądu

| Zakres | Minimalny moment przeglądu |
| --- | --- |
| Instrukcje ekranów i procesów | przy każdym wydaniu zmieniającym zachowanie oraz okresowo co kwartał |
| Architektura, instalacja i runbook | przy zmianie infrastruktury, zależności, backupu, DR albo integracji |
| Normy i regulacje | co kwartał oraz po publikacji nowej wersji aktu, wytycznej lub normy |
| Bezpieczeństwo i prywatność | po incydencie, zmianie ryzyka, dostawcy lub sposobu przetwarzania |
| Dokumenty prawne | zgodnie z decyzją właściciela prawnego i przed zmianą warunków usługi |

## Identyfikacja wersji

Kontrolowana kopia powinna wskazywać co najmniej:

- nazwę produktu i środowiska,
- wersję aplikacji albo commit Git,
- datę wygenerowania kopii,
- właściciela i status zatwierdzenia,
- zakres badania, jeżeli dokument jest specyficzny dla protokołu,
- informację, czy wydruk jest kopią niekontrolowaną.

## Dowody przeglądu

Sam commit potwierdza zmianę techniczną, ale nie zastępuje wymaganej akceptacji. Dla dokumentu kontrolowanego organizacja przechowuje zgłoszenie zmiany, komentarze recenzenta, wynik walidatora, decyzję zatwierdzającą oraz informację o wpływie na szkolenia i walidację. Dowód może być przechowywany w systemie jakości, systemie zgłoszeń albo zatwierdzonym repozytorium dokumentów.

## Kopie eksportowane

PDF, wydruk lub paczka przekazana audytorowi jest migawką. Po aktualizacji wiki wcześniejsza kopia nie aktualizuje się automatycznie. Odbiorca sprawdza wersję i commit przed użyciem. Materiały zawierające konfigurację infrastruktury, dane osobowe, sekrety albo prywatne dowody walidacyjne nie są publikowane w publicznej wiki.

## Zmiana źródła normatywnego

Nowa wersja normy nie jest automatycznie nowym zakresem certyfikacji. Właściciel wymagania wykonuje ocenę różnic, dokumentuje wpływ na system i procesy, otwiera działania korygujące, jeśli są potrzebne, oraz ustala datę przejścia. Rejestr powiązań znajduje się w [Macierzy wymagań i dowodów](Macierz-wymagan-i-dowodow).
