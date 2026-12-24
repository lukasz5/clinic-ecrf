# Instalacja i konfiguracja

Instrukcja obejmuje środowisko deweloperskie i przygotowanie konfiguracji produkcyjnej. Nie kopiuj wartości przykładowych do produkcji bez ich zastąpienia. Pliku `.env` ani `.env.production` nie wolno commitować.

## Wymagania

Instalacja bez Dockera wymaga:

- PHP 8.4.1 lub nowszego z rozszerzeniami używanymi przez Laravel, PostgreSQL i Sodium;
- Composer;
- Node.js zgodnego z lockfile, rekomendowany Node 22;
- PostgreSQL dla środowiska zbliżonego do produkcji;
- Redis dla cache i operacyjnych heartbeatów;
- narzędzi `pg_dump`, `pg_restore` i `tar` dla backupu i restore.

Do lokalnego pełnego stacku wystarczą Docker z Compose V2, Composer i Node/npm potrzebne do przygotowania zależności/builda.

## Instalacja lokalna bez Dockera

```bash
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
npm run build
php artisan clinic:bootstrap-admin admin@example.org \
  --tenant=acme \
  --tenant-name="ACME Research"
composer run dev
```

`clinic:bootstrap-admin` nie ma domyślnego hasła: pyta o nie po uruchomieniu i wymaga co najmniej 14 znaków, małych i wielkich liter, cyfry i znaku specjalnego. Nie umieszczaj hasła startowego w skrypcie wdrożeniowym.

## Instalacja lokalna w Docker Compose

```bash
cp .env.example .env
composer install
php artisan key:generate
docker compose up -d --build app postgres redis
docker compose exec app php artisan migrate --force
docker compose up -d
docker compose exec app php artisan clinic:bootstrap-admin admin@example.org \
  --tenant=acme \
  --tenant-name="ACME Research"
```

Domyślny adres lokalny to `http://127.0.0.1:8088`. Stan usług sprawdzisz poleceniem:

```bash
docker compose ps
curl -s http://127.0.0.1:8088/api/operations/live
```

## Grupy konfiguracji

### Aplikacja i domena

| Zmienna | Znaczenie produkcyjne |
| --- | --- |
| `APP_ENV` | musi być `production` dla release gate |
| `APP_KEY` | co najmniej 256 bitów materiału kluczowego; potrzebny także do restore |
| `APP_DEBUG` | musi być `false` |
| `APP_URL` | adres HTTPS; host musi zgadzać się z `CLINIC_DOMAIN` |
| `ECRF_RELEASE` | niezmienny identyfikator wydania lub digest |
| `ECRF_TRUSTED_PROXIES` | jawne adresy/CIDR proxy, nigdy wildcard `*` |

`APP_KEY` jest elementem zdolności odtworzenia danych szyfrowanych przez aplikację. Jego escrow musi być niezależnie kontrolowane; sama kopia bazy bez właściwego klucza nie jest kompletnym backupem.

### Baza, cache, sesje i kolejka

Produkcja wymaga PostgreSQL z TLS, Redis z TLS i hasłem, szyfrowanych bezpiecznych sesji oraz trwałej kolejki. Dla drivera database/Redis `retry_after` musi być większe od timeoutu workera, a `after_commit` musi pozostać włączone.

Najważniejsze ustawienia:

```dotenv
DB_CONNECTION=pgsql
DB_SSLMODE=verify-full
REDIS_SCHEME=tls
CACHE_STORE=redis
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=database
DB_QUEUE_AFTER_COMMIT=true
```

### Kontrole kliniczne

W środowisku kwalifikowanym pozostaw włączone:

```dotenv
CLINIC_MFA_REQUIRED=true
ECRF_REQUIRE_INDEPENDENT_APPROVAL=true
ECRF_REQUIRE_ACTIVE_STUDY_BUILD=true
ECRF_REQUIRE_DM_SIGNATURE_BEFORE_LOCK=true
ECRF_REQUIRE_REGISTERED_CONSENT_DOCUMENT=true
```

Wyłączenie tych bramek zmienia zamierzony profil kontroli i nie przejdzie produkcyjnego preflightu.

### Integracje HL7/FHIR

Limity określają okno podpisu, wielkość payloadu, retencję stagingu i maksymalną złożoność HL7:

```dotenv
HL7_GATE_SIGNATURE_TOLERANCE=300
HL7_GATE_PAYLOAD_RETENTION_HOURS=168
HL7_GATE_MAX_PAYLOAD_BYTES=1048576
HL7_GATE_V2_MAX_SEGMENTS=2000
HL7_GATE_V2_MAX_FIELDS=250
```

Credential utwórz dopiero dla istniejącego badania:

```bash
php artisan clinic:integration-create STUDY-UUID "FHIR szpitala" \
  --site=PL01 --type=fhir_r4
```

Sekret zostanie pokazany jeden raz. Przenieś go bezpośrednio do secret managera.

### Prywatność, E2B i dowody regulowane

Produkcja wymaga zatwierdzonych purpose rules i skonfigurowanego privacy adaptera/hosta. Endpoint hosta musi mieć dokładnie zatwierdzony host, port i path, bez userinfo, query, fragmentu lub traversal.

Kandydat all-profile wymaga także identyfikatora i sekretu adaptera E2B oraz słownika publicznych kluczy Ed25519 dla regulowanych dowodów. Nie używaj placeholderów z `.env.production.example`.

### AI

AI jest domyślnie wyłączone. Włączenie wymaga HTTPS, jawnej allowlisty hosta, sekretu HMAC, zatwierdzonego regionu i trybu `zero_retention` albo `no_store`:

```dotenv
CLINICAL_AI_ENABLED=false
CLINICAL_AI_APPROVED_BROKER_HOSTS=
CLINICAL_AI_DATA_REGION=eu
CLINICAL_AI_RETENTION_MODE=zero_retention
```

Szczegóły: [AI: architektura i governance](AI-architektura-i-governance).

### Backup, WORM i DR

Konfiguracja produkcyjna rozdziela:

- staging zaszyfrowanych backupów;
- memory-backed scratch dla krótkotrwałego plaintextu;
- KMS wrap/unwrap i klucz receipt;
- off-site repository z Object Lock;
- archive disk dla checkpointów badania;
- cele i dowody DR.

Nie wstawiaj sekretów AWS/KMS ani prywatnych kluczy do pliku Compose. Wstrzykuj je z zarządzanego secret managera.

## Walidacja konfiguracji

Sprawdź interpolację Compose bez uruchamiania usług:

```bash
docker compose --env-file .env.production \
  -f docker-compose.production.yml config --quiet
```

Następnie wykonaj sondy w docelowym obrazie i środowisku:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan clinic:readiness --startup-only --json
php artisan clinic:production-preflight --json
```

Kod wyjścia inny niż zero blokuje wydanie. Nie używaj `--skip-readiness` w produkcji: komenda jawnie to odrzuca.

## Bezpieczna zmiana konfiguracji

1. Zarejestruj change request i właściciela.
2. Porównaj zmianę z `.env.production.example` i planem walidacji.
3. Zweryfikuj sekret w secret managerze bez wypisywania wartości do logu.
4. Wykonaj `config --quiet`, testy i preflight na środowisku przedprodukcyjnym.
5. Zapisz identyfikatory dowodów, nie same sekrety.
6. Wydaj nowy niezmienny obraz lub release konfiguracji.
7. Po wdrożeniu sprawdź readiness, heartbeat, backlog i alarmy.
