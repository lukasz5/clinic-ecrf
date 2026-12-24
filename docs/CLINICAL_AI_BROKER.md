# Clinic AI Broker — kontrakt techniczny

Warstwa AI w Clinic korzysta z zatwierdzonego brokera, a nie z bezpośredniego
wywołania dostawcy modelu. Pozwala to współdzielić politykę i koszty ze
StrefaAnkiet bez współdzielenia tabel, sesji ani surowych danych uczestników.

## Niezmienne zasady

- `CLINICAL_AI_ENABLED=false` jest globalnym kill switchem.
- Do brokera nie wolno wysyłać bezpośrednich identyfikatorów ani surowego rekordu
  uczestnika.
- Każde wywołanie wymaga zatwierdzonego `AiUseCaseRelease`, zawierającego wersję
  modelu, hash szablonu promptu, hash zbioru walidacyjnego i dozwolone klasy wejścia.
- Wynik jest wyłącznie draftem. Nie modyfikuje CRF, query, kodowania, safety,
  randomizacji, zgody ani pakietu regulacyjnego.
- Decyzję `approved` albo `rejected` podejmuje inna osoba niż wnioskująca.
- Wejście, wynik i decyzja mają SHA-256, a lifecycle jest zapisany w osobnym
  append-only hash-chain.
- Referencja źródła jest przechowywana jako SHA-256; broker nie otrzymuje
  lokalnego identyfikatora rekordu.

## Wywołanie

Endpoint brokera:

```text
POST {CLINICAL_AI_BROKER_URL}/v1/clinical-ai/drafts
```

Nagłówki:

```text
X-Clinic-AI-Timestamp: unix timestamp
X-Clinic-AI-Nonce: losowy nonce
X-Clinic-AI-Signature: base64(HMAC-SHA256(secret, timestamp + "\n" + nonce + "\n" + canonical_body))
```

Treść jest kanonicznym JSON `clinic-ai-broker.v1`. Zawiera identyfikator sprawy,
zatwierdzony release, klasyfikację wejścia, zaszyfrowany w Clinic manifest po DLP,
hashe i jawne guardraile `human_review_required=true` oraz
`autonomous_mutations=false`.

Broker odpowiada JSON:

```json
{
  "contract": "clinic-ai-broker.v1",
  "case_uuid": "00000000-0000-0000-0000-000000000000",
  "findings": [],
  "confidence": 0.8,
  "abstained": false,
  "provider_request_id": "opaque-id",
  "usage": {"input_tokens": 0, "output_tokens": 0}
}
```

Nagłówek odpowiedzi `X-Clinic-AI-Signature` musi zawierać
`base64(HMAC-SHA256(secret, raw_response_body))`. Brak podpisu, inny kontrakt,
niezgodny `case_uuid`, nieprawidłowy zakres confidence lub zbyt duży wynik kończy
sprawę statusem `failed`; treść nie trafia do workflow klinicznego.

## Dozwolone klasy wejścia

| Use case | Klasa | Źródło |
|---|---|---|
| `protocol_to_crf_draft` | `protocol_metadata` | `protocol_release` |
| `form_lint` | `crf_metadata` | `crf_form` |
| `edit_check_draft` | `crf_metadata` | `crf_form`, `study_build` |
| `query_draft` | `deidentified_issue_context` | `validation_finding`, `rule_finding` |
| `coding_suggestion` | `terminology_candidate` | `coding_assignment` |
| `anomaly_triage` | `aggregate_metrics` | `site_metrics`, `study_metrics` |

Macierz jest egzekwowana po stronie serwera. Autor release nie może jej rozszerzyć
przez payload API.

## Operacje i monitoring

Produkcyjny preflight przy włączonym AI wymaga HTTPS, jawnej allowlisty hosta,
sekretu HMAC, regionu danych oraz trybu `zero_retention` albo `no_store`.
Kolejka `ai` powinna mieć osobny worker, limity współbieżności, alert dla spraw
`failed` i SLA dla `pending_review`. Zawieszenie aktywnego release natychmiast
blokuje nowe wywołania, a rozpoczęte zadanie kończy się fail-closed.
