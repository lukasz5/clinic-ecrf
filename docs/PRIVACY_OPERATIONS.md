# Operacje prywatności i praw osób

Ten runbook opisuje techniczny kontrakt `clinic-privacy-ops.v1`. Nie zastępuje
DPIA, ROPA, DPA/SCC/TIA, decyzji DPO, identity proofing ani procedury zgłoszenia
naruszenia do organu i osób, których dane dotyczą.

## 1. Zasada fail-closed

W produkcji `ECRF_PRIVACY_ENFORCE_POLICY=true`. Przed capture, eksportem,
integracją i kontrolowanym użyciem AI musi istnieć zatwierdzony, efektywny release
polityki badania. Polityka zawiera niezmienne reguły per purpose; każda wiąże:

- podstawy art. 6 i 9, cel przetwarzania i klasy rekordów;
- dozwolonych odbiorców i transfery;
- harmonogram retencji i wersję konfiguracji badania;
- maker-a i niezależnego checker-a z bieżącą delegacją, szkoleniem i access review.

Brak polityki lub niezgodny cel/odbiorca/transfer blokuje operację. Wycofanie zgody
na udział nie usuwa automatycznie danych, które muszą pozostać z uwagi na safety,
integralność badania, retencję albo aktywny legal hold.

## 2. Adapter privacy host

Endpointy `/api/privacy/*` przyjmują wyłącznie zamknięty JSON bez bezpośrednich
identyfikatorów. Każde żądanie wymaga identyfikatora adaptera, UTC timestamp,
jednorazowego nonce, SHA-256 body i HMAC. Nonce jest konsumowany dopiero po
walidacji kontraktu, a replay jest odrzucany.

Produkcyjnie ustaw:

```text
ECRF_PRIVACY_ADAPTER_ID
ECRF_PRIVACY_ADAPTER_SHARED_SECRET
ECRF_PRIVACY_HOST_ENDPOINT
ECRF_PRIVACY_HOST_APPROVED_HOST
ECRF_PRIVACY_ARTIFACT_DISK
```

Secret musi pochodzić z secret managera. Host outbox wysyła wyłącznie przez HTTPS
do dokładnie dozwolonego hosta/portu/ścieżki, bez userinfo/query/fragment i bez
automatycznych redirectów. Reguła jest sprawdzana przy każdej dostawie, a nie tylko
w preflight. Outbox stosuje lease, bounded retry i DLQ oraz weryfikuje podpisane
ACK związane z event hash i idempotency key.

## 3. Prawa osób

Request jest identyfikowany pseudonimowym `subject_uuid` albo `user_uuid` oraz
hashem zewnętrznego potwierdzenia tożsamości. Obsługiwane są access, portability,
restriction, rectification, disposition i objection. Discovery tworzy kanoniczny
manifest danych i ich lineage. Dla osoby, której dane dotyczą, zawiera jawnie
typowane wartości medyczne należące do jej grafu (w tym B/C/D), ale redaguje dane
osób trzecich, tajemnice, credentials i odślepione treatment mappings. Staff DSAR
jest ograniczony do wskazanego badania i obejmuje własne name/email, lecz nie dane
innych użytkowników.

Każda akcja adaptera ma `external_action_id` związany z kanonicznym SHA-256.
Powtórzenie identycznej akcji zwraca ten sam receipt; ponowne użycie identyfikatora
z innym payloadem jest odrzucane. Eksport access/portability ma dwa osobne stany:
`artifact_ready` i `delivery_acknowledged`. Samo utworzenie pliku nie zamyka DSAR,
a zwykłe uprawnienie `data.read` nie pozwala pobrać privacy-rights artifactu.

Termin podstawowy wynosi jeden miesiąc kalendarzowy od receipt. Przedłużenie:

- wymaga reason code i SHA-256 dowodu;
- musi być zakomunikowane przed pierwotnym terminem jednego miesiąca;
- może dodać najwyżej dalsze dwa miesiące do bazowego miesiąca, czyli nie może
  przesunąć terminu dalej niż trzy miesiące od receipt.

Disposition tworzy niezmienny plan per record class z dokładną obowiązującą
polityką retencji, zakresem legal hold, decyzją, podstawą, terminem i hashami
weryfikacji. Plan nie wykonuje automatycznego fizycznego kasowania.

Processing restriction działa default-deny dla capture, review/query, coding,
AI, RBM, IVDR, zwykłych odczytów i eksportów. Jawne wyjątki obejmują wyłącznie
storage, realizację praw osoby, consent management i obowiązkowy safety/legal
obligation. `legal_claims` i `substantial_public_interest` pozostają zablokowane
do czasu osobnego, zatwierdzonego workflow derogacji z dowodem i audytem.

## 4. Incydenty danych osobowych

Incydent zapisuje detected/aware time, zakres, klasy rekordów, liczbę osób, legal
hold i niezmienny evidence manifest. Triage klasyfikuje ryzyko dla praw i wolności
oraz jawnie ustala, czy wymagane jest zawiadomienie organu i osób. Zamknięcie jest
niemożliwe bez containment, processor notice i wszystkich wymaganych notifications.
Zawiadomienie organu po 72 godzinach wymaga reason code i immutable evidence hash
opóźnienia. Dla wysokiego ryzyka domyślną ścieżką jest zawiadomienie bezpośrednie.
Wyjątki art. 34 ust. 3 lit. a/b/c wymagają dokładnego kodu, hash dowodu, maker/checker
z ponownym uwierzytelnieniem; lit. c dodatkowo dowodu komunikatu publicznego.
System dostarcza kontrolę techniczną; kwalifikację prawną nadal zatwierdza DPO lub
inna uprawniona osoba zgodnie z procedurą.

## 5. Dyżur operacyjny

Scheduler uruchamia co minutę:

```bash
php artisan clinic:privacy-operations-sweep --limit=50
```

Alarmuj co najmniej na `overdue_privacy_requests`, `processor_notices_overdue`,
`controller_72h_clocks_overdue`, `dead_letters`, brak scheduler heartbeat i błędne
podpisy ACK. Logi i alerty nie mogą zawierać bezpośrednich identyfikatorów ani
payloadów CRF.

Przed go-live wykonaj test replay/tamper, deadline/extension, restriction bypass,
DSAR reconstruction, legal-hold disposition, incident 72 h, retry/DLQ/ACK, restore
oraz zatwierdzony breach tabletop. Dowody z testów przypisz do VMP/RTM.
