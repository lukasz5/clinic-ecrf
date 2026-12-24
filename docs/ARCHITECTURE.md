# Architektura Clinic eCRF

## Decyzja o osobnym repo i runtime

Clinic ma własne: repo, bazę PostgreSQL, `APP_KEY`, storage, sesje, kolejki, CI,
backupy i release evidence. Pozwala to walidować system kliniczny bez wciągania
całej ogólnej StrefyAnkiet do zakresu CSV i ogranicza blast radius danych zdrowotnych.

Nie wolno:

- importować `../app/*` ze StrefyAnkiet;
- współdzielić tabel ani wykonywać zapytań do jej bazy;
- współdzielić session cookie, `APP_KEY` lub storage prefix;
- publikować surowych danych klinicznych na istniejące survey/chat Kafka topics;
- mapować `survey/interview/answer` 1:1 na `study/visit/form instance`.

Reużywane są **wzorce**: wersjonowane metadata snapshoty, tenant scopes, AI DLP,
outbox/idempotency i evidence-driven CI. Wspólny kod może później powstać tylko
jako wersjonowany, samodzielny pakiet z osobnym procesem change control.

## Konteksty domenowe

```mermaid
flowchart TB
    Identity["Identity & tenant\nOIDC, accounts, delegation"]
    Study["Study design\nprotocol, site, metadata release"]
    Subject["Subject lifecycle\nconsent, enrollment, visits"]
    Data["Clinical data\nCRF instance, edit checks, source"]
    Review["Data management\nqueries, SDV/SDR, freeze/lock"]
    Safety["Safety\nAE/SAE, reconciliation, E2B"]
    Integration["Clinical integrations\nHL7/FHIR/lab/device staging"]
    Evidence["Evidence\naudit, signatures, exports, archive"]
    Privacy["Privacy operations\npurpose rules, rights, restriction, incidents"]
    AI["Governed AI\ndrafts and human review only"]

    Identity --> Study --> Subject --> Data --> Review --> Evidence
    Subject --> Safety --> Evidence
    Subject --> Privacy --> Evidence
    Integration --> Data
    Study --> AI
    Data --> AI
    AI --> Review
```

## Model danych funkcjonalnego rdzenia 0.5.1

- `tenants`, `users` — lokalny scope oraz przyszłe ID z OIDC StrefyAnkiet;
- `studies`, `study_sites`, `study_memberships` — study/site scoped RBAC;
- `subjects` — pseudonim, bez bezpośrednich identyfikatorów;
- `subject_consents` — każda decyzja i wersja dokumentu jako nowy rekord;
- `subject_visits`, `safety_events` — przebieg protokołu i fundament safety;
- `crf_forms` — immutable published schema z SHA-256;
- `crf_form_instances` — szyfrowany bieżący projection, revision i status;
- `data_queries`, `crf_signatures` — review i niezmienne zatwierdzenia;
- `audit_events` — szyfrowane old/new i kryptograficzny łańcuch;
- `clinical_integrations`, `inbound_clinical_messages` — per-connector secrets,
  replay ledger, hash, encrypted payload i kwarantanna;
- `clinical_mapping_versions`, `clinical_reconciliation_items` — zatwierdzane
  mapowania oraz decyzje człowieka przed zapisem do CRF;
- `protocol_amendments`, `reconsent_tasks`, `protocol_deviations`, `soft_freezes`,
  `access_review_*` — kontrola zmian i operacje profilu A;
- `record_retention_policies`, `legal_holds`, `archive_checkpoints` — retencja,
  legal hold i dowody niezależnego archiwum/WORM;
- `regulated_*` — izolowany moduł PV/E2B/RTSM/IMP/MDR/IVDR aktywowany per badanie;
- `regulated_access_grant_events` — append-only lifecycle dostępu regulowanego;
- `privacy_policy_releases`, `privacy_policy_processing_rules` — maker-checker i
  dokładne tuple purpose/podstawa/record class/recipient/transfer;
- `privacy_requests`, `privacy_action_receipts`, `privacy_disposition_*`,
  `subject_processing_restrictions`, `personal_data_incidents`,
  `privacy_incident_action_receipts`, `privacy_host_outbox` — prawa osób,
  idempotencja, delivery evidence, purpose-aware restriction, zegary 72 h,
  art. 34(3) i podpisana komunikacja z odrębnym privacy host;
- `ai_review_cases` — lokalna proweniencja sugestii i decyzji człowieka.

Historia danych nie jest odtwarzana wyłącznie z bieżącego JSON. Każdy zapis
tworzy append-only audit event z pełnym old/new. Kontrolowany eksport zawiera
snapshot danych/metadanych, audit evidence, ODM-XML, viewer offline oraz
deterministyczny `clinic-reconstruction.v2` z oddzielonym, fail-closed zakresem
odślepionym.

## Granice zaufania

```mermaid
sequenceDiagram
    participant HIS as HIS/LIS/EHR
    participant Gate as Integrator Gate
    participant Stage as Encrypted staging
    participant Reviewer as Data reviewer
    participant CRF as CRF service
    participant Audit as Audit chain

    HIS->>Gate: signed FHIR / HL7 message
    Gate->>Gate: authenticate, timestamp, nonce, hash
    Gate->>Stage: append encrypted payload
    Gate->>Audit: received/quarantined metadata only
    Reviewer->>Stage: review mapping + provenance
    Reviewer->>CRF: accept selected values with reason
    CRF->>Audit: old/new/source/mapping version/reviewer
    Note over Gate,CRF: No direct write to signed or locked CRF
```

StrefaAnkiet Core jest zewnętrznym systemem zaufania dla organizacji/billingu i
docelowo OIDC. Clinic zawsze egzekwuje własny study/site scope po zalogowaniu.

## Integralność i concurrency

- CRF data save wymaga `expected_revision`;
- korekta istniejących danych wymaga reason for change;
- complete blokują edit-check errors i open/answered queries;
- podpis wymaga re-authentication, study delegation i wiąże data+schema hashes;
- signed/locked record odrzuca edycję;
- lock wymaga podpisu i jawnego powodu;
- audit chain jest serializowany blokadą wiersza tenant; nowe wpisy używają v2
  storage-chain wiążącego ciphertext i metadata, a trigger bazy weryfikuje tenant/
  study/actor scope, bieżący tail, hash ciphertextu oraz hash zdarzenia;
- PostgreSQL i SQLite blokują UPDATE/DELETE audytu, a verifier rozumie historyczny
  semantyczny v1 i DB-verified storage-chain v2; produkcyjny runtime wymaga PostgreSQL;
- import ma HMAC, 5-min window, unikalny nonce i payload hash.
- aktywacja profilu/builda i grantów regulowanych wymaga niezależnego aktualnego
  managera z delegacją, szkoleniem oraz access review;
- privacy request/incident i ich outbox mają odrębne event hash-chain, replay
  protection, idempotency, lease/retry/DLQ oraz podpisane ACK.

## Bezpieczeństwo danych

- identyfikacja uczestnika pozostaje zasadniczo w identity vault ośrodka;
- `identity_vault_reference`, CRF, query, narrative safety i integration payload
  używają Laravel encrypted casts;
- audit payload jest szyfrowany, ale event type, scope, time i chain hash są
  dostępne do weryfikacji i filtrowania;
- secrets integracji są szyfrowane i wyświetlane tylko przy utworzeniu;
- logi nie mogą zawierać body FHIR, danych CRF, credentials ani session tokens;
- docelowo envelope/KMS key per tenant, rotation i crypto-shredding policy.

## Docelowa topologia produkcyjna

```mermaid
flowchart LR
    WAF["WAF / reverse proxy"] --> Web["Clinic web/API\nstateless replicas"]
    Web --> PG[("PostgreSQL HA")]
    Web --> Redis[("Redis HA")]
    Web --> S3["Encrypted object storage"]
    Web --> Queue["Workers / scheduler"]
    Gate["Integrator Gate isolated ingress"] --> Stage["Integration staging"] --> Queue
    PG --> Backup["Immutable off-site backups"]
    Logs["Audit-safe app logs"] --> SIEM["SIEM/SOC"]
    Web --> Logs
    Gate --> Logs
```

Pierwszy Docker Compose jest lokalny. W produkcyjnym Docker Compose V2 start web
wymaga wcześniejszego pomyślnego zakończenia jednorazowego `release-gate`, który
czeka na zdrowe app/worker/scheduler i wykonuje pełny preflight. Ten mechanizm nie
jest przenośną gwarancją Docker Swarm/Kubernetes ani automatyzacją blue/green
cutoveru — równoważny job i przełączenie ruchu musi zapewnić system wdrożeniowy.
Produkcyjny Compose i preflight deklarują kontrakty HA/KMS/WAF/SIEM/SMTP/off-site/
on-call oraz DR, ale rzeczywiste usługi, region, failover i evidence bundle musi
dostarczyć oraz zakwalifikować operator.

## Standardy i kontrakty

- wewnętrzny `clinic-crf.v3` z kompatybilnym odczytem v1/v2, docelowo także
  wersjonowane mapowanie CDASH;
- CDISC ODM-XML 1.3.2 eksport do wymiany metadata/data; ODM 2.0 i SDTM/ADaM jako
  kolejne kwalifikowane kontrakty downstream;
- FHIR R4 i wersjonowane implementation profiles;
- HL7 v2 przez izolowany gateway, nie przez proces webowy;
- LOINC, UCUM, SNOMED CT, ICD i MedDRA z wersją/licencją;
- API contracts versioned; compatibility tests z konkretnym commit/release Core.
