# Clinic eCRF

System eCRF/EDC open source do badań klinicznych, z polskim interfejsem: protokół,
ośrodki, wizyty, formularze, zapytania do danych, podpisy, blokada bazy i eksport.
Instalujesz go na własnym serwerze. Strona projektu:
[clinic.strefaankiet.pl](https://clinic.strefaankiet.pl).

**In English:** Clinic eCRF is an open source (AGPL-3.0) eCRF/EDC system for clinical
trials. You host it yourself on PHP 8.4 and PostgreSQL. It covers study protocol, sites,
visits, versioned forms, queries, signatures, database lock and export to CSV and
CDISC ODM-XML 1.3.2, and it receives HL7 v2 and FHIR R4 messages for review. The user
interface is in Polish. Version 0.6.2 is a technical candidate: each study needs its own
validation before real data is collected.

Repozytorium ma własny runtime, bazę, klucze, testy, CI i proces wydania. Docelowa
integracja ze StrefąAnkiet będzie używać wyłącznie wersjonowanego API/OIDC/zdarzeń;
adaptery Core/OIDC pozostają planowane. Nakładka nie współdzieli tabel `surveys`,
`interviews`, `answers`, sesji ani `APP_KEY`.

> **Status:** techniczny kandydat EDC/eCRF 0.6.2 dla profili A/B/C/D/MIXED.
> Profil A obejmuje CRF v3, study-build, re-consent, deviations, freeze, closeout
> i archiwizację; profil B — safety/PV/E2B outbox, CTIS companion, RTSM i IMP;
> profile C/D — kontrolowane wykonanie CIP/PSP, urządzenia, laboratorium, QC i CAPA.
> To nadal nie jest ogólne production go-live dla dowolnego badania klinicznego:
> E2B wymaga zewnętrznej walidacji/gateway, a każdy profil — kwalifikacji i UAT.
> Zgodność zależy także od QMS/SOP,
> walidacji konkretnej konfiguracji badania, kwalifikacji dostawców, UAT, DPIA,
> umów, szkoleń, bezpieczeństwa infrastruktury i prawa właściwego dla krajów badania.

## Co działa w tej wersji

- izolacja tenant → study → site i role badaniowe;
- badania, ośrodki i pseudonimizowani uczestnicy;
- techniczna bramka release badania i aktywacji ośrodka;
- zaproszenia, administracja kontami, delegacje, szkolenia, reset hasła i MFA;
- rejestr decyzji dotyczących zgody jako wersjonowane, append-only zdarzenia z
  hashem dokumentu oraz osobny gateway dowodów eConsent/ePRO (nie participant app);
- blokada enrolmentu bez aktywnej zgody głównej;
- wizyty i niezmienne, hashowane wersje definicji CRF;
- wersjonowane dokumenty zgody, eligibility i harmonogram wizyt protokołu;
- niezależne zatwierdzenie publikacji metadanych;
- `clinic-crf.v1/v2`: typowane pola, partial dates, missing reasons, branching,
  zakresy, jednostki, słowniki i bezpieczne reguły cross-field;
- zapis danych z optimistic locking oraz obowiązkowym reason for change;
- szyfrowane dane CRF, wartości old/new w audycie i łańcuch SHA-256;
- query: open → answer → resolve → close, assignment, priority/due, escalation,
  reopen oraz append-only event hash-chain;
- ponowne uwierzytelnienie i dwa odrębne podpisy — badacza oraz Data Management —
  związane z hashem danych i wersji formularza;
- blokada formularza dopiero po wymaganych podpisach i bez otwartych query;
- SDV/SDR, kontrolowany dwuosobowy unlock/re-sign oraz database lock/unlock/close;
- worklist Data Management, kontrolowane eksporty i certified copy uczestnika;
- amendment Draft → Test → UAT → Production, automatyczny diff/impact analysis,
  re-consent worklist i fail-closed capture do czasu nowej zgody;
- protocol deviations, soft freeze badania/uczestnika/formularza i okresowe access review;
- wersjonowane mapowania FHIR/HL7, ręczne reconciliation oraz CDISC ODM-XML 1.3.2;
- retencja klas rekordów, legal hold, offline viewer i checkpoint WORM wymagający
  niezależnego dowodu Object Lock;
- PV cases/follow-up z deterministyczną polityką terminów, reconciliation oraz
  lokalny ledger E2B z podpisanymi HMAC receipts adaptera — bez deklaracji
  połączenia z EudraVigilance;
- kontrolowana alokacja preloaded kits według FEFO, blinding i IMP accountability
  — bez twierdzenia o walidowanym algorytmie randomizacji;
- osobne workflow urządzeń MDR oraz specimen/performance/analyzer dla IVDR;
- serwerowy study-build manifest z SHA-256 i niezależnym approval oraz rejestr
  wersji terminologii i maker-checker medical coding;
- CTIS manual evidence companion, regulatory clocks i receipt-gated acceptance;
- CIP/PSP, endpoints, jurysdykcje, content-addressed artifacts i manual authority
  evidence dla MDR/IVDR — bez deklarowania transmisji EUDAMED/NCA;
- uwierzytelniony FHIR R4 JSON staging z lokalną walidacją strukturalną oraz HL7 v2
  ER7 `ORU^R01` z ACK/NACK; bez deklarowania pełnej walidacji profilu FHIR;
- szyfrowany staging/kwarantanna — nigdy automatyczny zapis do CRF;
- baseline dostępności, automatyczne testy krytycznych ekranów i profile k6;
- polski interfejs operacyjny i manifest możliwości bez fałszywej deklaracji compliance;
- osobny liveness i chroniony readiness/preflight, heartbeat, envelope-encrypted
  backup przez adapter KMS, podpisane receipts WORM/off-site, DR evidence chain
  oraz fail-closed kontrakty HA/KMS/WAF/SIEM/SMTP/on-call.

Pełny zakres docelowy i bramki opisuje [roadmapa](docs/ROADMAP.md). Wymogi i dowody
walidacyjne są w [macierzy zgodności UE](docs/COMPLIANCE_MATRIX_EU.md).
Aktualna ocena braków funkcjonalnych i kolejność wdrożenia znajduje się w
[roadmapie gotowości produkcyjnej](docs/ROADMAP_FUNCTIONAL_PRODUCTION.md).
Plan wszystkich profili zawiera [roadmapa A/B/C/D/MIXED](docs/ROADMAP_ALL_PROFILES.md).

## Szybki start

Wymagania: PHP 8.4.1+, Composer, Node.js 20.19+.

```bash
git clone https://github.com/lukasz5/clinic-ecrf.git
cd clinic-ecrf
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
npm run build
php artisan clinic:bootstrap-admin admin@example.org --tenant=acme --tenant-name="ACME Research"
composer run dev
```

`clinic:bootstrap-admin` pyta o imię i nazwisko oraz hasło: co najmniej 14 znaków,
małe i wielkie litery, cyfra i znak specjalny. Program działa pod adresem
`http://127.0.0.1:8000`, a wiadomości e-mail trafiają do `storage/logs/laravel.log`.

Pełny lokalny stack Docker (aplikacja, Nginx, worker, scheduler, PostgreSQL i Redis):

```bash
cp .env.example .env
composer install
php artisan key:generate
docker compose up -d --build app postgres redis
docker compose exec app php artisan migrate --force
docker compose up -d
docker compose exec app php artisan clinic:bootstrap-admin admin@example.org --tenant=acme --tenant-name="ACME Research"
```

Interfejs jest wtedy dostępny pod `http://127.0.0.1:8088`. Migracja musi być przed
startem pozostałych usług, bo czekają one na gotową bazę.

Nazwę, logo i kolor instalacji ustawisz w `.env`:
[Własna marka instalacji](docs/WHITE_LABEL.md).

Po zalogowaniu:

1. zaproś zespół; potrzebujesz co najmniej trzech osób: administratora, drugiej osoby
   zarządzającej badaniem lub danymi oraz badacza;
2. utwórz badanie i ośrodek, nadaj role i potwierdź szkolenia (szkolenie
   administratora potwierdza inna przeszkolona osoba);
3. utwórz pierwszą definicję CRF, a drugim kontem ją opublikuj;
4. zarejestruj zatwierdzony dokument zgody i harmonogram wizyt;
5. przygotuj pakiet konfiguracji badania i zatwierdź go drugim kontem;
6. uruchom badanie, aktywuj ośrodek i zarejestruj uczestnika;
7. zapisz kwalifikację i zgodę, a następnie wypełnij formularz, obsłuż zapytania
   i SDV/SDR, podpisz go i zablokuj.

## Integrator Gate: HL7/FHIR — bezpośrednio tylko staging

Utwórz poświadczenie dla konkretnego badania:

```bash
php artisan clinic:integration-create 00000000-0000-0000-0000-000000000000 "FHIR szpitala" --site=PL01 --type=fhir_r4
php artisan clinic:integration-create 00000000-0000-0000-0000-000000000000 "LIS HL7 v2" --site=PL01 --type=hl7_v2
php artisan clinic:integration-create 00000000-0000-0000-0000-000000000000 "eConsent/ePRO gateway" --site=PL01 --type=participant_gateway
```

Sekret jest wyświetlany jeden raz. Podpis żądania:

```text
base64(HMAC-SHA256(secret, timestamp + "\n" + nonce + "\n" + raw_body))
```

Nagłówki: `X-Clinic-Key`, `X-Clinic-Timestamp`, `X-Clinic-Nonce`,
`X-Clinic-Signature`. Endpointy: `POST /api/integrations/fhir` oraz
`POST /api/integrations/hl7-v2`. MLLP zapewnia zewnętrzny adapter Integrator Gate.
Participant evidence używa `POST /api/integrations/participant-evidence`; zawsze
pozostaje stagingiem do human review i nie aktywuje zgody ani nie zapisuje CRF.

Szczegóły: [Integrator Gate: HL7/FHIR](docs/HL7_FHIR_GATE.md).

## Kontrola integralności

```bash
php artisan clinic:audit-verify acme
php artisan test
vendor/bin/pint --test
npm run build
```

W PostgreSQL aktualizacja/usunięcie `audit_events`, `crf_signatures` i zdarzeń zgody
jest dodatkowo blokowane triggerami bazy. Triggery blokują również mutację lub
usunięcie opublikowanej definicji CRF. Model aplikacyjny odrzuca te mutacje, a
osobny zestaw testów wykonuje bezpośrednie próby naruszenia ograniczeń PostgreSQL.

## Dokumentacja

- [Pełna wiki Clinic eCRF](docs/wiki/Home.md)
- [Podręcznik użytkownika](docs/wiki/Podrecznik-uzytkownika.md)
- [Dokumentacja techniczna](docs/wiki/Architektura-techniczna.md)
- [Normy, regulacje i macierz dowodów](docs/wiki/Normy-i-regulacje.md)
- [Publikacja podręcznika w Forgejo Wiki](docs/forgejo-wiki.md)
- [Architektura](docs/ARCHITECTURE.md)
- [Roadmapa produktu](docs/ROADMAP.md)
- [Roadmapa funkcjonalnej gotowości produkcyjnej](docs/ROADMAP_FUNCTIONAL_PRODUCTION.md)
- [Roadmapa wszystkich profili A/B/C/D/MIXED](docs/ROADMAP_ALL_PROFILES.md)
- [Macierz zgodności UE](docs/COMPLIANCE_MATRIX_EU.md)
- [Validation Master Plan](docs/VALIDATION_MASTER_PLAN.md)
- [Integrator Gate: HL7/FHIR](docs/HL7_FHIR_GATE.md)
- [Governance AI](docs/AI_GOVERNANCE.md)
- [Runbook produkcyjny](docs/PRODUCTION_OPERATIONS.md)
- [Forgejo CI/CD i autodeploy](docs/FORGEJO_AUTODEPLOY.md)
- [Dostępność i testy obciążeniowe](docs/QUALITY_AND_LOAD_TESTING.md)

## Licencja i współpraca

Kod jest dostępny na licencji [AGPL-3.0](LICENSE): możesz go używać, zmieniać
i rozpowszechniać, także komercyjnie. Jeżeli udostępniasz zmienioną wersję
użytkownikom przez sieć, udostępnij im też jej kod źródłowy. Nazwa i logo mają
osobne zasady: [TRADEMARKS.md](TRADEMARKS.md).

- [Jak współtworzyć](CONTRIBUTING.md)
- [Zgłaszanie podatności](SECURITY.md)

Aplikacje w `public/studio/` to zbudowane wydania eCRF Studio na licencji MPL-2.0.

Instalację pod marką organizacji, przygotowanie formularzy i integracje wykonujemy
na zamówienie: [clinic.strefaankiet.pl/white-label](https://clinic.strefaankiet.pl/white-label).

Nie kopiujemy kodu REDCap, BioStat, OpenClinica,
LibreClinica, Rodano ani clinicedc. Otwarte i komercyjne systemy służą wyłącznie
jako benchmark zachowania; każda potencjalna zależność wymaga osobnej oceny licencji.
