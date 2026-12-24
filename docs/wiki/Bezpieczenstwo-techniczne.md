# Bezpieczeństwo techniczne

Bezpieczeństwo systemu opiera się na wielu niezależnych warstwach. Kod zapewnia mechanizmy aplikacyjne, natomiast operator odpowiada za bezpieczną sieć, hosty, kontenery, bazę, KMS, WAF, SIEM, zarządzanie sekretami i reakcję na incydenty.

## Tożsamość i dostęp

- osobne konto dla każdej osoby; brak kont współdzielonych;
- wymagane MFA w konfiguracji produkcyjnej;
- zakres tenant → study → site oraz role funkcjonalne;
- członkostwo, delegacja, szkolenie i data ważności dostępu;
- osobne granty do procesów regulowanych i odślepionych;
- ponowne uwierzytelnienie dla podpisów i krytycznych zatwierdzeń;
- maker-checker oraz blokada self-approval;
- okresowe access review i append-only lifecycle grantów.

Nieaktywne konto lub tenant powoduje wylogowanie, unieważnienie sesji i HTTP 401 dla API.

## Sesja i aplikacja web

Preflight wymaga szyfrowanej sesji, Secure cookie i SameSite `lax` lub `strict`. W produkcji middleware dodaje między innymi:

- HSTS na rok z `includeSubDomains`;
- CSP ograniczający źródła do własnej domeny;
- `X-Frame-Options: DENY` i `frame-ancestors 'none'`;
- `X-Content-Type-Options: nosniff`;
- `Referrer-Policy: no-referrer`;
- restrykcyjne Permissions Policy;
- COOP/CORP `same-origin`;
- `no-store` dla zalogowanych odpowiedzi i endpointów integracyjnych.

Produkcja ufa wyłącznie hostowi `CLINIC_DOMAIN`. Zaufane proxy muszą być jawnie wskazane, aby adres klienta i schemat HTTPS nie mogły być podszyte.

## Rate limiting

| Ścieżka | Limit |
| --- | --- |
| logowanie | 5/min na email + IP |
| HL7/FHIR | 60/min na IP i 120/min na hash key ID |
| privacy operations | 60/min na adapter i 120/min na IP |
| podpis kliniczny | 5/min na użytkownika + IP |
| AI | 10/min na użytkownika + IP oraz 100/h na tenant |
| readiness | 10/min |

Rate limiting ogranicza nadużycia, ale nie zastępuje WAF, ochrony DDoS i segmentacji sieci.

## Szyfrowanie i klucze

Wrażliwe atrybuty bazodanowe są szyfrowane aplikacyjnie. Połączenia PostgreSQL i Redis muszą używać TLS. Kopie są envelope-encrypted przez kwalifikowany KMS, a chwilowy plaintext może znajdować się wyłącznie na chronionym tmpfs scratch.

Minimalne zasady kluczy:

- generowanie i przechowywanie w secret managerze/KMS;
- brak sekretów w repozytorium, obrazie, logu i historii shell;
- niezależny escrow `APP_KEY` i kontrola dostępu;
- rotacja udokumentowana identyfikatorem wersji klucza;
- publiczne klucze receipt oddzielone od sekretów HMAC;
- procedura unieważnienia credentialu integracji i analiza replay ledger.

## Integralność

- opublikowane definicje i zatwierdzone dowody są immutable;
- audit event oraz domenowe ledgers są append-only;
- SHA-256 wiąże schematy, dane, payloady, eksporty i manifesty;
- łańcuch audytu wiąże ciphertext i metadata;
- PostgreSQL triggery blokują niedozwolone UPDATE/DELETE i niespójne inserty;
- optimistic locking chroni przed utratą równoległej zmiany;
- podpisy HMAC zawierają timestamp i nonce;
- receipts dostawcy są wiązane z checksumą i weryfikowane podpisem.

## Izolacja integracji

HL7/FHIR i participant gateway nigdy nie piszą automatycznie do CRF. Payload jest szyfrowany, walidowany i może zostać poddany kwarantannie. Mapowanie oraz reconciliation wymagają decyzji człowieka.

E2B, privacy host i AI broker używają jawnej tożsamości adaptera, dokładnego endpointu/allowlisty, HMAC, limitów czasu oraz idempotencji. Dozwolone hosty nie mogą być zastępowane przez URL z userinfo, query, fragmentem lub traversal.

## Logi i SIEM

Produkcja używa strukturalnego kanału, domyślnie JSON na stderr. Każde żądanie otrzymuje UUID `X-Request-Id`, który trafia do kontekstu logowania i odpowiedzi.

Do logów nie mogą trafiać:

- raw FHIR/HL7/E2B/privacy payload;
- CRF data, query narrative lub safety narrative;
- hasła, OTP, session cookies, bearer tokens, HMAC secrets i signatures;
- klucze prywatne, `APP_KEY` i plaintext backupu;
- bezpośrednie identyfikatory uczestnika.

SIEM powinien alarmować co najmniej na błędy preflight/readiness, naruszenie audit chain, wzrost 401/409/429/5xx, stale heartbeat, kolejkę/DLQ, nieudane podpisy, emergency unblind, WORM/backup/DR oraz krytyczne privacy/regulatory clocks.

## Kontenery i platforma

Runtime Compose usuwa capabilities, ustawia `no-new-privileges`, używa `init` i ogranicza log rotation. Web nie publikuje bazy ani Redis. Reverse proxy kończy TLS na zewnętrznej sieci edge.

Operator powinien dodatkowo zapewnić:

- obrazy uruchamiane jako nieuprzywilejowany użytkownik i read-only tam, gdzie możliwe;
- podpis obrazów, SBOM, skan CVE i politykę dopuszczenia;
- aktualizacje hosta i runtime kontenerowego;
- NetworkPolicy/firewall między edge, app, data i adapterami;
- blokadę egressu do jawnie zatwierdzonych hostów;
- zasady podziału obowiązków dla administratorów platformy i bazy.

## Testy bezpieczeństwa

Przed go-live wykonaj niezależnie:

- threat model i przegląd konfiguracji;
- SAST/SCA, scan kontenerów i sekretów;
- DAST oraz penetration test obejmujący tenancy, IDOR, auth/MFA i podpisy;
- test rotacji/odwołania sekretów i awarii KMS;
- test restore, failover, WAF i reguł SIEM;
- próbę naruszenia audit trail na kontrolowanej kopii;
- review retencji logów i braku danych klinicznych w telemetryce.

Wynik testu, zakres, wersja i zamknięcie findings są evidence, którego nie generuje sam runtime.

## Reakcja na naruszenie

1. Nie usuwaj logów ani rekordów evidence.
2. Ogranicz ruch lub zakres badania zgodnie z SOP.
3. Zabezpiecz `X-Request-Id`, czasy UTC, releasy i identyfikatory adapterów.
4. Unieważnij zagrożone credentiale i oceń replay/outbox.
5. Uruchom proces incydentu danych osobowych, jeżeli ma zastosowanie.
6. Zweryfikuj audit chain i backup przed przywróceniem.
7. Udokumentuj decyzję, naprawę, test i niezależne zatwierdzenie powrotu.

Powiązane strony: [Monitoring, readiness i obserwowalność](Monitoring-readiness-i-obserwowalnosc), [Kopie zapasowe, DR i WORM](Kopie-zapasowe-DR-i-WORM), [API i integracje](API-i-integracje).
