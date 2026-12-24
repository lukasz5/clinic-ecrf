# WCAG i dostępność

Stan źródeł: **13 lipca 2026 r.** Docelowym baseline produktu Clinic eCRF jest **WCAG 2.2 poziom AA**. Jest to cel projektowy i walidacyjny; nie jest jeszcze deklaracją pełnej zgodności całej usługi.

## Źródła i zakres prawny

- [WCAG 2.2](https://www.w3.org/TR/WCAG22/) jest rekomendacją W3C. W3C zaleca korzystanie z aktualnej wersji; zgodność z 2.2 obejmuje także kryteria 2.1 i 2.0, ale nie powstaje przez sam skan automatyczny.
- [Dyrektywa (UE) 2016/2102](https://eur-lex.europa.eu/eli/dir/2016/2102/oj) dotyczy stron i aplikacji mobilnych podmiotów sektora publicznego; odniesienie techniczne UE wykorzystuje EN 301 549.
- [Dyrektywa (UE) 2019/882 - European Accessibility Act](https://eur-lex.europa.eu/eli/dir/2019/882/oj) obejmuje wskazane w niej produkty i usługi od 28 czerwca 2025 r. Nie należy twierdzić, że każdy prywatny B2B eCRF podlega jej automatycznie - zastosowanie ocenia się dla klienta, odbiorcy i sposobu oferowania usługi.
- [EN 301 549 V3.2.1](https://www.etsi.org/deliver/etsi_en/301500_301599/301549/03.02.01_20/en_301549v030201a.pdf) obejmuje szersze wymagania dostępności ICT niż sama treść WWW. Status wersji i harmonizacji należy sprawdzić przed deklaracją prawną.

Dostępność może być wymagana również przez zamówienie publiczne, politykę sponsora, umowę, komisję bioetyczną albo potrzebę zapewnienia rzeczywistego udziału osobom z niepełnosprawnościami, nawet gdy konkretna dyrektywa nie ma bezpośredniego zastosowania.

## Zasada produktu

Krytyczny proces badania musi pozostać możliwy bez myszy, bez rozróżniania wyłącznie kolorem i bez polegania na wizualnym układzie. Nie wolno obniżać bezpieczeństwa ani znaczenia podpisu w imię dostępności; należy zapewnić dostępny sposób wykonania równoważnej operacji.

Dotyczy to w szczególności:

- logowania, MFA i ponownego uwierzytelnienia;
- wyboru badania, ośrodka i uczestnika;
- wprowadzania, walidacji i korekty danych CRF;
- zapytań, SDV/SDR, podpisu, freeze/lock i unlock;
- consent/re-consent/withdrawal oraz ePRO/eConsent, jeśli powstaną portale uczestnika;
- safety intake, komunikatów terminowych i eskalacji;
- tabel, historii, audit trail, eksportów i pomocy.

## Macierz kontroli

| Wymaganie | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| semantyka i relacje | landmarks, właściwe nagłówki, labels, grupy pól i semantyczne tabele | przegląd DOM/accessibility tree oraz test screen reader | **baseline wdrożony; pełny audyt otwarty** | Frontend + Accessibility Lead |
| obsługa klawiaturą | logiczna kolejność fokusu, widoczny focus i operacje bez drag-only | scenariusze keyboard-only dla wszystkich krytycznych ścieżek | **baseline wdrożony; regresja manualna wymagana** | Frontend QA |
| focus nie jest zasłonięty | zarządzanie focusem w dialogach, błędach i zmianach widoku | test WCAG 2.2 focus not obscured przy różnych viewportach | **częściowo automatyzowalne; audyt otwarty** | Frontend QA |
| percepcja informacji | informacja nie opiera się tylko na kolorze, kontrast komponentów i tekstu | pomiar kontrastu, high-contrast/forced-colors review | **baseline; pełna macierz otwarta** | Design System Owner |
| reflow i powiększenie | responsywny układ, czytelność przy zoom i bez utraty operacji | 200%/400% zoom, 320 CSS px, orientation i text-spacing tests | **wymaga pełnego audytu** | Frontend QA |
| błędy i instrukcje | tekstowe błędy przy polu, summary, `aria-live`, zachowanie danych | błędy required/type/range, server error, timeout i recovery tests | **baseline wdrożony; scenariusze per formularz** | Product + Frontend QA |
| przewidywalność | spójna nawigacja, nazwy akcji i brak nieoczekiwanej zmiany kontekstu | ekspercki review i usability test | **baseline; walidacja użytkowa otwarta** | UX/Product |
| dostępne uwierzytelnienie | password managers, paste, alternatywa dla testu poznawczego i czytelne MFA | test WCAG 2.2 accessible authentication oraz security review | **wymaga testu end-to-end** | IAM + Accessibility Lead |
| czas i sesja | ostrzeżenie, możliwość przedłużenia, zachowanie szkicu tam, gdzie dozwolone | timeout test bez naruszenia polityki bezpieczeństwa | **mechanizm zależny od konfiguracji** | Security + UX |
| animacja/ruch | `prefers-reduced-motion`, brak niebezpiecznego migania | test reduced motion i three-flashes review | **baseline wdrożony** | Frontend |
| rozmiar celu | minimalne cele akcji zgodne z baseline 2.2, bez gęstych ikon bez etykiet | pomiar target size i mobile/zoom test | **baseline wdrożony; audit otwarty** | Design + QA |
| dokumenty i eksporty | dane dostępne w strukturze maszynowej, nie wyłącznie w niedostępnym PDF | osobny audit PDF/CSV/ODM/viewer i instrukcja alternatywy | **eksporty strukturalne dostępne; PDF per template** | Data Management + Document Owner |

## Zakres testów

### Automatyczne

Automaty powinny działać na reprezentatywnych widokach oraz stanach, ale wykrywają tylko część problemów. Pakiet release powinien zawierać:

- skan reguł dostępności dla renderowanych stron;
- kontrolę nazw dostępności, duplikatów ID, labels, landmarks i kontrastu możliwego do oceny maszynowo;
- testy komponentów dla błędów, dialogów, menus, statusów i focus restoration;
- blokadę regresji krytycznej w CI;
- zapis wersji narzędzia, przeglądarki, strony i wyniku.

### Manualne i z technologiami wspomagającymi

Minimalna macierz kwalifikacyjna:

| Tryb | Scenariusze | Dowód |
| --- | --- | --- |
| tylko klawiatura | login/MFA, capture, query, correction, signature, safety, export | nagranie lub protokół kroków i wyników |
| screen reader | NVDA/Firefox i co najmniej VoiceOver/Safari; JAWS/Chrome, jeżeli w supported matrix | wersje systemu/AT/browser, obserwacje i defects |
| zoom/reflow | 200%, 400%, 320 CSS px, portrait/landscape | screenshots i checklist |
| low vision/contrast | forced colors, high contrast, text spacing i brak color-only | pomiary i obserwacje |
| motor/cognitive | target size, brak drag-only, timing, redundant entry, consistent help/auth | scenariusze eksperckie i usability |
| real users | krytyczne zadania przez osoby reprezentujące potrzeby docelowe | zatwierdzony usability report i CAPA |

Supported matrix musi wskazywać wersje przeglądarek, systemów i technologii wspomagających. „Najnowsza przeglądarka” bez wersji i daty nie jest odtwarzalnym dowodem.

## Kryteria release

| Poziom problemu | Przykład wpływu | Decyzja |
| --- | --- | --- |
| Critical | użytkownik nie może zgłosić SAE, podpisać lub odzyskać dostępu bez pomocy | blokada release/go-live |
| High | krytyczna ścieżka nie działa z klawiaturą albo screen readerem | blokada release, chyba że istnieje zatwierdzona dostępna alternatywa i plan natychmiastowej korekty |
| Medium | utrudnienie w procesie niekrytycznym z obejściem | risk acceptance, owner i termin |
| Low | kosmetyczna lub ograniczona niespójność | backlog z okresowym przeglądem |

Wyjątek nie może być jedynie wpisem „known issue”. Musi zawierać dotknięte osoby/procesy, alternatywę, sposób komunikacji, ryzyko GCP/privacy, właściciela, termin i zatwierdzenie Accessibility Lead oraz Process Ownera.

## Deklaracja zgodności

Przed opublikowaniem twierdzenia o zgodności WCAG 2.2 AA trzeba:

1. zdefiniować zakres: domeny, aplikacje, procesy, języki, responsywne warianty i dokumenty;
2. wykonać kombinację testów automatycznych, eksperckich, manualnych i z AT;
3. objąć pełne strony i wszystkie krytyczne stany, także błędy i timeout;
4. zamknąć niezgodności albo jawnie opisać częściową zgodność zgodnie z modelem W3C;
5. wskazać datę, wersję produktu, zastosowaną metodę i ograniczenia;
6. zapewnić dostępny kanał zgłaszania problemów i SLA naprawy;
7. powtarzać audyt po istotnych zmianach i okresowo.

Obecny prawidłowy status Clinic eCRF brzmi: **engineering baseline WCAG 2.2 AA wdrożony; formalny audyt pełnego zakresu, testy AT i deklaracja zgodności pozostają do wykonania**.

## Źródła oficjalne

- [W3C: WCAG 2.2](https://www.w3.org/TR/WCAG22/)
- [W3C: How to Meet WCAG 2.2](https://www.w3.org/WAI/WCAG22/quickref/)
- [EUR-Lex: dyrektywa (UE) 2016/2102](https://eur-lex.europa.eu/eli/dir/2016/2102/oj)
- [EUR-Lex: dyrektywa (UE) 2019/882](https://eur-lex.europa.eu/eli/dir/2019/882/oj)
- [ETSI: EN 301 549 V3.2.1](https://www.etsi.org/deliver/etsi_en/301500_301599/301549/03.02.01_20/en_301549v030201a.pdf)
