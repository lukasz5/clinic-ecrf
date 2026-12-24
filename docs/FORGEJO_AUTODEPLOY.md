# Forgejo CI/CD i autodeploy Clinic eCRF

Ten runbook opisuje techniczne uruchomienie pipeline dla `master`. Nie zastępuje
zatwierdzonego change requestu, kwalifikacji infrastruktury, UAT, QA ani wymagań
opisanych w [operacjach produkcyjnych](PRODUCTION_OPERATIONS.md).

## Publiczna strona przed uruchomieniem środowiska klinicznego

Workflow `.forgejo/workflows/public.yml` publikuje osobną, statyczną stronę
`https://clinic.strefaankiet.pl`. Obraz `ecrf-public` zawiera wyłącznie
wyrenderowane HTML, CSS, JavaScript, grafiki i Nginx. Nie zawiera PHP, bazy,
Redis, kolejek, panelu logowania ani danych klinicznych. Dzięki temu strona
ofertowa, kontakt i dokumenty prawne mogą działać, gdy pełna produkcja nadal jest
zatrzymana przez regulowaną bramkę `clinic:production-preflight`.

Ten sam statyczny obraz publikuje lokalne narzędzia demonstracyjne pod
`/studio/maker/` i `/studio/reader/`. Oba działają wyłącznie w przeglądarce na
danych syntetycznych; nie otrzymują dostępu do bazy ani usług środowiska
klinicznego. Umieszczenie ich pod domeną Clinic eliminuje zależność od osobnych
subdomen i certyfikatów.

Publiczny pipeline buduje, skanuje Trivy, podpisuje Cosign i wdraża jeden digest.
Pierwszy rollout uruchom ręcznie przez `workflow_dispatch` z `deploy=true`.
Po poprawnym smoke teście ustaw w Forgejo:

| Nazwa | Wartość |
| --- | --- |
| `PUBLIC_CONTAINER_IMAGE` | `strefa-ankiet/ecrf-public` |
| `PUBLIC_URL` | `https://clinic.strefaankiet.pl` |
| `PUBLIC_DOMAIN` | `clinic.strefaankiet.pl` |
| `AUTO_DEPLOY_PUBLIC` | `true` |

Publiczny workflow korzysta z tych samych sekretów registry, Cosign i SSH co
workflow produkcyjny. Na hoście wymaga tylko istniejącej sieci Traefik wskazanej
przez `ECRF_EDGE_NETWORK` (domyślnie `web`); nie odczytuje
`.env.production`. Kontrolowany powrót do poprzedniego obrazu wykonuje workflow
`.forgejo/workflows/rollback-public.yml` po wpisaniu `ROLLBACK`.

`AUTO_DEPLOY_PUBLIC` i `AUTO_DEPLOY_PRODUCTION` są niezależne. Publikacja strony
nie jest zgodą na uruchomienie aplikacji klinicznej i nie może służyć do obejścia
jej bramki produkcyjnej.

## Co robi pipeline

Workflow `.forgejo/workflows/production.yml`:

1. powtarza produkcyjną bramkę jakości na SQLite i PostgreSQL;
2. buduje osobne obrazy `runtime` i `web`;
3. publikuje SBOM i provenance, skanuje oba obrazy Trivy;
4. podpisuje i weryfikuje oba digesty Cosign;
5. przesyła wyłącznie Compose oraz `ops/deploy.sh`/`ops/rollback.sh`;
6. loguje host do registry tokenem read-only;
7. wykonuje backup, maintenance i `migrate --isolated --force`;
8. uruchamia app/worker/scheduler bez ruchu, a następnie obowiązkowy
   `clinic:production-preflight`;
9. uruchamia web dopiero po kodzie `0` z gate i wykonuje wewnętrzny oraz publiczny
   smoke test;
10. zapisuje bieżącą i poprzednią parę digestów do kontrolowanego rollbacku.

Push taga `v*` buduje, skanuje i podpisuje artefakty, ale nie przełącza produkcji.
Push do `master` wdraża automatycznie dopiero, gdy zmienna
`AUTO_DEPLOY_PRODUCTION` ma wartość `true`. `workflow_dispatch` pozwala wykonać
pierwszy, obserwowany rollout przed włączeniem autodeployu.

## Zmienne Forgejo Actions

Ustawienia znajdują się w:

`ecrf → Ustawienia → Akcje → Zmienne`

| Nazwa | Zalecana wartość |
| --- | --- |
| `CONTAINER_REGISTRY` | `git.strefabadan.pl` |
| `APP_CONTAINER_IMAGE` | `strefa-ankiet/ecrf-app` |
| `WEB_CONTAINER_IMAGE` | `strefa-ankiet/ecrf-web` |
| `DEPLOY_PLATFORM` | `linux/amd64` |
| `PRODUCTION_URL` | `https://clinic.strefaankiet.pl` |
| `AUTO_DEPLOY_PRODUCTION` | najpierw `false`, po udanym ręcznym rolloutcie `true` |

## Sekrety Forgejo Actions

Ustawienia znajdują się w:

`ecrf → Ustawienia → Akcje → Sekrety`

| Nazwa | Zawartość |
| --- | --- |
| `REGISTRY_USERNAME` | użytkownik publikujący pakiety OCI |
| `REGISTRY_PASSWORD` | token z prawem zapisu pakietów |
| `REGISTRY_READ_TOKEN` | osobny token tylko do odczytu pakietów |
| `COSIGN_PRIVATE_KEY` | pełna zawartość zaszyfrowanego `cosign.key` |
| `COSIGN_PASSWORD` | hasło klucza Cosign |
| `COSIGN_PUBLIC_KEY` | pełna zawartość `cosign.pub` |
| `DEPLOY_HOST` | nazwa DNS albo adres hosta wdrożeniowego |
| `DEPLOY_USER` | dedykowane konto wdrożeniowe |
| `DEPLOY_PORT` | port SSH, zwykle `22` |
| `DEPLOY_PATH` | bezwzględna ścieżka, np. `/opt/clinic-ecrf` |
| `DEPLOY_SSH_KEY` | pełny prywatny klucz dedykowany tylko temu wdrożeniu |
| `DEPLOY_KNOWN_HOSTS` | zweryfikowana linia host key dla hosta i portu |

Sekrety aplikacji, bazy, Redis, SMTP, archiwum, KMS, provider evidence i klucze
regulowane nie trafiają do Forgejo. Pozostają wyłącznie w chronionym
`.env.production`/secret managerze hosta.

### Klucz podpisu obrazów

W kontrolowanym katalogu operatora:

```bash
cosign generate-key-pair
```

Do Forgejo wprowadź `cosign.key`, jego hasło i `cosign.pub`. Prywatnego klucza nie
kopiuj na host wdrożeniowy. Workflow weryfikuje podpis przed przekazaniem digestów
do joba deploymentu.

### Klucz SSH i known hosts

Użyj dedykowanej pary kluczy bez dostępu do innych usług. Konto musi móc zapisywać
tylko w `DEPLOY_PATH` oraz wykonywać wymagane polecenia `docker`, `docker compose`,
`docker network inspect` i `docker volume inspect`.

Host key zawsze porównaj z odciskiem przekazanym drugim, zaufanym kanałem. Nie
usuwaj wpisu ani nie używaj `StrictHostKeyChecking=no`, gdy SSH zgłasza zmianę
tożsamości hosta.

```bash
ssh-keyscan -p "$DEPLOY_PORT" "$DEPLOY_HOST" > deploy_known_hosts
ssh-keygen -lf deploy_known_hosts
```

Po zatwierdzeniu odcisku pełna linia z `deploy_known_hosts` jest wartością
`DEPLOY_KNOWN_HOSTS`.

## Przygotowanie hosta

```bash
sudo install -d -o DEPLOY_USER -g DEPLOY_USER -m 0700 /opt/clinic-ecrf
sudo -u DEPLOY_USER install -m 0600 /dev/null /opt/clinic-ecrf/.env.production
```

Skopiuj `.env.production.example` do secret managera, wypełnij rzeczywiste
wartości i zapisz wynik jako `/opt/clinic-ecrf/.env.production` z trybem `600`.
Pola `ECRF_APP_IMAGE`, `ECRF_WEB_IMAGE` i `ECRF_RELEASE` są podczas rolloutów
nadpisywane przez zweryfikowane wartości z Forgejo. Wszystkie pozostałe wymagane
pola muszą być ustawione na serwerze.

Pipeline wymaga istniejących, jawnie nazwanych zasobów:

```bash
docker network inspect TRAEFIK_PUBLIC_NETWORK
docker volume inspect CLINIC_STORAGE_VOLUME
docker volume inspect CLINIC_BACKUP_VOLUME
```

W `.env.production` ustaw te same nazwy:

```dotenv
ECRF_EDGE_NETWORK=TRAEFIK_PUBLIC_NETWORK
ECRF_STORAGE_VOLUME=CLINIC_STORAGE_VOLUME
ECRF_BACKUP_VOLUME=CLINIC_BACKUP_VOLUME
ECRF_TRAEFIK_ENTRYPOINT=websecure
ECRF_TRAEFIK_CERT_RESOLVER=letsencrypt
```

Nie twórz automatycznie zamienników brakującego storage, backupu albo sieci edge.
Skrypt celowo kończy się błędem, jeśli kwalifikowany zasób nie istnieje.

Traefik otrzymuje router `clinic-ecrf`, kieruje host z `CLINIC_DOMAIN` na port `80`
usługi `web` i używa `/api/operations/live` jako taniego healthchecku. Wartość
`ECRF_TRUSTED_PROXIES` nadal musi zawierać jawny CIDR/adres proxy, nigdy `*`.

## Pierwsze uruchomienie

1. Pozostaw `AUTO_DEPLOY_PRODUCTION=false`.
2. Uzupełnij wszystkie zmienne i sekrety.
3. Potwierdź `.env.production`, edge, wolumeny, DB/Redis TLS, backup off-site,
   escrow `APP_KEY`, KMS, WAF, SIEM, SMTP, on-call i DR.
4. Uruchom `Build and deploy Clinic eCRF production` przez `workflow_dispatch` z
   `deploy=true`.
5. Sprawdź wynik jobów quality, image i deploy oraz publiczny
   `https://clinic.strefaankiet.pl/api/operations/live`.
6. Dopiero po zatwierdzeniu evidence ustaw `AUTO_DEPLOY_PRODUCTION=true`.

Preflight jest fail-closed. Brak dowodu dostawcy, świeżego backupu off-site,
heartbeat, prawidłowego łańcucha audytu lub dowolnej innej bramki zatrzymuje
rollout przed przełączeniem web. Nie obchodź tego warunku w workflow ani na hoście.

## Rollback

Uruchom `Controlled Clinic eCRF rollback` wyłącznie po ocenie kompatybilności
schematu, kolejek/outboxów i zgodzie operatora/QA. Wpisz `ROLLBACK`.

Bez jawnych digestów skrypt używa ostatniej zapisanej pary app/web. Można też podać
obie podpisane referencje oraz odpowiadający im `release`. Workflow zweryfikuje
podpis jawnych obrazów. Rollback:

- wykonuje nowy backup bieżącego stanu;
- nie uruchamia migracji wstecz;
- ponownie wymaga healthchecków, pełnego release gate i smoke testów;
- przy błędzie pozostawia maintenance do kontrolowanej decyzji operatora.

Nigdy nie używa `migrate:rollback`, `migrate:fresh`, `db:wipe` ani restore in-place.

## Diagnostyka

| Objaw | Sprawdź |
| --- | --- |
| CI kończy się przed checkoutem | runner `docker`, dostęp do przypiętych akcji i Node w obrazie joba |
| PostgreSQL CI nie startuje | brak hostowego mapowania `5432`; test łączy się z usługą `postgres` |
| publikacja obrazu odrzucona | uprawnienia `REGISTRY_PASSWORD` i ścieżki obu pakietów |
| skan nie widzi obrazu | `REGISTRY_READ_TOKEN` z prawem odczytu obu pakietów |
| Cosign odrzuca podpis | zgodność trzech sekretów Cosign i brak rotacji tylko jednego z nich |
| SSH odrzuca host | zweryfikowany `DEPLOY_KNOWN_HOSTS`; nie wyłączaj strict checking |
| Compose kończy się przed startem | komplet `.env.production`, tryb `600`, istniejąca sieć i wolumeny |
| `release-gate` kończy się niezerowo | jego JSON i [runbook produkcyjny](PRODUCTION_OPERATIONS.md), bez omijania kontroli |
| publiczny smoke nie przechodzi | DNS/TLS, router `clinic-ecrf`, edge network i `/api/operations/live` |
