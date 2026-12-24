# Integrator Gate: HL7/FHIR i kontrolowane uzgadnianie danych

## Stan wdrożenia

System przyjmuje obecnie dwa uwierzytelnione kanały HTTP:

- FHIR R4 JSON: lokalna walidacja struktury, allowlisty zasobów, deklarowanego
  profilu i podstawowych reguł `Observation`/`Bundle`;
- HL7 v2 ER7: parser ograniczony rozmiarem, obsługa `ORU^R01`, ACK/NACK,
  idempotencja i kwarantanna bezpośrednich identyfikatorów.

Oba kanały kończą się w szyfrowanym stagingu. Nigdy nie zapisują automatycznie
danych do CRF. Zapis wymaga zatwierdzonej, niezmiennej wersji mapowania oraz jawnej
decyzji człowieka w workbenchu reconciliation. MLLP pozostaje zadaniem izolowanego
adaptera Integrator Gate przed endpointem HTTP.

Lokalny walidator FHIR nie zastępuje pełnej walidacji profilu przez paczki
`StructureDefinition`, terminology server i operację `$validate`. Przed produkcją
każdy interfejs musi przejść kwalifikację względem konkretnej wersji profilu zgodnie
z [mechanizmem walidacji FHIR R4](https://hl7.org/fhir/R4/validation.html) i
[profilowaniem FHIR R4](https://hl7.org/fhir/R4/profiling.html).

## Tworzenie poświadczeń

```bash
php artisan clinic:integration-create STUDY_UUID "FHIR szpitala" --site=PL01 --type=fhir_r4
php artisan clinic:integration-create STUDY_UUID "LIS HL7 v2" --site=PL01 --type=hl7_v2
```

Sekret jest wyświetlany jeden raz. Canonical signed string:

```text
{unix_timestamp}\n{nonce}\n{exact_raw_http_body}
```

Wymagane nagłówki:

- `X-Clinic-Key`: publiczny key ID poświadczenia per study/site;
- `X-Clinic-Timestamp`: Unix seconds, domyślnie ±300 s;
- `X-Clinic-Nonce`: losowe 16–100 znaków `[A-Za-z0-9_-]`;
- `X-Clinic-Signature`: Base64 HMAC-SHA256;
- opcjonalnie `X-External-Message-Id` dla idempotencji treści.

HMAC nie zastępuje TLS. Połączenie produkcyjne wymaga mTLS lub prywatnej sieci,
rotacji sekretów, osobnego credential per źródło/study/site i możliwości revoke.

## FHIR R4 staging

Endpoint: `POST /api/integrations/fhir`, `Content-Type: application/fhir+json`.

Serwer sprawdza credential/status, zegar, podpis, nonce, rozmiar, JSON,
`resourceType`, allowlistę, deklarowane profile i lokalne reguły strukturalne.
`Patient` i `RelatedPerson` — także zagnieżdżone w `Bundle` — zawsze trafiają do
kwarantanny. Nieznany typ, brak profilu wymaganego przez ICD lub błąd lokalnej
walidacji również oznacza kwarantannę.

Odpowiedź `202` potwierdza przyjęcie do stagingu:

```json
{
  "message_id": "uuid",
  "status": "received",
  "validation_status": "locally_validated",
  "payload_sha256": "...",
  "auto_written_to_crf": false
}
```

`locally_validated` nie jest deklaracją zgodności FHIR R4 ani profilem krajowym.

## HL7 v2 ER7 staging

Endpoint: `POST /api/integrations/hl7-v2`, `Content-Type: application/hl7-v2`.

Obsługiwany pion referencyjny to `ORU^R01`. Parser sprawdza `MSH`, separator,
limity segmentów/pól, `MSH-9`, `MSH-10`, wersję oraz normalizuje `OBX`. Zwraca
`ACK` z `MSA|AA`, błąd aplikacyjny `AE` lub odrzucenie `AR`. `PID` zawierający
imię, nazwisko, datę urodzenia, adres lub obcy identyfikator powoduje kwarantannę.
Token ośrodkowy w namespace `CLINIC_SUBJECT` wymaga jawnej zgody w konfiguracji
interfejsu.

Endpoint HTTP jest kontrolowanym punktem wejścia dla Integrator Gate. Nie nasłuchuje
MLLP bezpośrednio i nie powinien być wystawiany do sieci szpitalnej bez adaptera,
TLS, store-and-forward, monitoringu ACK oraz DLQ.

## Mapowanie i reconciliation

1. Data Manager tworzy mapowanie źródło → pole konkretnej wersji CRF.
2. System sprawdza, czy ścieżka docelowa istnieje w opublikowanej definicji.
3. Inna osoba zatwierdza wersję po ponownym uwierzytelnieniu.
4. Wiadomość jest przypisywana do właściwego uczestnika i instancji CRF przez
   uprawnionego użytkownika; źródło nigdy nie wybiera rekordu docelowego samo.
5. Workbench pokazuje wartość źródłową, transformację, bieżącą rewizję i różnicę.
6. Człowiek odrzuca albo stosuje wartość z uzasadnieniem. Zapis przechodzi przez
   istniejące edit checks, optimistic locking, re-consent i soft freeze.
7. Audyt wiąże message hash, mapping hash, pole docelowe, aktora i reason.

Po zmianie ICD lub mapowania powstaje nowa wersja. Zatwierdzone mapowania są
niemodyfikowalne aplikacyjnie i dodatkowo chronione triggerem PostgreSQL.

## Retencja stagingu i legal hold

Raw payload jest szyfrowany i ma ograniczony TTL. Scheduler usuwa payload po TTL,
zachowując hash, wynik walidacji, status, provenance i audyt. `legal_hold` blokuje
purge. Mapowanie lub reconciliation nie może użyć payloadu już usuniętego.

```bash
php artisan clinic:purge-inbound-payloads --dry-run
php artisan clinic:purge-inbound-payloads
php artisan clinic:retention-review --json
```

## ODM i eksport

Kontrolowany eksport zawiera obok JSON/CSV manifestu także self-contained viewer
offline oraz CDISC ODM-XML 1.3.2. Celem jest interoperacyjny snapshot danych i
metadanych, a nie deklaracja walidacji ODM 2.0. Specyfikacje referencyjne:

- [CDISC ODM-XML 1.3.2](https://www.cdisc.org/standards/data-exchange/odm-xml/odm-xml-v1-3-2),
- [CDISC ODM v2.0](https://www.cdisc.org/standards/data-exchange/odm-xml/odm-v2-0).

Przed wymianą produkcyjną potrzebne są XSD validation, round-trip, controlled
terminology i uzgodniony profil odbiorcy.

## Bramy przed produkcją konkretnego interfejsu

- podpisany Interface Control Document i Source Data Agreement;
- mTLS/private network, rotacja/revoke i test odtworzenia po awarii;
- pełny walidator profilu FHIR albo walidacja partnera;
- MLLP store-and-forward, retry/DLQ i alarm brakującego ACK dla HL7 v2;
- golden dataset: normal, boundary, wrong unit, duplicate, correction,
  out-of-order, missing subject mapping i timezone edge;
- LOINC/UCUM oraz wersje terminology;
- reconciliation count/hash, load/soak/failure test i podpisane UAT;
- brak autonomicznego zapisu do signed/locked CRF.
