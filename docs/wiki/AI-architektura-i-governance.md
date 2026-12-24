# AI: architektura i governance

Warstwa AI jest asystentem przygotowującym drafty. Nie podejmuje autonomicznej decyzji klinicznej, nie modyfikuje rekordu klinicznego i nie wykonuje transmisji regulacyjnej. Domyślnie pozostaje wyłączona przez `CLINICAL_AI_ENABLED=false`.

## Niezmienne guardraile

Konfiguracja aplikacji utrzymuje w kodzie:

```text
allow_raw_clinical_data = false
human_review_required = true
autonomous_mutations = false
```

Nie da się zmienić tych wartości zmienną środowiskową. Ich modyfikacja wymaga zmiany kodu, oceny ryzyka i rewalidacji.

AI nie może autonomicznie:

- oceniać eligibility, enrolmentu lub randomizacji;
- ustalać diagnozy, terapii lub dawki;
- rozstrzygać seriousness, expectedness lub causality safety;
- edytować, complete, podpisywać, freeze, lock lub unlock CRF;
- resolve/close query;
- wykonać unblinding;
- transmitować do CTIS, EudraVigilance albo organu;
- kontaktować się z uczestnikiem.

## Architektura brokera

Clinic nie wywołuje bezpośrednio publicznego API modelu. Korzysta z zatwierdzonego broker endpointu:

```text
POST {CLINICAL_AI_BROKER_URL}/v1/clinical-ai/drafts
```

```mermaid
sequenceDiagram
    participant U as Użytkownik
    participant C as Clinic eCRF
    participant D as DLP i policy gate
    participant B as Zatwierdzony AI Broker
    participant R as Niezależny reviewer

    U->>C: Prośba o draft dla aktywnego release
    C->>D: Purpose, source, schema i identyfikatory
    D-->>C: Dozwolony minimalny manifest
    C->>B: Kanoniczny JSON + HMAC + nonce
    B-->>C: Podpisany draft albo abstention
    C->>C: Hash, szyfrowany output, event chain
    R->>C: Approved lub rejected z powodem
    Note over C,R: Brak automatycznej mutacji klinicznej
```

Broker musi być dostępny przez dokładny HTTPS endpoint, standardowy port 443 i host z allowlisty. Redirecty są wyłączone. Request i response używają HMAC; odpowiedź bez poprawnego `X-Clinic-AI-Signature`, z innym case UUID/contractem lub przekroczonym limitem kończy się stanem failed.

## Zatwierdzone przypadki użycia

| Use case | Klasa wejścia | Dozwolone źródło |
| --- | --- | --- |
| `protocol_to_crf_draft` | `protocol_metadata` | `protocol_release` |
| `form_lint` | `crf_metadata` | `crf_form` |
| `edit_check_draft` | `crf_metadata` | `crf_form`, `study_build` |
| `query_draft` | `deidentified_issue_context` | `validation_finding`, `rule_finding` |
| `coding_suggestion` | `terminology_candidate` | `coding_assignment` |
| `anomaly_triage` | `aggregate_metrics` | `site_metrics`, `study_metrics` |

Macierz jest zakodowana po stronie serwera. Payload użytkownika nie może dodać nowej klasy lub źródła.

## Lifecycle release AI

1. Maker tworzy wersję roboczą dla jednego badania i use case.
2. Release zawiera intended purpose, provider/model/version, hash prompt template, hash validation dataset oraz dozwolone klasy wejścia.
3. Inna uprawniona osoba zatwierdza release po ponownym uwierzytelnieniu.
4. Poprzedni aktywny release tego use case staje się superseded.
5. Kill switch może zmienić aktywny release na suspended z powodem.

Po zatwierdzeniu definicja release jest immutable. Self-approval jest blokowany przez usługę, model i constraints PostgreSQL.

## Lifecycle sprawy AI

```text
queued -> processing -> pending_review -> approved | rejected
                    \-> failed
```

Sprawa przechowuje szyfrowany manifest input, DLP summary i findings oraz hashe input, prompt, output i decyzji. Source ID jest hashowany, a provider request ID przechowywany wyłącznie jako hash. Każde przejście zwiększa lifecycle version i tworzy append-only AI review event.

Osoba wnioskująca nie może ocenić własnego draftu. `approved` nadal oznacza zatwierdzoną sugestię, a nie wykonanie zmiany w CRF. Właściwy workflow domenowy pozostaje osobną operacją z własnym audytem i uprawnieniami.

## DLP i minimalizacja

DLP v2 działa jako allowlista nazw pól per klasyfikacja oraz odrzuca między innymi:

- imię, nazwisko, email, telefon i adres;
- PESEL, national ID, passport, MRN;
- subject, screening i randomization number;
- datę urodzenia oraz identity vault reference;
- nieznane pola, kontrolne znaki, podejrzane wzorce i zbyt długie wartości;
- payload powyżej limitu i nadmiernie złożoną strukturę.

Flaga `contains_direct_identifiers=true` zawsze blokuje sprawę. Ta warstwa jest technicznym filtrem minimalizacji, nie gwarancją wykrycia każdego PII/PHI w każdym języku. Skuteczność dla konkretnego use case musi zostać zwalidowana.

## Privacy gate

Przed utworzeniem i ponownie przed wykonaniem joba system sprawdza zatwierdzoną purpose rule:

```text
clinical_ai_assistance.{use_case}
record class: ai_assistance
recipient: clinical_ai_broker
transfer: approved_ai_region
```

Aktywne ograniczenie przetwarzania uczestnika blokuje subject-derived sources. Broker powinien mieć zatwierdzony region i `zero_retention` albo `no_store`.

## Kolejka i fail-closed

AI job trafia do kolejki `ai`, ma pojedynczą próbę i timeout 60 sekund. Worker produkcyjny obsługuje `default,ai`, ale większe wdrożenie powinno rozważyć osobny worker i limit współbieżności.

Job sprawdza kill switch, release, purpose i restriction zarówno przed wywołaniem, jak i przed zapisem wyniku. Zawieszenie release podczas generowania nie pozwala przejść do pending review.

## Wymagana konfiguracja

```dotenv
CLINICAL_AI_ENABLED=true
CLINICAL_AI_BROKER_PROVIDER=strefaankiet-ai-broker
CLINICAL_AI_BROKER_URL=https://zatwierdzony-broker.example
CLINICAL_AI_BROKER_SHARED_SECRET=wartosc-z-secret-managera
CLINICAL_AI_APPROVED_BROKER_HOSTS=zatwierdzony-broker.example
CLINICAL_AI_DATA_REGION=eu
CLINICAL_AI_RETENTION_MODE=zero_retention
```

Preflight blokuje AI bez HTTPS, allowlisty, sekretu, regionu, właściwej retencji lub stałych guardrails.

## Walidacja use case

Każdy release wymaga osobnego evidence:

- intended purpose, użytkownicy i zakazane decyzje;
- klasyfikacja ryzyka, AI Act oraz granica MDR/IVDR/MDSW;
- wersja modelu, promptu, źródeł i validation dataset;
- reprezentatywność dla języków, krajów, protokołów i populacji;
- precision/recall lub inne właściwe metryki oraz próg abstention;
- false positive/negative i bezpieczny fallback manualny;
- prompt injection, data exfiltration i unsupported instruction;
- human factors i automation bias;
- test kill switch, awarii brokera, zły podpis, timeout i oversize;
- shadow mode, drift monitoring i kryterium wycofania.

Funkcje analizujące dane konkretnej osoby dla diagnozy, terapii lub dawki pozostają poza tą warstwą i wymagają osobnej kwalifikacji produktu medycznego, jeżeli ma zastosowanie.

## Monitoring AI

Monitoruj per release/use case:

- queued/processing/pending review age;
- failed i bezpieczny `error_code`;
- latency, tokeny, abstention i confidence distribution;
- DLP rejection rate oraz rodzaj polityki bez ujawniania payloadu;
- approved/rejected i reason taxonomy;
- drift, override oraz incydenty;
- aktywny/suspended/superseded release.

Nie zapisuj raw promptu lub outputu w ogólnym logu/SIEM. Wrażliwe evidence pozostaje zaszyfrowane w kontrolowanym rekordzie.
