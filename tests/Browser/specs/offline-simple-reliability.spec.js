import { test, expect } from '@playwright/test';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { assertNoHorizontalOverflow } from '../support/quality.js';

const fixture = JSON.parse(await readFile('storage/framework/testing/shop-refinements/fixture-private.json', 'utf8'));
if (fixture.synthetic !== true || fixture.domain !== 'browser-shop-refinements-20261009.localhost') throw new Error('Use only the separate synthetic review shop.');
const url = pathname => `http://${fixture.domain}${pathname}`;
const root = '[x-data^="posSystem"]';
const itemName = 'Synthetic reliable item';
const identity = 'v1:' + 'a'.repeat(64);

async function state(page) {
    return page.locator(root).evaluate(el => {
        const data = window.Alpine.$data(el);
        return { ready: data.storageReady && !data.catalogRefreshing && Boolean(data.catalogVersion), outbox: JSON.parse(JSON.stringify(data.outbox)), sync: data.syncState, online: data.online };
    });
}

async function setup(context) {
    const server = { session: 'actual', mode: 'unavailable', networkDown: false, stock: 10, requests: [], accepted: new Set(), csrf: null, unexpected: [] };
    await context.route('**/*', async route => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (server.networkDown && pathname.startsWith('/sales/offline-')) return route.abort('internetdisconnected');
        if (pathname === '/sales/offline-session') {
            if (server.session === 'auth') return route.fulfill({ status: 401, json: { message: 'Synthetic authentication expired' } });
            if (server.session === 'mismatch') return route.fulfill({ json: { data: { owner_key: 'f'.repeat(64), csrf_token: 'synthetic-token' } } });
            let response;
            try {
                response = await route.fetch({
                    url: `http://${process.env.BROWSER_APP_IP}${pathname}`,
                    headers: { ...request.headers(), host: fixture.domain },
                    maxRedirects: 0,
                });
            } catch {
                throw new Error('Synthetic session fixture request failed; credentials omitted.');
            }
            if (response.ok()) server.csrf = (await response.json()).data.csrf_token;
            return route.fulfill({ response });
        }
        if (pathname === '/sales/offline-catalog') return route.fulfill({ json: {
            data: [{ id: 999001, name: itemName, sku: 'RELIABLE', price: '10.00', uom: 'piece', identity_version: identity, tracks_stock: true, warranty_days: 0, stock: server.stock, tracks_expiry: false, stock_deliveries: [{ id: 1, remaining_quantity: server.stock }] }],
            meta: { tax_basis_points: 0, version: `stock-${server.stock}`, generated_at: new Date().toISOString() },
        } });
        if (pathname === '/sales/offline-sync' && request.method() === 'POST') {
            const body = request.postDataJSON();
            server.requests.push(body);
            expect(request.headers()['x-csrf-token'] === server.csrf).toBe(true);
            if (server.mode === 'unavailable') return route.fulfill({ status: 503, headers: { 'Retry-After': '300' }, json: { message: 'Synthetic outage' } });
            if (server.mode === '419' || (server.mode === '419-once' && server.requests.length === 1)) return route.fulfill({ status: 419, json: { message: 'Synthetic token race' } });
            if (server.mode === 'lost') {
                if (!server.accepted.has(body.client_operation_id)) server.stock -= 1;
                server.accepted.add(body.client_operation_id);
                return route.abort('failed');
            }
            const replayed = server.accepted.has(body.client_operation_id);
            server.accepted.add(body.client_operation_id);
            if (!replayed) server.stock -= 1;
            return route.fulfill({ status: replayed ? 200 : 201, json: { data: { client_operation_id: body.client_operation_id, sale_id: 880001, replayed } } });
        }
        if (pathname === '/login' && request.method() === 'POST') return route.continue();
        if (!['GET', 'HEAD'].includes(request.method())) {
            server.unexpected.push(pathname);
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    return server;
}

async function login(page) {
    await page.goto(url('/login'));
    await page.locator('input[name="email"]').fill(fixture.email);
    await page.getByLabel('Password', { exact: true }).fill(fixture.password);
    await page.getByRole('checkbox', { name: 'Remember me for 30 days' }).check();
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}

async function openPos(page) {
    await page.goto(url('/sales/create'));
    await expect.poll(async () => (await state(page)).ready).toBe(true);
}

async function offlineSale(page, expectedCount = 1) {
    await page.context().setOffline(true);
    await expect.poll(async () => (await state(page)).online).toBe(false);
    await page.getByRole('button', { name: new RegExp(itemName) }).click();
    await page.getByRole('button', { name: 'Suggest oldest received' }).click();
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    await page.getByLabel('Amount paid', { exact: true }).fill('10.00');
    await page.getByRole('button', { name: 'Save offline sale', exact: true }).click();
    await page.getByRole('button', { name: 'Yes, finalize', exact: true }).click();
    await expect.poll(async () => (await state(page)).outbox.length).toBe(expectedCount);
    return (await state(page)).outbox[expectedCount - 1];
}

async function assertCombinedExport(page, scope) {
    const expected = (await state(page)).outbox;
    const jsonButton = scope.getByRole('button', { name: 'Backup saved data (JSON)', exact: true });
    const csvButton = scope.getByRole('button', { name: 'Export saved sales (CSV)', exact: true });
    await expect(jsonButton).toHaveCount(1);
    await expect(csvButton).toHaveCount(1);
    await expect(page.getByRole('button', { name: 'Export saved sale', exact: true })).toHaveCount(0);
    const downloaded = page.waitForEvent('download');
    await jsonButton.click();
    const download = await downloaded;
    expect(download.suggestedFilename()).toMatch(/^saved-sales-\d{4}-\d{2}-\d{2}\.json$/);
    const exported = JSON.parse(await readFile(await download.path(), 'utf8'));
    expect(exported.export_version).toBe(2);
    expect(exported.owner_key).toBe(await page.locator(root).evaluate(el => window.Alpine.$data(el).ownerKey));
    expect(exported.saved_operations).toEqual(expected);
    expect((await state(page)).outbox).toEqual(expected);

    const csvDownloaded = page.waitForEvent('download');
    await csvButton.click();
    const csvDownload = await csvDownloaded;
    expect(csvDownload.suggestedFilename()).toMatch(/^saved-sales-export-\d{4}-\d{2}-\d{2}\.csv$/);
    const csv = await readFile(await csvDownload.path(), 'utf8');
    expect(csv.startsWith('\uFEFF')).toBe(true);
    expect(csv).toContain('"Saved sale ID","Checkout time (Asia/Manila)","Sync status","Customer","Items","Units","Estimated subtotal (PHP)"');
    expect(csv).toContain('"Cash received (PHP)","Estimated change (PHP)","Server order reference","Last issue"\r\n');
    expect(csv).toContain('pending — saved on this device');
    expect(csv).toContain('10.00');
    for (const operation of expected) {
        expect(csv.split(operation.client_operation_id)).toHaveLength(2);
    }
    expect((await state(page)).outbox).toEqual(expected);
}

test('cash confirmation can be cancelled and large change remains after the cart clears', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const server = await setup(context);
    const page = await context.newPage();
    await login(page);
    await openPos(page);
    await context.setOffline(true);
    await expect.poll(async () => (await state(page)).online).toBe(false);
    await page.getByRole('button', { name: new RegExp(itemName) }).click();
    await page.getByRole('button', { name: 'Suggest oldest received' }).click();
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    await page.getByLabel('Amount paid', { exact: true }).fill('20.00');
    await page.getByRole('button', { name: 'Save offline sale', exact: true }).click();
    const confirmation = page.getByRole('dialog', { name: 'Save this offline cash sale?' });
    await expect(confirmation).toBeVisible();
    await expect(confirmation).toContainText('Give customer: ₱10.00');
    await page.getByRole('button', { name: 'No, go back', exact: true }).click();
    expect((await state(page)).outbox).toHaveLength(0);
    await expect(page.getByLabel('Amount paid', { exact: true })).toHaveValue('20.00');
    await page.getByRole('button', { name: 'Save offline sale', exact: true }).click();
    await page.getByRole('button', { name: 'Yes, finalize', exact: true }).click();
    await expect.poll(async () => (await state(page)).outbox.length).toBe(1);
    await expect(page.locator('[x-show="lastCashReceipt"] p.text-3xl')).toHaveText('₱10.00');
    const receipt = await page.locator(root).evaluate(el => {
        const data = window.Alpine.$data(el);
        return { cart: data.cart.length, receipt: JSON.parse(JSON.stringify(data.lastCashReceipt)) };
    });
    expect(receipt.cart).toBe(0);
    expect(receipt.receipt.change).toBe('₱10.00');
    expect(server.requests).toHaveLength(0);
    expect(server.unexpected).toEqual([]);
    await context.close();
});

test('an expired open-page session recovers remembered login and fresh CSRF before replay', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const server = await setup(context);
    const page = await context.newPage();
    await login(page);
    await openPos(page);
    const oldCsrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const saved = await offlineSale(page);
    const session = (await context.cookies()).find(cookie => cookie.httpOnly && !cookie.name.startsWith('remember_'));
    await context.clearCookies({ name: session.name });
    server.mode = 'accept';
    await context.setOffline(false);
    await expect.poll(async () => (await state(page)).outbox.length).toBe(0);
    expect(server.csrf !== oldCsrf).toBe(true);
    expect(server.requests).toHaveLength(1);
    expect(server.requests[0].client_operation_id).toBe(saved.client_operation_id);
    expect(server.requests[0].occurred_at).toBe(saved.created_at_local);
    expect(server.unexpected).toEqual([]);
    await context.close();
});

for (const mode of ['419-once', '419', 'auth', 'mismatch']) {
    test(`recovery ${mode} preserves the operation and bounds retries`, async ({ browser }) => {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const server = await setup(context);
        const page = await context.newPage();
        await login(page);
        await openPos(page);
        const saved = await offlineSale(page);
        if (mode === 'auth' || mode === 'mismatch') server.session = mode;
        else server.mode = mode;
        await context.setOffline(false);
        if (mode === '419-once') {
            await expect.poll(async () => (await state(page)).outbox.length).toBe(0);
            expect(server.requests).toHaveLength(2);
            expect(server.requests[0]).toEqual(server.requests[1]);
        } else {
            await expect.poll(async () => (await state(page)).sync).toBe(mode === 'mismatch' ? 'blocked' : 'auth-required');
            const queue = (await state(page)).outbox;
            expect(queue[0].client_operation_id).toBe(saved.client_operation_id);
            expect(queue[0].created_at_local).toBe(saved.created_at_local);
            const count = server.requests.length;
            await page.waitForTimeout(1100);
            expect(server.requests).toHaveLength(count);
            expect(count).toBe(mode === '419' ? 2 : 0);
        }
        expect(server.unexpected).toEqual([]);
        await context.close();
    });
}

test('a lost server response retries the same sale and reconciles only one receipt', async ({ browser }) => {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const server = await setup(context);
    const page = await context.newPage();
    await login(page);
    await openPos(page);
    const saved = await offlineSale(page);
    server.mode = 'lost';
    await context.setOffline(false);
    await expect.poll(async () => (await state(page)).sync).toBe('transient');
    await page.locator(root).evaluate(el => window.Alpine.$data(el).cancelScheduledRetry());
    expect((await state(page)).outbox[0].client_operation_id).toBe(saved.client_operation_id);
    server.mode = 'accept';
    await page.locator(root).evaluate(el => window.Alpine.$data(el).syncQueue());
    await expect.poll(async () => (await state(page)).outbox.length).toBe(0);
    expect(server.accepted.size).toBe(1);
    expect(server.requests).toHaveLength(2);
    expect(server.requests[0]).toEqual(server.requests[1]);
    expect(server.unexpected).toEqual([]);
    await context.close();
});

test('phone checkout saves offline and uploads after connectivity returns', async ({ browser }, testInfo) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const server = await setup(context);
    const page = await context.newPage();
    await login(page);
    await openPos(page);
    await assertNoHorizontalOverflow(page);
    const saved = await offlineSale(page);
    const secondSale = await offlineSale(page, 2);
    await page.getByRole('button', { name: /^Offline queue:/ }).click();
    await assertCombinedExport(page, page.getByRole('dialog', { name: 'Offline sale queue' }));
    await assertNoHorizontalOverflow(page);
    await page.screenshot({ path: testInfo.outputPath('phone-saved-offline.png'), fullPage: true });
    await page.getByRole('dialog').getByRole('button', { name: 'Close offline queue', exact: true }).click();
    server.mode = 'accept';
    await context.setOffline(false);
    await expect.poll(async () => (await state(page)).outbox.length).toBe(0);
    expect(server.requests[0].client_operation_id).toBe(saved.client_operation_id);
    expect(server.requests[1].client_operation_id).toBe(secondSale.client_operation_id);
    expect(server.accepted.size).toBe(2);
    await assertNoHorizontalOverflow(page);
    expect(server.unexpected).toEqual([]);
    await context.close();
});

for (const viewport of [{ width: 390, height: 844 }, { width: 1280, height: 900 }]) {
test(`cached POS survives restart and continues checkout offline at ${viewport.width}px`, async ({ browser }, testInfo) => {
    const profile = await mkdtemp(path.join(tmpdir(), 'mtp-offline-restart-'));
    const options = { viewport, serviceWorkers: 'allow', args: [`--host-resolver-rules=MAP *.localhost ${process.env.BROWSER_APP_IP},MAP localhost ${process.env.BROWSER_APP_IP}`] };
    let context;
    try {
        context = await browser.browserType().launchPersistentContext(profile, options);
        let server = await setup(context);
        let page = context.pages()[0] ?? await context.newPage();
        await login(page);
        await openPos(page);
        await expect.poll(async () => page.evaluate(async () => Boolean(navigator.serviceWorker.controller && await caches.match('/build/offline-pos.html')))).toBe(true);
        const saved = await offlineSale(page);
        await page.close();
        await context.close();
        context = await browser.browserType().launchPersistentContext(profile, { ...options, offline: true });
        server = await setup(context);
        server.networkDown = true;
        await context.setOffline(true);
        page = context.pages()[0] ?? await context.newPage();
        await page.goto(url('/sales/create'));
        await expect.poll(async () => (await state(page)).outbox[0]?.client_operation_id).toBe(saved.client_operation_id);
        expect((await state(page)).outbox[0].created_at_local).toBe(saved.created_at_local);
        await expect(page.locator('meta[name="csrf-token"]')).toHaveCount(0);
        await assertNoHorizontalOverflow(page);
        await page.getByRole('button', { name: new RegExp(itemName) }).click();
    await page.getByRole('button', { name: 'Suggest oldest received' }).click();
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
        await page.getByLabel('Amount paid', { exact: true }).fill('10.00');
        await page.getByRole('button', { name: 'Save offline sale', exact: true }).click();
        await page.getByRole('button', { name: 'Yes, finalize', exact: true }).click();
        await expect.poll(async () => (await state(page)).outbox.length).toBe(2);
        await expect.poll(async () => page.locator(root).evaluate(el => window.Alpine.$data(el).syncing)).toBe(false);
        const secondSale = (await state(page)).outbox[1];
        expect(secondSale.client_operation_id).not.toBe(saved.client_operation_id);
        await assertCombinedExport(page, page.getByRole('region', { name: 'Sales saved on this device' }));
        await page.screenshot({ path: testInfo.outputPath(`restarted-offline-${viewport.width}.png`), fullPage: true });
        expect(server.requests).toHaveLength(0);
        server.mode = 'accept';
        server.networkDown = false;
        await context.setOffline(false);
        // Chromium's service-worker navigation can keep navigator.onLine true
        // under Playwright emulation. Deliver the browser reconnect event too.
        await page.evaluate(() => window.dispatchEvent(new Event('online')));
        await expect.poll(async () => {
            const current = await state(page);
            return { online: current.online, sync: current.sync, pending: current.outbox.length, posted: server.requests.length,
                error: current.outbox[0]?.last_error ?? null, operationState: current.outbox[0]?.state ?? null,
                message: await page.locator(root).evaluate(el => window.Alpine.$data(el).syncMessage) };
        }).toMatchObject({ online: true, sync: 'online', pending: 0, posted: 2, error: null, operationState: null });
        await expect.poll(async () => (await state(page)).outbox.length).toBe(0);
        expect(server.requests).toHaveLength(2);
        expect(server.requests[0].client_operation_id).toBe(saved.client_operation_id);
        expect(server.requests[0].occurred_at).toBe(saved.created_at_local);
        expect(server.requests[1].client_operation_id).toBe(secondSale.client_operation_id);
        expect(server.requests[1].occurred_at).toBe(secondSale.created_at_local);
        expect(server.accepted.size).toBe(2);
        expect(server.stock).toBe(8);
        await expect(page.getByRole('button', { name: 'Export saved sales (CSV)', exact: true })).toBeHidden();
        await expect(page.getByRole('button', { name: 'Backup saved data (JSON)', exact: true })).toBeHidden();
        expect(server.unexpected).toEqual([]);
    } finally {
        await context?.close();
        await rm(profile, { recursive: true, force: true });
    }
});
}
