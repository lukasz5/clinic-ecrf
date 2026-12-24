# Roadmapa techniczna wszystkich profili Clinic eCRF

Stan: 13 lipca 2026 r. Dokument opisuje kandydat wydania `0.5.1`, docelową architekturę
profili A/B/C/D/MIXED i kolejność dalszej pracy. „Wdrożone technicznie” oznacza
kod, migrację, kontrolę dostępu i test automatyczny. Nie oznacza automatycznie
zgodności prawnej ani dopuszczenia do konkretnego badania.

## Decyzja produktowa

Clinic pozostaje oddzielnym bounded contextem na bazie StrefaAnkiet. Współdzieli
wzorce metadanych, AI oraz docelowo OIDC i billing, ale nie współdzieli tabel
klinicznych. Profil badania jest wersjonowany i aktywowany niezależnie. `MIXED`
łączy wymagane moduły, ale nie osłabia żadnej z ich bram.

```mermaid
flowchart LR
    Core["StrefaAnkiet Core\nOIDC, organizacje, billing"] --> Clinic["Clinic eCRF\nProfile A common EDC"]
    Clinic --> B["Profile B\nCTR, PV, E2B, RTSM"]
    Clinic --> C["Profile C\nMDR, CIP, device evidence"]
    Clinic --> D["Profile D\nIVDR, PSP, specimen and lab evidence"]
    HIS["HIS / LIS / EHR"] --> Gate["Integrator Gate / HL7 / FHIR staging"] --> Clinic
    Part["Qualified participant client"] --> Pgw["eConsent/ePRO evidence gateway"] --> Clinic
    B --> ExtB["EV / CTIS / PV vendors\nexternal qualification"]
    C --> ExtC["NCA / EUDAMED process\nmanual or qualified adapter"]
    D --> ExtD["NCA / EUDAMED / LIS\nmanual or qualified adapter"]
```

## Stan techniczny 0.5.1

| Obszar | Wdrożone w repo | Granica pozostająca poza repo |
|---|---|---|
| Wspólny EDC / profil A | `clinic-crf.v3` z repeating groups, stabilnym UUID/revision/tombstone; bezpieczne calculations i reguły field/form/cross-form z immutable execution ledger; expected/missing/overdue forms, scheduled/repeating/unscheduled visits; build-scoped ICF, re-consent, e-signature v2, closeout maker-checker; deterministyczny `clinic-reconstruction.v2` z pełnymi jawnymi zasobami A/B/C/D/MIXED, UUID refs, content-addressed objects, verifierem i staging restore planem; query, deviations, freeze/lock/unlock, ODM, WORM i access review | study-specific CSV/UAT, pełny annotated CRF/data dictionary generator, kwalifikowany participant client, KMS envelope dla odślepionego dodatku oraz formalna inspekcja |
| Study build | kanoniczny manifest formularzy, wizyt, ICF, mapowań, retencji i profilu; SHA-256; niezależne zatwierdzenie; append-only activation; twarde powiązanie visit/form/consent/signature/export z buildem i kontrolowany plan bindingu danych historycznych | formalny podpis QA, URS/RTM/UAT i zatwierdzenie konfiguracji każdego badania |
| Coding | rejestr wersji MedDRA/WHODrug/LOINC/SNOMED/ICD/UCUM, hash zawartości i dowód licencji; szyfrowany verbatim term; maker-checker coding decision | licencjonowana zawartość słowników, kwalifikowany adapter lookup, medical coding SOP i golden dataset |
| eConsent/ePRO | HMAC, nonce, idempotencja, zaszyfrowana koperta, hash, czas/device/offline/late-entry, schema validation, identity quarantine i human review; brak automatycznej aktywacji zgody lub zapisu CRF | participant portal/app, identity proofing, podpis właściwy dla kraju/ethics, offline sync/usability/WCAG i kwalifikacja dostawcy |
| Profil B / CTR | canonical safety v2; odrębne assessment investigator/sponsor i medical review; SUSAR snapshot i zegary 7+8/15; lokalny E2B draft z transakcyjnym outbox/HMAC/lease/retry/DLQ/ACK; PV reconciliation v2; podpisany schedule statystyka i atomowa alokacja; IMP product/batch/QP/shipment/quarantine/accountability/reconciliation; CTIS/DSUR evidence package | oficjalny E2B(R3) XSD/business rules/terminologie, EV XCOMP/QAT/gateway, CTIS operator i credentials oraz study-specific statistical/PV validation |
| Profil C / MDR | zatwierdzony CIP/build execution release; fizyczne jednostki urządzeń i hash-chain; AE/ADE/SAE/SADE/USADE/device deficiency/new finding; odrębne oceny, reportability deadline snapshot, root cause/CAPA/actions/effectiveness i manual authority receipt ledger | country-specific regulatory assessment, merytoryczna akceptacja CIP i kwalifikowany kanał authority/EUDAMED |
| Profil D / IVDR | zatwierdzony PSP/build execution release; specimen parent/aliquot/volume/custody; assay, analyzer, lab run, QC i niezależny override; kontrolowane manualne lub uwierzytelnione LIS source staging; endpoint analysis/report snapshot i lineage | kwalifikacja LIS/mapowań, country-specific assessment, merytoryczna akceptacja PSP i kanał authority |
| Monitoring | wersjonowany plan RBM/SDV/SDR, KRI/QTL snapshots dla A/B/C/D, site/study scope, findings, response, niezależna weryfikacja, CAPA i effectiveness close; PostgreSQL lifecycle/hash/scope controls | zatwierdzony monitoring plan konkretnego badania, progi, ownerzy i operacyjny review cadence |
| Kontrolowane AI | per-use-case model/prompt/dataset release, globalny i lokalny kill switch, podstawowy policy/pattern DLP, HMAC request/response, wymuszona polityka `zero_retention`/`no_store`, encrypted payload at rest, append-only event chain i independent review; brak autonomous clinical mutation | niezależna walidacja detekcji identyfikatorów, atestacja retencji i kwalifikacja brokera/modelu, klasyfikacja AI Act/MDR/IVDR, validated dataset, drift/red-team i formalne release per use case |
| Prywatność/GDPR | wersjonowana polityka badania z dokładnymi tuple art. 6/9/purpose/record class/recipient/transfer; maker-checker; typowany subject i study-scoped staff DSAR; idempotentne action receipts; artifact-ready → signed delivery ACK; itemized disposition plan per record class/legal hold; purpose-aware restriction obejmująca capture/review/AI/coding/RBM/IVDR/export; termin miesiąca z kontrolowanym przedłużeniem; incydent, zegar 72 h, art. 34(3)(a–c) maker-checker/public communication i runtime allowlist privacy host | DPIA/ROPA, controller/processor map, DPA/SCC/TIA, identity proofing, decyzje DPO/prawne, ćwiczenie breach i formalna kwalifikacja privacy host |
| Trust roots i dostęp | profil wyłącznie draft→niezależna aktywacja; kanoniczny feature manifest; aktywne operacje wymagają bieżącej globalnej delegacji, szkolenia i access review; study-build maker-checker; grant request/approve/revoke/renew/supersede/expire z event chain; osobny scope `imp.supply` | zatwierdzona macierz ról, identity provider/OIDC, operacyjna recertyfikacja i study-specific negative authorization UAT |
| Worklisty B/C/D | jawny allowlist bezpiecznych read models, tenant/study/site scope, osobne uprawnienia blinded/unblinded, brak arm/allocation/source payload; katalog, lista, detail i UI operacyjne | study-specific ownerzy/SLA, bulk-review UX, alert routing i kwalifikowane procedury operacyjne |
| Operacje | fail-closed preflight HA/KMS/WAF/SIEM/SMTP/on-call/E2B/Ed25519, obowiązkowy przed startem web jednorazowy gate Docker Compose V2 z wymuszonym świeżym audit-chain sweep, dedykowany fail-closed S3 archive adapter, zaszyfrowane backupy, zewnętrzny WORM receipt, DR evidence/RPO/RTO, krytyczne backlogi blokujące readiness, DB-verified audit storage-chain v2, k6 i WCAG baseline | równoważny gate i blue/green cutover dla docelowego orkiestratora, rzeczywiści dostawcy, infrastruktura wielowęzłowa, SOC/on-call, pentest, audyt WCAG, wykonany restore/failover i podpisane dowody |

## Wykonana fala 0.5–0.5.1

1. Common EDC/Profile A: CRF v3, build binding, visit expectations, effective
   consent gate, e-signature v2, closeout i odtwarzalność.
2. Profile B: safety v2, SUSAR/E2B outbox, PV reconciliation v2, signed
   randomization schedule oraz pełny techniczny IMP ledger.
3. Profile C/D: execution release, device/safety/CAPA oraz specimen/lab/QC/source/
   analysis lineage.
4. Wspólne RBM i kontrolowane AI z human oversight.
5. Testy lifecycle i bezpośrednich prób obejścia kontroli dla krytycznych ścieżek
   PostgreSQL oraz nowych ledgerów SQLite/PostgreSQL; produkcyjnym silnikiem pozostaje
   wyłącznie PostgreSQL, a pełny parytet historycznych constraintów SQLite pozostaje
   technicznym backlogiem testowym.
6. Prywatność/GDPR, trust roots oraz bezpieczne operacyjne worklisty profili B/C/D.

## Kolejność dalszego wdrożenia po 0.5.1

Estymacje zakładają stały zespół: product/clinical data lead, 2–3 backend,
2 frontend/mobile, QA automation, CSV/QA, DevSecOps oraz dostępnych ekspertów PV,
regulatory, statystyka, MDR/IVDR i DPO. Czas oczekiwania na licencje, vendorów,
organy, ethics i UAT nie mieści się w czasie implementacji.

### Fala 0.5.2 — stabilizacja i operacyjny UX, 1–3 tygodnie

1. Zamrozić kontrakty `clinic-crf.v3`, safety v2, execution release, RBM i AI
   broker; opublikować OpenAPI i wersjonowane przykłady payloadów.
2. Rozszerzyć istniejące allowlistowane worklisty B/C/D o monitoring alertów,
   bulk-safe review i study-specific navigation bez ujawniania zaślepienia.
3. Wykonać race/soak i pełny backup/restore/archival reconstruction na docelowym
   PostgreSQL oraz performance envelope dla krytycznych ścieżek zapisu.
4. Uzupełnić SIEM alert routing, webhook/SMTP delivery receipts, rate-limit/DoS,
   threat model, przegląd kryptografii i pełną negative authorization matrix.
5. Domknąć semantyczny test parity historycznych triggerów/constraintów SQLite wobec
   produkcyjnego PostgreSQL, bez deklarowania SQLite jako wspieranego runtime produkcyjnego.

### Fala 0.6 — standardy i interoperacyjność, 3–8 tygodni plus partnerzy

- pełny ODM import staging/round-trip, Define-XML i traceable CDASH/SDTM/ADaM;
- partner-specific HL7 v2 MLLP/FHIR profile/terminology validators i golden sets;
- qualified participant client albo stabilny kontrakt z zewnętrznym eConsent/ePRO;
- DICOM/wearables oraz pseudonimizowane read-only analysis snapshots;
- CTMS/eTMF connectors z filing/receipt, bez udawania pełnego eTMF w Clinic.

### Fala 0.6B — kwalifikacja kanałów profilu B, 4–12 tygodni plus vendorzy

1. Canonical ICSR → kwalifikowany E2B validator/terminology/gateway. Capability
   zachowuje `external_xsd_and_business_rule_validation=false` oraz
   `eudravigilance_gateway=false` do zaliczenia partner validation i QAT.
2. Zweryfikować MedDRA/WHODrug/EDQM oraz maskowanie danych w ICSR.
3. Zwalidować signed schedule/statistical test vectors, blind-break drill i IMP
   reconciliation na konfiguracji konkretnego badania; AI nie uczestniczy w allocation.
4. Wykonać PV database reconciliation, CTIS/DSUR dry run i 24/7 alert routing.

Oficjalne raportowanie E2B wymaga ICH E2B(R3), właściwych terminologii oraz
development validation i QAT opisanych przez
[EMA EudraVigilance electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting).
SUSAR pozostaje raportowany do EudraVigilance, a annual safety report przez CTIS,
zgodnie z [informacją Komisji o CTR](https://health.ec.europa.eu/medicinal-products/clinical-trials/clinical-trials-regulation-eu-no-5362014_en).

### Fala 0.6C — kwalifikacja profilu C MDR, 3–8 tygodni

- zatwierdzić country rules, CIP i endpointy oraz ich powiązanie z buildem;
- wykonać safety/reportability/CAPA/UDI accountability UAT i failure drills;
- country rules jako zatwierdzana konfiguracja, nie autonomiczny „silnik prawa”;
- zakwalifikować authority/EUDAMED/manual evidence process i raport publikacyjny.

Podstawę bieżącej kwalifikacji stanowią m.in.
[MDCG 2024-3 — Clinical Investigation Plan](https://health.ec.europa.eu/latest-updates/mdcg-2024-3-guidance-content-clinical-investigation-plan-clinical-investigations-medical-devices-2024-03-12_en),
[MDCG 2024-15 — publication of clinical investigation reports](https://health.ec.europa.eu/latest-updates/mdcg-2024-15-guidance-publication-clinical-investigation-reports-and-their-summaries-absence-eudamed-2024-12-02_en)
oraz aktualny indeks [MDCG guidance](https://health.ec.europa.eu/medical-devices-sector/new-regulations/guidance-mdcg-endorsed-documents-and-other-guidance_en).

### Fala 0.6D — kwalifikacja profilu D IVDR, 3–8 tygodni

- zatwierdzić PSP, endpoints, assay/QC acceptance i invalid/indeterminate rules;
- zakwalifikować LIS, mapowania, units oraz golden dataset/duplicate/loss/retry;
- wykonać specimen/aliquot/volume/custody i analysis snapshot round-trip;
- zakwalifikować safety oraz authority/report process per jurysdykcja.

Aktualnym punktem odniesienia jest
[MDCG 2024-4 — IVDR safety reporting](https://health.ec.europa.eu/latest-updates/mdcg-2024-4-safety-reporting-performance-studies-vitro-diagnostic-medical-devices-under-regulation-2024-04-15_en)
oraz strona Komisji
[clinical investigations and performance studies](https://health.ec.europa.eu/medical-devices-clinical-investigations-and-performance-studies_en).

### Fala 0.7 — rozszerzenia eClinical, 8–16 tygodni

- prognozowanie supply, zaawansowane adaptive RBM i cross-study analytics;
- CTMS/eTMF connectors z filing plan i receipt; Clinic nie udaje pełnego eTMF;
- CDASH library, komplet ODM import/export, Define-XML, SDTM/ADaM lineage;
- DICOM/imaging, wearables/device i biospecimen connectors;
- pseudonimizowane read-only snapshots dla SAS/R/Python;
- country/language content packs oraz pełny WCAG 2.2 AA/usability program.

## Infrastruktura równoległa — 3–6 tygodni zależnie od dostawców

- co najmniej dwa węzły app/web/worker/scheduler, HA PostgreSQL/Redis i storage;
- KMS/HSM z rotacją, WAF/TLS/DNS, SIEM/SOC i kwalifikowany SMTP;
- niezmienny backup poza klastrem, Object Lock COMPLIANCE, PITR i exit export;
- udokumentowany failover oraz restore/DR osiągający zatwierdzone RPO/RTO;
- 24/7 on-call, synthetic checks, alert routing i ćwiczenie eskalacji;
- load/soak/race na zatwierdzonym envelope, nie tylko obecność skryptu k6.

Repo dostarcza kontrakty i fail-closed preflight. Nie dostarcza fizycznych usług,
umów, regionu, personelu ani podpisanego dowodu ich kwalifikacji.

## AI: innowacja z kontrolowaną odpowiedzialnością

Dozwolone kierunki, zawsze jako draft/recommendation z decyzją człowieka:

- protocol → draft CRF/visit/rules i linting study-build;
- sugestie query/coding oraz wykrywanie duplikatów i niespójności;
- anomaly/site-risk/QC triage z explainable evidence links;
- draft narracji, submission checklist i redaction review;
- porównanie amendmentu z aktywnym buildem i propozycja impact planu.

Zakazane autonomiczne działania: eligibility, causality/expectedness/reportability,
diagnosis, dose, randomization, unblinding, query close, result validity, consent
activation i external regulatory submission. Każdy use case wymaga model/version,
prompt/input/output hash, reviewer decision, validation set, drift threshold, kill
switch, DLP/no-store/region policy oraz oceny AI Act/MDR/IVDR.

## Definicja done i twarde go/no-go

### System release

- zatwierdzony intended purpose i profile; URS/FS/DS/RTM/risk assessment;
- wykonane IQ/OQ/PQ, podpisany Validation Summary Report i release approval;
- pentest, DPIA/DPA/ROPA, supplier qualification i przegląd open source/licencji;
- test audit/e-signature/export/archive, backup/restore/DR i exit;
- formalny audyt WCAG i capacity result bez otwartych Critical/High.

### Study release

- zatwierdzony protokół/CIP/PSP, ethics/regulatory/insurance per kraj;
- aktywny, zatwierdzony study-build oraz study-specific UAT;
- DMP, monitoring plan, safety plan/RSI/PV agreement i Source Data Agreement;
- zwalidowane interfejsy, terminologie, randomization schedule i authority workflow,
  jeżeli dany profil ich wymaga;
- mock inspection oraz podpisane go/no-go sponsora/CRO, QA, regulatory i DPO.

### Site activation

- aktywny PI/delegation/training/access review/MFA;
- źródła danych, identity linkage, lokalny sprzęt i interfejsy zatwierdzone;
- test SAE/USM/unblinding i komunikacji on-call;
- brak otwartego blocking re-consent albo krytycznego defektu.

Niespełnienie któregokolwiek obowiązkowego punktu oznacza `no-go`, niezależnie od
tego, że endpoint lub tabela istnieje w kodzie.
