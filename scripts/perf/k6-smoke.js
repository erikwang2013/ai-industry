// k6 load smoke for AI Industry API; run:
//   BASE_URL=http://127.0.0.1:8000 TENANT_CODE=acme USERNAME=alice PASSWORD=... k6 run scripts/perf/k6-smoke.js
import http from 'k6/http';
import { check, sleep } from 'k6';

export const options = {
    scenarios: {
        smoke: {
            executor: 'ramping-vus',
            startVUs: 1,
            stages: [
                { duration: '15s', target: 5 },
                { duration: '30s', target: 10 },
                { duration: '15s', target: 0 },
            ],
        },
    },
    thresholds: {
        http_req_failed: ['rate<0.01'],
        http_req_duration: ['p(95)<1000'],
        checks: ['rate>0.99'],
    },
};

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const TENANT_CODE = __ENV.TENANT_CODE || 'acme';
const USERNAME = __ENV.USERNAME || 'alice';
const PASSWORD = __ENV.PASSWORD || 'ChangeMe123!';

export function setup() {
    const res = http.post(`${BASE_URL}/api/v1/auth/login`, JSON.stringify({
        tenant_code: TENANT_CODE,
        username: USERNAME,
        password: PASSWORD,
    }), { headers: { 'Content-Type': 'application/json' } });
    check(res, { 'login ok': (r) => r.status === 200 && r.json('code') === 0 });
    const token = res.json('data.token');
    if (!token) throw new Error('login did not return token');
    return { token };
}

export default function (data) {
    const authHeaders = { headers: { Authorization: `Bearer ${data.token}` } };
    const jsonHeaders = { headers: { Authorization: `Bearer ${data.token}`, 'Content-Type': 'application/json' } };

    const health = http.get(`${BASE_URL}/healthz`);
    check(health, { 'healthz ok': (r) => r.status === 200 });

    const me = http.get(`${BASE_URL}/api/v1/me`, authHeaders);
    check(me, { 'me ok': (r) => r.status === 200 && r.json('code') === 0 });

    const manifest = http.get(`${BASE_URL}/api/v1/meta/manifest`, authHeaders);
    check(manifest, { 'meta manifest ok': (r) => r.status === 200 || r.status === 404 });

    const dashboards = http.get(`${BASE_URL}/api/v1/dashboards`, authHeaders);
    check(dashboards, { 'dashboards ok': (r) => r.status === 200 || r.status === 503 });

    const entities = http.get(`${BASE_URL}/api/v1/entities?page=1&page_size=10`, jsonHeaders);
    check(entities, { 'entities ok': (r) => r.status === 200 || r.status === 404 });

    sleep(1);
}
