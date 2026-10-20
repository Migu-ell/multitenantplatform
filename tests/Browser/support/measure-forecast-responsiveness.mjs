/** Local synthetic measurement only. Reads an existing shop-admin session. */
import assert from 'node:assert/strict';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { performance } from 'node:perf_hooks';
import { request } from '@playwright/test';
import { authState, credentials, tenantURL } from './environment.js';

const modelURL = 'http://forecast-verification:8000/forecast';
const output = 'storage/framework/testing/forecast-responsiveness-20261016.json';
assert.equal(new URL(tenantURL).hostname, 'browser-e2e.localhost');
assert.ok(credentials.shop_admin.email.endsWith('.test'));

function summarize(values) {
    const ordered = [...values].sort((a, b) => a - b);
    return {
        count: values.length,
        median_ms: Math.round(ordered[Math.floor(ordered.length / 2)] * 10) / 10,
        max_ms: Math.round(ordered.at(-1) * 10) / 10,
    };
}

const savedAuth = JSON.parse(await readFile(authState('shop_admin'), 'utf8'));
const nowSeconds = Date.now() / 1000;
const cookies = savedAuth.cookies.filter(cookie =>
    cookie.domain.replace(/^\./, '') === 'browser-e2e.localhost'
    && '/sales/create'.startsWith(cookie.path)
    && (cookie.expires < 0 || cookie.expires > nowSeconds)
);
let api = await request.newContext({ extraHTTPHeaders: { Host: 'browser-e2e.localhost' }, storageState: savedAuth });
if (cookies.length === 0) {
    await api.dispose();
    api = await request.newContext({ extraHTTPHeaders: { Host: 'browser-e2e.localhost' } });
    try {
        const page = await api.get('http://127.0.0.1/login', { maxRedirects: 0 });
        assert.equal(page.status(), 200, 'Synthetic login page unavailable. Measurement stopped.');
        const html = await page.text();
        const token = html.match(/name="_token"\s+value="([^"]+)"/)?.[1];
        assert.ok(token, 'Synthetic login CSRF token unavailable. Measurement stopped.');
        const submitted = await api.post('http://127.0.0.1/login', {
            form: { _token: token, email: credentials.shop_admin.email, password: credentials.shop_admin.password },
            maxRedirects: 0,
        });
        assert.equal(submitted.status(), 302, 'Synthetic login failed. Measurement stopped.');
        assert.equal(new URL(submitted.headers().location, 'http://127.0.0.1').pathname, '/dashboard', 'Synthetic login did not reach dashboard. Measurement stopped without changing account state.');
    } catch (error) {
        await api.dispose();
        throw error;
    }
}
const checkoutURL = 'http://127.0.0.1/sales/create';
async function checkoutGet() {
    const start = performance.now();
    const response = await api.get(checkoutURL, { maxRedirects: 0, timeout: 20_000 });
    const body = await response.body();
    const elapsed = performance.now() - start;
    const valid = response.status() === 200 && new URL(response.url()).pathname === '/sales/create'
        && body.includes(Buffer.from('name="csrf-token"'));
    await response.dispose();
    assert.ok(valid, `Checkout GET unavailable or session expired (HTTP ${response.status()}). Measurement stopped.`);
    return elapsed;
}

function syntheticHistory(variant) {
    const start = Date.UTC(2025, 0, 1);
    return Array.from({ length: 365 }, (_, index) => ({
        date: new Date(start + index * 86400000).toISOString().slice(0, 10),
        quantity: 4 + (index % 7) * 2 + (Number((index + variant) % 13 === 0) * 5) + variant % 3,
    }));
}

async function modelFit(variant) {
    const start = performance.now();
    const response = await fetch(modelURL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Forecast-Key': 'synthetic-local-forecast-verification' },
        body: JSON.stringify({ history: syntheticHistory(variant), horizon: 2 }),
        signal: AbortSignal.timeout(90_000),
    });
    assert.equal(response.status, 200, `Synthetic model fit ${variant} failed with HTTP ${response.status}`);
    const result = await response.json();
    assert.equal(result.model_version, 'daily-v3-sarima101-0107-prophet-weekly-selective-refit');
    assert.equal(result.models[result.winner].status, 'selected');
    assert.equal(result.models[result.winner].forecasts.length, 2);
    return performance.now() - start;
}

try {
    await checkoutGet();
    const idle = [];
    for (let index = 0; index < 15; index++) idle.push(await checkoutGet());

    const busy = [];
    const fits = [];
    let active = true;
    const batch = (async () => {
        try {
            for (let index = 0; index < 10; index++) fits.push(await modelFit(index));
        } finally {
            active = false;
        }
    })();
    while (active) {
        busy.push(await checkoutGet());
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    await batch;
    const report = {
        scope: 'Local browser fixture; ten sequential synthetic 365-day, horizon-two ML calls alongside authenticated checkout GETs. No VM scaling claim.',
        service_limits: { cpus: 0.70, memory_mib: 256 },
        checkout_idle: summarize(idle),
        checkout_during_ml: summarize(busy),
        model_batch: { ...summarize(fits), total_ms: Math.round(fits.reduce((sum, value) => sum + value, 0)) },
    };
    await mkdir('storage/framework/testing', { recursive: true });
    await writeFile(output, `${JSON.stringify(report, null, 2)}\n`);
    console.log(JSON.stringify(report, null, 2));
} finally {
    await api.dispose();
}
