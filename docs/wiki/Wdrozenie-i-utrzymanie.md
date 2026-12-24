# Wdrożenie i utrzymanie

Ta instrukcja opisuje techniczny proces wydania. Organizacja powinna uzupełnić ją o zatwierdzony SOP, role, kryteria akceptacji, rollback i evidence wymagane dla konkretnego środowiska.

## Artefakty wydania

Wydanie powinno wskazywać co najmniej:

- commit i niezmienny digest obrazów app/web;
- `ECRF_RELEASE` zgodny z wdrażanym artefaktem;
- inventory zależności i wynik audytu podatności;
- wynik testów SQLite i PostgreSQL oraz migracji upgrade/rollback/re-apply;
- wynik builda frontendowego i testów dostępności;
- podpis/SBOM/skan obrazu wykonany w środowisku wydaniowym;
- kwalifikowany zestaw konfiguracji, dostawców oraz aktualne dowody DR i backupu.

## Kolejność wydania

1. Zweryfikuj podpis lub digest obrazu i wyniki CI.
2. Potwierdź aktualny backup, off-site receipt i dostępność escrow `APP_KEY`.
3. Uruchom migrację jako pojedynczy job:

   ```bash
   php artisan migrate --isolated --force
   ```

4. Uruchom nowe app, worker i scheduler bez ruchu użytkowego.
5. Poczekaj na zdrowe probe startupowe i heartbeat.
6. Uruchom obowiązkowy gate z tego samego obrazu i konfiguracji:

   ```bash
   php artisan clinic:production-preflight --json
   ```

7. Wykonaj smoke test i dopiero potem przełącz reverse proxy.
8. Obserwuj błędy, latency, kolejkę, heartbeat, integracje oraz krytyczne worklisty.
9. Zachowaj poprzedni digest do kontrolowanego rollbacku aplikacji.

## Release gate w Compose

W `docker-compose.production.yml` usługa `release-gate` zależy od zdrowych `app`, `worker` i `scheduler`. `web` ma warunek `service_completed_successfully`, więc nie uruchomi się, jeżeli preflight zakończy się błędem.

```bash
docker compose --env-file .env.production \
  -f docker-compose.production.yml up -d
```

Nie zakładaj, że sekcja `deploy.replicas` wymusi repliki w każdym trybie Docker Compose. Orkiestrator musi rzeczywiście utworzyć co najmniej po dwie repliki, rozłożyć je na failure domains i zapewnić load balancing oraz współdzielony storage.

## Co sprawdza preflight

Preflight odświeża checkpoint łańcucha audytu i działa fail-closed. Weryfikuje między innymi:

- production, wyłączony debug, HTTPS, host i mocny `APP_KEY`;
- bezpieczne cookies, MFA i niezbędne bramki kliniczne;
- PostgreSQL/Redis z TLS, trwałą kolejkę i ustawienia timeout/after-commit;
- rzeczywisty mailer i strukturalny kanał logów;
- prywatność, privacy host/outbox i prywatny disk artefaktów;
- adapter E2B i klucze regulowanych receipts;
- konfigurację AI, jeśli jest włączone;
- backup/KMS/off-site, HA, WAF, SIEM, SMTP, on-call i DR;
- pełny runtime readiness bez krytycznych zaległości.

Status `ok` oznacza, że kontrola techniczna zaakceptowała konfigurację/dowód. Nie zastępuje to kwalifikacji dostawcy ani oceny evidence przez QA.

## Smoke test po wdrożeniu

```bash
curl --fail --silent https://clinic.example.org/api/operations/live

curl --fail --silent \
  -H "Authorization: Bearer $READINESS_TOKEN" \
  https://clinic.example.org/api/operations/readiness
```

Token readiness trzymaj w secret managerze i ogranicz endpoint na WAF. Sprawdź też logowanie, MFA, odczyt badania syntetycznego, zapis kontrolowany w izolowanym badaniu testowym oraz dostarczenie testowego maila.

## Rollback

Rollback kodu nie może automatycznie cofać migracji zawierającej dane. Dla każdej zmiany schematu ustal strategię forward-fix lub jawnie przetestowany downgrade.

Bezpieczna decyzja obejmuje:

- stan migracji i zgodność poprzedniego obrazu z nowym schematem;
- możliwość wstrzymania capture lub całego badania;
- stan kolejek/outboxów, aby nie zgubić ani nie powielić transmisji;
- checkpoint audytu przed i po zmianie;
- potwierdzenie operatora i QA.

Nigdy nie stosuj `migrate:fresh`, `db:wipe` ani restore in-place na produkcji.

## Utrzymanie cykliczne

Scheduler uruchamia:

| Częstotliwość | Komenda | Cel |
| --- | --- | --- |
| co minutę | `clinic:heartbeat scheduler` | świeżość schedulera |
| co minutę | `clinic:privacy-operations-sweep` | delivery outboxu i zegary privacy |
| co 5 minut | `clinic:regulated-operations-sweep` | E2B leases, CTIS i overdue work |
| co 5 minut | `clinic:audit-chain-sweep` | ograniczony checkpoint integralności |
| co godzinę | `clinic:purge-inbound-payloads` | usuwanie payloadu po retencji, z zachowaniem evidence |

Worker odświeża swój heartbeat podczas pętli kolejki. Obie usługi muszą działać stale; replika schedulerów używa `onOneServer` i `withoutOverlapping`, więc wymaga współdzielonego, niezawodnego cache.

## Aktualizacja zależności

1. Utwórz kontrolowaną zmianę i opisz wpływ.
2. Aktualizuj lockfile, nie instaluj „latest” podczas deployu.
3. Uruchom pełne testy, PostgreSQL integrity, build i audyty.
4. Sprawdź migracje i kompatybilność kontraktów integracyjnych.
5. Odtwórz scenariusze ryzyka oraz test wydajnościowy.
6. Utwórz nowy obraz i inventory; nie modyfikuj uruchomionego kontenera.

## Wyłączenie lub incydent

Jeśli integralność audytu, backup, DR, krytyczny backlog lub dostawca regulowany nie spełnia progu, nie obchodź bramki. Wstrzymaj release lub capture w odpowiednim zakresie, zachowaj evidence, rozpocznij proces incydentowy i udokumentuj przywrócenie.

Szczegółowe kroki awaryjne opisuje [Runbook operacyjny](Runbook-operacyjny).
