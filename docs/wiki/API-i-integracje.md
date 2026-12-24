# API i integracje

Clinic eCRF udostępnia ograniczone endpointy operacyjne i adapterowe. Większość operacji użytkownika działa przez sesję web i nie stanowi publicznego API partnerskiego. Każdy zewnętrzny kontrakt należy wersjonować, przetestować i ograniczyć sieciowo.

## Endpointy operacyjne

| Metoda i ścieżka | Uwierzytelnienie | Przeznaczenie |
| --- | --- | --- |
| `GET /up` | publiczne | prosty status aplikacji i deklarowany etap wydania |
| `GET /api/operations/live` | publiczne | tani liveness dla load balancera |
| `GET /api/operations/readiness` | Bearer token | pełny readiness; HTTP 200 albo 503 |
| `GET /api/capabilities` | publiczne | manifest zaimplementowanych i zewnętrznie kwalifikowanych możliwości |

Readiness ma limit 10 żądań/minutę, odpowiedź `private, no-store` i cache operacyjny domyślnie 15 sekund. W produkcji zwraca status każdej kontroli, ale ukrywa szczegółowe komunikaty i metadata.

```bash
curl --fail --silent \
  -H "Authorization: Bearer $READINESS_TOKEN" \
  https://clinic.example.org/api/operations/readiness
```

## Utworzenie credentialu klinicznego

```bash
php artisan clinic:integration-create STUDY-UUID "LIS PL01" \
  --site=PL01 --type=hl7_v2

php artisan clinic:integration-create STUDY-UUID "FHIR EHR" \
  --site=PL01 --type=fhir_r4

php artisan clinic:integration-create STUDY-UUID "eConsent gateway" \
  --site=PL01 --type=participant_gateway
```

Credential jest przypisany do badania i opcjonalnie ośrodka. Sekret jest szyfrowany w bazie i wyświetlany tylko raz. Oddziel credentiale produkcyjne, UAT i performance; nie współdziel ich między szpitalami.

## Podpis HL7/FHIR/participant gateway

Nagłówki:

```text
X-Clinic-Key: identyfikator klucza
X-Clinic-Timestamp: Unix timestamp
X-Clinic-Nonce: unikalny ciąg 16-100 znaków [A-Za-z0-9_-]
X-Clinic-Signature: base64 HMAC-SHA256
```

Podpis obejmuje dokładne bajty body:

```text
base64(HMAC-SHA256(secret, timestamp + "\n" + nonce + "\n" + raw_body))
```

Domyślne okno czasu wynosi 300 sekund. Użyty nonce jest odrzucany jako replay. Dla FHIR opcjonalny `X-External-Message-Id` daje idempotencję: ponowienie z identycznym body zwraca istniejący rekord, a ten sam ID z innym body kończy się HTTP 409.

## FHIR R4 staging

```http
POST /api/integrations/fhir
Content-Type: application/fhir+json
```

Lokalny validator obsługuje kontrolowany podzbiór JSON dla `Bundle` i `Observation`. `Patient` i `RelatedPerson` są kwarantannowane. Nie jest to pełna walidacja dowolnego profilu FHIR ani połączenie z EHR bez kwalifikacji interfejsu.

Pomyślna odpowiedź HTTP 202 zawiera `message_id`, `status`, `validation_status`, `payload_sha256` i zawsze `auto_written_to_crf: false`.

## HL7 v2 ER7 staging

```http
POST /api/integrations/hl7-v2
Content-Type: application/hl7-v2
```

Obsługiwany jest kontrolowany `ORU^R01` z segmentami `MSH`, `PID`, `OBR`, `OBX` i zatwierdzonymi typami wartości. Endpoint HTTP przyjmuje ER7 i zwraca ACK/NACK. Transport MLLP musi zapewnić zewnętrzny Integrator Gate; aplikacja web nie nasłuchuje na porcie MLLP.

## Participant evidence

```http
POST /api/integrations/participant-evidence
Content-Type: application/json
```

Gateway przyjmuje podpisany envelope eConsent/ePRO do przeglądu. `external_message_id` zapewnia kontrolowaną idempotencję. Odpowiedź jawnie zwraca:

```json
{
  "auto_written_to_crf": false,
  "auto_recorded_as_consent": false
}
```

Dowód nie aktywuje zgody ani nie modyfikuje CRF bez decyzji człowieka.

## Mapowanie i reconciliation

1. Stwórz wersję mapowania dla konektora i study build.
2. Niezależny użytkownik zatwierdza mapowanie po ponownym uwierzytelnieniu.
3. Wiadomość przechodzi walidację i staging/kwarantannę.
4. Reviewer porównuje źródło, jednostki, terminologię i docelowe pole.
5. Zastosowanie albo odrzucenie wymaga udokumentowanej decyzji.
6. Zapis do CRF nadal podlega consent, freeze, revision, signature i lock gates.

## E2B adapter

Endpointy pod `/api/regulated-adapter/e2b` obsługują claim outboxu, wynik transportu i acknowledgement. Adapter używa nagłówków `X-E2B-Adapter-Id`, `X-E2B-Timestamp`, `X-E2B-Nonce`, `X-E2B-Signature`.

Podpis E2B obejmuje:

```text
timestamp + "\n" + nonce + "\n" + METHOD + "\n" + PATH + "\n" + sha256(raw_body)
```

Nonce jest zapisywany atomowo. Outbox ma claim lease, retry, limit prób i DLQ. Lokalny builder/ledger E2B R3 oraz receipt nie oznaczają automatycznie kwalifikowanego połączenia z EudraVigilance; adapter transportowy, XSD/business rules, QAT i gateway ACK wymagają osobnej kwalifikacji.

## Privacy operations API

Endpointy intake i action znajdują się pod:

- `POST /api/privacy/requests`;
- `POST /api/privacy/requests/{uuid}/actions`;
- `POST /api/privacy/incidents`;
- `POST /api/privacy/incidents/{uuid}/actions`.

Adapter używa `X-Privacy-Adapter-Id`, timestampu, nonce i podpisu HMAC z tym samym schematem `METHOD/PATH/body_sha256` co E2B. Kontrakt ma wersję `clinic-privacy-ops.v1`, zamknięte envelope i `external_action_id`. Idempotentne ponowienie jest sygnalizowane nagłówkiem `Idempotent-Replayed`.

## Kody błędów i retry

- `401`: brak lub błędny podpis/credential albo timestamp poza oknem;
- `409`: zużyty nonce, replay lub konflikt idempotency key;
- `413`: pusty albo zbyt duży payload;
- `415`: niedozwolony Content-Type;
- `422`: poprawny transport, ale nieprawidłowy kontrakt lub payload;
- `429`: rate limit;
- `503`: adapter lub readiness nie jest gotowy.

Ponawiaj tylko operacje zaprojektowane jako idempotentne. Używaj nowego nonce i timestampu, ale zachowuj ten sam zewnętrzny identyfikator oraz identyczne body. Backoff, limit prób i przejście do worklisty/DLQ muszą być monitorowane.

## Zasady logowania integracji

Loguj `X-Request-Id`, identyfikator konektora, message UUID, status, hash i czas. Nie loguj raw body, sekretu, podpisu, tokenu, danych CRF ani bezpośrednich identyfikatorów uczestnika.
