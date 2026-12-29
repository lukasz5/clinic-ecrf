# Model danych i audit trail

Model danych jest podporządkowany zakresowi tenant → study → site, niezmienności opublikowanych metadanych i możliwości rekonstrukcji decyzji. Bieżący rekord jest projekcją operacyjną; dowód zmiany znajduje się także w zdarzeniach, wersjach, hashach i receipts.

## Główne agregaty

| Obszar | Przykładowe encje | Właściwości |
| --- | --- | --- |
| Organizacja i dostęp | `tenants`, `users`, `study_memberships`, `regulated_access_grants` | izolacja tenant/study/site, role, okres dostępu, delegacje |
| Projekt badania | `studies`, `study_sites`, `study_build_releases`, `crf_forms`, `visit_templates` | wersje, maker-checker, manifest i SHA-256 |
| Uczestnik | `subjects`, `subject_consents`, `eligibility_assessments`, `subject_visits` | pseudonim, zgody append-only, build binding |
| Dane CRF | `crf_form_instances`, `crf_repeating_group_rows`, `crf_rule_executions` | szyfrowane dane, rewizje, tombstone zamiast utraty historii |
| Data Management | `data_queries`, `query_events`, `data_review_marks`, `crf_signatures` | lifecycle query, SDV/SDR, podpis i invalidacja |
| Integracje | `clinical_integrations`, `inbound_clinical_messages`, `clinical_mapping_versions`, `clinical_reconciliation_items` | per-connector secret, replay ledger, staging i decyzja człowieka |
| Profile A/B/C/D | `protocol_amendments`, `regulated_*`, `e2b_*`, `rtms_*`, `imp_*` | odrębne workflow i dowody regulowane |
| Prywatność | `privacy_*`, `subject_processing_restrictions`, `personal_data_incidents` | purpose rules, idempotencja, zegary i delivery receipts |
| Archiwizacja | `record_retention_policies`, `legal_holds`, `archive_checkpoints`, `study_archive_requests` | retencja, legal hold, WORM, odrzucone wnioski i formalna zmiana do Archived |
| Evidence | `audit_events` i domenowe event ledgers | append-only, chain hash, podpisy i cutoff |

## Identyfikacja uczestnika

Clinic przechowuje klucz uczestnika i ograniczony zestaw danych potrzebnych protokołowi. Referencja do identity vault ośrodka jest szyfrowana. Nie należy przenosić bezpośrednich identyfikatorów osoby do `subject_key`, pól CRF, query, nazw plików ani logów.

Pola typu CRF data, narrative, integracyjny payload, sekret konektora i wybrane atrybuty uczestnika korzystają z szyfrowanych castów Laravel. Szyfrowanie aplikacyjne zależy od `APP_KEY`; dlatego rotacja i escrow klucza wymagają kontrolowanego planu.

## Study build i metadane

Opublikowana definicja CRF jest niezmienna. Study build zawiera manifest formularzy, wizyt, zgód i innych zatwierdzonych komponentów wraz z wersjami i hashami. Instancja wizyty oraz CRF jest trwale związana z konkretnym buildem.

Kod odrzuca zmianę tego powiązania i sprawdza, czy formularz z właściwą wersją i `schema_sha256` znajduje się w manifeście. Historyczne rekordy pozostają czytelne także po superseded buildzie.

## Rewizje i współbieżność

Zapis CRF używa optimistic locking. Klient przesyła oczekiwaną rewizję; równoległa zmiana powoduje konflikt zamiast cichego nadpisania. Zmiana istniejącej wartości wymaga reason for change.

Repeating group ma osobne wiersze i rewizje. Usunięcie logiczne tworzy kontrolowany tombstone, dzięki czemu poprzednia zawartość pozostaje w historii i audycie.

## Podpisy, freeze i lock

Podpis jest osobnym, niezmiennym rekordem. Wiąże osobę i znaczenie podpisu z hashem danych, hashem schematu, buildem oraz generacją podpisów. Kontrolowany unlock unieważnia wcześniejsze podpisy bez ich usuwania i zwiększa generację.

Soft freeze blokuje zmiany w określonym zakresie bez formalnego database lock. Database lock, closeout i archive mają oddzielne warunki oraz maker-checker. Rekord signed, locked, closed lub archived nie może być zmieniany zwykłą ścieżką zapisu.

## Łańcuch audit trail v2

Każdy audit event zawiera:

- UUID, tenant, opcjonalne badanie i aktora;
- typ zdarzenia, typ i identyfikator encji;
- uzasadnienie, czas UTC, IP i user agent;
- szyfrowany payload;
- `previous_hash`, `payload_cipher_sha256`, `event_hash` i wersję hasha.

Zdarzenie v2 wiąże hash SHA-256 zaszyfrowanych bajtów payloadu oraz kanoniczny dokument metadanych. Klucze JSON są sortowane deterministycznie, a łańcuch jest serializowany blokadą wiersza tenant. Dzięki temu zmiana ciphertextu, metadanych lub kolejności przerywa weryfikację.

```mermaid
flowchart LR
    E1["Event 1\nevent_hash"] -->|previous_hash| E2["Event 2\npayload cipher hash"]
    E2 -->|previous_hash| E3["Event 3\nmetadata + hash"]
    E3 --> Check["Audit verifier / checkpoint"]
```

Verifier obsługuje historyczny semantyczny v1 oraz storage-chain v2. PostgreSQL i SQLite blokują `UPDATE`/`DELETE` audit events, a produkcyjny PostgreSQL ma dodatkowe triggery sprawdzające insert chain i scope. Ochrona modelu aplikacyjnego nie jest jedynym zabezpieczeniem.

## Weryfikacja

Dla pojedynczego tenant:

```bash
php artisan clinic:audit-verify acme
php artisan clinic:audit-verify acme --json
```

Dla wszystkich tenantów i checkpointu readiness:

```bash
php artisan clinic:audit-chain-sweep --force
```

Komenda zwraca kod błędu, jeżeli dowolny łańcuch nie jest poprawny. Produkcyjny preflight wymusza świeże sprawdzenie niezależnie od istniejącego checkpointu.

## Rekonstrukcja i eksport

Kontrolowany eksport nie ogranicza się do bieżącego JSON. Pakiet może zawierać snapshot danych i metadanych, audit evidence, ODM-XML, viewer offline oraz deterministyczny dataset `clinic-reconstruction.v2`. Zakres odślepiony jest rozdzielony i fail-closed.

Cutoff identyfikuje moment, do którego audit trail i dane tworzą spójną kopię. Hash manifestu służy do wykrycia zmiany pakietu, ale nie zastępuje dowodu chain of custody ani receipt WORM.

## Retencja a usuwanie

Payload stagingu może być wyczyszczony po skonfigurowanym okresie, ale metadata evidence i audit event pozostają. Aktywny legal hold blokuje planowaną dyspozycję. Retention review tworzy worklistę, a nie wykonuje automatycznego niszczenia:

```bash
php artisan clinic:retention-review --json
php artisan clinic:retention-review --study=STUDY-UUID --json
```

Operacje usunięcia lub anonimizacji wymagają zatwierdzonego planu dyspozycji, uwzględnienia obowiązków prawnych i odrębnego dowodu wykonania.
