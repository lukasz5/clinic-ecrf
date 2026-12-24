# Architektura techniczna

Ta strona opisuje implementację kandydata technicznego Clinic eCRF 0.5.1. Nie jest deklaracją kwalifikacji infrastruktury ani dopuszczenia systemu do konkretnego badania. Stan wdrożenia należy zawsze potwierdzić dla używanego obrazu, konfiguracji i środowiska.

## Granica systemu

Clinic eCRF jest osobną aplikacją Laravel z własnym repozytorium, bazą PostgreSQL, `APP_KEY`, storage, sesjami, kolejką i procesem wydania. Nie współdzieli tabel, sesji ani kluczy ze StrefąAnkiet. Planowane połączenia z Core mają używać wersjonowanego API, OIDC lub zdarzeń; nie wolno wykonywać bezpośrednich zapytań między bazami.

Najważniejsze granice zaufania:

- przeglądarka komunikuje się z warstwą web przez TLS zakończony na zewnętrznym reverse proxy/WAF;
- stateless web i PHP-FPM korzystają z PostgreSQL, Redis, prywatnego storage oraz kolejki;
- HL7, FHIR i participant gateway zapisują wyłącznie do zaszyfrowanego stagingu;
- zewnętrzne E2B, privacy host, AI broker, KMS, repozytorium WORM i SIEM są odrębnymi dostawcami lub adapterami;
- operator musi dostarczyć rzeczywistą wysoką dostępność, routing, certyfikaty, kopie poza klastrem oraz obsługę incydentów.

```mermaid
flowchart LR
    User["Użytkownik"] --> Edge["TLS / WAF / reverse proxy"]
    Edge --> Web["Nginx + stateless app"]
    Web --> PG[("PostgreSQL HA")]
    Web --> Redis[("Redis HA")]
    Web --> Storage["Prywatny storage"]
    Worker["Worker kolejki"] --> PG
    Worker --> Redis
    Scheduler["Scheduler"] --> PG
    Gate["Integrator Gate / HL7 / FHIR"] --> Stage["Szyfrowany staging"]
    Stage --> Review["Przegląd i reconciliation"]
    Review --> Web
    Web --> Archive["WORM / off-site"]
    Web --> Providers["E2B / privacy host / AI broker"]
    Web --> SIEM["Logi JSON / SIEM"]
```

## Warstwy aplikacji

| Warstwa | Odpowiedzialność |
| --- | --- |
| HTTP i kontrolery | walidacja wejścia, uwierzytelnienie, rate limiting i odpowiedź |
| Serwisy domenowe | lifecycle badania, zgody, CRF, query, podpisy, profile regulowane, prywatność |
| Modele i baza | stan transakcyjny, szyfrowane atrybuty, ograniczenia i triggery integralności |
| Audit i evidence | append-only zdarzenia, łańcuchy hash, podpisane receipts, snapshoty |
| Adaptery | staging HL7/FHIR, E2B outbox, privacy host outbox, AI broker i storage S3 |
| Operacje | readiness, preflight, heartbeat, backup, DR, retencja i okresowe sweeps |

## Konteksty domenowe

- Identity i tenancy: organizacje, użytkownicy, zaproszenia, MFA, delegacje i szkolenia.
- Study design: protokół, ośrodki, formularze, harmonogram wizyt, study build i terminologie.
- Subject lifecycle: pseudonimizowani uczestnicy, eligibility, zgody, wizyty i statusy.
- Clinical data: CRF v3, repeating groups, reguły, optimistic locking i reason for change.
- Data Management: query, SDV/SDR, podpisy, unlock, freeze, database lock i eksport.
- Interoperability: podpisane wiadomości, staging, mapowania i ręczne reconciliation.
- Profile regulowane: CTR/PV/E2B/RTSM/IMP, MDR oraz IVDR.
- Evidence i privacy: audit trail, retencja, WORM, DSAR, ograniczenie przetwarzania i incydenty.
- Governed AI: wersjonowany use case, DLP, broker i obowiązkowa decyzja człowieka.

## Przepływ danych klinicznych

1. Każde żądanie działa w zakresie tenant → study → site i podlega politykom dostępu.
2. Formularz jest powiązany z opublikowaną, niezmienną definicją i aktywnym study build.
3. Zapis wymaga oczekiwanej rewizji; korekta istniejącej wartości wymaga powodu.
4. Reguły wykonują się po stronie serwera, a wynik jest zachowywany jako evidence.
5. Podpis wiąże hash danych i schematu z osobą, rolą oraz ponownym uwierzytelnieniem.
6. Każda istotna operacja tworzy append-only audit event.

Import integracyjny nie omija tego przepływu. Wiadomość trafia do stagingu, następnie człowiek zatwierdza mapowanie i rozbieżność. Dopiero kontrolowana decyzja może utworzyć zmianę w CRF; signed lub locked CRF nadal odrzuca zapis.

## Runtime lokalny i produkcyjny

`docker-compose.yml` tworzy lokalne PostgreSQL, Redis, app, web, worker i scheduler. Baza i Redis są związane z localhostem, ale nie stanowią topologii HA.

`docker-compose.production.yml` oczekuje usług zarządzanych i zewnętrznych wolumenów. Web nie startuje przed jednorazową usługą `release-gate`. Ta zależność działa w Docker Compose V2 poprzez `service_completed_successfully`; dla Kubernetes, Swarm lub blue/green należy zbudować równoważny job i kontrolę przełączenia ruchu.

## Zasada fail-closed

Brak wymaganej konfiguracji nie jest traktowany jako ostrzeżenie. W ścieżkach regulowanych system odrzuca między innymi:

- produkcyjny start bez bieżących migracji, aktualnego audytu lub krytycznego backlogu;
- dostęp bez aktywnego konta, członkostwa, delegacji albo szkolenia;
- capture bez aktywnego zatwierdzonego study build i wymaganej zgody;
- self-approval w procesach maker-checker;
- zapis do signed, locked, frozen, closed lub archived scope;
- automatyczny zapis z HL7/FHIR/participant gateway do CRF lub zgody;
- użycie AI bez aktywnego wydania use case, DLP i obowiązkowego review;
- archiwizację bez właściwego closeout, eksportu i zweryfikowanego receipt WORM.

## Założenia, których kod sam nie realizuje

Kod nie tworzy klastra PostgreSQL/Redis, nie konfiguruje WAF, DNS failover, SIEM, SMTP ani dyżurów. Zmienne `ECRF_*_PROVIDER_ID`, `*_CONTRACT_ID`, `*_EVIDENCE_ID` i health URL wiążą runtime z zewnętrznymi dowodami. Ich wpisanie nie jest dowodem, że usługa istnieje lub została zakwalifikowana.

## Powiązane strony

- [Instalacja i konfiguracja](Instalacja-i-konfiguracja)
- [Wdrożenie i utrzymanie](Wdrozenie-i-utrzymanie)
- [Model danych i audit trail](Model-danych-i-audit-trail)
- [Bezpieczeństwo techniczne](Bezpieczenstwo-techniczne)
- [Monitoring, readiness i obserwowalność](Monitoring-readiness-i-obserwowalnosc)
