# Testy i walidacja techniczna

Repozytorium zawiera zautomatyzowany baseline jakości, ale wynik CI nie jest pełną walidacją użycia w konkretnym badaniu. Evidence musi wskazywać wymaganie, wersję, konfigurację, dane testowe, wynik, odchylenia i zatwierdzenie.

## Piramida testów

| Poziom | Zakres |
| --- | --- |
| Unit | kanonizacja CRF/JSON, walidator schematu, reguły, deadline policies, backup/DR primitives |
| Feature SQLite | workflow aplikacyjne, negatywne ścieżki, auth, privacy, profile i API |
| Feature PostgreSQL | triggery, constraints, append-only i concurrency właściwe dla produkcji |
| Migracje | fresh, upgrade ze starszego fundamentu, rollback/re-apply ostatniej fali |
| Build/static | Pint, Composer validate/audit, npm build/audit, route/config/view cache |
| Image smoke | build runtime/web, Artisan help i `nginx -t` |
| Accessibility | automatyczna inspekcja krytycznych ekranów i manualny WCAG review |
| Load | k6 baseline oraz podpisany FHIR idempotency/concurrency |

## Szybka regresja lokalna

```bash
composer install
npm ci
php artisan test
vendor/bin/pint --test
composer validate --no-check-publish
composer audit --locked
npm run build
npm audit --audit-level=high
```

Testy domyślne używają SQLite in-memory, `QUEUE_CONNECTION=sync` i testowych driverów. Są szybkie, lecz nie sprawdzają wszystkich właściwości PostgreSQL.

## Testy PostgreSQL

Przygotuj osobną pustą bazę testową zgodnie z `phpunit.pgsql.xml`, nigdy bazę deweloperską z danymi ani produkcyjną:

```bash
vendor/bin/phpunit --configuration phpunit.pgsql.xml
```

Zestaw obejmuje między innymi bezpośrednie próby naruszenia immutable audit, podpisów, query events, study build, AI evidence i workflow regulowanych. Skip testu PostgreSQL w SQLite jest oczekiwany; w release evidence musi znaleźć się wynik faktycznego uruchomienia na PostgreSQL.

## Migracje

Minimalna bramka:

```bash
php artisan migrate:fresh --force
php artisan migrate:status
php artisan migrate:rollback --step=14 --force
php artisan migrate --force
php artisan migrate:status
```

Uruchamiaj to wyłącznie na jednorazowej bazie testowej. CI dodatkowo buduje upgrade od migracji fundamentu do bieżącego schematu. Dla wydania zapisz wersję PostgreSQL, listę migracji i czasy wykonania.

## Cache kompilacyjne

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

Te kroki wykrywają błędne closure/config lub niekompatybilną trasę jeszcze przed budową obrazu.

## Docker i kontrakt release gate

```bash
docker compose -f docker-compose.production.yml \
  config --no-interpolate --quiet

docker build --target runtime --tag clinic-ecrf:test .
docker build --target web --tag clinic-ecrf-web:test .

docker run --rm clinic-ecrf:test php artisan --version
docker run --rm clinic-ecrf:test php artisan clinic:production-preflight --help
docker run --rm --add-host app:127.0.0.1 \
  clinic-ecrf-web:test nginx -t
```

Samo `config --quiet` nie dowodzi, że warunek `web -> release-gate` jest właściwy. CI parsuje także Compose JSON i potwierdza `service_completed_successfully`.

## Testy obciążeniowe k6

Walidacja składni bez ruchu:

```bash
docker run --rm -v "$PWD/tests/load:/scripts:ro" \
  grafana/k6:0.54.0 inspect /scripts/baseline.js

docker run --rm -v "$PWD/tests/load:/scripts:ro" \
  grafana/k6:0.54.0 inspect /scripts/integration.js
```

Baseline na lokalnym stacku:

```bash
docker compose up -d --build
docker compose -f docker-compose.yml -f docker-compose.load.yml \
  --profile load run --rm --no-deps k6-baseline
```

Wymaga `LOAD_READINESS_TOKEN` zgodnego z chronionym endpointem. Domyślnie trzy scenariusze generują po 5 żądań/s przez 30 sekund. Progi p95:

| Endpoint | p95 | Błąd |
| --- | ---: | ---: |
| `/up` | < 250 ms | < 1% |
| readiness, pojedynczy smoke | < 750 ms | 0% |
| `/login` | < 700 ms | < 1% |
| `/api/capabilities` | < 500 ms | < 1% |

Test integracji FHIR wymaga dedykowanego credentialu i syntetycznego badania:

```bash
export INTEGRATION_KEY_ID='z-secret-managera'
export INTEGRATION_SHARED_SECRET='z-secret-managera'

docker compose -f docker-compose.yml -f docker-compose.load.yml \
  --profile load run --rm --no-deps k6-integration
```

Sprawdza podpis HMAC, idempotentne retry i burst współbieżny; p95 ma być poniżej 1500 ms, a błędy poniżej 1%. `INTEGRATION_WRITE_MODE=true` twórz wyłącznie w izolowanej bazie performance z planem purge.

## Dostępność

```bash
php artisan test tests/Feature/AccessibilityBaselineTest.php
npm run build
```

Automaty sprawdzają między innymi nazwy kontrolek, unikalne ID, landmark, język, tytuł, skip link i komunikat błędu. Przed wydaniem wykonaj manualnie klawiaturę, fokus, NVDA/Firefox, VoiceOver/Safari, reflow 320 px, zoom 200%, kontrast i zachowanie błędów/sesji. Wynik automatu nie jest certyfikatem WCAG 2.2 AA.

## Negatywne testy obowiązkowe

- cross-tenant, cross-study i cross-site IDOR;
- self-approval, brak delegacji/szkolenia i wygasły access grant;
- stale revision, brak reason for change i write do signed/locked/frozen;
- nieaktywny consent lub zaległy re-consent;
- zmieniony audit event, payload ciphertext i błędny previous hash;
- replay nonce, ten sam external ID z innym body i zły HMAC;
- niedozwolony FHIR resource/HL7 segment oraz oversize payload;
- AI disabled/suspended, DLP hit, niezatwierdzony broker i brak human review;
- zły/stary receipt WORM, brak legal hold guard i restore na niepusty cel;
- krytyczny backlog powodujący readiness/preflight failure.

## Evidence i traceability

Dla każdego test run zachowaj:

- requirement/risk ID i zatwierdzony protokół testu;
- commit, release, digest obrazu i konfigurację bez sekretów;
- wersje PHP, PostgreSQL, Redis, Node, przeglądarek i narzędzi;
- dane wejściowe syntetyczne, oczekiwany oraz rzeczywisty wynik;
- surowy raport, log i kod wyjścia;
- deviation/defect z oceną wpływu i retest;
- osobę wykonującą, reviewera i daty UTC.

Zmiana progu tylko po to, by test przeszedł, wymaga formalnego deviation i akceptacji ryzyka; nie jest naprawą.
