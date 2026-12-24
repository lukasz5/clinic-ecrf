# Pharmacovigilance, E2B i EudraVigilance

Stan źródeł: **13 lipca 2026 r.** Ta strona opisuje techniczne wsparcie profilu B. Decyzje o seriousness, causality, expectedness, reportability i treści medycznej podejmują uprawnione osoby zgodnie z protokołem, RSI/IB, safety management plan i procedurami sponsora.

> Clinic eCRF nie jest sam przez się kwalifikowaną bazą PV ani partnerem produkcyjnym EudraVigilance. Lokalny dokument E2B lub status „queued/sent” nie jest dowodem przyjęcia przez EMA. Dowodem końcowym jest właściwe acknowledgement i uzgodnienie w kwalifikowanym procesie.

## Kanały i odpowiedzialności

[Komisja Europejska](https://health.ec.europa.eu/medicinal-products/clinical-trials/clinical-trials-regulation-eu-no-5362014_en) wskazuje, że SUSAR są raportowane przez EudraVigilance, natomiast CTIS służy m.in. do raportów okresowych i innych obowiązków CTR. System utrzymuje dwa rozdzielne procesy:

- **EudraVigilance/E2B(R3):** indywidualne raporty SUSAR jako ICSR, wraz z ACK/NACK i follow-up;
- **CTIS companion:** kalendarz, pakiet i receipt dla obowiązków CTIS, bez udawania automatycznego submission API.

| Odpowiedzialność | Rola główna | Rola kontrolna |
| --- | --- | --- |
| pierwsza rejestracja AE/SAE i terminowa eskalacja | Investigator/Site | Medical Monitor |
| sponsor awareness i triage | PV Intake | PV Lead |
| seriousness/causality/expectedness | kwalifikowany assessor medyczny | niezależny medical reviewer |
| decyzja SUSAR/reportability | Sponsor Medical/PV | Regulatory/PV checker |
| przygotowanie i transmisja ICSR | PV Operations z grantem `PV_TRANSMIT` | PV QA/Reconciliation |
| utrzymanie połączenia EV i terminologii | EV Gateway Owner | IT QA/PV System Owner |

## Terminy CTR

Zgodnie z załącznikiem III [rozporządzenia (UE) nr 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj):

- śmiertelny lub zagrażający życiu SUSAR zgłasza się możliwie szybko, nie później niż w 7 dni od uzyskania przez sponsora wiedzy; istotny follow-up przekazuje się w dodatkowych 8 dniach;
- pozostałe SUSAR zgłasza się możliwie szybko, nie później niż w 15 dni;
- brak pełnych danych początkowych nie powinien blokować terminowego initial report, jeżeli spełnione są minimalne kryteria; nowe informacje są follow-upem.

Zegar liczony jest od udokumentowanego **sponsor awareness**, nie od momentu wprowadzenia rekordu do systemu. Lokalne SLA ośrodka, np. SAE w 24 godziny, wspiera dotrzymanie terminu sponsora, ale nie zastępuje przepisu.

| Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| jednoznaczny czas awareness | immutable awareness event, actor i czas UTC | SOP intake, test stref czasowych i eskalacji po godzinach | **wdrożone technicznie; SOP otwarte** | PV Intake Lead |
| poprawny deadline 7+8/15 dni | wersjonowana deadline policy, due date, overdue escalation i worklist | testy graniczne, weekend/holiday policy i zatwierdzenie PV | **wdrożone; reguły per study/jurisdiction** | PV System Owner |
| initial/follow-up tworzą historię | immutable case versions i powiązane follow-ups | case narrative review i reconciliation | **wdrożone technicznie** | PV Case Processor |
| oceny są niezależne i rozliczalne | osobne assessment investigator/sponsor oraz medical review | delegation, training i medical governance | **workflow wdrożony; kompetencje zewnętrzne** | Medical Monitor |

## E2B(R3)

EMA podaje, że użycie ISO ICSR opartego na ICH E2B(R3) jest obowiązkowe dla raportowania do EudraVigilance od 30 czerwca 2022 r.; system nie przyjmuje już komunikatów E2B(R2). Aktualne zasady, terminologie i materiały utrzymuje strona [EudraVigilance: electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting).

Zgodność techniczna wymaga jednocześnie:

1. poprawnego XML i schematu dla bieżącej wersji;
2. zgodności z ICH E2B(R3) i EU ICSR Implementation Guide;
3. przejścia aktualnych EudraVigilance validation/business rules;
4. właściwych, licencjonowanych i wersjonowanych terminologii, m.in. MedDRA oraz EDQM/RMS;
5. spójnej identyfikacji message, sender, receiver, study, product i case;
6. obsługi initial, follow-up, correction/nullification oraz attachments zgodnie z procesem;
7. pozytywnego ACK i biznesowego reconciliation.

Lokalny builder Clinic eCRF zapewnia kontrolowany **draft strukturalny** i nie może być nazywany pełną zgodnością E2B(R3), dopóki nie przejdzie oficjalnych walidatorów, business rules, golden cases i testów EMA w konfiguracji sponsora.

## Przepływ transmisji

```text
AE/SAE intake
  → sponsor awareness
  → medical assessments
  → finalizacja wersji safety case
  → draft E2B(R3) + walidacje lokalne
  → maker-checker approval
  → podpisany transactional outbox
  → kwalifikowany adapter EV Gateway/EVPOST
  → ACK/NACK
  → reconciliation i zamknięcie lub poprawa/follow-up
```

| Etap | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| source case | safety v2, immutable versions, seriousness criteria i assessments | source verification, duplicate search i medical review | **wdrożone technicznie** | PV Case Processor |
| dokument ICSR | deterministyczny builder, message ID, payload hash i zachowana wersja | oficjalne XSD/business rules, golden cases i approved mapping spec | **draft wdrożony; pełna kwalifikacja otwarta** | PV System Owner + CSV |
| approval | role/grant, training expiry, maker-checker i re-auth | access matrix, training records i negative tests | **wdrożone technicznie; dowody organizacyjne otwarte** | PV Operations Lead |
| wysyłka | HMAC-signed outbox, nonce/timestamp, lease, retry, idempotency i DLQ | qualified adapter, TLS/certyfikaty, EMA test evidence i runbook | **kontrakt wdrożony; EV adapter zewnętrzny** | Integration Owner |
| potwierdzenie | podpisany ACK/NACK callback, replay protection i correlation | ACK test pack, exception handling i evidence retention | **mechanizm wdrożony; test z EMA otwarty** | Integration + PV Ops |
| reconciliation | line items case/message/ACK, discrepancy owner i closure evidence | dzienne/okresowe reconciliation, second-person review i deviation/CAPA | **workflow wdrożony; eksploatacja otwarta** | PV Reconciliation Owner |

## Rejestracja i kwalifikacja EudraVigilance

Przed produkcyjnym raportowaniem sponsor powinien:

- zarejestrować organizację i wymagane role zgodnie z [instrukcją EMA](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-how-register);
- wybrać EVWEB, EVPOST albo Gateway zgodnie z wolumenem i architekturą;
- ukończyć wymagane szkolenia/knowledge evaluation dla właściwych użytkowników;
- przeprowadzić wymagane testy transmisji w środowisku testowym EMA, szczególnie dla nowego partnera lub istotnej zmiany;
- zatwierdzić EU ICSR mapping, terminologie, certyfikaty, rotację kluczy, zegary i monitoring;
- wykonać pozytywne i negatywne przypadki: initial, follow-up, duplicate, nullification, NACK, timeout, retry, kolejność komunikatów i awarię adaptera;
- podpisać raport kwalifikacji oraz procedurę przejścia na kanał awaryjny.

## Niedostępność i kanał awaryjny

EMA publikuje na stronie electronic reporting zasady postępowania przy niedostępności EudraVigilance. Clinic eCRF powinien zachować:

- czas pierwszej próby i wszystkie ponowienia;
- komunikat o awarii, źródło statusu EMA i decyzję operatora;
- niezmieniony payload albo kontrolowaną nową wersję;
- moment przywrócenia usługi i wysyłki;
- ACK oraz ocenę compliance clock;
- deviation/CAPA, jeśli termin mógł zostać naruszony.

Nie wolno ręcznie oznaczyć raportu jako „przyjęty” bez receipt. Manual override może jedynie zapisać rzeczywisty dowód z innego zatwierdzonego kanału i wymaga niezależnej weryfikacji.

## Go-live PV/E2B

Go-live profilu B z automatyczną transmisją jest zabroniony bez:

- zatwierdzonego Safety Management Plan i RSI/IB;
- aktywnych, przeszkolonych osób i całodobowej eskalacji;
- oficjalnej rejestracji organizacji oraz partnera EDI;
- zwalidowanego mappingu i terminologii;
- testów EMA/gateway i podpisanego raportu kwalifikacji;
- testów zegarów, duplicate/follow-up/NACK/retry/DLQ;
- reconciliation SOP i udanego end-to-end dry run;
- planu awaryjnego oraz monitoringu overdue/ACK backlog;
- study-specific UAT i zatwierdzonego Validation Summary Report.

## Źródła oficjalne

- [EUR-Lex: CTR 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj)
- [Komisja Europejska: CTR i safety reporting](https://health.ec.europa.eu/medicinal-products/clinical-trials/clinical-trials-regulation-eu-no-5362014_en)
- [EMA: EudraVigilance](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance)
- [EMA: electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting)
- [EMA: training and support](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-training-support)
- [EMA: change management i wymaganie testów](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/change-management-eudravigilance-system)
