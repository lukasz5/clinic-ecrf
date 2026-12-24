# MDR i IVDR

Stan źródeł: **13 lipca 2026 r.** Strona dotyczy profilu C - badania kliniczne wyrobu medycznego - oraz profilu D - badania działania wyrobu medycznego do diagnostyki in vitro. Zakres trzeba potwierdzić dla intended purpose wyrobu, rodzaju badania, krajów i statusu przed- lub po-wprowadzeniu do obrotu.

## Podstawy

- [Rozporządzenie (UE) 2017/745 - MDR](https://eur-lex.europa.eu/eli/reg/2017/745/oj) reguluje m.in. clinical investigations wyrobów; kluczowe są właściwe przepisy rozdziału VI i załącznika XV.
- [Rozporządzenie (UE) 2017/746 - IVDR](https://eur-lex.europa.eu/eli/reg/2017/746/oj) reguluje m.in. performance studies IVD; zastosowanie zależy m.in. od rodzaju studium, pobierania próbek i ryzyka.
- Komisja utrzymuje [portal clinical investigations i performance studies](https://health.ec.europa.eu/medical-devices-clinical-investigations-and-performance-studies_en), aktualny wykaz wymagań krajowych oraz [rejestr dokumentów MDCG](https://health.ec.europa.eu/medical-devices-sector/new-regulations/guidance-mdcg-endorsed-documents-and-other-guidance_en).
- Dokumenty MDCG nie są prawnie wiążące. Należy rejestrować wersję wykorzystaną do decyzji i ponownie sprawdzać listę przed submission oraz istotną zmianą.

## Granica produktu eCRF i oprogramowania medycznego

Rdzeń Clinic eCRF gromadzi, organizuje, przegląda, podpisuje i eksportuje dane. Nie diagnozuje, nie dobiera leczenia, nie ustala dawki i nie generuje autonomicznej rekomendacji dla pojedynczego pacjenta. Taki intended purpose nie powoduje automatycznie uznania całego systemu za medical device software.

Każda nowa funkcja, która interpretuje dane dla indywidualnej diagnozy, terapii, monitorowania fizjologicznego lub decyzji klinicznej, wymaga osobnej kwalifikacji i klasyfikacji na podstawie MDR/IVDR oraz [MDCG 2019-11 rev.1](https://health.ec.europa.eu/document/download/b45335c5-1679-4c71-a91c-fc7a4d37f12b_en). Ocena musi poprzedzać implementację claims, AI lub alertów klinicznych.

## Profil C - badanie kliniczne wyrobu

| Wymaganie | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| zatwierdzony Clinical Investigation Plan (CIP) | immutable plan version, endpoints, jurysdykcje, artifacts i niezależne zatwierdzenie execution release | zatwierdzony CIP, Investigator's Brochure, opinion/authorisation i country checklist | **wdrożone technicznie; decyzje zewnętrzne** | Sponsor/Manufacturer Regulatory + QA |
| wersja konfiguracji odpowiada CIP | powiązanie study build–CIP–endpoint–release, checksum i maker-checker | annotated CRF, RTM, UAT oraz podpisany study release | **wdrożone; UAT per badanie** | Clinical/DM + QA |
| identyfikowalność wyrobu i accountability | device/UDI registry, physical unit lifecycle i hash-chain zdarzeń | device accountability plan, shipping/receipt/use/return/destruction reconciliation | **workflow wdrożony; dane master do kwalifikacji** | Device Accountability Owner |
| bezpieczeństwo obejmuje właściwe zdarzenia | AE/ADE/SAE/SADE/USADE/device deficiency/new finding, niezależne oceny i wersje | safety plan, medical review, MDCG/country reportability assessment | **workflow wdrożony; decyzja medyczna wymagana** | Medical Safety + Regulatory |
| raportowanie jest terminowe i uzgodnione | zegary, owner, CAPA, reporting package, receipt i reconciliation | zgłoszenie do właściwego kanału, potwierdzenie organu i line listing | **pakiet lokalny; submission zewnętrzne** | Regulatory Safety |
| istotne modyfikacje są kontrolowane | nowa wersja planu/release, impact i blokada użycia draftu | ocena zgodnie z MDR/MDCG 2021-28, decyzja organu i re-consent, jeśli dotyczy | **kontrola techniczna; ocena zewnętrzna** | Sponsor Regulatory + QA |
| raport końcowy i podsumowanie są odtwarzalne | zamknięcie, export, evidence index, archive package i WORM receipt | clinical investigation report, summary, submission evidence i TMF | **technicznie wdrożone; publikacja zewnętrzna** | Sponsor + Medical Writer/Regulatory |

Pomocnicze dokumenty należy wybierać z bieżącego rejestru MDCG, m.in. MDCG 2024-3 dla zawartości CIP, MDCG 2024-5 dla Investigator's Brochure, MDCG 2020-10/1 rev.1 dla safety reporting oraz MDCG 2021-6 rev.1 dla pytań i odpowiedzi MDR.

## Profil D - performance study IVD

| Wymaganie | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| zatwierdzony Performance Study Plan (PSP) | immutable PSP, endpoints, jurisdictions, artifacts i execution release | zatwierdzony PSP, device/performance documentation, opinion/authorisation | **wdrożone technicznie; decyzje zewnętrzne** | Sponsor/Manufacturer Regulatory + QA |
| próbka ma pełny chain of custody | specimen/aliquot IDs, pobranie, objętość, warunki, transfer i append-only custody events | specimen handling manual, reconciliation, temperature/deviation evidence | **workflow wdrożony; procedura laboratoryjna otwarta** | Laboratory/Specimen Owner |
| wynik ma proweniencję | analyzer, assay/run, reagent/calibration references, source i result version | LIS/interface spec, metoda, raw evidence, golden dataset i UAT | **model wdrożony; LIS do kwalifikacji** | Laboratory + Data Management |
| jakość serii jest kontrolowana | QC status, independent override i reason/evidence | QC plan, acceptance criteria, exception review i CAPA | **workflow wdrożony; kryteria per PSP** | Laboratory QA |
| analiza jest odtwarzalna | immutable analysis snapshot z populacją, endpointem i hashami wejść | Statistical Analysis Plan, validated code, review i signed output | **snapshot wdrożony; walidacja statystyczna zewnętrzna** | Biostatistics + QA |
| safety reporting spełnia IVDR i wymagania krajowe | adverse event/device deficiency, zegary, package i receipt | klasyfikacja, MDCG 2024-4/country assessment i submission evidence | **workflow lokalny; kanał zewnętrzny** | Medical Safety + Regulatory |
| modyfikacja performance study jest kontrolowana | nowa wersja PSP/release i impact | ocena zgodnie z IVDR/MDCG 2022-20 oraz decyzja organu | **kontrola wdrożona; ocena zewnętrzna** | Regulatory + QA |

W szczególności należy sprawdzić aktualne: MDCG 2025-5 Q&A dla performance studies, MDCG 2022-19 dla dokumentów application/notification, MDCG 2022-20 dla substantial modifications oraz MDCG 2024-4 dla safety reporting.

## EUDAMED - stan na 13 lipca 2026 r.

Według [Komisji Europejskiej](https://health.ec.europa.eu/medical-devices-eudamed/overview_en) od 28 maja 2026 r. obowiązkowe są cztery moduły: Actor registration, UDI/Device registration, Notified Bodies & Certificates oraz Market Surveillance. Moduły Clinical Investigations & Performance Studies oraz Post-Market Surveillance/Vigilance pozostają w rozwoju.

Konsekwencje dla Clinic eCRF:

- system przechowuje pakiet, daty, ownera i receipt, ale nie udaje oficjalnego submission;
- do czasu uruchomienia właściwego modułu stosuje się aktualne procedury UE i krajowe;
- przed każdym go-live/submission Regulatory Owner sprawdza portal Komisji i wymagania państwa członkowskiego;
- integrację EUDAMED wolno oznaczyć „produkcyjną” dopiero po opublikowaniu interfejsu, kwalifikacji, testach i uzyskaniu realnego potwierdzenia odbioru.

## ISO 14155 i ISO 20916

MDR/IVDR są prawem. ISO 14155 i ISO 20916 są normami dobrowolnymi, chyba że ich stosowanie wynika z umowy, QMS lub innego wiążącego zobowiązania. Nie należy zakładać domniemania zgodności bez sprawdzenia aktualnego wykazu norm zharmonizowanych w Dzienniku Urzędowym UE.

- dla profilu C stosuje się aktualne [ISO 14155:2026](https://www.iso.org/standard/83968.html), które zastąpiło ISO 14155:2020;
- dla profilu D [ISO 20916:2019](https://www.iso.org/standard/69455.html) pozostaje opublikowane i zostało potwierdzone w 2025 r.;
- szczegółowe mapowanie znajduje się na stronie [ISO 14155 i 20916](ISO-14155-i-20916).

## Minimalny go/no-go C/D

1. zatwierdzone intended purpose i klasyfikacja badania oraz oprogramowania;
2. CIP albo PSP, endpoints, kraje, wymagania organu/komisji i plan safety;
3. study build powiązany z właściwą wersją planu i podpisany release;
4. role, szkolenia, accountability oraz procedury urządzeń/próbek;
5. zwalidowane interfejsy, mapowania, terminologie i jednostki;
6. testy zdarzeń bezpieczeństwa, modyfikacji, reconciliation i receipt;
7. UAT, mock inspection, archive/reconstruction i zatwierdzony Validation Summary Report;
8. potwierdzony rzeczywisty kanał submission dla każdego kraju.

## Źródła oficjalne

- [EUR-Lex: MDR](https://eur-lex.europa.eu/eli/reg/2017/745/oj)
- [EUR-Lex: IVDR](https://eur-lex.europa.eu/eli/reg/2017/746/oj)
- [Komisja Europejska: clinical investigations i performance studies](https://health.ec.europa.eu/medical-devices-clinical-investigations-and-performance-studies_en)
- [Komisja Europejska: MDCG endorsed documents](https://health.ec.europa.eu/medical-devices-sector/new-regulations/guidance-mdcg-endorsed-documents-and-other-guidance_en)
- [Komisja Europejska: EUDAMED](https://health.ec.europa.eu/medical-devices-eudamed/overview_en)
