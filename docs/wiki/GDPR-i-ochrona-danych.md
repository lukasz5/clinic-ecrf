# GDPR i ochrona danych

Stan źródeł: **13 lipca 2026 r.** „GDPR” i „RODO” oznaczają na tej stronie [rozporządzenie (UE) 2016/679](https://eur-lex.europa.eu/eli/reg/2016/679/oj). Ostateczny podział ról, podstawy przetwarzania, okresy retencji i zakres praw osób zatwierdza administrator wraz z IOD i doradcą prawnym.

## Najpierw role i cele

W typowym modelu sponsor jest administratorem danych badania, ośrodek może być odrębnym albo wspólnym administratorem zależnie od rzeczywistych decyzji, a dostawca Clinic eCRF działa jako procesor w zakresie określonym umową. Nazwa w umowie nie zastępuje analizy faktycznych celów i sposobów przetwarzania.

Dla każdego celu trzeba oddzielnie udokumentować:

- administratora, procesora, współadministratorów i odbiorców;
- cel i kategorie danych oraz osób;
- podstawę z art. 6 i, dla danych o zdrowiu, warunek z art. 9 RODO;
- źródło danych, systemy docelowe i lokalizacje;
- retencję, legal hold oraz sposób usunięcia lub anonimizacji;
- transfer poza EOG i zastosowany mechanizm;
- prawa osoby, ewentualne prawne ograniczenia i kanał obsługi.

## Zgoda na badanie a podstawa RODO

Świadoma zgoda na udział w badaniu chroni autonomię uczestnika i wynika z reżimu badawczego. Nie należy jej automatycznie utożsamiać ze zgodą jako podstawą przetwarzania z art. 6 lub 9 RODO. [Opinia EROD 3/2019](https://www.edpb.europa.eu/documents/legislative-opinion/opinion-32019-concerning-the-questions-and-answers-on-the-interplay_en) wyjaśnia relację CTR–RODO.

Wycofanie zgody na udział:

- zatrzymuje dalsze działania zgodnie z protokołem i decyzją sponsora;
- nie oznacza automatycznego usunięcia wszystkich już zgromadzonych danych;
- wymaga decyzji według celu, podstawy, obowiązku bezpieczeństwa, integralności badania, retencji i prawa krajowego;
- musi zostać udokumentowane bez „cichego” nadpisania historii.

## Macierz prywatności

| Wymaganie | Kontrola techniczna Clinic eCRF | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| zgodność z prawem, rzetelność i przejrzystość | wersjonowany privacy policy release wiążący cel, art. 6/9, odbiorców, transfery i klasy rekordów | legal-basis matrix, klauzule informacyjne i zatwierdzenie IOD/prawne | **mechanizm wdrożony; treść per klient/badanie** | Administrator + IOD |
| ograniczenie celu | fail-closed purpose binding dla capture, export i integracji | ROPA, DMP, DPIA oraz test zabronionego użycia | **wdrożone technicznie; decyzje otwarte** | Data Owner + IOD |
| minimalizacja | pseudonimowy Subject ID, rozdzielenie identity reference, zamknięte kontrakty danych i DLP dla AI | data inventory, field justification, source data agreement i przegląd logów | **baseline wdrożony; przegląd per badanie** | Data Management + Privacy |
| prawidłowość | query, reason for change, sprostowanie z historią i reconciliation | SOP korekt, test ścieżki, data review records | **wdrożone technicznie** | Investigator + Data Management |
| ograniczenie przechowywania | klasy retencji, legal hold, WORM, disposition i kontrolowane usuwanie | retention schedule, decyzja prawna, protokół usunięcia i wygaszenia backupów | **workflow wdrożony; harmonogram i wykonanie otwarte** | Records Owner + IOD/QA |
| integralność i poufność | tenant/study/site RBAC, MFA/re-auth, szyfrowanie pól, TLS, HMAC, audit chain i readiness | threat model, access matrix, pentest, key rotation, vendor evidence | **kontrole aplikacyjne; infrastruktura do kwalifikacji** | Security Owner + DevSecOps |
| rozliczalność | immutable zdarzenia, receipt, wersje polityki, eksport dowodowy | ROPA, DPIA, DPA, SOP, szkolenia, okresowe przeglądy i audyty | **narzędzia wdrożone; dowody organizacyjne otwarte** | Administrator + IOD |
| privacy by design/default | fail-closed bramy, minimalne zakresy i wyłączone domyślnie use-case AI | DPIA, privacy review w change control i test ustawień domyślnych | **baseline wdrożony; ocena per zmiana** | Product + IOD + Security |

Pseudonimizowane dane pozostają danymi osobowymi, jeżeli ponowne przypisanie jest możliwe przy użyciu dodatkowych informacji. Clinic eCRF nie powinien oznaczać eksportu jako anonimowy bez udokumentowanej oceny ryzyka reidentyfikacji.

## Prawa osób

| Proces | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| intake i potwierdzenie tożsamości | pseudonimowy request, identity-reference i kontrolowane akcje | procedura identity proofing i rejestr kontaktu | **workflow wdrożony; identyfikacja poza eCRF** | Privacy Operations |
| dostęp i kopia | discovery, kontrolowany export, hash i receipt | decyzja administratora, redakcja danych innych osób i kopia odpowiedzi | **wdrożone technicznie** | Administrator/IOD |
| sprostowanie | correction z reason, old/new i audit trail | zatwierdzony wniosek, wpływ na źródło i reconciliation | **wdrożone technicznie** | Investigator + Data Management |
| usunięcie | disposition uwzględniające cel, klasę, legal hold i retencję | udokumentowana decyzja art. 17 oraz prawo badawcze/krajowe | **workflow wdrożony; decyzja ludzka** | Administrator + IOD/Legal |
| ograniczenie przetwarzania | subject processing restriction i blokada operacji objętych zakresem | decyzja, zakres wyjątku i okresowy przegląd | **fail-closed wdrożony** | Administrator + IOD |
| sprzeciw | rejestr żądania, decyzji i dalszego statusu | analiza art. 21 i podstawa dalszego przetwarzania | **workflow wdrożony; ocena zewnętrzna** | Administrator + IOD |
| przenoszenie | eksport strukturalny tam, gdzie art. 20 ma zastosowanie | ocena podstawy i wykonalności, proof of delivery | **eksport dostępny; zastosowanie per przypadek** | Privacy Operations |
| termin odpowiedzi | zegar jednego miesiąca i udokumentowane przedłużenie | rejestr korespondencji; informacja o przedłużeniu w pierwszym miesiącu | **wdrożone technicznie** | Privacy Operations Lead |

Prawo krajowe lub art. 23 RODO może w określonych warunkach ograniczyć prawa. System nie podejmuje tej decyzji automatycznie; wymaga ona podstawy prawnej, zakresu i dowodu zatwierdzenia.

## DPIA, ROPA i umowy

Przed produkcyjnym użyciem administrator powinien co najmniej:

1. uzupełnić rejestr czynności przetwarzania z art. 30;
2. wykonać lub formalnie ocenić konieczność DPIA z art. 35; przetwarzanie danych zdrowotnych na dużą skalę zwykle wymaga pogłębionej oceny;
3. podpisać DPA zgodną z art. 28 i opisać instrukcje, poufność, podprocesorów, bezpieczeństwo, prawa osób, incydenty, audyty i zakończenie usługi;
4. ustalić współadministrację z art. 26, jeżeli rzeczywisty model tego wymaga;
5. zatwierdzić regiony, podprocesorów oraz mechanizm każdego transferu poza EOG;
6. przeprowadzić TIA, gdy wymaga tego zastosowany mechanizm transferowy.

Pomocniczymi źródłami są [wytyczne EROD 07/2020 dotyczące administratora i procesora](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-072020-concepts-controller-and-processor-gdpr_en), [standardowe klauzule umowne dla transferów - decyzja 2021/914](https://eur-lex.europa.eu/eli/dec_impl/2021/914/oj) oraz [klauzule administrator–procesor - decyzja 2021/915](https://eur-lex.europa.eu/eli/dec_impl/2021/915/oj).

## Incydenty danych osobowych

| Wymaganie | Kontrola techniczna | Dowód organizacyjny lub walidacyjny | Status | Właściciel |
| --- | --- | --- | --- | --- |
| procesor powiadamia administratora bez zbędnej zwłoki | intake, klasyfikacja, signed privacy outbox, retry/DLQ i ACK | DPA, on-call, test ścieżki i potwierdzenie odbioru | **mechanizm wdrożony; kanał do kwalifikacji** | Processor Security/Privacy |
| administrator dokumentuje każde naruszenie | append-only incident/event chain, containment i evidence references | incident file, analiza przyczyny i CAPA | **wdrożone technicznie; procedura operacyjna otwarta** | Administrator Security + IOD |
| zgłoszenie organowi następuje, jeśli istnieje ryzyko, w miarę możliwości do 72 godzin | controller-awareness clock, eskalacja i pakiet danych | decyzja ryzyka, kopia zgłoszenia i uzasadnienie opóźnienia | **zegar/pakiet wdrożony; wysłanie zewnętrzne** | Administrator + IOD |
| osoba jest zawiadamiana przy wysokim ryzyku, z uwzględnieniem wyjątków art. 34 ust. 3 | disposition maker-checker i zapis public communication | ocena wysokiego ryzyka, treść komunikatu lub podstawa wyjątku | **workflow wdrożony; decyzja zewnętrzna** | Administrator + IOD/Legal |

## AI i dane osobowe

Przekazanie danych do modelu jest odrębną operacją przetwarzania. Każdy use-case wymaga celu, podstawy, minimalizacji, oceny dostawcy, retencji, lokalizacji, zakazu treningu na danych klienta, kontroli transferu i nadzoru człowieka. Clinic eCRF stosuje broker, DLP, wersjonowany release, `zero_retention`/`no_store` i kill switch, lecz te kontrole nie zastępują DPIA, umowy ani sprawdzenia faktycznego zachowania dostawcy.

## Go-live privacy

Go-live jest zablokowany, jeśli brakuje choć jednego z następujących elementów:

- zatwierdzonego podziału ról oraz DPA;
- legal-basis matrix dla celów i art. 6/9;
- ROPA oraz DPIA lub udokumentowanej decyzji o jej braku;
- zatwierdzonej klauzuli informacyjnej i procesu praw osób;
- rejestru podprocesorów, regionów i transferów;
- polityki retencji, legal hold i zakończenia usługi;
- testu incydentowego z 72-godzinnym zegarem;
- testu izolacji tenant/study/site, eksportu i ograniczenia przetwarzania;
- właścicieli i całodobowych kontaktów, jeśli wymaga tego ryzyko/SLA.

## Źródła oficjalne

- [EUR-Lex: RODO](https://eur-lex.europa.eu/eli/reg/2016/679/oj)
- [EROD: Opinia 3/2019 dotycząca CTR i RODO](https://www.edpb.europa.eu/documents/legislative-opinion/opinion-32019-concerning-the-questions-and-answers-on-the-interplay_en)
- [EROD: Guidelines 07/2020](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-072020-concepts-controller-and-processor-gdpr_en)
- [EUR-Lex: decyzja 2021/914](https://eur-lex.europa.eu/eli/dec_impl/2021/914/oj)
- [EUR-Lex: decyzja 2021/915](https://eur-lex.europa.eu/eli/dec_impl/2021/915/oj)
