# GCP, CTR i Annex 11

Stan źródeł: **13 lipca 2026 r.** Strona dotyczy przede wszystkim profilu B, lecz zasady integralności, proporcjonalności i wiarygodności danych mogą zostać przyjęte przez sponsora także w innych profilach.

## Co obowiązuje obecnie

- [Rozporządzenie (UE) nr 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj) stosuje się od 31 stycznia 2022 r. Od 31 stycznia 2023 r. CTIS jest pojedynczym punktem składania nowych wniosków; okres przejściowy starych badań zakończył się 30 stycznia 2025 r. Aktualny opis publikuje [Komisja Europejska](https://health.ec.europa.eu/medicinal-products/clinical-trials/clinical-trials-regulation-eu-no-5362014_en).
- [ICH E6(R3) Principles i Annex 1](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline) są obowiązującą wersją w UE od 23 lipca 2025 r. Sponsor powinien potwierdzić status Annex 2 przed powołaniem go jako obowiązującego dokumentu UE.
- [EMA Guideline on computerised systems and electronic data in clinical trials](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf), EMA/INS/GCP/112288/2023, obowiązuje od 9 września 2023 r.
- [EMA notice EMA/INS/GCP/467532/2019, wersja z 8 kwietnia 2026 r.](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf), pierwotnie opublikowane w 2020 r., podkreśla, że sponsor odpowiada ostatecznie za walidację i musi zapewnić inspektorom dostęp do dowodów, również gdy kwalifikację wykonywał dostawca.

## CTR i CTIS

Clinic eCRF jest systemem prowadzenia i rekonstrukcji danych badania. Nie zastępuje CTIS i nie powinien przedstawiać lokalnego rekordu jako skutecznego zgłoszenia do organu.

| Wymaganie | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| badanie ma zatwierdzony protokół i właściwą autoryzację | wersjonowany profil, study build, protokół/amendment i niezależna aktywacja | decyzja organu/komisji, numer CTIS, zatwierdzony protokół i release package | **per badanie** | Sponsor Regulatory + QA |
| substantial modification jest kontrolowana | amendment, impact, nowa wersja build i re-consent worklist | ocena substantial modification, zgłoszenie i potwierdzenie CTIS | **technicznie wdrożone; kanał zewnętrzny** | Regulatory + Study Manager |
| poważne naruszenie zgłaszane jest najpóźniej w 7 dni od uzyskania wiedzy | klasyfikacja, zegar, owner, eskalacja, pakiet i receipt | SOP serious breach, ocena medyczna/regulatory, potwierdzenie CTIS/authority | **technicznie wdrożone; decyzja i wysłanie zewnętrzne** | Sponsor QA/Regulatory |
| urgent safety measure jest rejestrowany i komunikowany | decyzja, zdarzenia, zegar, maker-checker i dowód odbioru | plan bezpieczeństwa, notyfikacja i potwierdzenie organu | **technicznie wdrożone; wykonanie zewnętrzne** | Medical + Regulatory |
| safety reporting ma właściwy kanał | CTIS companion dla raportów okresowych; osobny E2B outbox dla SUSAR | receipt CTIS lub ACK EudraVigilance i reconciliation | **adaptery lokalne; kwalifikacja kanałów otwarta** | PV + Regulatory |
| TMF jest zachowywany co najmniej 25 lat po zakończeniu badania, o ile inne prawo nie wymaga dłużej | klasy retencji, legal hold, zamknięcie, archiwum WORM i reconstruction package | plan retencji, wykaz TMF, receipt storage, test odczytu i decyzja zniszczenia | **kontrola techniczna; repozytorium do kwalifikacji** | TMF Owner + QA |

Retencja 25-letnia z art. 58 CTR dotyczy zawartości clinical trial master file. Nie wolno przekształcać jej w ogólną regułę zachowania wszystkich danych osobowych przez 25 lat.

## ICH E6(R3) i system komputerowy

Podejście powinno być proporcjonalne do ryzyka dla praw, bezpieczeństwa i dobrostanu uczestnika oraz do znaczenia danych dla wiarygodności wyniku. „Więcej testów wszystkiego” nie zastępuje identyfikacji critical-to-quality factors i krytycznych procesów/danych.

| Wymaganie GCP | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| system jest fit for purpose | wersjonowane wymagania, profile A–D/MIXED, fail-closed readiness i release gate | intended purpose, URS, risk assessment, RTM, IQ/OQ/PQ/UAT i Validation Summary Report | **kandydat techniczny; CSV otwarte** | Sponsor System Owner + QA/CSV |
| dane są kompletne, dokładne, identyfikowalne i odtwarzalne | wersje CRF, reguły, source/provenance, optimistic lock, reason for change i reconstruction v2 | testy ALCOA+, data review plan, audit-trail review i mock inspection | **wdrożone technicznie; wykonanie SOP otwarte** | Data Management + QA |
| zmiany nie nadpisują historii | append-only audit trail, old/new, actor, czas UTC, powód, request ID i chain verification | negatywne testy DB, przegląd audit trail, raport integralności i odchylenia | **wdrożone technicznie** | System Owner + QA |
| dostęp jest indywidualny i ograniczony | konta, role tenant/study/site, MFA, re-auth, granty regulowane i access review | access matrix, identity proofing, delegation/training log, recertyfikacja i offboarding | **mechanizmy wdrożone; cykl operacyjny otwarty** | Study Manager + IAM Owner |
| zaślepienie pozostaje skuteczne | rozdzielne granty blinded/unblinded, zaszyfrowane ramię i kontrolowane unblinding | leakage tests, statystyczna walidacja schedule, unblinding drill i post-review | **mechanizmy wdrożone; kwalifikacja per badanie** | Statistician + Medical + QA |
| elektroniczny podpis ma znaczenie i jest związany z rekordem | re-auth, identity/role/site, statement, hash danych i build, generacja po unlock | identity proofing, SOP podpisu, test zmiany po podpisie, eksport/certified copy | **wdrożone technicznie; akceptacja procesu otwarta** | Process Owner + QA |
| sponsor nadzoruje dostawców | rejestr parametrów, eksport/exit, readiness i kontrakty adapterów | supplier assessment, quality agreement, DPA/SLA, audit i test exit | **poza kodem / do wykonania** | Vendor Manager + QA/DPO |
| stan zwalidowany trwa przez cały cykl życia | kontrola zmian, immutable build, migracje, monitoring i archive package | release/change records, periodic review, revalidation i decommissioning plan | **narzędzia wdrożone; proces ciągły** | System Owner + QA/CSV |

## Annex 11 - kiedy ma zastosowanie

[EudraLex Volume 4 Annex 11](https://health.ec.europa.eu/document/download/8d305550-dd22-4dad-8463-2ddb4a1345f1_en) jest wytyczną GMP dotyczącą systemów komputerowych. Na 13 lipca 2026 r. wersją opublikowaną pozostaje rewizja ze stycznia 2011 r. Komisja zakończyła konsultacje nad [projektem zrewidowanego Annex 11 i nowego Annex 22](https://health.ec.europa.eu/consultations/stakeholders-consultation-eudralex-volume-4-good-manufacturing-practice-guidelines-chapter-4-annex_en), ale projekt nie może być traktowany jako obowiązujący tekst.

Annex 11 stosuje się do Clinic eCRF tylko w takim zakresie, w jakim konkretny moduł wspiera proces GMP, np. zarządzanie IMP, operację związaną z QP release, magazynowanie lub dystrybucję produktu badanego. Sam fakt, że system obsługuje badanie kliniczne, nie obejmuje automatycznie całego eCRF zakresem GMP.

| Wymaganie w zakresie GMP | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| zdefiniowany zakres GMP i właściciel procesu | osobny profil/funkcje RTSM oraz IMP, wydzielone granty | scope memo, process map, product/process risk assessment | **decyzja zewnętrzna** | GMP Process Owner + QA |
| system i infrastruktura są kwalifikowane | release gate, konfiguracja, backup, logi, KMS adapter, disaster readiness | URS, supplier assessment, IQ/OQ/PQ, raport walidacji | **techniczny baseline; kwalifikacja otwarta** | CSV + DevSecOps + QA |
| integralność i audit trail danych GMP | append-only zdarzenia, chain i reason for change | test audit trail, periodic review i exception handling | **kontrola wdrożona; review SOP otwarte** | GMP QA |
| ciągłość, backup i archiwizacja | backup manifest, off-cluster target, restore/DR gate, WORM | wykonany restore, DR exercise i dowody retencji | **adaptery/gates; rzeczywiste dowody otwarte** | Infrastructure Owner + QA |

## Minimalny pakiet dowodowy przed użyciem

1. intended purpose oraz pisemna klasyfikacja zakresu CTR/GCP/GMP;
2. zatwierdzone URS, ocena ryzyka critical data/processes i RTM;
3. supplier assessment oraz dostęp do dokumentacji kwalifikacyjnej dostawcy;
4. IQ środowiska i OQ funkcji krytycznych;
5. PQ/UAT study build z syntetycznymi danymi i reprezentatywnymi rolami;
6. testy audit trail, podpisu, lock/unlock, eksportu, backup/restore, DR i archiwum;
7. zatwierdzone SOP, role, szkolenia i plan okresowego przeglądu;
8. podpisany Validation Summary Report oraz decyzja go/no-go.

## Źródła oficjalne

- [EUR-Lex: rozporządzenie (UE) nr 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj)
- [Komisja Europejska: CTR i CTIS](https://health.ec.europa.eu/medicinal-products/clinical-trials/clinical-trials-regulation-eu-no-5362014_en)
- [EMA: ICH E6 Good Clinical Practice](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline)
- [EMA GCP Inspectors Working Group i aktualne wytyczne](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/compliance-research-development/good-clinical-practice/good-clinical-practice-inspectors-working-group)
- [EudraLex Volume 4](https://health.ec.europa.eu/medicinal-products/eudralex/eudralex-volume-4_en)
