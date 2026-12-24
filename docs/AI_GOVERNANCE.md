# Governance AI w Clinic eCRF

## Pozycja domyślna

AI jest wyłączone (`CLINICAL_AI_ENABLED=false`). Kod wymusza:

- `allow_raw_clinical_data = false`;
- `human_review_required = true`;
- `autonomous_mutations = false`.

Włączenie providera nie może zmienić tych stałych bez formalnej zmiany kodu,
review regulacyjnego i rewalidacji. AI tworzy propozycję, nie rekord kliniczny.

## Kandydackie przypadki użycia

Poniższa lista nie stanowi automatycznej zgody na uruchomienie. Każdy przypadek
przechodzi osobno klasyfikację, ocenę danych, walidację i formalny release:

- draft CRF/visit schedule z kontrolowanej wersji protokołu;
- linting metadanych i draft edit checks;
- draft query i priorytetyzacja do decyzji monitora/DM;
- coding suggestion do decyzji uprawnionego kodera;
- anomaly/site-risk triage;
- draft narrative safety do decyzji safety professional.

## Zabronione autonomiczne działania

- eligibility/enrollment i randomization;
- diagnoza, terapia lub dawka;
- causality/expectedness/seriousness SAE;
- direct edit, completion, signature, freeze/lock/unlock;
- query close/resolve;
- unblinding;
- submission do CTIS/EudraVigilance;
- kontakt z uczestnikiem bez zatwierdzonego workflow.

## Kontrola każdego przypadku użycia

Każdy AI use case ma kartę:

1. intended purpose i użytkownicy;
2. wpływ na participant safety/data integrity;
3. AI Act classification i ocena MDR/IVDR;
4. dozwolone/zakazane dane oraz DLP test;
5. provider, region, retention/no-store, subprocessors i DPA;
6. model/version, prompt template/version i knowledge sources;
7. validation dataset reprezentatywny dla języków/krajów/protokołów;
8. acceptance metrics, abstention threshold i failure modes;
9. human reviewer/override, reason i escalation;
10. monitoring drift/bias/incidents, kill switch i rollback.

## Proweniencja

`ai_use_case_releases` przechowuje wersjonowany intended purpose, provider/model,
hash prompt template i zbioru walidacyjnego, dozwolone klasy wejścia oraz
niezależną akceptację albo stan kill switch. `ai_review_cases` przechowuje input,
prompt i output hash, zaszyfrowany manifest po DLP, podpisany draft brokera,
tokeny/latency, confidence/abstention oraz niezależną decyzję z powodem i hashem.
`ai_review_events` jest append-only hash-chainem całego lifecycle.

PostgreSQL wymusza w bazie stan początkowy, tenant/study scope, niezależność
zatwierdzeń, dozwolone przejścia oraz kompletność łańcucha zdarzeń odroczonym
constraint triggerem. SQLite ma równoważne bramy stanu, zakresu i sekwencji do
testów/development; środowiskiem produkcyjnym pozostaje PostgreSQL.

Raw promptów z PHI/PII nie przechowujemy ani nie wysyłamy do providera. Dla danych
klinicznych preferowany jest lokalny/de-identified feature extraction; każda
rekonstrukcja do uczestnika pozostaje poza AI boundary.

Wejście brokera przechodzi wersjonowany schemat dozwolonych pól, limity złożoności
oraz podstawowy skaner polityk i wzorców identyfikatorów. Jest to warstwa
minimalizacji, nie deklaracja kompletnego wykrywania PII: pełna skuteczność DLP
pozostaje bramą kwalifikacyjną konkretnego modelu, języka i przypadku użycia.

Kontrakt transportowy i podpisy brokera opisuje
[Clinic AI Broker](CLINICAL_AI_BROKER.md).

## AI Act i medical-device boundary

Nie opieramy komercyjnego produktu CRO na ogólnym wyjątku research. Przed
produkcją każdego use case powstaje applicability/classification memo. Funkcja
analizująca dane konkretnej osoby dla diagnozy, terapii lub dawki może być MDSW;
pozostaje poza core EDC, dopóki nie ma osobnego QMS, oceny zgodności i release path.

## Walidacja

- testy jakości, false positive/negative i abstention;
- edge cases, prompt injection, data exfiltration i unsupported instructions;
- język polski/angielski, różne grupy i protokoły;
- human-factors: automation bias i czytelność niepewności;
- regression per model/prompt/source release;
- shadow mode przed wpływem na workflow;
- okresowy drift review i real-world error sampling;
- pełny test kill switch, fallback manual i rollback.
