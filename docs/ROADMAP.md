# Roadmapa Clinic StrefaAnkiet eCRF

Stan: 13 lipca 2026 r. Roadmapa zakłada produkt SaaS dla sponsorów/CRO i ośrodków
w UE. Terminy są warunkowymi estymacjami dla stałego zespołu: product owner z
doświadczeniem clinical data management, 2–3 backend, 2 frontend/mobile, QA
automation, CSV/QA, DevSecOps oraz konsultanci: data manager, monitor/CRA,
safety/PV, regulatory i DPO. Zegar etapu zatrzymuje się na oczekiwaniu na decyzje
etyczne/regulacyjne, vendorów, licencje, środowiska, UAT i zewnętrzne dowody.

## Zasada produktu

Clinic nie jest „ankietą z pacjentem”. To osobny bounded context:

```mermaid
flowchart LR
    Core["StrefaAnkiet Core\norganizacje, billing, OIDC"] -->|"OIDC + versioned API"| Clinic["Clinic eCRF\nstudy, site, subject, visit, CRF"]
    Studio["Survey Studio patterns\nmetadata UX"] -->|"versioned contract, no shared DB"| Clinic
    Hospital["HIS/LIS/EHR"] --> Gate["Integrator Gate\nHL7 MLLP / FHIR / quarantine"] --> Review["Mapping + human review"] --> Clinic
    Clinic --> Safety["Safety database / E2B(R3)"]
    Clinic --> CTIS["CTIS companion\ncalendar + evidence, not unofficial submission"]
```

Własność danych, audyt, konfiguracja badania, wersje formularzy i role pozostają
w repo/runtime Clinic. Wspólne usługi są integrowane kontraktem, nigdy zapytaniem
do bazy drugiego produktu.

## Stan wdrożony — Functional Core 0.5.1

Kod w repo realizuje działający pion:

`study → site → subject → consent → enrollment → visit → published CRF → data
entry → edit check → query → completion → e-signature → lock → audit verification`.

Wdrożone są także: tenant/site RBAC, pseudonimizacja, szyfrowanie pól klinicznych,
release badania i aktywacja ośrodka, delegacje/training, MFA/reset, zatwierdzane ICF,
eligibility, harmonogram wizyt, schema-driven UI, SDV/SDR, controlled unlock/re-sign,
database lock/unlock/close, kontrolowane eksporty/certified copy, readiness,
backup/restore, production preflight, HMAC/replay-safe integration staging,
AI fail-closed config, testy SQLite/PostgreSQL i CI. Fala 0.3 dodała amendment
Draft/Test/UAT/Production, re-consent, deviations, soft freeze, access review,
FHIR/HL7 v2 staging z wersjonowanym mappingiem i human reconciliation, ODM 1.3.2,
retencję/legal hold/WORM checkpoint, fail-closed kontrakty infrastruktury i DR.
Fala 0.4 dodała CRF v2 i pełny lifecycle query, zatwierdzany study-build, rejestr
terminologii/coding, eConsent/ePRO evidence staging, CTIS companion i emergency
unblinding oraz CIP/PSP i manual authority evidence spine dla MDR/IVDR. Fala 0.5
dodała CRF v3/repeating groups/rule ledger, twarde build binding, visit expectations,
consent/signature v2, closeout/reconstruction, safety v2/SUSAR/E2B outbox, PV v2,
signed randomization schedule i IMP supply, C/D execution/device/safety/CAPA/lab/QC/
source/analysis, wspólny RBM oraz kontrolowane AI.
Fala 0.5.1 dodała wersjonowane purpose-specific privacy rules, typowany DSAR,
purpose-aware processing restriction, idempotentne akcje i rozdzielenie
artifact-ready/delivery ACK, itemized disposition, breach/72 h wraz z art. 34(3)
oraz podpisany privacy-host outbox. Utwardziła profile/build/access-grant trust
roots, udostępniła allowlistowane worklisty B/C/D z rozdzieleniem
blinded/unblinded i wprowadziła deterministyczny `clinic-reconstruction.v2` dla
profili A/B/C/D/MIXED. Profile B/C/D nadal są warunkowe:
kod nie zastępuje oficjalnego E2B/EV QAT, study-specific statistical/PV validation
ani kwalifikacji MDR/IVDR/LIS/authority.

Aktualne rozróżnienie profili A/B/C/D, zamknięte elementy i kolejność następnych
fal zawiera [roadmapa funkcjonalnej gotowości produkcyjnej](ROADMAP_FUNCTIONAL_PRODUCTION.md).
Docelowy harmonogram każdego profilu zawiera [roadmapa A/B/C/D/MIXED](ROADMAP_ALL_PROFILES.md).

To **nie zamyka** walidacji produktu ani badania. Poniższe etapy są nadal wymagane.

## Etap 1 — Walidacja i utwardzenie profilu A (estymacja 4–8 tygodni + dostawcy)

Cel: wąsko zdefiniowany pilot w profilu A (obserwacyjny/nieinterwencyjny) w UAT,
a po formalnym potwierdzeniu intended purpose i wszystkich bramek — produkcyjny.
Profile B/C/D wymagają własnej analizy i walidacji modułów warunkowych. Poniższa
lista jest zakresem walidacji i rozbudowy, nie listą funkcji całkowicie nieobecnych:

### Study build i metadata release

- protocol versions/amendments są wdrożone; dodać wersjonowane kraje, ramiona,
  kohorty, endpointy i milestone'y do pełnego study design;
- visit schedule, windows, unscheduled/repeating events i expectations są wdrożone;
- `clinic-crf.v3` ma partial dates, missing reasons, branching, repeating groups,
  calculations i wersjonowany rule execution ledger; study-specific edit checks
  nadal wymagają zatwierdzenia i testów;
- środowiska Draft/Test/UAT/Production i study-build hash są wdrożone; dodać
  formalną promocję zatwierdzonego pakietu jako obowiązkową release gate;
- diff amendmentu i impact analysis dla już zebranych danych;
- annotated CRF, data dictionary i wersjonowany edit-check specification;
- migracja instancji tylko przez zatwierdzony plan, bez zmiany historycznego snapshotu.

### Data management i monitoring

- field-level audit viewer oraz eksport old/new/reason/source/actor/timezone;
- query lifecycle reopen/close/priority/assignment/escalation i event hash-chain jest
  wdrożony; dodać pełne aging/SLA metrics, alert outbox i operacyjny dashboard;
- SDV/SDR per pole/form/visit; korekta danych unieważnia właściwy seal;
- missing/overdue forms, discrepancy dashboard, protocol deviations;
- soft freeze, hard lock, controlled unlock/relock z maker-checker i podpisem;
- certified copy dla badacza i kompletnego uczestnika;
- eksport danych, metadanych, queries i audytu do CSV/JSON/CDISC ODM.

### Access i operacje

- pełne role sponsor/CRO/country/site, PI, coordinator, CRA, medical monitor, DM,
  statistician, pharmacist/unblinded, safety i auditor;
- delegation log, training expiry, access recertification, MFA i OIDC;
- ograniczenia blinding/unblinding jako osobna strefa bezpieczeństwa;
- session controls, emergency access, break-glass i kwartalne access reviews;
- lokalizacja danych EOG, backupy off-site, restore test, DR i plan exit.

### Bramka wyjścia etapu 1

- zatwierdzone URS/FS/DS, risk assessment i traceability matrix;
- IQ/OQ/PQ/UAT bez otwartych defektów krytycznych/wysokich;
- test kompletnego eksportu i odczytu bez systemu produkcyjnego;
- pentest, test restore/DR i mock inspection jednego uczestnika;
- QMS/SOP, DPIA, DPA/SLA, szkolenia i kwalifikacja dostawców;
- podpisany Validation Summary Report, formalny release approval i revalidation
  po zmianie funkcji krytycznej;
- odrębne go/no-go dla systemu, badania i każdego ośrodka, podpisane przez właściwe
  role sponsora/CRO, QA, regulatory, DPO i ownerów.

## Etap 2 — Kwalifikacja Safety, lab, coding i interoperacyjności (12–18 tygodni)

Kod 0.5 zawiera safety v2, SUSAR/E2B outbox, PV reconciliation v2, CTIS companion,
IMP/RTSM, C/D execution/safety/lab, coding registry oraz FHIR/HL7/participant
evidence staging i reconciliation.
Etap obejmuje doprowadzenie ich do oficjalnej walidacji profilu, terminology,
zewnętrznych gatewayów i study-specific UAT.

### Safety/PV

- safety v2 i wersje/assessment/medical review są wdrożone; zwalidować ich
  study-specific zakres, słowniki i governance medyczną;
- zegar SAE do sponsora (operacyjny cel 24 h), eskalacje i dyżury;
- SUSAR: 7 dni dla fatal/life-threatening + 8 dni na komplet follow-up oraz
  15 dni dla pozostałych; monitorowane ACK/NACK, retry i eskalacja;
- serious breach do 7 dni, unexpected event wpływający na benefit-risk do 15 dni
  oraz urgent safety measures do 7 dni — gdy profil badania tego wymaga;
- deduplikacja i reconciliation EDC–safety database;
- MedDRA (po zakupie właściwej licencji), WHODrug i wersjonowane coding decisions;
- eksport/adapter E2B(R3), ACK/NACK/retry i zwalidowany dry run EudraVigilance;
- raporty DSUR/ASR tylko jako kontrolowane wejścia, nie autonomiczne zgłoszenia.

### Integrator Gate i laboratoria

- osobna usługa gateway dla HL7 v2 MLLP i FHIR R4/SMART-on-FHIR;
- `Observation`, `DiagnosticReport`, `Specimen`, `MedicationAdministration`;
- wersjonowane mapowania LOINC/UCUM/SNOMED CT/ICD i jawne transformacje jednostek;
- provenance: system źródłowy, author, event time, receive time, message/profile version,
  mapping version, payload hash, reviewer i decyzja accept/reject;
- idempotency, ACK/NACK, retry, DLQ/quarantine, reconciliation i golden datasets;
- automatyczny prefill wyłącznie do stanu „source pending review”; nigdy nadpisanie
  podpisanych/zablokowanych danych.

### Bramka wyjścia etapu 2

- zwalidowany Interface Control Document dla każdego systemu szpitalnego;
- testy jednostek, zakresów, stref czasowych, duplikatów i utraty komunikatu;
- scenariusze wszystkich właściwych zegarów safety, follow-up, ACK/NACK/retry,
  reconciliation i eskalacji;
- licencje słowników oraz potwierdzone role EV/organizacji;
- formalne PV UAT, revalidation/impact assessment, podpisany Validation Summary
  Report i release approval modułu oraz każdego interfejsu.

## Etap 3 — eClinical Suite (16–24 tygodnie, moduły opcjonalne)

RTSM 0.5 importuje podpisany schedule statystyka, atomowo konsumuje sloty, obsługuje
kit/IMP supply oraz awaryjne odślepienie ze step-up i retrospektywnym review. Nie
jest autonomicznym silnikiem randomizacji/minimization ani forecastingiem; plan i
test vectors muszą zostać niezależnie zatwierdzone dla badania.

- ePRO/eCOA: HMAC evidence gateway, offline/late rules i schema validation są
  wdrożone; dodać portal/aplikację, reminder privacy, accessibility i device accountability;
- eConsent: evidence gateway i document/identity/signature hashes są wdrożone;
  dodać multimedia, quiz UI, LAR/minors, re-consent ceremony i ocenę wymagań
  podpisu dla każdego kraju/ethics committee;
- RTSM/IRT: zwalidować signed schedule, strata/bloki, failure/concurrency,
  allocation concealment, emergency unblinding i IMP reconciliation; forecasting
  i automatyczny resupply pozostają rozszerzeniem;
- eTMF connector i filing plan; nie próbować zastąpić pełnego eTMF pojedynczym folderem;
- CTIS companion ma zegary, maker-checker, package i manual receipt; dodać
  EU Trial Number validation, redaction UI, alerts i formalny CTIS dry run;
- central/risk-based monitoring ma KRI/QTL, site/study snapshots, findings i CAPA;
  dodać zaawansowane trendy/alert routing oraz study-specific thresholds;
- biospecimens, imaging/DICOM gateway i device/wearables connectors.

Każdy moduł ma własny intended purpose i ocenę regulacyjną. Randomizacja, dosing,
unblinding, safety i diagnostyczne rekomendacje są funkcjami najwyższego ryzyka.

### Bramka wyjścia etapu 3

- oddzielne URS/risk assessment/traceability i formalna klasyfikacja każdego modułu;
- niezależne testy statystyczne RTSM, drill unblinding i testy failure/concurrency;
- country/ethics assessment eConsent, usability/accessibility i identity evidence;
- modułowe IQ/OQ/PQ/UAT, Validation Summary Report, release approval oraz test
  wyłączenia modułu bez naruszenia rdzenia EDC.

## Etap 4 — CDISC, analityka i kontrolowane AI (ciągły)

### Standardy i eksport

- CDASH-aligned library z udokumentowanym odstępstwem od standardu;
- ODM-XML import/export, Define-XML i pipeline SDTM/ADaM;
- SAS/R/Python workspace na pseudonimizowanych snapshotach read-only;
- lineage od pola CRF przez mapping do SDTM/ADaM i tabel CSR;
- kompletna archival package z metadanymi, checksums i viewerem offline.

### AI — tylko jako współpracownik

1. protocol → draft CRF i draft visit schedule;
2. linting formularzy, suggested edit checks i wykrywanie kolizji amendmentu;
3. draft queries i priorytetyzacja bez automatycznego wysłania/zamknięcia;
4. coding suggestions z obowiązkową decyzją kodera;
5. anomaly/site-risk triage dla monitora;
6. draft narracji safety bez autonomicznej causality/expectedness.

Każda funkcja AI ma: intended purpose, classification memo, approved data profile,
DLP, no-store/region policy, model+version, prompt hash, output, confidence, reviewer,
accept/reject/override, validation dataset, drift threshold, kill switch i rollback.

AI nigdy samodzielnie nie: kwalifikuje uczestnika, randomizuje, zmienia dawki,
odślepia, ocenia SAE, zmienia dane źródłowe ani zamyka query.

### Bramka wydania etapu 4

- round-trip i lineage testy eksportów standardowych oraz niezależny archival viewer;
- dla każdego AI use case: classification memo, zatwierdzony profil danych,
  walidacyjny dataset, security/DLP/red-team, human-factors, drift/kill-switch test;
- shadow mode, udokumentowana decyzja człowieka i osobny Validation Summary Report;
- formalne go/no-go bez rozszerzania intended purpose przez samą zmianę modelu.

## Priorytety funkcjonalne

| Priorytet | Funkcja | Uzasadnienie |
|---|---|---|
| P0 | audit, reason for change, immutable metadata, RBAC/site scope | integralność i prawa uczestnika |
| P0 | consent/reconsent, source ownership, certified copy | odpowiedzialność badacza |
| P0 | queries, SDV/SDR, freeze/lock/unlock, exports | podstawowy data management |
| P0 warunkowy | SAE/PV, randomizacja/RTSM, blinding | zależy od protokołu, krytyczne dla safety |
| P1 | HL7/FHIR/lab, coding, CDISC ODM | interoperacyjność i jakość danych |
| P1 | ePRO/eConsent/offline | badania zdecentralizowane |
| P1 | CTIS/eTMF companions | regulatory operations |
| P2 | AI-assisted build/query/coding | efektywność po ustabilizowaniu kontroli |
| P2 | forecasting i zaawansowane RBM | wartość operacyjna po uzyskaniu danych |

## Model komercyjny i wdrożeniowy

- jeden control plane, izolacja tenant/study/site i możliwość dedicated deployment;
- konfiguracja konkretnego badania jest osobnym, podpisanym artefaktem walidowanym;
- EU-region hosting, per-tenant encryption strategy i osobny identity vault po stronie site;
- podstawowy EDC + płatne moduły Safety, RTSM, ePRO/eConsent, Integrator Gate i CDISC;
- usługowy pakiet study build/UAT/validation podobnie jak dojrzałe CRO — klient kupuje
  nie tylko licencję, lecz kontrolowany proces uruchomienia badania;
- SLA, named data owner, 24/7 safety escalation tylko po zbudowaniu odpowiedniej organizacji.

## Otwarta lista bramek zewnętrznych

- opinia prawna i regulacyjna dla intended purpose oraz krajów badania;
- ISO 27001 lub równoważny ISMS; docelowo ISO 27701, rozważenie ISO 13485 tylko dla MDSW;
- QA/QMS, SOP, CAPA, vendor management i szkolenia;
- DPIA, ROPA, role administrator/processor/joint controller, SCC/TIA gdy potrzebne;
- rzeczywista infrastruktura EOG, secrets/KMS/HSM, WAF, SIEM, SOC i on-call;
- kwalifikacja dostawców AI/chmury/mail/SMS oraz DPA/subprocessors;
- MedDRA/WHODrug/SNOMED CT i inne licencje zależnie od rynku;
- EudraVigilance/CTIS credentials oraz testy kanałów;
- kwalifikacja HL7 mappingu dla każdego HIS/LIS;
- protokół UAT i formalna akceptacja każdej konfiguracji badania;
- cybertesty, restore/DR, obciążenie, chaos/failover i mock inspection.

Żadna z tych bramek nie może być oznaczona jako „done” wyłącznie na podstawie kodu.
