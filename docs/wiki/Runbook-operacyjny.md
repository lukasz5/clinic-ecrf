# Runbook operacyjny

Runbook służy administratorom platformy i dyżurnym. Każda organizacja powinna przypisać właścicieli, numery procedur, kanały eskalacji i dopuszczone czasy reakcji. Nie wklejaj do ticketu sekretów ani danych klinicznych.

## Szybki stan systemu

```bash
docker compose -f docker-compose.production.yml ps
php artisan clinic:readiness --json
php artisan clinic:audit-chain-sweep
php artisan clinic:dr-drill status --json
php artisan queue:failed
```

Zapisz czas UTC, `ECRF_RELEASE`, środowisko, kod wyjścia i `X-Request-Id`. Jeżeli polecenie pokazuje sekret lub payload, zredaguj go przed dołączeniem do incydentu.

## Macierz pierwszej reakcji

| Objaw | Pierwsze działanie | Warunek eskalacji |
| --- | --- | --- |
| liveness nie odpowiada | usuń replikę z ruchu, sprawdź proces/Nginx/PHP | wiele replik lub brak capacity |
| readiness 503 | odczytaj nazwę failed check, nie promuj release | krytyczny backlog, audit, DR lub provider |
| stale heartbeat worker | sprawdź proces, Redis i queue age | brak konsumpcji lub growing backlog |
| stale heartbeat scheduler | sprawdź scheduler i shared cache lock | niewykonane sweeps/deadlines |
| audit invalid | zamroź release/capture zgodnie z SOP, zabezpiecz DB/logi | natychmiast security/QA |
| failed jobs/DLQ | zidentyfikuj klasę i idempotency | E2B/privacy/AI lub wiele rekordów |
| backup/DR stale | zablokuj release, wykonaj backup/restore drill | brak off-site/WORM/KMS |
| WAF/SIEM/KMS provider down | uruchom procedurę dostawcy | wpływ na poufność/integralność |

## Readiness: database lub migrations

1. Potwierdź DNS/TLS/credentials bez wypisywania hasła.
2. Sprawdź status zarządzanego PostgreSQL i certyfikat CA.
3. Wykonaj `php artisan migrate:status` z obrazu release.
4. Jeżeli są pending migrations, nie uruchamiaj ich z wielu replik. Użyj pojedynczego joba:

   ```bash
   php artisan migrate --isolated --force
   ```

5. Ponów startup-only, pełny readiness i preflight.

Nie stosuj `migrate:fresh`, `db:wipe` ani ręcznej zmiany tabel produkcyjnych.

## Queue lub failed jobs

```bash
php artisan queue:failed
php artisan clinic:heartbeat worker --check --max-age=90
php artisan clinic:readiness --json
```

Sprawdź queue age, liczbę workerów, Redis/DB, locki oraz timeout/retry_after. Przed `queue:retry` potwierdź idempotencję joba i stan zewnętrznego outboxu. Dla E2B/privacy nigdy nie uznawaj transmisji za dostarczoną bez właściwego ACK/receipt.

## Scheduler i operacyjne sweeps

Uruchom diagnostycznie:

```bash
php artisan clinic:heartbeat scheduler --check --max-age=150
php artisan clinic:privacy-operations-sweep --limit=50
php artisan clinic:regulated-operations-sweep
php artisan clinic:audit-chain-sweep --force
```

Nie zeruj `critical_total`. Ustal konkretną sprawę, deadline, właściciela i kolejny bezpieczny krok. Manualne działanie musi pozostawić równoważny evidence trail.

## Naruszenie audit chain

1. Nie edytuj ani nie „naprawiaj” eventu ręcznie.
2. Ogranicz zapisy w dotkniętym tenant/study zgodnie z procedurą incydentu.
3. Zabezpiecz snapshot bazy, logi, release/digest i checkpoint.
4. Uruchom scoped verifier:

   ```bash
   php artisan clinic:audit-verify TENANT --json
   ```

5. Zapisz `failed_event_uuid` i reason bez odszyfrowanego payloadu w ticketcie.
6. Porównaj z ostatnim zweryfikowanym backupem/WORM i zbadaj dostęp administracyjny.
7. Wznowienie wymaga udokumentowanej przyczyny, oceny wpływu i akceptacji QA/security.

## Awaria integracji HL7/FHIR

Sprawdź rate limit, timestamp, nonce, key status, typ credentialu, Content-Type, payload limit i wynik stagingu. HTTP 409 może oznaczać bezpieczny replay albo konflikt external message ID z innym body.

Nie omijaj stagingu ręcznym SQL. Jeżeli dane trzeba wprowadzić manualnie, użytkownik robi to zatwierdzoną ścieżką CRF z source/reason i reconciliation evidence.

## E2B albo privacy outbox

1. Potwierdź tożsamość adaptera, dokładny endpoint i health zależności.
2. Sprawdź claim lease, attempt, next retry i DLQ.
3. Ustal, czy request został przyjęty zewnętrznie przed ponowieniem.
4. Ponawiaj przez mechanizm outbox/idempotency, nie przez nowy niezależny rekord.
5. Brak podpisanego ACK/receipt oznacza niedostarczone lub niepotwierdzone.
6. Eskaluj overdue clock do Safety/Privacy owner.

## AI broker

Przy błędach AI sprawdź globalny kill switch, aktywny release, privacy purpose, restriction, allowlistę, TLS, podpis odpowiedzi i limity. Draft może pozostać failed; nie kopiuj niesprawdzonego outputu do CRF.

W razie podejrzenia niewłaściwego wyniku:

1. zawieś release AI z powodem;
2. zatrzymaj nowe joby AI;
3. zachowaj case UUID, release, hashe i review evidence;
4. oceń wszystkie sprawy od ostatniego prawidłowego checkpointu modelu;
5. wznów dopiero po rewalidacji i nowym release.

## Brak backupu albo nieudany restore

```bash
php artisan clinic:backup --dry-run
php artisan clinic:dr-drill status --json
```

Sprawdź tmpfs scratch, miejsce, `pg_dump`, KMS wrap receipt, APP_KEY escrow, off-site receipt i Object Lock. Restore wykonuj tylko w nieprodukcyjnym pustym recovery environment. Nie próbuj nadpisywać aktywnej bazy.

## Planowane zatrzymanie

1. Ogłoś okno i wstrzymaj nowe operacje według SOP.
2. Opróżnij lub bezpiecznie zatrzymaj kolejki/outbox claims.
3. Wymuś audit checkpoint.
4. Wykonaj backup, transfer off-site i receipt.
5. Zapisz ostatni poprawny readiness i release.
6. Zatrzymaj app po workerach, aby nie pozostawić nowych jobów bez konsumenta.

## Powrót do ruchu

1. Zweryfikuj obraz/digest i konfigurację.
2. Sprawdź bazę, migracje, cache i storage przez startup-only.
3. Uruchom worker/scheduler i poczekaj na heartbeat.
4. Uruchom pełny `clinic:production-preflight --json`.
5. Wykonaj smoke i kontrolowany test syntetyczny.
6. Przełącz ruch i obserwuj co najmniej HTTP, DB, queue, integration i clocks.

## Zamknięcie incydentu

Incydent można zamknąć po udokumentowaniu:

- osi czasu UTC i zakresu wpływu;
- releasu, infrastruktury i zewnętrznych providerów;
- przyczyny źródłowej i danych/evidence dotkniętych problemem;
- naprawy, retestu, audit/backup/readiness statusu;
- decyzji dotyczącej privacy/regulatory notification;
- działań zapobiegawczych, właściciela i terminu;
- niezależnego review zgodnego z SOP.
