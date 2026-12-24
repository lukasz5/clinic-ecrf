# Polityka cookies

Wersja projektu: 1.1 z 18 lipca 2026 r.

## 1. Cel

Clinic eCRF korzysta z pamięci przeglądarki w celu utrzymania bezpiecznej sesji, ochrony formularzy i zapamiętania ustawień potrzebnych do działania serwisu.

Administratorem danych dla publicznej strony jest Strefabadań.pl Łukasz Szemiako. Kontakt: `info@strefabadan.pl`.

## 2. Kategorie

| Kategoria | Cel | Typowy czas |
| --- | --- | --- |
| Sesyjne i uwierzytelniające | Logowanie, utrzymanie sesji, wylogowanie i ochrona konta | Do zakończenia sesji albo czasu określonego w konfiguracji |
| Bezpieczeństwa i CSRF | Powiązanie formularza z sesją oraz ochrona operacji | Sesja lub krócej |
| Preferencji technicznych | Ustawienia interfejsu potrzebne do wygodnej pracy | Zgodnie z opisem ustawienia |
| Analityczne GA4 | Pomiar odsłony wyłącznie publicznego landingu po zgodzie; bez panelu, formularzy eCRF, PII i danych medycznych | Zgodnie z cookies `_ga*` dostawcy; weryfikowane skanem domeny |

Dokładna nazwa cookie może zależeć od domeny i konfiguracji środowiska. Administrator wdrożenia prowadzi skan cookies przed publikacją i po każdej zmianie komponentów zewnętrznych.

## 3. Podstawa korzystania

Cookies wymagane do przekazania komunikatu i świadczenia usługi żądanej przez użytkownika są stosowane w zakresie przewidzianym art. 399 Prawa komunikacji elektronicznej. Kategorie analityczne, personalizacyjne lub reklamowe wymagają uprzedniej informacji i właściwej zgody przed uruchomieniem.

Publiczny landing może użyć Google Analytics 4, strumień `G-ERMBKJ1CH8`, dopiero po zgodzie analitycznej. Consent Mode v2 domyślnie ustawia `analytics_storage`, `ad_storage`, `ad_user_data` i `ad_personalization` na `denied`, a przed zgodą skrypt Google nie jest pobierany. Po zgodzie tylko `analytics_storage` otrzymuje `granted`; reklamy, sygnały reklamowe i personalizacja pozostają wyłączone.

## 4. Zarządzanie

Ustawienia przeglądarki pozwalają wyświetlić, usunąć i blokować cookies. Zablokowanie cookies sesyjnych może przerwać logowanie, zapis formularza i ochronę operacji.

Instrukcje są dostępne w dokumentacji używanej przeglądarki. Na urządzeniu współdzielonym wyloguj się i usuń dane strony zgodnie z zasadami organizacji.

## 5. Zgoda

Panel wyboru pozwala zaakceptować lub odrzucić analitykę oraz później zmienić decyzję przez „Ustawienia cookies” w stopce landingu. Wycofanie zgody działa na przyszłość i usuwa dostępne dla domeny cookies `_ga*`. Decyzja jest przechowywana w `localStorage` pod kluczem `clinic.analytics-consent.v1` i nie zawiera danych badania ani identyfikatora użytkownika.

## 6. Aktualizacja rejestru

Właściciel serwisu wykonuje przegląd po zmianie domeny, systemu logowania, analityki, czatu, hostowanych multimediów lub dostawcy marketingowego. Wynik skanu i decyzja o podstawie są zachowywane jako dowód publikacyjny.

Podstawa: [ustawa z 12 lipca 2024 r. Prawo komunikacji elektronicznej](https://eli.gov.pl/eli/DU/2024/1221/ogl), w szczególności art. 399.
