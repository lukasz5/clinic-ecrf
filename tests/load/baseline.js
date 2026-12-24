import http from 'k6/http';
import { check } from 'k6';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8088').replace(/\/$/, '');
const DURATION = __ENV.LOAD_DURATION || '30s';
const RATE = positiveInteger(__ENV.LOAD_RATE, 5);
const PRE_ALLOCATED_VUS = positiveInteger(__ENV.LOAD_PRE_ALLOCATED_VUS, Math.max(8, RATE * 2));
const MAX_VUS = positiveInteger(__ENV.LOAD_MAX_VUS, Math.max(24, RATE * 6));
const READINESS_TOKEN = __ENV.LOAD_READINESS_TOKEN || '';

export const options = {
    discardResponseBodies: true,
    insecureSkipTLSVerify: __ENV.LOAD_INSECURE_TLS === 'true',
    userAgent: 'Clinic-eCRF-k6-quality-gate/1.0',
    scenarios: {
        health: scenario('healthCheck', RATE),
        readiness: {
            executor: 'shared-iterations',
            exec: 'readinessCheck',
            vus: 1,
            iterations: 1,
            maxDuration: '30s',
        },
        login: scenario('loginPage', RATE),
        capability_api: scenario('capabilityApi', RATE),
    },
    thresholds: {
        'checks{endpoint:up}': ['rate>0.99'],
        'http_req_failed{endpoint:up}': ['rate<0.01'],
        'http_req_duration{endpoint:up}': ['p(95)<250'],

        'checks{endpoint:readiness}': ['rate>0.99'],
        'http_req_failed{endpoint:readiness}': ['rate<0.01'],
        'http_req_duration{endpoint:readiness}': ['p(95)<750'],

        'checks{endpoint:login}': ['rate>0.99'],
        'http_req_failed{endpoint:login}': ['rate<0.01'],
        'http_req_duration{endpoint:login}': ['p(95)<700'],

        'checks{endpoint:capabilities}': ['rate>0.99'],
        'http_req_failed{endpoint:capabilities}': ['rate<0.01'],
        'http_req_duration{endpoint:capabilities}': ['p(95)<500'],
    },
};

export function healthCheck() {
    getAndCheck('/up', 'up');
}

export function readinessCheck() {
    const response = http.get(`${BASE_URL}/api/operations/readiness`, {
        redirects: 0,
        tags: { endpoint: 'readiness' },
        timeout: __ENV.LOAD_HTTP_TIMEOUT || '10s',
        headers: { Authorization: `Bearer ${READINESS_TOKEN}` },
    });
    check(response, {
        'readiness responds with HTTP 200': (result) => READINESS_TOKEN !== '' && result.status === 200,
    }, { endpoint: 'readiness' });
}

export function loginPage() {
    getAndCheck('/login', 'login');
}

export function capabilityApi() {
    getAndCheck('/api/capabilities', 'capabilities');
}

function getAndCheck(path, endpoint) {
    const response = http.get(`${BASE_URL}${path}`, {
        redirects: 0,
        tags: { endpoint },
        timeout: __ENV.LOAD_HTTP_TIMEOUT || '10s',
    });

    check(response, {
        [`${endpoint} responds with HTTP 200`]: (result) => result.status === 200,
    }, { endpoint });
}

function scenario(exec, rate) {
    return {
        executor: 'constant-arrival-rate',
        exec,
        rate,
        timeUnit: '1s',
        duration: DURATION,
        preAllocatedVUs: PRE_ALLOCATED_VUS,
        maxVUs: MAX_VUS,
        gracefulStop: '10s',
    };
}

function positiveInteger(value, fallback) {
    const parsed = Number.parseInt(value || '', 10);

    return Number.isInteger(parsed) && parsed > 0 ? parsed : fallback;
}
