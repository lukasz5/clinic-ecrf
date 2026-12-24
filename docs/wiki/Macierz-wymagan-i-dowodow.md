# Macierz wymagań i dowodów

Stan: **13 lipca 2026 r.** Macierz jest punktem startowym Requirements Traceability Matrix. Nie jest podpisanym RTM konkretnego wdrożenia ani opinią prawną. Przed go-live sponsor uzupełnia identyfikatory URS/FS/testów, wersje, linki do niezmiennych dowodów, wyniki i podpisy.

## Statusy

| Kod | Znaczenie |
| --- | --- |
| **T** | kontrola istnieje w kandydacie technicznym produktu i jest objęta testami repozytorium |
| **K** | wymaga konfiguracji i kwalifikacji rzeczywistego środowiska/dostawcy |
| **P** | wymaga konfiguracji, testów i zatwierdzenia per badanie |
| **O** | wymaga procedury, kompetencji, umowy, przeglądu lub decyzji organizacyjnej |
| **X** | wymaga działania albo receipt z zewnętrznego systemu/organu |

Status **T** nie oznacza „zgodny/certyfikowany”. Pozycja może zostać zamknięta dopiero po podaniu zatwierdzonego dowodu dla konkretnej wersji i zakresu.

## Źródła skrócone

- **CTR:** [rozporządzenie (UE) nr 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj)
- **E6:** [ICH E6(R3), Principles i Annex 1](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline)
- **EMA-CS:** [EMA/INS/GCP/112288/2023](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf) oraz [notice EMA/INS/GCP/467532/2019, wersja z 8.04.2026 r.](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf) (pierwotnie opublikowane w 2020 r.)
- **GDPR:** [rozporządzenie (UE) 2016/679](https://eur-lex.europa.eu/eli/reg/2016/679/oj)
- **MDR/IVDR:** [2017/745](https://eur-lex.europa.eu/eli/reg/2017/745/oj) / [2017/746](https://eur-lex.europa.eu/eli/reg/2017/746/oj)
- **EV:** [EMA EudraVigilance electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting)
- **ISO-IS:** [ISO/IEC 27001:2022](https://www.iso.org/standard/27001), [ISO/IEC 27701:2025](https://www.iso.org/standard/27701), [ISO 22301:2019](https://www.iso.org/standard/75106.html)
- **ISO-C:** [ISO 14155:2026](https://www.iso.org/standard/83968.html), [ISO 20916:2019](https://www.iso.org/standard/69455.html)
- **WCAG:** [WCAG 2.2](https://www.w3.org/TR/WCAG22/)
- **GAMP:** [ISPE GAMP 5, wydanie 2](https://ispe.org/publications/guidance-documents/gamp-5-guide-2nd-edition), jako dobra praktyka, nie źródło prawa.

## Governance i walidacja

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| GOV-01 / E6, EMA-CS | intended use, profile i granice są jawne | wersjonowany profil A–D/MIXED i feature gates | zatwierdzone Intended Purpose/Regulatory Scope | **T/P/O** | Product + Regulatory + QA |
| GOV-02 / E6 | critical-to-quality factors sterują kontrolami | build-scoped plans, risk fields, RBM/KRI/QTL | Quality Management Plan i risk register | **T/P/O** | Sponsor QA + Clinical |
| CSV-01 / EMA-CS | system jest zwalidowany dla intended use | immutable release, automated tests i preflight | VMP, URS/FS/DS, RTM, IQ/OQ/PQ/UAT, VSR | **T/K/P/O** | Sponsor System Owner + CSV/QA |
| CSV-02 / EMA-CS | sponsor ocenia dowody dostawcy i zachowuje odpowiedzialność | release evidence, export/exit i provider gates | supplier assessment, quality agreement, audit i exit test | **T/K/O** | Vendor Manager + QA/DPO |
| CSV-03 / E6, GAMP | zmiana utrzymuje stan zwalidowany | versioning, migrations, change/release gates i rollback | impact assessment, approvals, regression/revalidation | **T/P/O** | Change Owner + QA/CSV |
| CSV-04 / E6 | stan jest okresowo przeglądany | sweeps, metrics, access review i evidence exports | periodic review, incidents/CAPA, vendor i regulatory review | **T/O** | System Owner + QA |
| ARCH-01 / EMA-CS | inspekcja może odtworzyć przebieg badania | reconstruction v2, evidence index, viewer/export i hashes | mock inspection i participant reconstruction protocol | **T/P/O** | QA/TMF Owner |

## GCP, dane i dostęp

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| GCP-01 / E6 | dane są wiarygodne, identyfikowalne i fit for purpose | CRF v3, reguły, provenance, versions i query lifecycle | DMP, annotated CRF, edit-check spec, OQ/PQ | **T/P/O** | Data Management |
| GCP-02 / E6, EMA-CS | brak cichego nadpisywania | old/new, actor, UTC, reason, source/request ID i audit chain | negative DB tests, audit review SOP i chain report | **T/O** | System Owner + QA |
| GCP-03 / E6 | źródła i transkrypcja są zdefiniowane | source per field, staging i reconciliation | Source Data Agreement/Location List i interface diagrams | **T/P/O** | Investigator + DM |
| IAM-01 / E6, ISO-IS | indywidualne konta i least privilege | tenant/study/site scopes, MFA, re-auth i regulated grants | identity proofing, access matrix i negative tests | **T/K/O** | IAM Owner + Study Manager |
| IAM-02 / E6, ISO-IS | dostęp pozostaje aktualny | expiry, revoke/renew, training/delegation checks i access campaigns | JML/offboarding i okresowa recertyfikacja | **T/O** | IAM/Study Owner |
| ESIG-01 / E6, EMA-CS | podpis wskazuje osobę, znaczenie i rekord | identity/role/site, statement, auth, data/build hash i generation | SOP, identity proofing, OQ zmiany po podpisie i export verification | **T/P/O** | Process Owner + QA |
| BLIND-01 / E6 | zaślepienie jest chronione | blinded/unblinded scopes, encrypted arm i controlled break | leakage tests, stats review, drill i post-review | **T/P/O** | Statistician + Medical + QA |
| LOCK-01 / E6 | freeze/lock i unlock są kontrolowane | scope freeze, dual sign-off, hard lock, maker-checker unlock i re-sign | lock checklist, open-items report i unlock drill | **T/P/O** | Data Management + QA |
| CONS-01 / CTR, E6 | właściwa wersja ICF i re-consent | country/site/language/build selection, consent events i capture gates | ethics-approved ICF, consent SOP i UAT | **T/P/X/O** | Sponsor + PI + Ethics/Regulatory |

## CTR, PV i archiwizacja

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| CTR-01 / CTR | protokół i substantial modifications mają kontrolowane wersje | amendment, impact, build i re-consent worklist | decision/opinion, CTIS receipt i signed release | **T/P/X/O** | Regulatory + QA |
| CTR-02 / CTR | serious breach najpóźniej w 7 dni | classification, clock, escalation, package i receipt gate | SOP, regulatory assessment i CTIS/authority evidence | **T/X/O** | Sponsor QA/Regulatory |
| CTR-03 / CTR | urgent safety measure jest terminowo komunikowany | decision/event chain, clock i package | medical decision, communication i authority receipt | **T/X/O** | Medical + Regulatory |
| PV-01 / CTR | SAE/SUSAR ma udokumentowany awareness i ocenę | awareness event, independent assessments i immutable versions | Safety Management Plan, medical review i source verification | **T/P/O** | PV/Medical Monitor |
| PV-02 / CTR | SUSAR dotrzymuje 7+8/15 dni | deadline policy, worklist, overdue escalation i follow-up | clock boundary tests i reconciliation SOP | **T/P/O** | PV Operations |
| PV-03 / EV | ICSR spełnia E2B(R3), EU rules i terminologie | local structural draft, hashes i versioning | official XSD/business-rule validation, mapping, MedDRA/EDQM evidence | **T/K/P/X** | PV System Owner + CSV |
| PV-04 / EV | transmisja ma ACK/NACK, retry i reconciliation | signed outbox, lease, idempotency, DLQ i signed callback | EMA partner registration/testing, end-to-end qualification i daily reconciliation | **T/K/X/O** | EV Integration Owner + PV Ops |
| CTIS-01 / CTR | CTIS pozostaje oficjalnym kanałem | companion calendar, package, maker-checker i receipt | CTIS dry run, user roles i real receipt | **T/X/O** | Regulatory Operations |
| RET-01 / CTR | TMF co najmniej 25 lat po zakończeniu | class retention, legal hold, archive request/approval i WORM | retention schedule, provider receipt, retrieval i destruction approval | **T/K/P/O** | TMF/Records Owner + QA |

## Prywatność i bezpieczeństwo

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| PRIV-01 / GDPR | cele, art. 6/9, odbiorcy i transfery są zatwierdzone | versioned privacy policy release i fail-closed purpose binding | legal-basis matrix, ROPA, DPIA i privacy notices | **T/P/O** | Administrator + IOD |
| PRIV-02 / GDPR | minimalizacja i privacy by design/default | pseudonimowy ID, separated identity ref, field controls i AI DLP | data inventory, DPIA i privacy change review | **T/P/O** | Product + DM + IOD |
| PRIV-03 / GDPR | prawa osób są obsługiwane terminowo | request/action lifecycle, export, rectification, restriction i disposition | identity proofing, decision records i response evidence | **T/O** | Privacy Operations + IOD |
| PRIV-04 / GDPR | naruszenie ma 72 h clock i właściwe komunikacje | incident chain, risk/containment, clock, outbox i disposition | breach exercise, DPA SLA, authority/subject evidence i CAPA | **T/K/X/O** | Security Incident Lead + IOD |
| SEC-01 / GDPR, ISO-IS | poufność i integralność | RBAC, encrypted fields, TLS, HMAC/Ed25519, KMS adapter i audit chain | threat model, pentest, key rotation i SIEM tests | **T/K/O** | Security Owner |
| SEC-02 / ISO-IS | podatności i bezpieczny SDLC są kontrolowane | dependency audits, tests, immutable build i release gate | SAST/SCA/SBOM, review, patch SLA i exception register | **T/K/O** | AppSec + Engineering |
| BCM-01 / ISO-IS | ciągłość ma zatwierdzone RPO/RTO | health/readiness, backup manifest, restore/DR and fail-closed gates | BIA, strategy, restore/failover/failback report | **T/K/O** | BC/Infrastructure Owner |
| VEND-01 / GDPR, ISO-IS | podprocesorzy i transfery są nadzorowane | allowlisted signed adapters, region/vendor config i exit export | DPA/SCC/TIA, supplier audit, subprocessor register i exit test | **T/K/O** | Vendor Manager + IOD/Security |
| AI-01 / GDPR, E6 | AI ma cel, minimalne dane i human oversight | disabled by default, model/prompt/dataset release, DLP, no-store i kill switch | classification, DPIA, provider assessment, bias/drift/override tests | **T/K/P/O** | AI Owner + IOD/QA |

## MDR, IVDR i badania wyrobów

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| MDSW-01 / MDR, MDCG | intended purpose software jest oceniony | core zakazuje diagnosis/dose/therapy; regulowane features są wydzielone | qualification/classification memo i claims review | **T/P/O** | Product + Medical Device Regulatory |
| MDR-01 / MDR, ISO-C | CIP i execution release są wersjonowane | plan/endpoints/jurisdictions/artifacts/build linkage | approved CIP/IB, authority/ethics evidence i UAT | **T/P/X/O** | Sponsor/Manufacturer + QA |
| MDR-02 / MDR | device traceability i accountability | UDI/device/unit registry i append-only lifecycle | shipping/use/return/destruction reconciliation | **T/P/O** | Device Accountability Owner |
| MDR-03 / MDR, MDCG | device safety/reportability i CAPA | AE/ADE/SAE/SADE/USADE/DD/new finding, assessments i CAPA | Safety Plan, medical/regulatory decision, submission receipt i effectiveness review | **T/P/X/O** | Medical Safety + Regulatory |
| IVDR-01 / IVDR, ISO-C | PSP i execution release są wersjonowane | plan/endpoints/jurisdictions/artifacts/build linkage | approved PSP, authority/ethics evidence i UAT | **T/P/X/O** | Sponsor/Manufacturer + QA |
| IVDR-02 / IVDR, ISO-C | specimen ma chain of custody | specimen/aliquot/volume/condition/custody events | handling plan, stability/temperature evidence i reconciliation | **T/P/O** | Laboratory/Specimen Owner |
| IVDR-03 / IVDR, ISO-C | wynik i QC mają proweniencję | analyzer/assay/run/reagent/calibration/source/QC/override versions | equipment/LIS qualification, golden dataset, QC plan i CAPA | **T/K/P/O** | Laboratory + Lab QA |
| IVDR-04 / IVDR | analiza jest odtwarzalna | immutable population/endpoint/input snapshot i hashes | SAP, validated code, independent review i final report | **T/P/O** | Biostatistics + QA |
| EUD-01 / MDR/IVDR | właściwy kanał UE/krajowy jest użyty | local submission package i receipt record | aktualna ocena EUDAMED/kraju i real receipt | **T/X/O** | Regulatory Operations |

## Integracje, dostępność i eksploatacja

| ID / źródło | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| INT-01 / EMA-CS | każdy interfejs i transformacja są zwalidowane | HMAC/nonce/time, quarantine, versioned mapping, review i reconciliation | ICD, golden set, failure/duplicate/out-of-order tests i sign-off | **T/K/P/O** | Integration Owner + DM/QA |
| INT-02 / E6 | terminologie i jednostki mają wersję/licencję | terminology registry, content hash i coding decisions | license/version register, qualified lookup i conversion tests | **T/K/P/O** | Coding/Lab Data Owner |
| INT-03 / E6 | FHIR/HL7 nie nadpisuje bezpośrednio CRF | controlled staging, identity quarantine i human reconciliation | interface qualification i Source Data Agreement | **T/K/P/O** | Integration Owner + Investigator/DM |
| ACC-01 / WCAG | krytyczne procesy są dostępne | semantic baseline, keyboard/focus, errors/live, reduced motion i target size | full WCAG 2.2 AA audit, AT/zoom/reflow/usability report | **T/P/O** | Accessibility Lead + QA |
| OPS-01 / EMA-CS, ISO-IS | krytyczny backlog blokuje gotowość | protected readiness, sweeps i mandatory release gate | alert routing, on-call drill i signed operational report | **T/K/O** | SRE/Operations + QA |
| OPS-02 / ISO-IS | wydajność odpowiada zatwierdzonemu envelope | k6 scenarios, health metrics i capacity hooks | load/soak/failover report w kwalifikowanym środowisku | **T/K/P/O** | Performance/SRE Owner |

## Jak uzupełnić macierz do podpisu

Dla każdego wiersza sponsor dodaje:

1. applicability: tak/nie z uzasadnieniem dla profilu, kraju i intended use;
2. identyfikatory URS, risk/control, FS/DS/configuration item;
3. commit/release/image digest i study build hash;
4. test ID, environment ID, wynik, deviation/CAPA i retest;
5. link do niezmiennego dowodu oraz jego checksum;
6. residual risk i decyzję akceptacji;
7. imię/rolę wykonawcy, reviewera i approvera oraz daty;
8. trigger i termin następnego przeglądu.

## Minimalna reguła zamknięcia

Wymaganie jest „zamknięte” tylko wtedy, gdy:

- źródło i applicability są aktualne;
- kontrola odpowiada wymaganiu i wersji używanej produkcyjnie;
- test obejmuje pozytywny, negatywny i failure path proporcjonalnie do ryzyka;
- dowód jest kompletny, czytelny, chroniony i odtwarzalny;
- deviations są zamknięte albo formalnie zaakceptowane;
- niezależny reviewer i właściwy Process Owner/QA zatwierdzili wynik.

ISO, GAMP, automatyczne testy i funkcje produktu wspierają wykazanie kontroli, lecz żaden z tych elementów samodzielnie nie zamyka wymogu prawnego ani nie tworzy certyfikacji.
