# Validation Master Plan — Clinic eCRF

Wersja robocza VMP-001. Owner dokumentu: Quality/CSV Lead. Dokument zaczyna
proces, nie stanowi sam w sobie dowodu walidacji.

## 1. Cel i zakres

Wykazać, że Clinic eCRF w zadeklarowanym intended use konsekwentnie:

- chroni prawa, bezpieczeństwo i dobrostan uczestników;
- zachowuje wiarygodność, integralność i odtwarzalność danych;
- realizuje zatwierdzone wymagania sponsora oraz konkretnego badania;
- działa w zwalidowanej infrastrukturze i kontrolowanym cyklu życia.

Zakres obejmuje aplikację, konfigurację badania, bazę, kolejki, storage, backup,
monitoring, identity provider, dostawców, interfejsy, eksporty, migracje i procedury.

## 2. Model walidacji

Podejście risk-based zgodne z ICH E6(R3) i EMA computerised systems guideline.
Każde wymaganie otrzymuje wpływ:

- **Critical:** safety, consent, eligibility, randomization, dosing, unblinding,
  primary endpoints, SAE, audit, e-signature, lock/export;
- **Major:** kompletność, query, SDV, lab mapping, coding, access scope;
- **Minor:** ergonomia nie wpływająca na znaczenie/kompletność danych.

Ryzyko = severity × probability × detectability. Zakres testów i niezależność
review rosną wraz z ryzykiem. Defekt krytyczny blokuje release.

## 3. Artefakty bazowe

| Artefakt | Owner | Approval |
|---|---|---|
| Intended Purpose / Regulatory Classification | Product + Regulatory | Sponsor QA/Regulatory |
| User Requirements Specification (URS) | Product + Clinical Ops/DM | Process Owners + QA |
| Functional/Design Specification (FS/DS) | Engineering/Architecture | Engineering + QA |
| Data Flow and Source Data Agreement | DM + Privacy | Sponsor/Site/DPO |
| Risk Assessment / Critical Data & Processes | QA + Clinical | Sponsor QA |
| Requirements Traceability Matrix | CSV/QA | QA |
| Supplier Qualification Package | Vendor Management | QA/DPO/Security |
| IQ/OQ/PQ protocols and reports | DevSecOps/QA/Users | QA + Process Owner |
| Study UAT protocol/report | Study Team | Sponsor/CRO |
| Validation Summary Report | CSV Lead | QA/System Owner |
| Release/rollback/known issues | Engineering | QA/System Owner |

Wszystkie artefakty mają ID, wersję, ownera, status, podpisy i historię zmian.

## 4. Traceability

Każdy URS musi mapować się co najmniej na:

```text
URS → risk/control → FS/DS → implementation commit → automated test
    → OQ/PQ/UAT evidence → deviation/CAPA (jeżeli wystąpi) → release approval
```

Obecny CI wykonuje testy SQLite i PostgreSQL, próby naruszenia triggerów, kontrolę
stylu, audyty zależności, build frontendu oraz build obrazów aplikacji i Nginx.
Docelowy, kwalifikowany pipeline musi dodatkowo eksportować wersję kodu, lockfiles,
status migracji, raporty testów i analiz statycznych, SBOM, raport podatności,
digest/podpis obrazu i checksum artefaktu. Pakiet dowodowy musi być przechowywany
poza mutable workspace zgodnie z zatwierdzoną retencją.

## 5. Qualification i testing

### IQ

- zgodność wersji OS/runtime/database/Redis/web server;
- immutable image digest, SBOM i podpis obrazu;
- konfiguracja, secrets/KMS, certyfikaty i region danych;
- migracje, scheduler/workers, monitoring, alerting i log shipping;
- backup, retention, access do infrastruktury i time synchronization.

### OQ

- positive/negative RBAC per tenant/study/site/blinding;
- metadata draft/review/publish, checksum i próba mutacji;
- consent/reconsent/withdrawal oraz enrollment gate;
- edit checks: typy, granice, precision, units, partial/missing;
- concurrent edit/optimistic lock i reason for change;
- audit create/change/delete, old/new, source, actor, time, chain verification;
- queries, SDV invalidation, signature, freeze/lock/unlock/relock;
- AE/SAE clocks, duplicate/follow-up/reconciliation;
- privacy policy maker-checker, art. 6/9 purpose/recipient/transfer binding, DSAR
  one-month/extension clocks, rectification/disposition/restriction i legal hold;
- personal-data incident triage, containment, processor/authority/data-subject
  notification, 72 h, HMAC replay/tamper oraz outbox retry/DLQ/signed ACK;
- regulated profile/build/access-grant lifecycle, expired delegation/training/access
  review oraz worklist leakage tests dla tenant/site i blinded/unblinded;
- exports/certified copy/archival viewer i round-trip checks;
- failure/retry/idempotency/quarantine dla integracji;
- session timeout, MFA, account disable, emergency access.

### PQ/UAT

Użytkownicy wykonują reprezentatywne scenariusze protokołu na study-specific
configuration w UAT: happy path, screen failure, withdrawal, missed/unscheduled
visit, late data, query, correction, SAE, signature, lock i export. Dane testowe są
syntetyczne. Wynik zatwierdzają sponsor/CRO, PI/site representative, DM i QA.

## 6. Interfejsy i migracje

Każdy HL7/FHIR/lab/device connector ma osobny Interface Control Document:

- systemy/wersje/profile, ownerzy i SLA;
- transport/auth, retry, ACK/NACK, idempotency, timeout, DLQ;
- field-to-field mapping, terminologie, jednostki i timezone;
- provenance, reconciliation, manual override i failure handling;
- golden dataset, boundary cases, duplicates, out-of-order i partial failure.

Migracja danych wymaga mapping spec, dry run, record counts, checksums, exception
report, sampling, business reconciliation, rollback i formalnego sign-off.

## 7. Security, privacy i resilience evidence

- threat model, secure code review, SAST/SCA/secret scan i pentest;
- encryption in transit/at rest, key rotation i break-glass procedure;
- tenant/site isolation tests i test identyfikowalności eksportów;
- DPIA controls, data location/transfer map i retention/legal hold;
- backup verification codzienny, pełny restore co najmniej kwartalny;
- DR exercise przed go-live i okresowo; RPO/RTO zatwierdza sponsor;
- ransomware/tabletop, incident clock i breach notification exercise;
- capacity/load/soak tests względem zatwierdzonego envelope.

## 8. Deviations, CAPA i release

Odchylenie zawiera wpływ na participant safety/data integrity, root cause,
containment, correction, CAPA, retest i approval. Release jest niedopuszczalny z:

- otwartym defektem Critical/High;
- niezamkniętą niespójnością traceability;
- niezatwierdzonym security/privacy risk;
- nieudanym restore/DR lub interface reconciliation;
- brakiem UAT konkretnego study release.

Emergency change ma oddzielną ścieżkę: ocena ryzyka, ograniczony rollout,
prospektywny test gdy możliwy, retrospektywna dokumentacja w określonym SLA.

## 9. Periodic review i revalidation

Co najmniej rocznie oraz po znaczącej zmianie: intended use, prawo/wytyczne,
vendors, incidents/CAPA, access reviews, vulnerabilities, drift infrastruktury,
backup/DR, audit-trail reviews, model AI drift, retention i exit readiness.

Revalidation wymaga m.in. zmiana logiki danych krytycznych, podpisów/audytu,
randomizacji, safety, interfejsu, platformy bazodanowej, szyfrowania, migracji,
regionu/vendor lub intended purpose.

## 10. Decommissioning

Plan zakończenia zapewnia freeze, kompletność i reconciliation; podpisany eksport
danych/metadanych/audytu/queries/signatures; checksums; viewer niezależny od SaaS;
chain of custody; transfer ownership; retention/legal hold; bezpieczne usunięcie
po potwierdzonym odbiorze i upływie obowiązków.
