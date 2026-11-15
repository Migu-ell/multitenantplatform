import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const fixture = JSON.parse(await readFile('storage/framework/testing/shop-refinements/fixture-private.json', 'utf8'));
if (fixture.synthetic !== true || !String(fixture.domain ?? '').startsWith('browser-shop-refinements-')) {
    throw new Error('Remember audit requires the separate synthetic shop fixture.');
}
const url = path => `http://${fixture.domain}${path}`;
const root = '[x-data^="posSystem"]';
const identityVersion = 'v1:' + 'a'.repeat(64);

async function signIn(page, { remember = true } = {}) {
    await page.goto(url('/login'));
    await page.getByLabel('Email address').fill(fixture.email);
    await page.getByLabel('Password', { exact: true }).fill(fixture.password);
    const checkbox = page.getByRole('checkbox', { name: /Remember me for 30 days/ });
    await expect(checkbox).toHaveAttribute('value', '1');
    if (remember) await checkbox.check();
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}

async function cookies(context) {
    const all = await context.cookies(url('/'));
    const remembered = all.filter(cookie => cookie.name.startsWith('remember_web_'));
    const session = all.filter(cookie => cookie.httpOnly && !cookie.name.startsWith('remember_'));
    expect(remembered).toHaveLength(1);
    expect(session).toHaveLength(1);
    return { remembered: remembered[0], session: session[0] };
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    const device = viewport.width < 600 ? 'mobile' : 'desktop';

    test(`${device} remembers login for thirty days and restores a session without changing account`, async ({ browser }, testInfo) => {
        const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
        const page = await context.newPage();
        const runtime = watchRuntime(page);
        await signIn(page);
        const { remembered, session } = await cookies(context);
        const remainingSeconds = remembered.expires - Date.now() / 1000;
        expect(remainingSeconds).toBeGreaterThan(30 * 24 * 60 * 60 - 120);
        expect(remainingSeconds).toBeLessThan(30 * 24 * 60 * 60 + 120);
        expect(remembered.httpOnly).toBe(true);
        expect(remembered.domain).toBe(fixture.domain);
        expect(remembered.secure).toBe(false); // The local synthetic browser fixture uses HTTP.

        await context.clearCookies({ name: session.name, domain: session.domain, path: session.path });
        expect((await context.cookies(url('/'))).some(cookie => cookie.name === remembered.name)).toBe(true);
        await page.goto(url('/dashboard'));
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByRole('heading').first()).toBeVisible();
        await page.reload();
        await expect(page).toHaveURL(/\/dashboard$/);
        await assertNoHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`${device}-remembered-dashboard.png`), fullPage: true });
        runtime.assert();
        await context.close();
    });
}

test('remembered account can recover its own offline queue without sending a real sale', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
    const page = await context.newPage();
    const runtime = watchRuntime(page, { expectedConsoleErrors: [/status of 401/, /status of 401/] });
    const databaseSource = (await readFile('resources/js/offline-pos-db.js', 'utf8')).replace("'./delivery-picks'", "'/__remember-audit-delivery.js'");
    const deliverySource = await readFile('resources/js/delivery-picks.js', 'utf8');
    const server = { mode: 'auth', stock: 10, syncRequests: [], otherWrites: [] };

    await context.route('**/*', async route => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (pathname === '/__remember-audit-delivery.js') return route.fulfill({ contentType: 'application/javascript', body: deliverySource });
        if (pathname === '/__remember-audit-db.js') {
            return route.fulfill({ contentType: 'application/javascript', body: databaseSource });
        }
        if (pathname === '/sales/offline-catalog') {
            return route.fulfill({ json: {
                data: [{
                    id: 999001, name: 'Synthetic remembered queue item', sku: 'REMEMBER-SAFE',
                    price: '10.00', uom: 'piece', identity_version: identityVersion,
                    stock: server.stock, tracks_stock: true, tracks_expiry: false, stock_deliveries: [{ id: 1, remaining_quantity: server.stock }], warranty_days: 0,
                    updated_at: '2026-10-09T00:00:00Z',
                }],
                meta: { version: `remember-safe-${server.stock}`, tax_basis_points: 0, generated_at: new Date().toISOString() },
            } });
        }
        if (pathname === '/sales/offline-sync' && request.method() === 'POST') {
            const body = request.postDataJSON();
            server.syncRequests.push(body);
            if (server.mode === 'auth') {
                return route.fulfill({ status: 401, json: { message: 'Synthetic session expired' } });
            }
            server.stock = 9;
            return route.fulfill({ status: 201, json: { data: {
                client_operation_id: body.client_operation_id, sale_id: 880001, replayed: false,
            } } });
        }
        if (pathname === '/login' && request.method() === 'POST') return route.continue();
        if (!['GET', 'HEAD'].includes(request.method())) {
            server.otherWrites.push({ pathname, method: request.method() });
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });

    await signIn(page);
    const { remembered } = await cookies(context);
    await page.goto(url('/sales/create'));
    await expect(page.getByRole('heading', { name: 'New sale', exact: true })).toBeVisible();
    await expect.poll(async () => page.locator(root).evaluate(element => {
        const state = window.Alpine.$data(element);
        return state.storageReady && !state.catalogRefreshing && Boolean(state.catalogVersion);
    })).toBe(true);
    const saved = await page.locator(root).evaluate(async element => {
        const state = window.Alpine.$data(element);
        const database = await import('/__remember-audit-db.js');
        const operation = {
            client_operation_id: crypto.randomUUID(), payment_method: 'cash',
            expected_tax_basis_points: 0, discount_type: 'amount', amount_paid: '10.00', discount: null,
            cart_items: [{ id: 999001, quantity: 1, expected_unit_price: '10.00', expected_identity_version: 'v1:' + 'a'.repeat(64), delivery_allocations: [{ delivery_id: 1, quantity: 1 }] }],
        };
        await database.enqueueOfflineSale(state.ownerKey, operation);
        await state.refreshLocalSnapshot();
        return { id: operation.client_operation_id, ownerKey: state.ownerKey };
    });
    const queue = await page.locator(root).evaluate(element => window.Alpine.$data(element).outbox);
    expect(queue).toHaveLength(1);
    expect(queue[0].client_operation_id).toBe(saved.id);
    expect(queue[0].attempts).toBe(0);
    const originalSaleTime = queue[0].created_at_local;
    await page.locator(root).evaluate(element => window.Alpine.$data(element).syncQueue());
    expect(await page.locator(root).evaluate(element => window.Alpine.$data(element).syncState)).toBe('auth-required');
    expect(server.syncRequests.length).toBeGreaterThanOrEqual(1);
    expect(server.syncRequests.every(body => body.client_operation_id === saved.id)).toBe(true);
    expect(server.syncRequests.every(body => body.occurred_at === originalSaleTime)).toBe(true);
    const failedAttempts = server.syncRequests.length;
    expect((await page.locator(root).evaluate(element => window.Alpine.$data(element).outbox))[0].client_operation_id).toBe(saved.id);
    await page.locator(root).evaluate(element => window.Alpine.$data(element).cancelScheduledRetry());
    await page.waitForTimeout(1100);
    expect(server.syncRequests).toHaveLength(failedAttempts);
    expect((await page.locator(root).evaluate(element => window.Alpine.$data(element).outbox))[0].attempts).toBe(0);
    const mismatch = await page.evaluate(async ownerKey => {
        const database = await import('/__remember-audit-db.js');
        try {
            await database.initializeOfflinePosOwner('b'.repeat(64));
            return { rejected: false };
        } catch (error) {
            const snapshot = await database.readCatalogSnapshot(ownerKey);
            return {
                rejected: error.name === 'OfflinePosOwnershipError',
                savedId: snapshot.operations[0]?.client_operation_id,
            };
        }
    }, saved.ownerKey);
    expect(mismatch).toEqual({ rejected: true, savedId: saved.id });

    await context.clearCookies();
    await signIn(page);
    await page.goto(url('/sales/create'));
    await expect.poll(async () => page.locator(root).evaluate(element => {
        const state = window.Alpine.$data(element);
        return state.storageReady && state.outbox.length === 1;
    })).toBe(true);
    const restored = await page.locator(root).evaluate(element => {
        const state = window.Alpine.$data(element);
        return { ownerKey: state.ownerKey, id: state.outbox[0]?.client_operation_id };
    });
    expect(restored).toEqual(saved);
    expect((await context.cookies(url('/'))).some(cookie => cookie.name === remembered.name)).toBe(true);

    server.mode = 'accept';
    const attemptsBeforeAcceptance = server.syncRequests.length;
    await page.locator(root).evaluate(element => window.Alpine.$data(element).syncQueue());
    await expect.poll(async () => page.locator(root).evaluate(element => window.Alpine.$data(element).outbox.length)).toBe(0);
    expect(server.syncRequests).toHaveLength(attemptsBeforeAcceptance + 1);
    expect(server.syncRequests.every(body => body.client_operation_id === saved.id)).toBe(true);
    expect(server.otherWrites).toEqual([]);
    runtime.assert();
    await context.close();
});
