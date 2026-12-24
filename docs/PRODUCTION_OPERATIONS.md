# Operacje produkcyjne Clinic eCRF

Ten runbook opisuje techniczne zabezpieczenia eksploatacyjne. Nie zastępuje CSV,
QMS, SOP, DPIA, kwalifikacji dostawców ani akceptacji konkretnego badania.
Operacje DSAR, processing restriction, privacy host i breach/72 h opisuje osobny
[runbook operacji prywatności](PRIVACY_OPERATIONS.md).

## 1. Topologia i sekrety

`docker-compose.yml` służy wyłącznie lokalnie. Porty PostgreSQL i Redis są związane
z `127.0.0.1`, ale nadal używają lokalnych poświadczeń i nie są topologią HA.

`docker-compose.production.yml` definiuje runtime web, PHP-FPM, worker i scheduler
oraz obowiązkową, jednorazową usługę `release-gate`. W Docker Compose V2 `web`
zależy od jej pomyślnego zakończenia przez `service_completed_successfully`, a sama
bramka czeka na zdrowe app, worker i scheduler. Plik nie publikuje portów DB/Redis
i oczekuje:

- zewnętrznych PostgreSQL i Redis z TLS, backupem/PITR oraz właściwym regionem;
- zewnętrznego wolumenu storage, stagingu zaszyfrowanych backupów oraz osobnego
  tmpfs `/run/clinic-backup-scratch` na krótkotrwały plaintext procesu backup/restore;
- reverse proxy/WAF na zewnętrznej sieci Docker, który kończy połączenia TLS;
- sekretów przekazanych przez chronione środowisko operatora/secret manager.

Plik produkcyjny deklaruje co najmniej po dwie repliki app, web, worker i scheduler.
Jest to oczekiwany stan dla orkiestratora, a nie dowód HA. Dostawca musi zapewnić
rozłożenie na co najmniej dwie strefy/failure domains, load balancing, współdzielony
storage, automatyczny failover PostgreSQL/Redis i wykonać test failover. Identyfikator
tego testu trafia do `ECRF_HA_FAILOVER_EVIDENCE_ID`.
Preflight odrzuca liczbę replik mniejszą niż dwa, lecz rozmieszczenie replik nadal
musi zostać potwierdzone zewnętrznym dowodem orkiestratora.

Nie commituj `.env.production`. Zacznij od `.env.production.example`, uzupełnij
wartości w secret managerze i sprawdź interpolację bez uruchamiania usług:

```bash
docker compose --env-file .env.production -f docker-compose.production.yml config --quiet
```

`ECRF_TRUSTED_PROXIES` musi zawierać jawne adresy/CIDR reverse proxy, nigdy `*`.
Reverse proxy kieruje ruch HTTPS do `web:80` na `ECRF_EDGE_NETWORK`; sam Nginx
aplikacji nie kończy połączeń TLS.

## 2. Preflight i kolejność wydania

Każdy release ma niezmienny identyfikator/digest w `ECRF_RELEASE`. Zalecana
sekwencja blue/green:

1. zweryfikuj podpis/digest obrazu, SBOM/inventory i wyniki CI;
2. wykonaj i zweryfikuj backup oraz potwierdź dostęp do escrow `APP_KEY`;
3. uruchom migrację jako pojedynczy job: `php artisan migrate --isolated --force`;
4. uruchom nowe app/worker/scheduler poza ruchem;
5. wykonaj jednorazowy, fail-closed release gate z dokładnie tego samego obrazu
   i środowiska, które ma przejąć ruch;
6. wykonaj smoke test i dopiero wtedy przełącz reverse proxy;
7. obserwuj błędy, latency, kolejkę, heartbeat i integracje;
8. zachowaj poprzedni digest do kontrolowanego rollbacku aplikacji.

Preflight działa fail-closed i sprawdza m.in. HTTPS, debug, secure/encrypted cookie,
MFA, PostgreSQL/Redis TLS, trwałą kolejkę, `retry_after > worker timeout`, mail,
logowanie, trusted proxies, heartbeat, backup root, szyfrowanie i escrow klucza.
Ponadto wymaga kompletnych kontraktów dostawców HA, KMS, WAF, SIEM, SMTP, on-call
i off-site backupu, wykonywalnego adaptera KMS, podpisów receipt Ed25519, świeżego
zaszyfrowanego backupu poza klastrem oraz aktualnego, poprawnego dowodu DR. Dla
privacy operations sprawdza też fail-closed policy enforcement, trwały artifact
disk, nieplaceholderowy HMAC secret, tolerancję podpisu, wyłącznie HTTPS i jawny
allowlist hosta oraz bezpieczne granice timeout/retry/lease. Kandydat all-profile
0.5.1 wymaga ponadto adaptera E2B z sekretem HMAC, nazwanych kluczy Ed25519 oraz
dedykowanego S3 archive disk z `throw=true`, jawnym regionem/bucketem i inną
tożsamością storage niż primary. Krytyczny backlog privacy/PV/SUSAR/CTIS lub DLQ
zamyka readiness zamiast pozostawać wyłącznie wpisem w logu.

```bash
php artisan clinic:production-preflight
php artisan clinic:production-preflight --json

# Docker Compose V2 uruchomi app/worker/scheduler, następnie jednorazowy gate,
# a web dopiero po kodzie wyjścia 0 z pełnego preflightu.
docker compose --env-file .env.production -f docker-compose.production.yml up -d
```

Usługa `release-gate` czeka na zdrowe app, worker i scheduler, montuje ten sam
storage/backup, a następnie uruchamia pełny preflight razem z readiness. Nie jest
serwerem ani procesem długotrwałym. W Docker Compose V2 jej niezerowy kod wyjścia
blokuje start nowego `web`.

Ta zależność jest kontraktem Docker Compose V2; Docker Swarm/`docker stack deploy`,
Kubernetes i inne orkiestratory muszą odtworzyć ją jako obowiązkowy job wdrożeniowy
przed udostępnieniem nowego web. Repo nie wykonuje przełączenia blue/green ani nie
zatrzymuje wcześniej obsługującego ruch stosu — system wdrożeniowy musi osobno
uznać niezerowy kod bramki za twardą blokadę cutoveru.

Każde uruchomienie `clinic:production-preflight` najpierw wymusza świeży sweep
wszystkich tenantowych audit chains. Brak checkpointu, błąd weryfikacji albo
uszkodzony łańcuch kończy komendę niezerowym kodem przed dalszym preflightem.
W produkcji opcja `--skip-readiness` jest odrzucana. Harmonogram odświeża checkpoint
co pięć minut, lecz pełną weryfikację może ponownie wykorzystać do czasu
`ECRF_AUDIT_CHAIN_VERIFY_INTERVAL`; readiness odrzuca checkpoint starszy niż
`ECRF_AUDIT_CHAIN_CHECKPOINT_MAX_AGE`. Drugi limit musi być większy od pierwszego
i pozostawiać margines na scheduler/Redis failover. Wymuszony test operatora:

```bash
php artisan clinic:audit-chain-sweep --force
```

Każdy kontrakt dostawcy składa się z niepustych identyfikatorów: dostawcy, umowy,
konkretnej usługi i dowodu jej ostatniego testu. Wartości `pending`, `unknown`,
`example` i placeholdery są odrzucane. Health URL musi używać HTTPS i nie może
zawierać loginu, hasła, query string ani fragmentu. Dzięki temu readiness nie
przesyła sekretów. Odpowiedź health `2xx` dowodzi jedynie dostępności sondy;
kwalifikacja dostawcy i treść dowodu pozostają w QMS/CMDB.
Znacznik czasu każdego testu musi mieścić się w `ECRF_PROVIDER_EVIDENCE_MAX_AGE_DAYS`;
przyszła lub przeterminowana data zamyka preflight.
Health URL powinien wskazywać zarządzaną przez operatora sondę syntetyczną konkretnej
usługi, nie ogólną stronę statusową dostawcy.

| Obszar | Minimalne identyfikatory poza wspólnym kontraktem |
|---|---|
| HA | klastry DB/Redis, storage, co najmniej 2 strefy, test failover |
| KMS/HSM | key ID, niezmienna wersja klucza, test rotacji |
| WAF/edge | policy ID, certyfikat TLS, DNS failover, test reguł |
| SIEM/SOC | sink, reguła alarmowa, retencja, test alarmu |
| SMTP | konto, DKIM, DMARC, test dostarczenia |
| on-call | usługa, polityka eskalacji, grafik, test eskalacji |
| backup off-site | repozytorium, region, replikacja, Object Lock COMPLIANCE |

`ECRF_BACKUP_APP_KEY_ESCROW_ID` i `ECRF_BACKUP_KMS_KEY_ID` muszą wskazywać dokładnie
wersję klucza z `ECRF_KMS_KEY_VERSION_ID`; alias „latest” nie przejdzie bramki.
`ECRF_BACKUP_KMS_WRAP_COMMAND` i `...UNWRAP_COMMAND` są tablicami argv JSON, nie
fragmentami shella. Pierwszy program musi istnieć w obrazie i implementować opisany
kontrakt adaptera; preflight odrzuca sam placeholder lub nieistniejący plik.

Nie wykonuj automatycznego `migrate:rollback` na bazie klinicznej. Migracje powinny
być expand/contract i kompatybilne z poprzednią wersją aplikacji. Gdy migracja jest
niekompatybilna, rollback wymaga odtworzenia do nowej instancji z backupu/PITR i
formalnego cutover, a nie nadpisania działającej bazy.

## 3. Liveness, readiness i heartbeat

Publiczny, tani endpoint liveness dla kontenera/load balancera to:

```text
GET /api/operations/live
```

Nie wykonuje zapisu ani sond dostawców. Pełny endpoint readiness to
`GET /api/operations/readiness`; wymaga nagłówka
`Authorization: Bearer <ECRF_READINESS_TOKEN>`, ma rate limit i krótki cache.
Zwraca HTTP `200` tylko gdy wymagane kontrole są gotowe, inaczej `503`. W produkcji
ujawnia wyłącznie statusy, nie komunikaty wyjątków ani liczniki. Sprawdza DB,
migracje, cache Redis, zapis/storage i wolne miejsce, kolejkę, failed jobs,
krytyczny backlog privacy/regulatory, świeży poprawny audit-chain checkpoint oraz
heartbeat worker/scheduler. Token umieść w konfiguracji sondy/secret managerze,
nie w URL ani repo. Pełny widok operatora bez HTTP:

```bash
php artisan clinic:readiness
php artisan clinic:readiness --json
```

`clinic:readiness --startup-only` jest osobnym kontraktem healthchecku podczas
sekwencyjnego startu kontenerów. Sprawdza wyłącznie DB, migracje, cache, storage
i osiągalność kolejki, dzięki czemu nie tworzy deadlocku przed uruchomieniem
workera i schedulera. Nie może zastępować bramki ruchu ani wydania. Pełna
readiness zawsze sprawdza audit chain oraz backlogi privacy/regulatory, a release
gate wcześniej wymusza świeży sweep łańcucha audytowego. `--skip-heartbeats`
pozostaje opcją diagnostyczną operatora i również nie może być używane jako
bramka ruchu ani wydania.
Worker zapisuje heartbeat w pętli kolejki, scheduler co minutę. Kontenery sprawdzają
ich maksymalny wiek. Sondy zewnętrzne są krótko cache'owane, aby nie przeciążać API
dostawców; błąd połączenia lub status inny niż `2xx` zamyka readiness.

Alarmuj co najmniej na: `503`, brak heartbeat, wiek najstarszego ready job,
failed jobs, brak purge, błędny audit chain, wzrost quarantine/integration backlog,
brak miejsca oraz błędy mail/safety. Metryki i logi nie mogą zawierać CRF/PHI.

## 4. Backup

Backup zawiera PostgreSQL i `storage/app`. Komenda nie zapisuje `APP_KEY`; manifest
zawiera wyłącznie jego fingerprint SHA-256 i identyfikator niezależnego escrow.
Bez właściwego klucza zaszyfrowane CRF, audit payload, query i integracje są
nieodtwarzalne.

```bash
php artisan clinic:backup --dry-run
php artisan clinic:backup
```

Powstają wyłącznie `database.dump.enc`, `storage.tar.gz.enc`, `manifest.json` i
`manifest.sha256`. Dump i tar są tworzone w memory-backed tmpfs, szyfrowane
strumieniowo XChaCha20-Poly1305 losowym DEK, a plaintext jest usuwany przed atomowym
przeniesieniem finalnego katalogu. DEK jest opakowany przez skonfigurowany adapter
KMS; podpis adaptera zostaje zweryfikowany i ponownie sprawdzany z manifestu.
Awaria procesu może pozostawić plaintext tylko w tmpfs; kolejna operacja usuwa
stare katalogi, a restart węzła/kontenera usuwa pamięć. Nie wolno zamieniać tmpfs
na zwykły wolumen.

`ECRF_BACKUP_ROOT` jest stagingiem zaszyfrowanym, nie pełnym backupem off-site.
Manifest zawiera repozytorium, region, cel replikacji, Object Lock COMPLIANCE,
minimalny termin retencji i status `pending_external_receipt`. Samo utworzenie
stagingu nigdy nie jest raportowane jako off-site backup.

Po transferze porównaj checksumę z obiektem zdalnym, odczytaj niezmienny version ID
i termin retencji bezpośrednio od dostawcy, a następnie zapisz receipt:

```bash
php artisan clinic:backup-offsite-receipt BACKUP_ID \
  --provider-receipt-id='RECEIPT_ID' \
  --object-version-id='VERSION_ID' \
  --replication-evidence-id='REPLICATION_EVIDENCE_ID' \
  --remote-manifest-sha256='SHA256_MANIFESTU_ZDALNEGO' \
  --retain-until='2036-01-01T00:00:00Z' \
  --provider-signature='BASE64_ED25519_SIGNATURE' \
  --confirm=RECORD-OFFSITE-RECEIPT
```

Podpis obejmuje `backup_id`, provider/repository, tryb blokady, receipt/version,
replikację, hash zdalnego manifestu i `retain_until`. Komenda odrzuca podpis
niezgodny z `ECRF_OFFSITE_BACKUP_RECEIPT_PUBLIC_KEY`, inną checksumę, krótszą
retencję i nadpisanie receipt. Restore ponownie weryfikuje receipt i podpis KMS.

RPO/RTO ustala właściciel systemu i zapisuje jawnie w `ECRF_DR_RPO_MINUTES` oraz
`ECRF_DR_RTO_MINUTES`. Harmonogram backupów/PITR i alarm świeżości muszą wynikać
z tych zatwierdzonych celów; wartości zerowe są odrzucane.

## 5. Restore i DR

Restore nigdy nie nadpisuje działającej produkcji. Komenda odmawia działania przy
`APP_ENV=production` oraz gdy recovery DB lub private storage nie są puste.

1. utwórz pustą bazę PostgreSQL i pusty storage w izolowanym środowisku recovery;
2. wstaw escrowed `APP_KEY` i ten sam `ECRF_BACKUP_APP_KEY_ESCROW_ID`;
3. podłącz tylko wybrany backup;
4. wykonaj dry-run i użyj wyświetlonego tokenu:

```bash
php artisan clinic:restore BACKUP_ID --dry-run
php artisan clinic:restore BACKUP_ID --confirm='RESTORE:BACKUP_ID'
```

Recovery musi również montować memory-backed `ECRF_BACKUP_SCRATCH_ROOT`. Komenda
odszyfrowuje tylko w tym tmpfs, odrzuca z tar linki, urządzenia i path traversal,
rozpakowuje do pustego stagingu, weryfikuje realpath każdego obiektu, a dopiero
potem kopiuje storage. Weryfikuje manifest, checksumy, fingerprint klucza,
pustość celów i po restore wszystkie łańcuchy audytu. Następnie wykonaj smoke/UAT,
reconciliation liczników, eksport próbki oraz zatwierdzony cutover. Pełny restore
drill należy wykonywać cyklicznie; samo powodzenie `pg_dump` nie jest dowodem DR.

Po rzeczywistym drill w izolowanym środowisku przygotuj atestację. `backup-id` musi
wskazywać katalog bezpośrednio pod `ECRF_BACKUP_ROOT`; komenda ponownie weryfikuje
manifest, podpis KMS i podpisany off-site receipt. `recovery-point` musi być równy
podpisanemu `manifest.created_at`, dzięki czemu deklarowanego RPO nie można przesunąć
bez nowego manifestu i receipt dostawcy. Skonfiguruj niezależny klucz publiczny
Ed25519 w `ECRF_DR_RECEIPT_PUBLIC_KEY`.

Najpierw wygeneruj kanoniczny payload poleceniem `prepare`. Obejmuje on znormalizowane
czasy, operatora i niezależnego attestor-a, checksumy manifestu/receipt, osadzony
podpis off-site, zmierzone RPO/RTO oraz aktualne identyfikatory PITR/runbook/owner.
Niezależny system lub osoba podpisuje dokładnie bajty kanonicznego JSON. Następnie
uruchom `record` z tym samym zestawem pól i podpisem:

```bash
php artisan clinic:dr-drill prepare \
  --backup-id='BACKUP_ID' \
  --recovery-point='2026-07-13T08:45:00Z' \
  --started-at='2026-07-13T09:00:00Z' \
  --completed-at='2026-07-13T10:15:00Z' \
  --environment-id='recovery-eu-1' \
  --restore-evidence-id='QMS-RESTORE-2026-01' \
  --audit-evidence-id='QMS-AUDIT-2026-01' \
  --operator-id='OPS-ACCOUNT-17' \
  --attestation-id='QMS-DR-ATTESTATION-2026-01' \
  --attestor-id='QA-ACCOUNT-04' \
  --attested-at='2026-07-13T10:30:00Z' \
  --json

php artisan clinic:dr-drill record \
  --backup-id='BACKUP_ID' \
  --recovery-point='2026-07-13T08:45:00Z' \
  --started-at='2026-07-13T09:00:00Z' \
  --completed-at='2026-07-13T10:15:00Z' \
  --environment-id='recovery-eu-1' \
  --restore-evidence-id='QMS-RESTORE-2026-01' \
  --audit-evidence-id='QMS-AUDIT-2026-01' \
  --operator-id='OPS-ACCOUNT-17' \
  --attestation-id='QMS-DR-ATTESTATION-2026-01' \
  --attestor-id='QA-ACCOUNT-04' \
  --attested-at='2026-07-13T10:30:00Z' \
  --attestation-signature='BASE64_ED25519_SIGNATURE' \
  --confirm=RECORD-DR-DRILL

php artisan clinic:dr-drill status
php artisan clinic:dr-drill status --json
```

Status jest zdrowy tylko, gdy łańcuch dowodów jest integralny, podpis DR i osadzony
podpis off-site przechodzą ponowną weryfikację, backup nadal odpowiada związanym
checksumom, ostatni drill mieści się w `ECRF_DR_DRILL_MAX_AGE_DAYS`, konfiguracja
PITR/runbook/owner nie zmieniła się i osiągnięto aktualne RPO/RTO.

## 6. Logi, incident i rollback

Produkcja używa JSON do `stderr` z rotacją na poziomie runtime i `X-Request-Id` w
kontekście. Kontenery mają etykietę nieujawniającego sekretu `clinic.siem.sink-id`,
którą collector może wykorzystać do routingu. Centralny collector/SIEM musi
redagować sekrety i dane kliniczne. Oddziel audit trail od logów technicznych.

Przy incydencie: ogranicz wpływ, zachowaj dowody, nie modyfikuj audit trail,
zidentyfikuj release/request IDs, uruchom proces bezpieczeństwa i wymagane zegary.
Rollback aplikacji oznacza przełączenie na poprzedni zweryfikowany digest, jeśli
schema pozostaje kompatybilna. W przeciwnym razie uruchom recovery/PITR do nowego
środowiska i kontrolowany cutover.

## 7. Otwarte elementy infrastrukturalne

Repo dostarcza kontrakty, bramki, manifesty, receipts, sondy oraz integralny zapis
DR, ale nie może samodzielnie dostarczyć zewnętrznej usługi: regionu EOG, HA,
KMS/HSM, immutable off-site storage, certyfikatów, WAF, SIEM/SOC, SMTP/SMS,
registry/signingu ani zespołu on-call. Puste identyfikatory i brak aktualnego drill
powodują błąd preflight/readiness. Dopiero rzeczywiste uruchomienie, kwalifikacja,
testy i przypisanie właścicieli zamykają te bramki.
