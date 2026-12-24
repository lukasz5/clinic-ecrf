import crypto from 'k6/crypto';
import http from 'k6/http';
import { check, fail } from 'k6';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8088').replace(/\/$/, '');
const KEY_ID = __ENV.INTEGRATION_KEY_ID || '';
const SHARED_SECRET = __ENV.INTEGRATION_SHARED_SECRET || '';
const DURATION = __ENV.LOAD_DURATION || '30s';
const RATE = positiveInteger(__ENV.LOAD_RATE, 2);
const BURST_VUS = positiveInteger(__ENV.LOAD_BURST_VUS, 10);
const BURST_ITERATIONS = positiveInteger(__ENV.LOAD_BURST_ITERATIONS, 3);
const WRITE_MODE = __ENV.INTEGRATION_WRITE_MODE === 'true';
const REPLAY_ID = __ENV.INTEGRATION_REPLAY_ID || 'k6-functional-load-replay-v1';
const BODY = JSON.stringify({
    resourceType: 'Observation',
    id: 'k6-synthetic-observation',
    status: 'final',
    code: { coding: [{ system: 'http://loinc.org', code: '718-7' }] },
    valueQuantity: { value: 13.4, unit: 'g/dL', system: 'http://unitsofmeasure.org', code: 'g/dL' },
});

export const options = {
    discardResponseBodies: true,
    insecureSkipTLSVerify: __ENV.LOAD_INSECURE_TLS === 'true',
    userAgent: 'Clinic-eCRF-k6-integration-gate/1.0',
    scenarios: {
        signed_fhir_ingestion: {
            executor: 'constant-arrival-rate',
            exec: 'signedFhirIngestion',
            rate: RATE,
            timeUnit: '1s',
            duration: DURATION,
            preAllocatedVUs: positiveInteger(__ENV.LOAD_PRE_ALLOCATED_VUS, Math.max(4, RATE * 2)),
            maxVUs: positiveInteger(__ENV.LOAD_MAX_VUS, Math.max(12, RATE * 6)),
            gracefulStop: '15s',
        },
        ...(!WRITE_MODE ? {
            idempotent_retry_burst: {
                executor: 'per-vu-iterations',
                exec: 'signedFhirIngestion',
                vus: BURST_VUS,
                iterations: BURST_ITERATIONS,
                startTime: '1s',
                maxDuration: '30s',
                gracefulStop: '10s',
            },
        } : {}),
    },
    thresholds: {
        'checks{endpoint:fhir_ingestion}': ['rate>0.99'],
        'http_req_failed{endpoint:fhir_ingestion}': ['rate<0.01'],
        'http_req_duration{endpoint:fhir_ingestion}': ['p(95)<1500'],
    },
};

export function setup() {
    requireCredentials();

    if (WRITE_MODE) {
        return;
    }

    const response = send(BODY, REPLAY_ID, `k6_setup_${Date.now()}_seed`);
    if (response.status !== 200 && response.status !== 202) {
        fail(`Nie udało się przygotować rekordu do testu idempotentnych retry (HTTP ${response.status}).`);
    }
}

export function signedFhirIngestion() {
    requireCredentials();

    const iterationToken = `${Date.now()}_${__VU}_${__ITER}`;
    const externalMessageId = WRITE_MODE ? `k6-write-${iterationToken}` : REPLAY_ID;
    const response = send(BODY, externalMessageId, `k6_nonce_${iterationToken}`);

    check(response, {
        'podpisana wiadomość FHIR jest przyjęta lub rozpoznana jako idempotentne retry': (result) => (
            WRITE_MODE ? result.status === 202 : result.status === 200
        ),
    }, { endpoint: 'fhir_ingestion' });
}

function send(body, externalMessageId, nonce) {
    const timestamp = `${Math.floor(Date.now() / 1000)}`;
    const signature = crypto.hmac('sha256', SHARED_SECRET, `${timestamp}\n${nonce}\n${body}`, 'base64');

    return http.post(`${BASE_URL}/api/integrations/fhir`, body, {
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/fhir+json',
            'X-Clinic-Key': KEY_ID,
            'X-Clinic-Timestamp': timestamp,
            'X-Clinic-Nonce': nonce,
            'X-Clinic-Signature': signature,
            'X-External-Message-Id': externalMessageId,
        },
        redirects: 0,
        tags: { endpoint: 'fhir_ingestion', mode: WRITE_MODE ? 'write' : 'idempotent-replay' },
        timeout: __ENV.LOAD_HTTP_TIMEOUT || '15s',
    });
}

function requireCredentials() {
    if (KEY_ID === '' || SHARED_SECRET === '') {
        fail('Ustaw INTEGRATION_KEY_ID i INTEGRATION_SHARED_SECRET dla dedykowanej integracji testowej.');
    }
}

function positiveInteger(value, fallback) {
    const parsed = Number.parseInt(value || '', 10);

    return Number.isInteger(parsed) && parsed > 0 ? parsed : fallback;
}
