# Roadmapa funkcjonalnej gotowości produkcyjnej

Stan: 13 lipca 2026 r. Dokument rozdziela cztery rzeczy: funkcję w kodzie,
automatyczny test, kwalifikację środowiska oraz zgodę na użycie w konkretnym
badaniu. Implementacja nie zastępuje QMS/SOP, UAT, DPIA, oceny prawnej, kwalifikacji
dostawcy ani podpisanego go/no-go sponsora.

## Ocena techniczna kandydata 0.5.1

| Profil | Stan kodu | Brama, której repo nie może zamknąć | Decyzja |
|---|---|---|---|
| A — obserwacyjny/nieinterwencyjny | EDC/CRF v3, repeating groups, rules/calculations ledger, build binding, visits/expectations, consent/e-signature v2, query, amendment/re-consent, deviations, freeze, ODM/reconciliation, WORM, access review, privacy operations, closeout, reconstruction i maker-checker `Closed → Archived` | study UAT, CSV/IQ/OQ/PQ, DPIA/pentest, qualified infra/repozytorium WORM, pełny WCAG/capacity i mock inspection | **techniczny kandydat do walidacji/UAT**, nie automatyczne production go-live |
| B — produkt leczniczy CTR | safety v2, niezależne assessments/medical review, SUSAR 7+8/15, local E2B outbox/ACK, PV reconciliation v2, CTIS/DSUR evidence, signed randomization schedule, blinding i IMP supply/reconciliation | oficjalna E2B(R3)/terminologia, EV QAT/gateway, CTIS credentials, qualified PV database, statystyczne i study-specific validation | **techniczny kandydat workflow do walidacji**, official-channel no-go do zamknięcia bram |
| C — MDR | CIP/build execution release, fizyczne device units, accountability hash-chain, MDR safety classifications/assessments/reportability, CAPA/effectiveness i manual receipt ledger | merytoryczna/krajowa walidacja CIP, authority/EUDAMED process i study-specific UAT | **techniczny kandydat workflow do walidacji**, authority no-go do zamknięcia bram |
| D — IVDR | PSP/build execution release, specimen/aliquot/volume/custody, assay/analyzer/run/QC/override, controlled LIS/manual source, performance analysis/report lineage i manual receipts | merytoryczna walidacja PSP, LIS/interface qualification, authority process i study-specific UAT | **techniczny kandydat workflow do walidacji**, external-channel no-go do zamknięcia bram |

Fail-closed preflight blokuje produkcję bez kompletnych, nieplaceholderowych referencji
do kontraktów i dowodów HA, KMS, WAF, SIEM, SMTP, on-call, off-site Object Lock i DR.
Nie weryfikuje merytorycznej treści QMS/CMDB: wpisanie identyfikatora w `.env` nie jest
samo w sobie kwalifikacją i identyfikator musi wskazywać rzeczywisty, zatwierdzony dowód.
Preflight sprawdza również adapter E2B, nazwane klucze Ed25519, rzeczywisty
fail-closed S3 archive disk i brak aliasu primary/archive. W Docker Compose V2
jednorazowy `release-gate` jest obowiązkową zależnością startu web, wymusza świeżą
weryfikację audit chain, a następnie pełny preflight z readiness; krytyczne zegary
lub DLQ blokują gotowość środowiska. Inny orkiestrator i właściwy blue/green cutover
muszą odtworzyć tę bramę w systemie wdrożeniowym.

## Wdrożone w fali 0.5–0.5.1

- `clinic-crf.v3`: repeating groups ze stabilnym UUID/revision/tombstone,
  deterministic calculations i reguły field/form/cross-form z immutable hashami
  input/schema/output;
- append-only study-build activation, hard binding visit/form/consent/signature/
  export, kontrolowany legacy binding plan i fail-closed verifier;
- visit occurrences oraz expected/missing/overdue form worklists, effective ICF
  per build/kraj/ośrodek/język, consent evidence i podpis v2 z identity/role/site/
  auth/attestation/record/build snapshot;
- maker-checker closeout, cross-profile unresolved-work gates i deterministyczny
  `clinic-reconstruction.v2` dla A/B/C/D/MIXED z UUID refs, substantive payload,
  content-addressed objects, verifierem i staging restore planem bez automatycznych
  zapisów do danych klinicznych;
- maker-checker `Closed → Archived` z reauth, transakcyjnymi lockami i immutable
  bindingiem current closeout/lock generation do study export oraz podpisanego receipt WORM;
- profil B safety/PV/RTSM/IMP: canonical safety versions, SUSAR clocks, lokalny
  E2B draft/outbox/HMAC/lease/retry/DLQ/ACK, PV line-item reconciliation, signed
  statistician schedule oraz supply/QP/shipment/quarantine/accountability closeout;
- profile C/D: zatwierdzony execution release, physical device unit ledger,
  MDR safety/reportability/CAPA oraz specimen aliquot/volume, assay/run/QC/source/
  analysis lineage;
- centralny monitoring: build-scoped plan, KRI/QTL snapshots A/B/C/D, findings,
  niezależna verification i CAPA effectiveness;
- kontrolowane AI: versioned use-case release, podstawowy policy/pattern DLP,
  HMAC request/response i wymuszana polityka `zero_retention`/`no_store`,
  global/use-case kill switch, append-only review chain i zakaz autonomicznych
  decyzji klinicznych lub submissions;
- wersjonowany privacy policy release z dokładnymi regułami art. 6/9, celu,
  odbiorcy, transferu i klasy rekordu; typowany subject i study-scoped staff DSAR,
  idempotentne akcje, artifact-ready/delivery ACK, itemized disposition oraz
  purpose-aware restriction obejmująca capture i przetwarzanie wtórne;
- personal-data incident workflow z triage ryzyka, containment, processor notice,
  zegarem 72 h, authority/data-subject notification, art. 34(3)(a–c) z niezależnym
  zatwierdzeniem i dowodem komunikatu publicznego; HMAC, nonce, idempotencja,
  lease/retry/DLQ/signed-ACK i runtime exact-host egress do privacy host;
- trust roots: draft→niezależna aktywacja profilu i builda, kanoniczne manifesty,
  bieżąca globalna delegacja/training/access review, pełny lifecycle access grants
  i oddzielny scope `imp.supply`;
- bezpieczne worklisty B/C/D oparte na jawnym katalogu read models, ze scope
  tenant/study/site i rozdzieleniem blinded/unblinded bez ujawnienia treatment arm,
  allocation code ani źródłowych payloadów klinicznych.

Manifest `/api/capabilities` rozróżnia te funkcje od nadal nieobecnych oficjalnych
walidatorów/gatewayów i od dowodów kwalifikacji środowiska.
Procedury konfiguracji adaptera, DSAR, restriction i breach clocks opisuje
[runbook operacji prywatności](PRIVACY_OPERATIONS.md).

## Wdrożone w fali 0.4

- `clinic-crf.v2`: partial dates, jawne kody braków i ich powody, conditional
  visibility/required oraz bezpieczny AST reguł cross-field bez `eval`;
- query assignment/priority/due/escalation/close/reopen, optimistic lifecycle
  version i append-only `query_events` z hash-chain;
- serwerowy, kanoniczny study-build manifest z SHA-256, niezależnym approval i
  supersession oraz wersjonowany rejestr terminologii/coding maker-checker;
- HMAC/replay-safe participant evidence gateway dla eConsent/ePRO, szyfrowanie,
  identity quarantine, offline/late provenance i human review bez direct write;
- CTR: serious breach/USM/unexpected event/ASR/DSUR worklist, zegary, eskalacje,
  manual CTIS package/receipt oraz emergency unblinding badacza ze step-up i
  niezależnym retrospective review;
- MDR/IVDR: wersjonowane CIP/PSP, endpointy, jurysdykcje, content-addressed
  artifacts, manual submission packages i `accepted/rejected` wyłącznie po receipt;
- PostgreSQL/SQLite lifecycle controls i testy negatywne nowych ledgerów; nie jest to
  deklaracja pełnego parytetu historycznych constraintów obu silników.

Szczegółową kolejność dalszej pracy wszystkich profili opisuje
[roadmapa A/B/C/D/MIXED](ROADMAP_ALL_PROFILES.md).

## Wdrożone wcześniej w fali 0.3

### 1. Profil podstawowy A

- poprawka protokołu `Draft → Test → UAT → Production` z snapshotami, diffem,
  impact analysis, niezależnym approval i niezmiennością wersji produkcyjnej;
- automatyczna worklista re-consent per aktywny uczestnik oraz fail-closed capture,
  completion, podpis i reconciliation do czasu udokumentowania decyzji;
- protocol deviations z numerem, zakresem site/subject, priorytetem, assignee,
  terminem, agingiem, CAPA i kontrolowanymi przejściami;
- soft freeze dla całego badania, uczestnika albo formularza, egzekwowany w capture,
  podpisie, lock i unlock;
- okresowa kampania access review z immutable snapshotem, zakazem self-review,
  retain/modify/revoke, ochroną ostatniego Sponsor Admina i blokadą po terminie;
- PostgreSQL constraints, partial unique indexes i triggery dla krytycznych stanów.

### 2. Interoperacyjność, ODM i retencja

- FHIR R4 JSON: uwierzytelniony staging, lokalna walidacja struktury i allowlista
  deklarowanych profili (bez pełnej walidacji profilu/terminologii), kwarantanna
  identity/invalid resource i brak direct write;
- HL7 v2 ER7 `ORU^R01`: uwierzytelniony endpoint HTTP, bounded parser, ACK/NACK,
  idempotencja, encrypted raw evidence i identity quarantine;
- wersjonowane mapowania do pola opublikowanego CRF z niezależnym approval;
- human reconciliation z optimistic locking, transformacją typów i provenance;
- CDISC ODM-XML 1.3.2 oraz self-contained offline viewer w kontrolowanym eksporcie;
- zatwierdzane klasy retencji, legal hold, kopia archiwalna z read-after-write SHA,
  checkpoint i niezależny, kryptograficznie weryfikowany receipt Ed25519 WORM/
  Object Lock COMPLIANCE;
- finalne przejście badania do `Archived` wymaga eksportu po closeout, aktualnego
  closeout snapshot/approval i ponownej lokalnej weryfikacji skonfigurowanego
  podpisu provider receipt; nie stanowi to kwalifikacji zewnętrznego dostawcy;
- nieinwazyjny worklist `clinic:retention-review` — brak automatycznego niszczenia.

Pełna walidacja FHIR profile/terminology, MLLP adapter i partner-specific golden
dataset nadal są wymagane per interfejs. Eksport nie deklaruje zgodności ODM 2.0.

### 3. Infrastruktura i DR

- produkcyjny kontrakt co najmniej dwóch replik app/web/worker/scheduler;
- fail-closed provider contracts i HTTPS health probes dla HA/KMS/WAF/SIEM/SMTP,
  on-call i off-site backup;
- powiązanie escrow `APP_KEY` oraz envelope encryption DEK z kwalifikowaną wersją
  klucza KMS, podpisanym receipt adaptera i memory-backed scratch;
- manifest zaszyfrowanego backupu `pending_external_receipt`, checksum i podpisany
  receipt provider/version/Object Lock COMPLIANCE/retention;
- chroniony i cache'owany pełny readiness oraz osobny bezstanowy liveness;
- restore odmawia pracy bez integralnego off-site receipt;
- hash-chained DR drill evidence związany ze zweryfikowanym backupem/off-site receipt,
  niezależnie podpisany Ed25519, z wyliczeniem osiągniętego RPO/RTO i freshness gate;
- etykiety routingu logów do SIEM oraz jawny runbook operacyjny.

Repo nie dostarcza fizycznego klastra, HSM, WAF, SOC, dostawcy e-mail, regionu,
zespołu on-call ani niezmiennego bucketu. Ich zakup, konfiguracja, test i ownerzy
pozostają obowiązkową pracą wdrożeniową.

### 4. Moduły warunkowe B/C/D

- CTR/PV: AE/SAE/AESI case, sponsor-awareness clocks, append-only follow-up,
  niezależne PV reconciliation, lokalny generator/ledger E2B z maker-checker,
  kolejką, transport result, ACK/NACK i manual retry;
- alokacja/dispensing: preloaded kits wydawane według FEFO, szyfrowane i ukryte ramię, odrębne granty blinded/unblinded; moduł nie generuje randomizacji ani minimizacji,
  concurrency lock, dwuosobowy blind break i append-only IMP accountability;
- MDR: device/UDI registry, incydent, powaga/causality/reportability/vigilance due
  oraz accountability jednostek;
- IVDR: qualified analyzer, specimen accession, integralny chain of custody,
  performance endpoint, validity/invalid reason i source payload provenance.

Lokalny XML E2B jest technicznym draftem w kontrolowanym ledgerze. Wynik transportu
i ACK/NACK wymagają HMAC dedykowanego adaptera i tworzą niezmienne receipty, ale nadal nie jest to pełna
walidacja ISO/ICH E2B(R3), reguł UE, EDQM terminology ani połączenie z
EudraVigilance. EMA wymaga odpowiedniej walidacji i QAT przed transmisją:
[EudraVigilance electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting).

Workflow MDR/IVDR musi zostać dopasowany do rodzaju badania, krajów i aktualnych
wytycznych Komisji/MDCG:
[clinical investigations and performance studies](https://health.ec.europa.eu/medical-devices-clinical-investigations-and-performance-studies_en).

### 5. Jakość interfejsu i wydajność

- baseline krytycznych ekranów: skip link, landmarki, jawny focus, live/error
  summaries, klawiaturowa nawigacja, reduced motion i minimalny target 44 px;
- automatyczne testy renderowanego loginu, dashboardu, błędów i pól CRF;
- powtarzalne profile k6 dla web/API/integration oraz osobny Compose load;
- workflow jakości publikuje wyniki jako dowód, bez udawania wyniku kwalifikowanego.

To jest engineering baseline względem
[WCAG 2.2](https://www.w3.org/TR/WCAG22/), nie formalna deklaracja zgodności AA.
Pełna zgodność wymaga oceny wszystkich stron i wariantów, zoom/reflow/contrast,
screen reader/keyboard, osób z niepełnosprawnościami i podpisanego raportu.

## Praca pozostająca do pierwszego production go-live profilu A

### Strumień produktowo-walidacyjny — szacunkowo 4–8 tygodni

1. Zamrozić intended purpose, referencyjny protokół i konfigurację study.
2. Utworzyć URS/FS/DS/RTM, risk assessment oraz zatwierdzone IQ/OQ/PQ/UAT.
3. Wykonać amendment/re-consent, unlock, archival reconstruction i inspection
   package E2E na PostgreSQL w docelowym środowisku.
4. Przeprowadzić pełny audyt WCAG 2.2 AA oraz load/soak/race na zatwierdzonym
   capacity envelope; zapisać p95/p99, error rate i bottleneck evidence.
5. Zamknąć pentest, DPIA/DPA/ROPA, supplier qualification, SOP/training i mock inspection.

### Strumień infrastrukturalny — szacunkowo 3–6 tygodni zależnie od dostawców

1. Uruchomić HA PostgreSQL/Redis/storage w wymaganym regionie i przetestować failover.
2. Podłączyć KMS/HSM, WAF/TLS/DNS, centralny SIEM/SOC i kwalifikowany SMTP.
3. Włączyć adapter KMS wrap/unwrap, podpisy receipt, off-site Object Lock
   COMPLIANCE, PITR oraz monitoring świeżości backupu.
4. Wykonać pełny restore/DR drill i osiągnąć zatwierdzone RPO/RTO.
5. Uruchomić 24/7 on-call, alert routing, escalation drill oraz podpisać go/no-go.

### Strumień B/C/D — osobny release per profil

- B: podłączyć oficjalny E2B(R3) validator, EU business rules/terminology i
  gateway po XCOMP/QAT; zwalidować reconciliation z bazą PV, podpisany schedule,
  failure/unblinding drills i IMP closeout; forecasting pozostaje rozszerzeniem;
- C: poddać UAT istniejący CIP/build execution, physical-device, MDR safety,
  reportability i CAPA workflow; zatwierdzić reguły krajowe i authority process;
- D: poddać UAT istniejący PSP/build execution, specimen/aliquot, assay/run/QC,
  controlled source i performance analysis workflow; zakwalifikować LIS/mapowania
  i authority process.

## Twarde kryteria go/no-go

Go-live jest zabroniony, jeżeli którekolwiek z poniższych jest niespełnione:

- preflight/readiness nie są w pełni zielone na rzeczywistej infrastrukturze;
- brak podpisanego Validation Summary Report albo study-specific UAT;
- nieudany backup/restore/DR, audit chain, tenant/site boundary lub archival round-trip;
- otwarty defekt Critical/High, niezamknięty pentest/DPIA albo brak ownera on-call;
- wymagany profil B/C/D nie ma zwalidowanych zewnętrznych interfejsów i SOP;
- test obciążenia nie mieści się w zatwierdzonym envelope albo audyt dostępności
  wykazuje blokującą barierę krytycznego procesu.
