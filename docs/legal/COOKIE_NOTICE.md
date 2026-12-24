# Informacja o cookies Clinic eCRF

Status: szkic operacyjny do przeglądu prawnego.
Wersja: 0.2.0-draft.
Data: 2026-07-18.

## 1. Mechanizmy niezbędne

Pełna aplikacja Clinic eCRF używa cookies sesyjnych i bezpieczeństwa wymaganych do logowania, ochrony operacji i działania konta. Publiczny landing zapisuje decyzję o analityce w `localStorage` pod kluczem `clinic.analytics-consent.v1`, aby nie pytać o ten sam wybór przy każdej wizycie. Ten wpis nie zawiera identyfikatora użytkownika ani danych badania.

## 2. Google Analytics 4 na publicznym landingu

Na publicznym landingu `clinic.strefaankiet.pl` możemy uruchomić Google Analytics 4, Measurement ID `G-ERMBKJ1CH8`, wyłącznie po zgodzie analitycznej. Przed wyborem Consent Mode v2 ma ustawione `analytics_storage`, `ad_storage`, `ad_user_data` i `ad_personalization` na `denied`, a skrypt Google nie jest pobierany. Po zgodzie tylko `analytics_storage` zmienia się na `granted`; storage reklamowy, sygnały reklamowe i personalizacja pozostają wyłączone.

Konfiguracja aplikacji inicjuje pomiar odsłony publicznego landingu, przekazując jego stały tytuł i ścieżkę bez parametrów zapytania i fragmentu URL. Google Analytics może tworzyć także podstawowe zdarzenia techniczne sesji. Analityka nie jest uruchamiana w panelu Clinic eCRF, formularzach eCRF, stronach kontaktowych i prawnych ani na ekranach zawierających dane uczestników. Nie wysyłamy danych z formularzy, identyfikatorów konta lub badania, PII ani danych medycznych.

Dostawcą jest Google Ireland Limited. Google może ustawić cookies `_ga` i `_ga_<identyfikator>` służące do rozróżniania wizyt; ich faktyczny czas działania należy potwierdzać skanem produkcyjnej domeny po wdrożeniu.

## 3. Zarządzanie zgodą

Baner pozwala zaakceptować albo odrzucić analitykę. Przycisk „Ustawienia cookies” w stopce landingu pozwala później zmienić decyzję. Wycofanie zgody blokuje przyszłe pomiary i usuwa cookies `_ga*` dostępne dla bieżącej domeny; nie cofa przetwarzania wykonanego przed wycofaniem.

Użytkownik może również usunąć dane strony lub zablokować cookies w ustawieniach przeglądarki. Zablokowanie mechanizmów sesyjnych pełnej aplikacji może uniemożliwić logowanie lub wykonanie chronionej operacji.
