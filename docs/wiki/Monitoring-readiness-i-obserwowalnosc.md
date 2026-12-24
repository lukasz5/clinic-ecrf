# Monitoring, readiness i obserwowalność

System rozdziela liveness, readiness i preflight, ponieważ odpowiadają na inne pytania. Użycie kosztownego readiness jako ciągłego liveness może przeciążyć zależności i ukryć znaczenie bramki wydania.

## Trzy poziomy sond

| Sonda | Pytanie | Typowe użycie |
| --- | --- | --- |
| `GET /api/operations/live` | czy proces HTTP odpowiada | częsty healthcheck load balancera |
| `clinic:readiness --startup-only` | czy kontener może wystartować i uzyskać podstawowe zależności | healthcheck app przed workerem/release gate |
| pełny readiness | czy runtime i krytyczne operacje są aktualnie gotowe | chroniony monitoring i gate |
| `clinic:production-preflight` | czy konfiguracja i wszystkie warunki wydania są spełnione | jednorazowo przed przełączeniem ruchu |

`/up` pozostaje prostym endpointem kompatybilności i pokazuje release stage. Do healthchecku używaj `/api/operations/live`.

## Startup-only

```bash
php artisan clinic:readiness --startup-only --json
```

Sprawdza bazę, migracje, cache, prywatny storage i osiągalność tabeli kolejki. Celowo pomija backlog, audit checkpoint, heartbeat, providerów i DR, aby worker i scheduler mogły wystartować i usunąć problem. Nie wolno traktować tej sondy jako zgody na ruch użytkowy.

## Pełny readiness

```bash
php artisan clinic:readiness --json
```

Pełna sonda dodaje:

- wiek gotowej kolejki i liczbę failed jobs;
- krytyczny backlog privacy i regulated operations;
- świeżość checkpointu audit chain;
- wymagane heartbeat workera i schedulera;
- health dostawców HA, KMS, WAF, SIEM, SMTP i on-call;
- stan podpisanego evidence DR.

Status `warning` nie zmienia `ready` na false, ale wymaga oceny operatora. Każdy `failed` daje kod wyjścia 1 lub HTTP 503.

Chroniony endpoint:

```bash
curl --silent --show-error \
  -H "Authorization: Bearer $READINESS_TOKEN" \
  https://clinic.example.org/api/operations/readiness
```

W produkcji szczegóły exception i metadata nie są ujawniane. Endpoint ma `Cache-Control: private, no-store` i `Vary: Authorization`.

## Heartbeat

Worker odświeża heartbeat w pętli kolejki co około 15 sekund. Scheduler wykonuje beat co minutę.

```bash
php artisan clinic:heartbeat worker --check --max-age=90
php artisan clinic:heartbeat scheduler --check --max-age=150
```

Heartbeat przechowywany jest we współdzielonym cache. Lokalny cache plikowy lub osobny Redis per replika da fałszywy obraz stanu.

## Audit checkpoint

```bash
php artisan clinic:audit-chain-sweep
php artisan clinic:audit-chain-sweep --force
```

Sweep zapisuje bounded checkpoint z cutoffem, liczbą eventów i tenantów oraz listą nieprawidłowych tenantów. Domyślny interwał weryfikacji to 3600 sekund, a maksymalny wiek checkpointu 4500 sekund. Preflight zawsze wymusza refresh.

## Worklisty krytyczne

```bash
php artisan clinic:privacy-operations-sweep --limit=50
php artisan clinic:regulated-operations-sweep
```

Komendy wypisują JSON i zwracają błąd, gdy istnieje krytyczny unresolved work. Privacy sweep obsługuje signed outbox i terminy rights/incidents. Regulated sweep wygasza leases/granty, tworzy eskalacje CTIS companion i raportuje E2B/PV/RTSM/IMP/MDR/IVDR deadlines.

Krytycznej zaległości nie rozwiązuj zmianą progu bez formalnej analizy; należy usunąć przyczynę i zachować dowód.

## Logi i korelacja

Każde żądanie ma UUID `X-Request-Id`. Jeśli klient przesyła prawidłowy UUID, system go zachowuje; inaczej generuje nowy. Ten sam identyfikator wraca w odpowiedzi i trafia do kontekstu logów.

Produkcja używa JSON stderr, który platforma powinna przesyłać do SIEM. Ustaw retencję, immutability i uprawnienia w systemie logów, nie na lokalnym filesystemie kontenera.

Minimalne pola telemetryczne:

- UTC timestamp, release, service/replica i request ID;
- route/status/latency bez body i parametrów zawierających dane kliniczne;
- tenant/study jako bezpieczny identyfikator techniczny tylko tam, gdzie jest to zatwierdzone;
- job class, attempt, queue age i wynik;
- connector/adapter ID, message UUID, hash i status;
- alert/evidence ID dla operacji regulowanej.

## Zalecane alarmy

| Sygnał | Reakcja |
| --- | --- |
| liveness failure | usuń replikę z ruchu, sprawdź crash/runtime |
| readiness 503 | zablokuj promocję, sprawdź nazwany failed check |
| stale worker/scheduler | sprawdź proces, cache i kolejkę |
| audit chain invalid/stale | natychmiast wstrzymaj release i zabezpiecz evidence |
| queue age/failed jobs ponad próg | oceń poison message, capacity i retry |
| privacy/regulatory critical total > 0 | eskaluj do właściciela procesu |
| E2B/privacy DLQ lub ACK overdue | zatrzymaj automatyczne uznanie delivery |
| backup/receipt/DR stale | zablokuj release i wykonaj procedurę backup/DR |
| wzrost 401/409/429 | oceń credential abuse, replay lub klienta w pętli |
| WAF/SIEM/SMTP/KMS health failure | uruchom runbook dostawcy i ocenę wpływu |

## Dashboard operacyjny

Dashboard powinien rozdzielać:

- service health: HTTP, PHP-FPM, DB, Redis, storage;
- data plane: latency, errors, lock contention, queue age;
- control plane: release, migrations, readiness, audit checkpoint;
- regulated operations: clocks, outbox/ACK/DLQ, access review, unblind;
- protection: WAF, auth/MFA failures, SIEM delivery;
- resilience: backup age, off-site receipt, Object Lock i DR drill age.

Nie wyświetlaj payloadu klinicznego w dashboardzie.

## Diagnostyka

```bash
php artisan about
php artisan migrate:status
php artisan queue:failed
php artisan clinic:readiness --json
php artisan clinic:audit-chain-sweep --force
php artisan clinic:dr-drill status --json
```

W diagnostyce zapisuj komendę, czas UTC, release, środowisko i kod wyjścia. Usuń sekrety przed dołączeniem wyniku do zgłoszenia.
