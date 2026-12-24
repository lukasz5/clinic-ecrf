# Normy i regulacje

Stan źródeł: **13 lipca 2026 r.** Ta część wiki opisuje sposób użycia Clinic eCRF w środowisku regulowanym. Nie jest opinią prawną dla konkretnego protokołu i nie zastępuje decyzji sponsora, komisji bioetycznej, właściwego organu, QA ani IOD.

> Funkcja dostępna w aplikacji nie oznacza sama w sobie zgodności badania, zwalidowanego stanu systemu ani certyfikacji ISO. Zgodność powstaje dopiero przez połączenie właściwego prawa, zatwierdzonej konfiguracji, procedur, kompetentnych użytkowników i zachowanych dowodów.

## Jak czytać tę dokumentację

Obowiązuje następująca kolejność interpretacji:

1. bezpośrednio stosowane rozporządzenia UE i właściwe prawo krajowe;
2. decyzje właściwego organu i komisji bioetycznej dla danego badania;
3. obowiązujące wytyczne GCP/GMP i dokumenty organów UE;
4. normy dobrowolne oraz dobre praktyki, jeżeli sponsor włączył je do QMS, umowy albo planu walidacji;
5. SOP, polityki i instrukcje organizacji;
6. dokumentacja produktu Clinic eCRF.

Wytyczne MDCG nie są prawnie wiążące, ale przedstawiają wspólne rozumienie stosowania MDR i IVDR. Normy ISO oraz GAMP 5 nie są zezwoleniem regulatora ani automatycznym certyfikatem produktu.

## Profile zastosowania

| Profil | Intended use | Podstawowy zestaw do oceny | Właściciel decyzji |
| --- | --- | --- | --- |
| A | badanie obserwacyjne lub nieinterwencyjne | RODO, prawo krajowe, governance badawcze, ewentualnie GCP przyjęte umownie | Sponsor + Regulatory + IOD |
| B | badanie kliniczne produktu leczniczego | CTR 536/2014, CTIS, ICH E6(R3), EMA GCP, PV/EudraVigilance; GMP tylko dla procesów objętych GMP | Sponsor + QA + Regulatory/PV |
| C | badanie kliniczne wyrobu medycznego | MDR 2017/745, wymagania krajowe, MDCG, właściwe wydanie ISO 14155 | Sponsor/Manufacturer + QA/Regulatory |
| D | badanie działania IVD | IVDR 2017/746, wymagania krajowe, MDCG, ISO 20916 | Sponsor/Manufacturer + QA/Regulatory |
| MIXED | kombinacja profili | suma wymagań po analizie interfejsów i odpowiedzialności; wymagania nie przenoszą się automatycznie | Sponsor + interdyscyplinarny zespół QA/Regulatory/IOD |

## Rejestr podstawowych źródeł

| Obszar | Aktualne źródło | Znaczenie dla Clinic eCRF |
| --- | --- | --- |
| Badania lekowe | [Rozporządzenie (UE) nr 536/2014](https://eur-lex.europa.eu/eli/reg/2014/536/oj) | zgody, prowadzenie, bezpieczeństwo, CTIS, inspekcje i archiwizacja |
| GCP | [EMA: ICH E6(R3), Principles i Annex 1](https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline) | wersja obowiązująca w UE od 23 lipca 2025 r. |
| Systemy komputerowe GCP | [EMA guideline EMA/INS/GCP/112288/2023](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf) i [notice EMA/INS/GCP/467532/2019, wersja z 8 kwietnia 2026 r.](https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/notice-sponsors-validation-qualification-computerised-systems-used-clinical-trials_en.pdf) (pierwotnie opublikowane w 2020 r.) | walidacja intended use, integralność danych, dostawcy i dostęp do dowodów |
| GMP | [EudraLex Volume 4](https://health.ec.europa.eu/medicinal-products/eudralex/eudralex-volume-4_en) | Annex 11 dotyczy funkcji działających w zakresie GMP, a nie automatycznie całego eCRF |
| Dane osobowe | [RODO - rozporządzenie (UE) 2016/679](https://eur-lex.europa.eu/eli/reg/2016/679/oj) | role, podstawy, prawa osób, bezpieczeństwo, incydenty i transfery |
| CTR i RODO | [Opinia EROD 3/2019](https://www.edpb.europa.eu/our-work-tools/our-documents/opinion-art-70/opinion-32019-concerning-questions-and-answers_en) | rozdzielenie zgody na udział od podstawy przetwarzania danych |
| Wyroby | [MDR - rozporządzenie (UE) 2017/745](https://eur-lex.europa.eu/eli/reg/2017/745/oj) | badania kliniczne, bezpieczeństwo, urządzenia i raportowanie |
| IVD | [IVDR - rozporządzenie (UE) 2017/746](https://eur-lex.europa.eu/eli/reg/2017/746/oj) | performance studies, próbki, wyniki i bezpieczeństwo |
| MDCG | [Rejestr aktualnych wytycznych Komisji](https://health.ec.europa.eu/medical-devices-sector/new-regulations/guidance-mdcg-endorsed-documents-and-other-guidance_en) | aktualne formularze i wspólne interpretacje MDR/IVDR |
| PV | [EMA EudraVigilance electronic reporting](https://www.ema.europa.eu/en/human-regulatory-overview/research-development/pharmacovigilance-research-development/eudravigilance/eudravigilance-electronic-reporting) | E2B(R3), terminologie, testy partnera EDI, ACK/NACK i kanał produkcyjny |
| Bezpieczeństwo informacji | [ISO/IEC 27001:2022](https://www.iso.org/standard/27001) | wymagania dla organizacyjnego ISMS |
| Prywatność | [ISO/IEC 27701:2025](https://www.iso.org/standard/27701) | wymagania i wytyczne dla PIMS administratora lub procesora |
| Ciągłość działania | [ISO 22301:2019](https://www.iso.org/standard/75106.html) wraz z Amd 1:2024 | organizacyjny BCMS, BIA, plany i ćwiczenia |
| Wyroby - GCP | [ISO 14155:2026](https://www.iso.org/standard/83968.html) | aktualne wydanie dla badań klinicznych wyrobów; zastąpiło wydanie 2020 |
| IVD - good study practice | [ISO 20916:2019](https://www.iso.org/standard/69455.html) | wydanie potwierdzone w 2025 r. dla clinical performance studies |
| Dostępność | [WCAG 2.2](https://www.w3.org/TR/WCAG22/) | docelowy baseline produktu: poziom AA |
| Walidacja risk-based | [ISPE GAMP 5, wydanie 2](https://ispe.org/publications/guidance-documents/gamp-5-guide-2nd-edition) | dobrowolna dobra praktyka cyklu życia, a nie prawo ani certyfikat |

## Model odpowiedzialności i dowodów

| Warstwa | Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- | --- |
| Produkt | funkcje krytyczne są projektowane i testowane proporcjonalnie do ryzyka | role, audit trail, wersje, podpisy, blokady, eksport, readiness | specyfikacje, testy automatyczne, release notes i traceability dostawcy | **kandydat techniczny** | Product/Engineering |
| Środowisko | kwalifikowana, bezpieczna i odporna infrastruktura | KMS, WAF, monitoring, backup, DR i niezmienny storage po konfiguracji | IQ, skany, pentest, restore i DR report, dowody dostawców | **do kwalifikacji wdrożeniowej** | DevSecOps + Security + QA |
| Organizacja | QMS, SOP, kompetencje i nadzór dostawców | mechanizmy wspierające workflow i rozliczalność | zatwierdzone SOP, szkolenia, supplier assessment, audyty i CAPA | **poza kodem** | Sponsor/CRO QA |
| Badanie | konfiguracja realizuje protokół i decyzje organów | wersjonowany study build, maker-checker i fail-closed gates | URS/RTM, UAT, zatwierdzony protokół/ICF, DMP i release package | **per badanie** | Sponsor Study Team + QA |
| Eksploatacja | stan zwalidowany jest utrzymywany | alerty, access review, audit sweeps, retention i change control | periodic review, incydenty, deviations, CAPA i revalidation | **ciągłe** | System Owner + Process Owners |

## Znaczenie statusów

- **Kandydat techniczny** - mechanizm istnieje w kodzie i ma testy, ale nie jest jeszcze dowodem kwalifikacji środowiska ani UAT konkretnego badania.
- **Do kwalifikacji wdrożeniowej** - wymagane są rzeczywiste usługi, konfiguracja, testy i podpisany raport dla wybranego środowiska.
- **Per badanie** - konfigurację oraz intended use trzeba zatwierdzić oddzielnie dla wersji protokołu, krajów i interfejsów.
- **Poza kodem** - obowiązek wymaga decyzji, procedury, umowy, kompetencji albo działania człowieka.
- **Zamknięte** - status można nadać dopiero po wskazaniu zatwierdzonego dowodu, wersji i osoby zatwierdzającej.

## Przegląd zmian regulacyjnych

Regulatory Owner prowadzi rejestr źródeł i co najmniej kwartalnie, a także przed każdym istotnym wydaniem:

1. sprawdza EUR-Lex, EMA/ICH, Komisję Europejską, MDCG, EROD, ISO i W3C;
2. zapisuje datę sprawdzenia, wersję dokumentu i link do źródła;
3. ocenia wpływ na intended use, URS, ryzyko, SOP, umowy, szkolenia i walidację;
4. zakłada zmianę kontrolowaną albo uzasadnia brak działania;
5. aktualizuje macierz wymagań oraz plan rewalidacji.

Wersji norm nie należy ustalać na podstawie kopii znalezionej w Internecie. Źródłem statusu normy jest katalog ISO, a legalności stosowania w UE - właściwy akt i, jeżeli ma znaczenie, wykaz norm zharmonizowanych w Dzienniku Urzędowym UE.

## Powiązane strony

- [GCP, CTR i Annex 11](GCP-CTR-i-Annex-11)
- [GDPR i ochrona danych](GDPR-i-ochrona-danych)
- [MDR i IVDR](MDR-IVDR)
- [Pharmacovigilance, E2B i EudraVigilance](Pharmacovigilance-E2B-i-EudraVigilance)
- [ISO 27001, 27701 i 22301](ISO-27001-27701-22301)
- [ISO 14155 i 20916](ISO-14155-i-20916)
- [WCAG i dostępność](WCAG-i-dostepnosc)
- [CSV, GAMP 5 oraz IQ/OQ/PQ](CSV-GAMP5-IQ-OQ-PQ)
- [Macierz wymagań i dowodów](Macierz-wymagan-i-dowodow)
