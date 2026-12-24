# Macierz zgodności UE dla Clinic eCRF

Stan źródeł: 13 lipca 2026 r. Dokument jest bazą wymagań produktowych i
walidacyjnych, a nie opinią prawną dla konkretnego protokołu. „Zgodny system”
nie powstaje przez zaznaczenie funkcji; sponsor musi wykazać walidację intended use,
kontrolę procesu, QMS/SOP, przeszkolenie użytkowników i komplet dowodów.

## Źródła nadrzędne

- [Rozporządzenie (UE) 536/2014 — Clinical Trials Regulation](https://eur-lex.europa.eu/legal-content/PL/TXT/?uri=CELEX:32014R0536)
- [EMA: ICH E6(R3) Good Clinical Practice — status i dokumenty obowiązujące w UE](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline)
- [EMA Guideline on computerised systems and electronic data in clinical trials](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf)
- [EMA Notice to sponsors on validation/qualification of computerised systems, 8 kwietnia 2026](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf)
- [GDPR — Rozporządzenie (UE) 2016/679](https://eur-lex.europa.eu/eli/reg/2016/679/2016-05-04)
- [EDPB Opinion 3/2019: CTR i GDPR](https://www.edpb.europa.eu/documents/legislative-opinion/opinion-32019-concerning-the-questions-and-answers-on-the-interplay_en?lspt_context=gdpr)
- [eIDAS — Rozporządzenie (UE) 910/2014](https://eur-lex.europa.eu/eli/reg/2014/910/en/cons)
- [EMA: safety reporting in clinical trials](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/clinical-trials-human-medicines/reporting-safety-information-clinical-trials)
- [AI Act — Rozporządzenie (UE) 2024/1689](https://eur-lex.europa.eu/eli/reg/2024/1689/oj)
- [MDCG 2019-11 rev.1 — software qualification/classification](https://health.ec.europa.eu/document/download/b45335c5-1679-4c71-a91c-fc7a4d37f12b_en?filename=mdcg_2019_11_en.pdf)
- [Komisja Europejska: clinical investigations MDR i performance studies IVDR](https://health.ec.europa.eu/medical-devices-clinical-investigations-and-performance-studies_en)
- [EudraLex Volume 4 — GMP i Annex 11](https://health.ec.europa.eu/medicinal-products/eudralex/eudralex-volume-4_en)

## Intended purpose i profile zastosowania

Bazowy intended purpose: kontrolowane gromadzenie, przegląd, korekta, podpis,
blokada, audyt i eksport pseudonimizowanych danych badawczych przez sponsorów/CRO
i ośrodki. Rdzeń nie diagnozuje, nie zaleca terapii ani nie ustala dawki.
Opcjonalny moduł RTSM przypisuje wcześniej przygotowane zestawy i obsługuje
kontrolowane odślepienie; moduły regulowane nie wysyłają autonomicznie zgłoszeń.

Każdy release produktu i konfiguracji badania musi wskazać jeden lub kilka
wersjonowanych profili; wymagania oznaczone „jeśli dotyczy” nie przechodzą między
profilami automatycznie:

| Profil | Zakres | Podstawowy reżim do potwierdzenia |
|---|---|---|
| A | badanie obserwacyjne/nieinterwencyjne | GDPR, prawo krajowe, ethics/governance; CTR nie ma automatycznie zastosowania |
| B | badanie kliniczne produktu leczniczego | CTR 536/2014, CTIS, GCP, safety/PV i prawo krajowe |
| C | badanie kliniczne wyrobu medycznego | MDR 2017/745, właściwe MDCG, ethics i prawo krajowe |
| D | badanie działania IVD | IVDR 2017/746, właściwe MDCG, ethics i prawo krajowe |

Ostateczny zakres ustala sponsor z QA/regulatory/DPO na podstawie protokołu,
krajów, danych, integracji i claims; oznaczenie profilu nie jest opinią prawną.

## Macierz

| ID | Wymóg | Kontrola produktowa | Dowód wymagany przed produkcją | Stan repo |
|---|---|---|---|---|
| GCP-01 | Dane ALCOA++ i brak cichych nadpisań | field-level old/new, actor, czas UTC, reason, source, request ID, hash chain | test create/change/delete, audit trail review SOP, traceability | audit/event ledgers, filtrowane read-only API z osobnym uprawnieniem do payloadu i verifier łańcucha, CRF rule input/schema/output hash oraz reconstruction evidence index wdrożone; study-specific review SOP pozostaje bramą zewnętrzną |
| GCP-02 | Quality by design i risk-proportionate approach | klasyfikacja funkcji/danych krytycznych; silniejsze kontrole safety, randomizacji, blinding, endpointów | Quality Management Plan, Critical-to-Quality factors, risk register | dokument/roadmapa; proces zewnętrzny |
| CSV-01 | Walidacja intended use przed użyciem i po zmianie | signed metadata releases, immutable version, automated tests, change control | VMP, URS/FS/DS, RTM, IQ/OQ/PQ/UAT, validation report | Validation Master Plan istnieje jako dokument planistyczny, a serwerowy study-build z SHA-256/maker-checker jest wdrożony; wykonanie protokołów i podpisany raport walidacji pozostają otwarte |
| CSV-02 | Walidacja konfiguracji każdego badania | Draft/Test/UAT/Prod, snapshot/diff/impact, independent approval | study-specific UAT i podpisany release package | amendment, kanoniczny manifest i append-only activation; visit/form/ICF/signature/export oraz C/D execution są związane z buildem; formalne UAT/QA signature otwarte |
| VEND-01 | Sponsor zachowuje odpowiedzialność za vendor/SaaS/OSS | vendor register, SLA/DPA hooks, export/exit | supplier assessment/audit, quality agreement, DR/exit test | proces zewnętrzny |
| SRC-01 | Udokumentowane źródła i przepływy | source per field, provenance, staging mapowania, no direct overwrite | Source Data Agreement/Location List, DMP, interface diagrams | source w schema; pełna provenance P2 |
| IAM-01 | Indywidualne konta, least privilege i segregation of duties | tenant/study/site role scopes, independent metadata approval, signing delegation, periodic recertification | access matrix, negative tests, recertyfikacja, training/delegation logs | konta, MFA, delegacje, training expiry i kampanie access review wdrożone; OIDC otwarte |
| BLIND-01 | Ochrona zaślepienia i emergency unblinding | odrębny grant blinded/unblinded, szyfrowane ramię, planowy maker-checker oraz investigator emergency step-up z post-review | test leakage, unblinding drill, alert/notification evidence | oba tryby i immutable disclosure/review wdrożone; alert routing, kwalifikacja i statystyczna walidacja otwarte |
| AUD-01 | Audit trail stale aktywny i chroniony | append-only models, zaszyfrowany payload, semantyczny chain v1 oraz DB-verified storage-chain v2 wiążący ciphertext/scope/tail/hash | próba INSERT/UPDATE/DELETE, chain verification, audit review | nowe inserty są serializowane per tenant i weryfikowane przez trigger na PostgreSQL/SQLite, verifier zachowuje odczyt historycznego v1; role DB, monitoring admina i zewnętrzny checkpoint/WORM pozostają bramą operacyjną |
| ESIG-01 | Podpis identyfikuje osobę, znaczenie i rekord | re-auth password, signer role, statement, time, data/schema hashes; odrębny podpis badacza i DM przed lock | identity proofing, MFA, test zmiany po podpisie, export verification | podpis v2 zapisuje immutable identity/role/site/auth/attestation/record/build snapshot; dwa znaczenia, certified copy i generacje po unlock wdrożone |
| CONS-01 | Consent/re-consent/withdrawal z wersją | append-only consent events, document hash, amendment worklist, decision/effective time, enrollment/capture gate | ethics-approved ICF, country/legal assessment, eConsent SOP | effective ICF jest wybierany per build/kraj/ośrodek/język; evidence, supersession, withdrawal/re-consent i fail-closed enrollment/capture wdrożone; participant identity/client, LAR/minors i country validation otwarte |
| CONS-02 | CTR consent nie zastępuje podstawy GDPR | retencja/usunięcie per cel, podstawa prawna i klasa rekordu; withdrawal nie uruchamia jednej globalnej reguły | DPIA, ROPA, legal basis matrix, privacy notice, retention schedule | wersjonowany privacy policy release wiąże cele z podstawami art. 6/9, odbiorcami, transferami i klasami rekordów; merytoryczna decyzja DPO/prawna pozostaje zewnętrzna |
| INV-01 | Badacz kontroluje dane źródłowe i zatwierdza | site capture, sponsor query zamiast nadpisania, investigator signature | test braku sponsor edit, investigator copy, sign-off SLA | pełny query lifecycle/event chain, investigator signature i certified copy wdrożone; SLA/operacyjny alerting otwarte |
| LOCK-01 | Freeze/lock i wyjątkowy unlock | soft freeze scope, signed → lock, reason/audit i maker-checker unlock | lock checklist, open-item report, unlock drill | soft freeze form/subject/study, hard lock, unlock, invalidacja i re-sign wdrożone |
| RET-01 | TMF co najmniej 25 lat; inne klasy wg celu/prawa | class-based retention, legal hold, archival package i WORM checkpoint | retention schedule, destruction record, country assessment, provider Object Lock evidence | workflow i niezależnie weryfikowany podpis Ed25519 receipt COMPLIANCE wdrożone; provider qualification/destruction approval otwarte |
| PRIV-01 | Privacy by design, art. 6 i 9 GDPR | pseudonymous Subject ID, encrypted clinical fields, separated identity reference, wersjonowany policy release i purpose limitation | DPIA, ROPA, controller/processor map, DPA, legal-basis approval | policy maker-checker oraz fail-closed capture/export binding wdrożone; merytoryczna kwalifikacja podstaw pozostaje zewnętrzna |
| PRIV-02 | Minimalizacja, prawa osób i separacja identyfikacji | brak bezpośrednich identyfikatorów w subject i zamkniętych kontraktach; pseudonimowy discovery; access/portability, rectification, objection, restriction i disposition związane z retencją/legal hold | identity proofing, DPO decisions, emergency linkage policy, DSAR exercise | pseudonimowy subject/staff manifest, kontrolowany export, zegar miesiąca i dowodowe przedłużenie oraz DB capture restriction wdrożone |
| PRIV-03 | Naruszenia i transfery | incident intake, triage ryzyka, containment, processor/authority/data-subject notification, 72 h clock, lokalizacja/transfer policy i podpisany outbox | breach exercise, SCC/TIA, location map, kwalifikowany privacy host i decyzje DPO | append-only incident/event chain, legal hold, HMAC/replay protection, lease/retry/DLQ i signed ACK wdrożone; wykonanie procedury i zgłoszenia pozostają zewnętrzne |
| SEC-01 | Poufność, integralność, dostępność | encrypted fields, TLS, rate limit, replay, chroniony readiness, envelope encryption przez adapter KMS, podpisane receipts i fail-closed provider/DR gates | pentest, vuln scan, key rotation, restore/DR/failover evidence | kontrakty, tmpfs scratch, zaszyfrowany backup, receipts i DR chain wdrożone; rzeczywiste usługi/dowody otwarte |
| SAFE-01 | SAE bez zbędnej zwłoki, operacyjnie do 24 h | AE/SAE/AESI case, serious criteria, sponsor awareness, initial/follow-up clocks i reconciliation | medical review, clock tests, duplicate/follow-up i reconciliation SOP | safety v2 z niezależnymi assessment investigator/sponsor, medical review, immutable versions i PV reconciliation line items wdrożony; plan safety/UAT/medical governance otwarte |
| SAFE-02 | SUSAR 7/15 dni; follow-up 8 dni dla fatal/life-threatening | expectedness/causality, lokalny E2B ledger, ACK/NACK/manual retry | EV registration, oficjalna E2B validation, EU business rules, clocks i gateway QAT | SUSAR snapshot, zegary 7+8/15 i transakcyjny HMAC outbox z lease/retry/DLQ/ACK wdrożone; oficjalny validator/terminology/gateway/QAT otwarte |
| SAFE-03 | Serious breach do 7 dni i unexpected benefit-risk event do 15 dni | klasyfikacja zdarzeń, regulatory clock, maker-checker, dowód przyjęcia | procedura, tabletop, CTIS/authority evidence i eskalacja braku ACK | wersjonowane zegary, owner/escalation, pakiet i manual receipt wdrożone; SOP/dry run otwarte |
| SAFE-04 | Urgent safety measures — informacja do 7 dni | rejestr decyzji/środka, zegar i pakiet dowodowy | dry run, role medyczne/regulatory, dowód wysłania i odbioru | CTIS companion i receipt-gated closure wdrożone; merytoryczna governance i dry run otwarte |
| CTIS-01 | CTIS pozostaje oficjalnym kanałem | regulatory calendar/evidence companion, bez udawania submission API | CTIS dry run, maker-checker, ACK evidence | manual companion dla SB/USM/UE/ASR/DSUR wdrożony; operator/credentials/official process otwarte |
| INT-01 | Każdy interfejs i transformacja zwalidowane | HMAC, nonce, timestamp, payload hash, encrypted quarantine, versioned mapping, human reconciliation, no auto-write | ICD, mapping spec/version, golden set, reconciliation | FHIR local staging i HL7 v2 ORU/ACK oraz mapping/review wdrożone; pełny profile/MLLP qualification otwarte |
| INT-02 | Terminologie/jednostki wersjonowane | LOINC/UCUM/SNOMED/ICD/MedDRA/WHODrug metadata i maker-checker coding | license/version register, qualified lookup, conversion/golden tests | registry, content hash, license evidence i coding decisions wdrożone; licencjonowana treść/adapters otwarte |
| INT-03 | Zdecentralizowane eConsent/ePRO zachowuje identity/time/device/provenance | HMAC, nonce, encrypted evidence, schema validation, identity quarantine, human review, no direct write | qualified participant client, identity proofing, offline/usability/accessibility UAT | evidence gateway wdrożony; participant client i kwalifikacja otwarte |
| RTSM-01 | Walidowana randomizacja i blinding | osobny high-risk module, preloaded kits, encrypted arm, concurrency control i controlled break | independent stats review, seed/strata/failure tests, supply validation | signed statistician design/schedule, atomowa konsumpcja slotu, dispensing/blinding, emergency unblinding i IMP supply/reconciliation wdrożone; study-specific stats validation i forecasting otwarte |
| EPRO-01 | Tożsamość, czas, offline, late entry i device completeness | participant evidence gateway, encrypted payload, device/time/offline/late rules i manual reconciliation | usability/accessibility, clock/offline/device tests i qualified client | bezpieczny staging wdrożony; portal/app i study-specific validation otwarte |
| AI-01 | AI ma określony cel, proweniencję i human oversight | default disabled; no raw clinical data; review cases; no autonomous mutation | classification memo, dataset validation, drift/bias/override tests | versioned model/prompt/dataset release, podstawowy policy/pattern DLP, encrypted-at-rest evidence, HMAC broker i wymuszana polityka `zero_retention`/`no_store`, kill switch oraz immutable human review wdrożone; niezależna walidacja DLP, atestacja retencji i kwalifikacja każdego use case pozostają otwarte |
| AI-02 | AI Act applicability per use case | registry, literacy, transparency; MDR boundary review | AI policy, training, tech docs/QMS gdy high-risk | governance doc; ocena przed każdą funkcją |
| MDR-01 | Moduł z indywidualnym celem medycznym może być MDSW | clinical decision/dose/diagnosis poza core EDC | intended-purpose memo, Rule 11 assessment, claims control | architektonicznie zabronione w core |
| MDR-02 | Badanie kliniczne wyrobu ma kontrolować urządzenia, incydenty i accountability | registry/UDI, incident/vigilance, accountability oraz wersjonowany CIP/endpoints/jurisdictions/evidence | CIP, country workflow, MDCG/MDR review i authority evidence | CIP/build execution, physical unit hash-chain, AE/ADE/SAE/SADE/USADE/DD/new finding, independent assessment, reportability i CAPA/effectiveness wdrożone; country/authority qualification otwarte |
| IVDR-01 | Badanie działania ma zachować specimen, analyzer, endpoint i provenance | analyzer, custody hash chain, result provenance oraz wersjonowany PSP/endpoints/jurisdictions/evidence | performance study plan, IVDR/MDCG, LIS/authority qualification | PSP/build execution, specimen/aliquot/volume/custody, assay/run/QC/override, controlled LIS/manual source i analysis snapshot wdrożone; LIS/country/authority qualification otwarte |
| RBM-01 | Monitoring jest proporcjonalny do ryzyka i udokumentowany | build-scoped plan, KRI/QTL snapshots, site/study findings, response, independent verification i CAPA effectiveness | zatwierdzony monitoring plan, progi, review cadence, escalation/visit evidence i study UAT | techniczny RBM A/B/C/D i lifecycle/hash/scope controls wdrożone; konfiguracja i operacyjne wykonanie otwarte |
| GMP-01 | Annex 11 tylko gdy funkcja działa w procesie GMP | wydzielenie IMP/QP/manufacturing module | scope memo, qualification/QMS dla GMP | poza rdzeniem; ocena P3 RTSM/IMP |
| ARCH-01 | Gotowość inspekcyjna i odtwarzalność | read-only auditor, export/audit verifier, ODM, offline viewer, dedykowany fail-closed S3 archive disk, WORM checkpoint i kontrolowane `Closed → Archived` | mock inspection, participant reconstruction, provider receipt i chain of custody | dwustopniowe archive request/approval z reauth wiąże bieżący closeout i lock generation z eksportem całego badania oraz ponownie zweryfikowanym podpisem receipt WORM; preflight odrzuca brak/alias primary archive; kwalifikacja repozytorium, chain-of-custody SOP i mock inspection pozostają otwarte |
| ACC-01 | Krytyczne procesy dostępne dla użytkowników z niepełnosprawnościami | landmarks, keyboard/focus, error/live status, reduced motion, target size i testy baseline | pełny audyt WCAG 2.2 AA, screen reader/zoom/reflow/usability evidence | engineering baseline wdrożony; formalna deklaracja zgodności otwarta |

## Ważne interpretacje

1. Zgoda na udział w badaniu z CTR i podstawa przetwarzania z GDPR to dwa
   powiązane, ale różne zagadnienia. Wycofanie z udziału nie oznacza automatycznego
   usunięcia wszystkich danych wymaganych dla bezpieczeństwa, wiarygodności i prawa.

2. 25-letnia retencja z CTR dotyczy clinical trial master file. Nie wolno z tego
   wyprowadzać reguły „zachowaj wszystkie dane osobowe przez 25 lat”.

3. Podpis kwalifikowany nie jest automatycznie wymagany dla każdego investigator
   sign-off w zamkniętym EDC. eConsent wymaga osobnej oceny prawa krajowego i komisji.

4. Rdzeń EDC przechowujący i organizujący dane nie staje się automatycznie wyrobem.
   Indywidualna diagnoza, terapia, dawka lub kliniczny alarm może wejść w MDR/IVDR.

5. Annex 11 nie jest ogólną podstawą każdego eCRF. Jest właściwy, gdy moduł pracuje
   w procesie GMP, np. produkcji/importu IMP, QP release lub operacji jakościowych.

6. ICH E6(R3) Principles i Annex 1 są obowiązującym punktem odniesienia w UE od
   23 lipca 2025 r. Annex 2 przyjęto na ICH Step 4 w czerwcu 2026 r., ale jego status
   wdrożenia UE należy sprawdzić przed każdym release; projektujemy pod niego RWD,
   interoperacyjność i decentralizację bez nazywania go dziś prawem UE.

7. AI literacy i zakazy określonych praktyk stosuje się od 2 lutego 2025 r.
   Szerokie stosowanie AI Act rozpoczyna się etapami, w tym zasadniczo od
   2 sierpnia 2026 r., z wyjątkami i przepisami przejściowymi. Rejestr obowiązków,
   dat i klasyfikację konkretnego use case należy aktualizować przed release na
   podstawie [harmonogramu Komisji Europejskiej](https://digital-strategy.ec.europa.eu/en/policies/regulatory-framework-ai).

## Minimalne go/no-go przed pierwszym badaniem

### 1. System release

- zatwierdzone intended purpose/profile i ocena CTR/GDPR/AI Act/MDR/IVDR/GMP;
- QMS/SOP, ownerzy, kwalifikacja vendorów, DPIA/umowy/legal-basis matrix;
- wykonany VMP i podpisany Validation Summary Report, traceability i release approval;
- pentest, backup/restore/DR, exit test, test audit/e-signature/export/archive oraz
  zamknięte krytyczne i wysokie odchylenia.

### 2. Study release

- właściwa autoryzacja i pozytywne rozstrzygnięcie etyczne, zatwierdzony protokół,
  ICF/eConsent i ubezpieczenie — odpowiednio do profilu i krajów;
- podpisany release konfiguracji po study-specific UAT wraz z annotated CRF,
  edit checks, rolami, harmonogramem, safety plan i data management plan;
- Source Data Agreement/Location List, zwalidowane mapowania każdego interfejsu,
  komplet eksportu/certified copy oraz gotowość medical monitoring/PV, jeśli dotyczy;
- mock inspection i formalne go/no-go sponsora/CRO, QA, regulatory, DPO oraz ownerów.

### 3. Site activation

- umowy i wymagane zgody ośrodka, aktywny PI i delegation log;
- training potwierdzone dla konfiguracji/releasu, właściwe dostępy i MFA;
- potwierdzone źródła danych, identity-linkage, lokalny sprzęt/integracje i procedury;
- gotowość SAE/urgent safety escalation, test komunikacji oraz podpisana decyzja
  aktywacyjna. Brak któregokolwiek wymagania blokuje enrolment i capture w ośrodku.
