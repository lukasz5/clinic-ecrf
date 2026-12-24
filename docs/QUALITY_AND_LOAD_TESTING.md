# Dostępność i testy obciążeniowe

## Zakres i ograniczenia

Ta warstwa ustanawia powtarzalne bramki jakości dla krytycznego shellu aplikacji, logowania, komunikatów walidacyjnych, formularzy CRF oraz publicznych endpointów operacyjnych. Nie stanowi certyfikacji WCAG 2.2 AA ani dowodu wydajności środowiska produkcyjnego.

Automatyczne testy HTML wykrywają między innymi brak nazw kontrolek, powtórzone identyfikatory DOM, brak głównego landmarku, brak tytułu lub języka dokumentu oraz regresje skip linku, aktywnej nawigacji i komunikatu błędu. Nie zastępują testów czytnikami ekranu, kontroli kolejności fokusu, analizy kontrastu piksel po pikselu ani oceny treści przez użytkownika.

## Wbudowane zabezpieczenia dostępności

- skip link prowadzi bezpośrednio do `main` i może przenieść fokus;
- desktopowa i mobilna nawigacja mają nazwy, a bieżąca strona używa `aria-current`;
- mobilne menu opiera się na natywnych `details/summary`, działa bez JavaScriptu i nie przechwytuje fokusu;
- statusy używają spokojnego regionu live, a błędy atomowego `role="alert"`;
- fokus klawiatury pozostaje zawsze widoczny, także w trybie wysokiego kontrastu;
- podstawowe kontrolki i przyciski mają co najmniej 44 px wysokości;
- `prefers-reduced-motion` ogranicza animacje i płynne przewijanie;
- pola logowania i generowane pola CRF są sprawdzane pod kątem programatycznych nazw.

Uruchomienie regresji:

```bash
php artisan test tests/Feature/AccessibilityBaselineTest.php
npm run build
```

Przed wydaniem osoba niezależna od implementacji powinna udokumentować co najmniej:

1. pełną obsługę tylko klawiaturą, widoczny fokus i brak pułapek;
2. NVDA z Firefoxem oraz VoiceOver z Safari dla logowania, CRF, query i podpisu;
3. powiększenie 200% i reflow przy szerokości 320 CSS px;
4. kontrast tekstu, kontrolek, stanów fokusu i komunikatów;
5. rozpoznawanie błędu, instrukcji i wymaganego pola bez polegania wyłącznie na kolorze;
6. zachowanie po wygaśnięciu sesji i przy błędzie sieciowym.

Wyniki, użyte wersje przeglądarek i technologii asystujących, znane odstępstwa oraz decyzje o akceptacji ryzyka należy dołączyć do pakietu walidacyjnego wydania.

## Kontrakty k6

Plik `tests/load/baseline.js` uruchamia trzy scenariusze ze stałą intensywnością
oraz pojedynczy, chroniony smoke pełnego readiness:

| Endpoint | Domyślny próg p95 | Dopuszczalny błąd |
| --- | ---: | ---: |
| `GET /up` | poniżej 250 ms | poniżej 1% |
| `GET /api/operations/readiness` (1 smoke) | poniżej 750 ms | 0% |
| `GET /login` | poniżej 700 ms | poniżej 1% |
| `GET /api/capabilities` | poniżej 500 ms | poniżej 1% |

Trzy scenariusze obciążeniowe generują domyślnie po 5 żądań/s przez 30 sekund,
czyli łącznie około 15 żądań/s. Readiness jest wywoływany raz, aby nie obchodzić
jego limitu i nie traktować kosztownej sondy jako endpointu ruchu użytkowego.
Dodatkowo ponad 99% kontroli statusu musi być poprawnych. Brak świeżego heartbeat
workera lub schedulera powinien spowodować błąd readiness i przerwać bramkę.

Lokalny baseline na już uruchomionym stacku:

```bash
docker compose up -d --build
docker compose -f docker-compose.yml -f docker-compose.load.yml --profile load run --rm --no-deps k6-baseline
```

Baseline pełnego readiness wymaga `LOAD_READINESS_TOKEN` zgodnego z
`ECRF_READINESS_TOKEN`. Token przekazuj przez sekret środowiska wykonawczego,
nie zapisuj go w repozytorium ani w artefakcie k6. Publiczny healthcheck
kontenera korzysta z taniego `GET /api/operations/live`.

Test zewnętrznego środowiska, po uzgodnieniu okna obciążenia:

```bash
LOAD_BASE_URL=https://clinic-performance.example.test \
LOAD_DURATION=5m \
LOAD_RATE=20 \
docker compose -f docker-compose.load.yml --profile load run --rm k6-baseline
```

`LOAD_RATE` oznacza intensywność każdego z trzech endpointów obciążeniowych; nie
zmienia pojedynczego smoke readiness. Progi nie powinny być podnoszone tylko po to,
aby przepuścić wydanie; zmiana wymaga uzasadnienia i zatwierdzenia w zmianie kontrolowanej.

## Podpisana integracja FHIR i współbieżne retry

`tests/load/integration.js` wykonuje pełną autentykację HMAC endpointu FHIR. W trybie domyślnym `setup` zapisuje jedną syntetyczną obserwację, a współbieżne iteracje przesyłają ten sam identyfikator wiadomości i treść z nowym nonce. Oprócz ruchu stałego uruchamiany jest burst 10 równoległych VU po 3 iteracje, który chroni ścieżkę idempotentnych retry przed regresjami współbieżności. Oczekiwane `HTTP 200` potwierdza idempotentne retry bez masowego tworzenia rekordów. Próg wynosi p95 poniżej 1500 ms, mniej niż 1% błędów i ponad 99% poprawnych kontroli. Wielkość burstu można kontrolować przez `LOAD_BURST_VUS` i `LOAD_BURST_ITERATIONS`.

Używać wyłącznie osobnego aktywnego credentialu przeznaczonego do testów wydajnościowych, przypisanego do syntetycznego badania i dopuszczającego `Observation`. Sekret należy pobrać z zarządzanego magazynu, nie zapisywać go w repozytorium ani historii powłoki.

```bash
export INTEGRATION_KEY_ID='credential-z-sekretnego-magazynu'
export INTEGRATION_SHARED_SECRET='sekret-z-sekretnego-magazynu'

docker compose -f docker-compose.yml -f docker-compose.load.yml --profile load run --rm --no-deps k6-integration
```

Tryb zapisu tworzy unikalną wiadomość na każdą iterację i oczekuje `HTTP 202`:

```bash
INTEGRATION_WRITE_MODE=true \
LOAD_DURATION=2m \
LOAD_RATE=5 \
docker compose -f docker-compose.yml -f docker-compose.load.yml --profile load run --rm --no-deps k6-integration
```

Tryb zapisu wolno uruchamiać tylko na izolowanej bazie performance z planem retencji syntetycznych rekordów. Testu integracji nie należy kierować do badania zawierającego rzeczywiste dane ani do współdzielonego credentialu szpitala.

## Procedura bramki wydania

1. Uruchomić testy funkcjonalne, dostępności i build frontendu.
2. Potwierdzić zdrowie wszystkich replik oraz brak aktywnego incydentu.
3. Zapisać wersję obrazu, commit, topologię, parametry k6 i okno pomiaru.
4. Uruchomić co najmniej 5 minut rozgrzewki, następnie uzgodniony test stały i test szczytowy.
5. Skorelować p95, błędy i porzucone iteracje z bazą danych, kolejką, Redisem, PHP-FPM, WAF i SIEM.
6. Zachować podsumowanie k6 oraz metryki infrastruktury jako artefakt wydania.
7. Przy przekroczeniu progu zablokować wydanie albo zarejestrować formalne odstępstwo z właścicielem i terminem usunięcia.

Workflow Forgejo automatycznie uruchamia renderowane testy dostępności, kompilację CSS oraz `k6 inspect`. `k6 inspect` sprawdza kontrakt i składnię bez generowania ruchu. Pełny test obciążeniowy pozostaje kontrolowaną operacją na dedykowanym środowisku i wymaga udokumentowanego okna.
