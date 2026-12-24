# CSV, GAMP 5 oraz IQ/OQ/PQ

Na tej stronie **CSV** oznacza Computerised System Validation, a nie format pliku comma-separated values. Stan źródeł: **13 lipca 2026 r.**

> GAMP 5 jest dobrowolną dobrą praktyką ISPE. Nie jest rozporządzeniem, certyfikatem produktu ani zamiennikiem ICH E6(R3), CTR, MDR/IVDR, RODO czy Annex 11. Zastosowanie GAMP powinno być proporcjonalne, udokumentowane i osadzone w QMS sponsora.

## Podstawa podejścia

- [ICH E6(R3)](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline) wymaga podejścia fit for purpose i proporcjonalnego do ryzyka uczestników oraz znaczenia danych.
- [EMA guideline EMA/INS/GCP/112288/2023](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf) określa oczekiwania wobec systemów komputerowych i elektronicznych danych w badaniach.
- [EMA notice EMA/INS/GCP/467532/2019, wersja z 8 kwietnia 2026 r.](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf), pierwotnie opublikowane w 2020 r., potwierdza ostateczną odpowiedzialność sponsora za walidację oraz dostęp inspektorów do dowodów dostawcy.
- [ISPE GAMP 5, wydanie 2 z lipca 2022 r.](https://ispe.org/publications/guidance-documents/gamp-5-guide-2nd-edition) dostarcza risk-based lifecycle framework, uwzględniający dostawców, iteracyjne wytwarzanie i automatyzację.
- [GAMP Good Practice Guide dla systemów GCP, wydanie 2](https://ispe.org/pharmaceutical-engineering/ispeak/ispe-releases-updated-ispe-gampr-good-practice-guide-validation) został opublikowany przez ISPE w 2024 r. i może być źródłem pomocniczym po nabyciu/licencjonowaniu.

Annex 11 jest benchmarkiem dla funkcji w zakresie GMP. Formalna applicability wynika z intended use i mapy procesów GMP/IMP; nie obejmuje automatycznie całego eCRF.

## Trzy oddzielne poziomy walidacji

| Poziom | Przedmiot | Przykładowy dowód | Właściciel |
| --- | --- | --- | --- |
| platforma produktu | wspólny kod, modele, bezpieczeństwo, audit, export, deployment | specyfikacje dostawcy, testy automatyczne, release package, SBOM i known issues | Clinic eCRF Product/Engineering + Vendor QA |
| środowisko | konkretny hosting, wersje, sieć, KMS, backup, monitoring, dostawcy | IQ, konfiguracja, skany, restore/DR, capacity i provider qualification | DevSecOps/Infrastructure + Sponsor QA |
| konfiguracja badania | protokół, CRF, reguły, wizyty, role, safety, interfejsy, kraje | annotated CRF, study URS/RTM, test build, PQ/UAT i signed release | Sponsor Study Team + DM/QA |

Zatwierdzenie platformy nie waliduje automatycznie nowego study build. UAT badania nie zastępuje kwalifikacji infrastruktury.

## Cykl życia i traceability

```text
Intended purpose i regulatory scope
  → URS i critical data/processes
  → risk assessment i kontrola
  → FS/DS / configuration specification
  → implementacja i review
  → test automatyczny / OQ / PQ / UAT
  → deviation/CAPA i retest
  → release approval
  → monitoring, periodic review i change control
  → decommissioning/archiwizacja
```

| Artefakt | Minimalna zawartość | Zatwierdzający | Status w Clinic eCRF |
| --- | --- | --- | --- |
| Intended Purpose / Regulatory Scope | profile A–D/MIXED, użytkownicy, granice, wyłączenia i decyzja GMP/MDSW/AI | Product + Regulatory + QA | **szablon/założenia dostępne; per wdrożenie** |
| Validation Plan | zakres, strategia risk-based, role, deliverables, akceptacja i odchylenia | CSV Lead + QA | **VMP bazowy istnieje; wykonanie otwarte** |
| URS | jednoznaczne, testowalne wymagania użytkownika z krytycznością | Process Owners + QA | **do przygotowania dla klienta/badania** |
| FS/DS/config spec | zachowanie, dane, interfejsy, bezpieczeństwo i konfiguracja | Engineering/Architecture + QA | **część w kodzie/dokumentacji; formalizacja per release** |
| Risk Assessment | wpływ na participant safety, rights, data reliability i privacy | QA + Clinical/DM/Security | **do wykonania dla intended use** |
| RTM | URS → ryzyko → specyfikacja → implementacja → test → evidence | CSV Lead + QA | **do wygenerowania i zatwierdzenia** |
| IQ/OQ | środowisko oraz funkcje krytyczne | DevSecOps/CSV + QA | **automatyczny baseline; formalne protokoły otwarte** |
| PQ/UAT | reprezentatywne użycie konfiguracji badania | Sponsor users + QA | **per badanie** |
| Validation Summary Report | zakres, wyniki, deviations, residual risk i decyzja | System Owner + QA | **wymagany przed go-live** |
| Periodic Review | zmiany, incydenty, CAPA, dostęp, vendorzy, backup/DR i stan walidowany | System Owner + QA | **proces cykliczny** |

Każdy artefakt powinien mieć ID, wersję, ownera, status, daty, approvers i historię zmian. Link do bieżącego pliku bez zamrożonego hasha/wersji nie jest wystarczającym dowodem release.

## IQ - Installation Qualification

IQ potwierdza, że zatwierdzona wersja została poprawnie zainstalowana w kontrolowanym środowisku.

Minimalny zakres:

- identyfikator środowiska, region, tenancy i network boundaries;
- digest/podpis obrazu, wersje runtime, systemu, bazy, Redis, proxy i workerów;
- lockfiles, SBOM, wynik vulnerability/secret scan i exception register;
- migracje, seed/configuration manifest, scheduler, kolejki i time synchronization;
- TLS, DNS, WAF, firewall, KMS/secrets oraz rotacja certyfikatów;
- monitoring, SIEM/log shipping, alert routing i on-call;
- storage podstawowy, archive/WORM i off-cluster immutable backup;
- wynik backupu, restore, RPO/RTO i DR prerequisites;
- konta administracyjne, least privilege i break-glass;
- approved supplier/service versions oraz umowy.

| Kryterium IQ | Kontrola techniczna | Dowód | Status | Właściciel |
| --- | --- | --- | --- | --- |
| dokładnie zatwierdzony artefakt | immutable container build i release stage | digest, signature, provenance i release record | **build wdrożony; podpis/provenance środowiskowe** | Release Manager |
| poprawna konfiguracja | production preflight i mandatory release gate | podpisany IQ protocol, config export bez sekretów i wynik gate | **gate wdrożony; wykonanie per env** | DevSecOps + CSV |
| zależności działają | health/readiness dla aplikacji, bazy, kolejki i storage | timestamped output, monitoring i alert test | **mechanizmy wdrożone** | SRE |
| backup/DR są realne | manifest, receipts i fail-closed readiness | restore report i DR exercise | **mechanizmy wspierają; test zewnętrzny otwarty** | Infrastructure + QA |

## OQ - Operational Qualification

OQ potwierdza funkcjonalność względem zatwierdzonych wymagań, w tym granice, błędy i próby obejścia. Dane są syntetyczne.

Zakres krytyczny Clinic eCRF:

- izolacja tenant/study/site oraz role pozytywne i negatywne;
- MFA, session, re-auth, delegation/training expiry i access review;
- draft/review/publish CRF/build, checksum i próba mutacji wersji aktywnej;
- consent/re-consent/withdrawal i enrollment/capture gates;
- typy, granice, jednostki, partial/missing, repeating groups i reguły;
- optimistic locking, concurrent edits, reason for change i query lifecycle;
- audit old/new/actor/time/source, próba DB update/delete i chain verification;
- SDV/SDR, signature, soft freeze, hard lock, unlock i ponowny podpis;
- safety clocks, duplicate/follow-up, E2B outbox/ACK/DLQ i reconciliation;
- RTSM/blinding/unblinding/IMP, jeśli objęte zakresem;
- device/specimen/lab/QC workflows dla profilu C/D;
- privacy purpose binding, DSAR, restriction, incident 72 h i signed receipt;
- eksport, ODM, certified copy, reconstruction, archive i WORM verification;
- integracje: auth, replay, timeout, retry, duplicate, out-of-order, quarantine i reconciliation;
- backup/restore, degraded dependency i fail-closed readiness.

Test ma: ID, powiązany URS/risk, preconditions, dane, kroki, expected result, actual result, dowód, wykonawcę, datę, wersję i reviewer. Screenshot bez kroków, expected result i wersji środowiska nie jest samodzielnym testem.

## PQ i UAT

**PQ** wykazuje działanie rozwiązania w reprezentatywnym procesie i środowisku. **UAT** potwierdza przez uprawnionych użytkowników, że study build nadaje się do intended use. Organizacja może połączyć protokoły, jeśli role, kryteria i traceability są jednoznaczne.

Minimalne scenariusze study-specific:

1. screening/enrollment oraz screen failure;
2. consent, re-consent po amendment i withdrawal;
3. wizyty planowe, missed, unscheduled oraz late data;
4. capture, repeating row, query, correction, SDV/SDR i investigator sign-off;
5. odchylenie, soft freeze, lock, kontrolowany unlock i re-sign;
6. SAE/SUSAR i eskalacja, jeżeli profil B;
7. randomizacja/dispensing/unblinding/IMP, jeżeli w zakresie;
8. urządzenie i safety, jeżeli profil C;
9. specimen–aliquot–run–QC–result, jeżeli profil D;
10. eksport/ODM, reconciliation, archive i rekonstrukcja losowego uczestnika.

UAT wykonują reprezentanci sponsora/CRO, ośrodka/PI, Data Management, PV/laboratorium/urządzeń odpowiednio do profilu i QA. Developer nie powinien być jedynym wykonawcą i zatwierdzającym.

## Deviations i kryteria go/no-go

Odchylenie zawiera:

- wymaganie i krok testu;
- actual vs expected oraz obiektywny dowód;
- wpływ na prawa/bezpieczeństwo uczestnika, integralność danych, prywatność i compliance;
- klasyfikację, containment, root cause, correction/CAPA;
- retest, residual risk, ownera i approvals.

Release jest zabroniony przy:

- otwartym Critical/High wpływającym na safety, consent, eligibility, blinding, endpoint, audit, signature, lock, export albo privacy isolation;
- luce URS–test w RTM dla funkcji krytycznej;
- niewyjaśnionej utracie lub niespójności danych;
- nieudanym restore/DR lub interface reconciliation w wymaganym zakresie;
- braku PQ/UAT konkretnego study build;
- braku decyzji QA/System Ownera i podpisanego Validation Summary Report.

## Agile, automatyzacja i dowody dostawcy

GAMP nie wymaga liniowego modelu „waterfall”. Iteracje są dopuszczalne, jeśli:

- wymagania i ryzyko mają wersje i historię;
- definition of done obejmuje wymagane dowody;
- automated tests są kontrolowane, reviewowane i powiązane z RTM;
- pipeline i narzędzia są ocenione proporcjonalnie do tego, jak wspierają decyzję jakościową;
- release zamraża kod, konfigurację, zależności, wyniki i deviations;
- sponsor ocenia adekwatność pakietu dostawcy zamiast przyjmować go bezkrytycznie.

Sponsor może wykorzystać dowody Clinic eCRF po supplier assessment, lecz pozostaje odpowiedzialny za swoje intended use, środowisko, konfigurację badania, interfejsy, procedury i UAT.

## Zmiana i rewalidacja

Każda zmiana otrzymuje impact assessment. Rewalidację uruchamiają w szczególności zmiany:

- intended purpose, profilu lub przepisów/wytycznych;
- krytycznej logiki CRF, eligibility, safety, randomizacji, blinding lub endpointów;
- audit trail, podpisu, retencji, archiwum albo rekonstrukcji;
- platformy bazy, systemu, KMS, regionu, hostingu lub kluczowego dostawcy;
- mapowania/terminologii interfejsu lub migracja danych;
- modelu/promptu/datasetu AI w regulowanym use-case;
- wynikające z incydentu, CAPA albo znaczącego driftu.

Periodic review odbywa się co najmniej zgodnie z VMP i po zdarzeniu wyzwalającym. Musi objąć releases, incidents, deviations/CAPA, access, vendor status, vulnerabilities, audit review, backup/DR, capacity, zmiany prawa oraz decommissioning readiness.

## Decommissioning

Plan wyłączenia powstaje przed go-live i obejmuje freeze, końcowe reconciliation, podpisane eksporty danych/metadanych/audytu/queries/signatures, checksums, niezależny viewer, chain of custody, przekazanie własności, retencję/legal hold, wygaszenie dostępów, usunięcie po potwierdzonym odbiorze oraz dowód zakończenia u podprocesorów i w backupach.

## Źródła oficjalne i branżowe

- [EMA: ICH E6(R3)](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline)
- [EMA: computerised systems and electronic data in clinical trials](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf)
- [EMA: notice on validation and qualification, EMA/INS/GCP/467532/2019, wersja z 8.04.2026 r.](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf) (pierwotnie opublikowane w 2020 r.)
- [Komisja Europejska: EudraLex Volume 4](https://health.ec.europa.eu/medicinal-products/eudralex/eudralex-volume-4_en)
- [ISPE: GAMP 5 Guide, wydanie 2](https://ispe.org/publications/guidance-documents/gamp-5-guide-2nd-edition)
