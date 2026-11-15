import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { authState, tenantPath } from '../support/environment.js';

const root = '[x-data^="posSystem"]';
const name = 'Synthetic recovery item';
const identityVersion = 'v1:' + 'a'.repeat(64);

test.use({ storageState: process.env.BROWSER_DELIVERY_AUTH ?? authState('shop_admin') });

async function snapshot(page) {
    return page.locator(root).evaluate((element) => {
        const state = window.Alpine.$data(element);
        return {
            ready: state.storageReady && !state.catalogRefreshing && Boolean(state.catalogVersion),
            online: state.online,
            syncing: state.syncing,
            syncState: state.syncState,
            retryScheduled: Boolean(state.retryTimer),
            cart: JSON.parse(JSON.stringify(state.cart)),
            outbox: JSON.parse(JSON.stringify(state.outbox)),
            available: state.products[0] ? state.availableStock(state.products[0]) : null,
            error: state.clientError,
            message: state.syncMessage,
        };
    });
}

async function stored(page) {
    return page.evaluate(async () => {
        const database = await new Promise((resolve, reject) => {
            const request = indexedDB.open('magjp-pos-offline');
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        const result = await new Promise((resolve, reject) => {
            const request = database.transaction('outbox', 'readonly').objectStore('outbox').getAll();
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        database.close();
        return result.sort((left, right) => (
            (left.queued_order ?? 0) - (right.queued_order ?? 0)
            || left.created_at_local.localeCompare(right.created_at_local)
            || left.client_operation_id.localeCompare(right.client_operation_id)
        ));
    });
}

async function harness(context, { stock = 1, tracksStock = true } = {}) {
    const databaseSource = (await readFile('resources/js/offline-pos-db.js', 'utf8')).replace("'./delivery-picks'", "'/__recovery-delivery.js'");
    const deliverySource = await readFile('resources/js/delivery-picks.js', 'utf8');
    const server = { stock, catalogStatus: 200, mode: 'unavailable', requests: [], unexpectedWrites: [], accepted: new Set(), catalogHandler: null };
    // Context routing covers secondary tabs too. No test sale can reach Laravel.
    await context.route('**/*', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (pathname === '/__recovery-delivery.js') return route.fulfill({ contentType: 'application/javascript', body: deliverySource });
        if (pathname === '/__recovery-db.js') {
            return route.fulfill({ contentType: 'application/javascript', body: databaseSource });
        }
        if (pathname === '/sales/offline-catalog') {
            if (server.catalogHandler && await server.catalogHandler(route)) return;
            return route.fulfill({
                status: server.catalogStatus,
                json: server.catalogStatus === 200 ? {
                    data: [{ id: 999001, name, sku: 'SAFE-RECOVERY', price: '10.00', uom: 'piece', identity_version: identityVersion, stock: server.stock, tracks_stock: tracksStock, tracks_expiry: false, stock_deliveries: tracksStock ? [{ id: 1, remaining_quantity: server.stock }] : [], updated_at: '2026-10-03T00:00:00Z' }],
                    meta: { version: `safe-${server.stock}`, tax_basis_points: 0, generated_at: new Date().toISOString() },
                } : { message: 'Synthetic catalog outage' },
            });
        }
        if (pathname === '/sales/offline-sync' && request.method() === 'POST') {
            const payload = request.postDataJSON();
            server.requests.push(payload);
            if (server.mode === 'lost') {
                server.accepted.add(payload.client_operation_id);
                return route.abort('failed');
            }
            if (server.mode === 'review') return route.fulfill({ status: 409, json: { code: 'sale_conflict', message: 'Synthetic stock needs review', conflicts: [{ type: 'insufficient_stock', product_id: 999001, available_stock: 0 }] } });
            if (server.mode === 'blocked') return route.fulfill({ status: 403, json: { message: 'Synthetic permission denied' } });
            if (server.mode !== 'accept') return route.fulfill({ status: 503, headers: { 'Retry-After': '300' }, json: { message: 'Synthetic sync unavailable' } });
            const replayed = server.accepted.has(payload.client_operation_id);
            server.accepted.add(payload.client_operation_id);
            return route.fulfill({ status: replayed ? 200 : 201, json: { data: { client_operation_id: payload.client_operation_id, sale_id: 880001 + server.accepted.size, order_reference: `ORD-20261021-${String(server.accepted.size).padStart(6, '0')}`, replayed } } });
        }
        if (!['GET', 'HEAD'].includes(request.method())) {
            server.unexpectedWrites.push({ pathname, method: request.method() });
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    return server;
}

async function ready(page) {
    await page.goto(tenantPath('/sales/create'));
    await expect(page.getByRole('heading', { name: 'New sale', exact: true })).toBeVisible();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
    await expect(page.getByRole('button', { name: new RegExp(name) })).toBeVisible();
}

// Seed an isolated workstation through the same storage API used by the POS.
// Only the rendered POS belongs to the account in this test's login session.
async function seedPreviousWorkstation(page, context, saved) {
    await harness(context);
    await context.route('**/__previous-workstation', (route) => route.fulfill({
        contentType: 'text/html', body: '<title>Previous workstation</title>',
    }));
    await page.goto(tenantPath('/__previous-workstation'));
    return page.evaluate(async ({ saved, identityVersion }) => {
        const db = await import('/__recovery-db.js');
        const owner = 'a'.repeat(64);
        db.noteAuthenticatedOfflineOwner(owner);
        await db.initializeOfflinePosOwner(owner);
        const product = { id: 100, name: 'Previous account item', price: '2.00', tracks_stock: false, identity_version: identityVersion };
        await db.saveCatalogSnapshot(owner, [product], { tax_basis_points: 0 });
        const line = { id: product.id, quantity: 1, expected_unit_price: product.price, expected_identity_version: identityVersion };
        if (saved === 'draft') await db.saveOfflineCart(owner, [line]);
        if (saved === 'sale') {
            await db.enqueueOfflineSale(owner, {
                client_operation_id: crypto.randomUUID(), expected_tax_basis_points: 0, cart_items: [line],
            });
        }
        return { draft: await db.readOfflineCart(owner), queue: await db.listOfflineSales(owner) };
    }, { saved, identityVersion });
}

test('switching accounts replaces a cache-only workstation and fetches the signed-in catalog', async ({ page, context }) => {
    await seedPreviousWorkstation(page, context, 'cache');
    await ready(page);
    await expect(page.getByText('Previous account item', { exact: true })).toHaveCount(0);
    expect(await stored(page)).toEqual([]);
});

test('a stale previous-account tab cannot clear the new account workstation', async ({ page, context }) => {
    const server = await harness(context);
    await ready(page);
    const originalOwner = await page.locator(root).getAttribute('data-offline-owner-key');
    const nextOwner = originalOwner === 'b'.repeat(64) ? 'c'.repeat(64) : 'b'.repeat(64);
    const html = await page.evaluate(async () => (await fetch('/sales/create')).text());
    const second = await context.newPage();
    await second.route('**/sales/create', route => route.fulfill({
        contentType: 'text/html', body: html.replaceAll(originalOwner, nextOwner),
    }));
    await second.route('**/sales/offline-session', route => route.fulfill({
        json: { data: { owner_key: nextOwner, csrf_token: 'synthetic-owner-token' } },
    }));
    // Keep the next catalog request open until the stale tab has received the
    // real cross-tab storage event generated by the new account's claim.
    let releaseCatalog;
    const catalogGate = new Promise(resolve => { releaseCatalog = resolve; });
    await page.evaluate(nextOwner => {
        window.receivedNextOwnerEvent = false;
        window.addEventListener('storage', event => {
            if (event.key === 'magjp:offline-pos-active-owner' && event.newValue === nextOwner) {
                window.receivedNextOwnerEvent = true;
            }
        });
    }, nextOwner);
    server.catalogHandler = async route => {
        if (route.request().frame().page() !== second) return false;
        await catalogGate;
        return false;
    };
    await second.goto(tenantPath('/sales/create'));
    await expect.poll(() => page.evaluate(() => window.receivedNextOwnerEvent)).toBe(true);
    await expect.poll(async () => (await snapshot(page)).ready).toBe(false);
    releaseCatalog();
    await expect.poll(async () => (await snapshot(second)).ready).toBe(true);
    expect(await second.evaluate(() => ({
        activeMatches: localStorage.getItem('magjp:offline-pos-active-owner')
            === document.querySelector('[data-offline-owner-key]').dataset.offlineOwnerKey,
        workstationMatches: JSON.parse(localStorage.getItem('magjp:offline-pos-workstation:v1'))?.ownerKey
            === document.querySelector('[data-offline-owner-key]').dataset.offlineOwnerKey,
    }))).toEqual({ activeMatches: true, workstationMatches: true });
    expect(await stored(second)).toEqual([]);
    expect(server.requests).toEqual([]);
    expect(server.unexpectedWrites).toEqual([]);
});

for (const saved of ['draft', 'sale']) {
    test(`switching accounts preserves the previous account's ${saved}`, async ({ page, context }) => {
        const before = await seedPreviousWorkstation(page, context, saved);
        await page.goto(tenantPath('/sales/create'));
        await expect.poll(async () => (await snapshot(page)).message).toContain(saved === 'draft'
            ? 'Another account has saved carts'
            : 'Another account has saved sales');
        await expect(page.getByRole('button', { name: /Offline queue:/ })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Reload POS', exact: true })).toBeVisible();
        await expect(page.getByText('Previous account item', { exact: true })).toHaveCount(0);
        await page.goto(tenantPath('/__previous-workstation'));
        const recovered = await page.evaluate(async () => {
            const db = await import('/__recovery-db.js');
            const owner = 'a'.repeat(64);
            db.noteAuthenticatedOfflineOwner(owner);
            await db.initializeOfflinePosOwner(owner);
            return { draft: await db.readOfflineCart(owner), queue: await db.listOfflineSales(owner) };
        });
        expect(recovered).toEqual(before);
    });
}

test('explicitly discarding previous carts opens a durable current-account workstation', async ({ page, context }) => {
    const writes = [];
    context.on('request', request => {
        if (!['GET', 'HEAD'].includes(request.method())) writes.push(new URL(request.url()).pathname);
    });
    await seedPreviousWorkstation(page, context, 'draft');
    await page.goto(tenantPath('/sales/create'));
    const discard = page.getByRole('button', { name: 'Discard previous carts', exact: true });
    await expect(discard).toBeVisible();
    await discard.click();
    const confirmation = page.locator('#decision-confirmation[open]');
    await expect(confirmation).toContainText('Discard previous carts?');
    await confirmation.locator('[data-decision="no"]').click();
    await expect(discard).toBeVisible();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(false);
    await discard.click();
    await confirmation.locator('[data-decision="yes"]').click();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
    await expect(discard).toHaveCount(0);
    expect((await snapshot(page)).cart).toEqual([]);
    expect(await stored(page)).toEqual([]);
    await page.reload();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
    expect((await snapshot(page)).cart).toEqual([]);
    await expect(page.getByText('Previous account item', { exact: true })).toHaveCount(0);
    expect(writes).toEqual([]);
});

for (const obstruction of ['pending', 'synced-awaiting-catalog', 'review', 'unknown-metadata', 'malformed-draft']) {
    test('explicit previous-cart discard preserves ' + obstruction, async ({ page, context }) => {
        await seedPreviousWorkstation(page, context, 'draft');
        await page.goto(tenantPath('/sales/create'));
        await expect(page.getByRole('button', { name: 'Discard previous carts', exact: true })).toBeVisible();
        const result = await page.evaluate(async obstruction => {
            const db = await import('/__recovery-db.js');
            const currentOwner = document.querySelector('[data-offline-owner-key]').dataset.offlineOwnerKey;
            const database = await new Promise((resolve, reject) => {
                const request = indexedDB.open('magjp-pos-offline');
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            });
            const transaction = database.transaction(['catalog', 'meta', 'outbox'], 'readwrite');
            if (obstruction === 'unknown-metadata') {
                transaction.objectStore('meta').put({ key: 'future-important-record', owner_key: 'a'.repeat(64), value: 'Keep this record' });
            } else if (obstruction === 'malformed-draft') {
                transaction.objectStore('meta').put({ key: 'cart-draft:malformed', owner_key: 'a'.repeat(64), cart: { quantity: 1 } });
            } else {
                transaction.objectStore('outbox').put({
                    client_operation_id: crypto.randomUUID(), owner_key: 'a'.repeat(64),
                    state: obstruction, created_at_local: new Date().toISOString(),
                    cart_items: [{ id: 100, quantity: 1 }],
                });
            }
            await new Promise((resolve, reject) => {
                transaction.oncomplete = resolve;
                transaction.onabort = () => reject(transaction.error);
            });
            async function records() {
                const transaction = database.transaction(['catalog', 'meta', 'outbox'], 'readonly');
                return Promise.all(['catalog', 'meta', 'outbox'].map(name => new Promise((resolve, reject) => {
                    const request = transaction.objectStore(name).getAll();
                    request.onsuccess = () => resolve(request.result);
                    request.onerror = () => reject(request.error);
                })));
            }
            const before = await records();
            let rejected = false;
            try {
                await db.initializeOfflinePosOwner(currentOwner, { discardForeignDrafts: true });
            } catch (error) {
                rejected = error.name === 'OfflinePosOwnershipError';
            }
            const after = await records();
            database.close();
            return { rejected, before, after };
        }, obstruction);
        expect(result.rejected).toBe(true);
        expect(result.after).toEqual(result.before);
    });
}

async function cart(page) {
    await page.getByRole('button', { name: new RegExp(name) }).click();
    const suggestion = page.getByRole('button', { name: 'Suggest oldest received' });
    if (await suggestion.isVisible()) {
        await suggestion.click();
        await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    }
    await page.getByLabel('Amount paid').fill('20.00');
}

async function submit(page) {
    await page.getByRole('button', { name: /^(Save offline sale|Complete sale)$/ }).click();
    const confirmation = page.locator('#decision-confirmation[open]');
    if (await confirmation.isVisible()) {
        await confirmation.locator('[data-decision="yes"]').click();
    }
    await expect.poll(async () => page.locator(root).evaluate((element) => !window.Alpine.$data(element).submitting)).toBe(true);
}

async function openQueue(page) {
    await page.getByRole('button', { name: /Offline queue:/ }).click();
    return page.getByRole('dialog', { name: 'Offline sale queue' });
}

async function cancelRetry(page) {
    await page.locator(root).evaluate((element) => window.Alpine.$data(element).cancelScheduledRetry());
}

async function screenshot(page, testInfo, label) {
    const path = testInfo.outputPath(`${label}.png`);
    await page.screenshot({ path, fullPage: true });
    await testInfo.attach(label, { path, contentType: 'image/png' });
}

async function exportedSale(page, button) {
    const downloading = page.waitForEvent('download');
    await button.click();
    const download = await downloading;
    const stream = await download.createReadStream();
    const chunks = [];
    for await (const chunk of stream) chunks.push(chunk);
    return { filename: download.suggestedFilename(), data: JSON.parse(Buffer.concat(chunks).toString('utf8')) };
}

async function exportedCsv(page, button) {
    const downloading = page.waitForEvent('download');
    await button.click();
    const download = await downloading;
    const stream = await download.createReadStream();
    const chunks = [];
    for await (const chunk of stream) chunks.push(chunk);
    return { filename: download.suggestedFilename(), text: Buffer.concat(chunks).toString('utf8') };
}

async function directCheckout(page, overrides = {}) {
    return page.locator(root).evaluate(async (element, overrides) => {
        const state = window.Alpine.$data(element);
        const database = await import('/__recovery-db.js');
        const operation = {
            client_operation_id: crypto.randomUUID(), payment_method: 'cash',
            expected_tax_basis_points: 0, discount_type: 'amount', amount_paid: '20.00', discount: null,
            cart_items: [{ id: 999001, quantity: 1, expected_unit_price: '10.00', expected_identity_version: 'v1:' + 'a'.repeat(64), delivery_allocations: state.products[0]?.tracksStock ? [{ delivery_id: 1, quantity: 1 }] : [] }],
            ...overrides,
        };
        try {
            await database.enqueueOfflineSale(state.ownerKey, operation);
            return { accepted: true, operation };
        } catch (error) {
            return { accepted: false, error: error.message, operation };
        }
    }, overrides);
}

test('untracked service at zero stock can be saved repeatedly without finite reservations', async ({ context, page }) => {
    await harness(context, { stock: 0, tracksStock: false });
    await ready(page);
    await expect(page.getByRole('button', { name: new RegExp(name) })).toBeEnabled();
    const first = await directCheckout(page);
    const second = await directCheckout(page);
    expect(first.accepted).toBe(true);
    expect(second.accepted).toBe(true);
    const oversized = await directCheckout(page, {
        cart_items: [{ id: 999001, quantity: 100001, expected_unit_price: '10.00', expected_identity_version: identityVersion }],
    });
    expect(oversized.accepted).toBe(false);
    expect((await stored(page)).length).toBe(2);
    await page.reload();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
    expect((await stored(page)).length).toBe(2);
});

test('F1 storage transaction rejects simultaneous direct last-unit checkouts', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    const second = await context.newPage();
    await ready(second);
    await context.setOffline(true);
    const attempts = await Promise.all([directCheckout(page), directCheckout(second)]);
    expect(attempts.filter(({ accepted }) => accepted)).toHaveLength(1);
    expect(attempts.find(({ accepted }) => !accepted).error).toMatch(/only 0 (?:available|remain)/);
    const saved = await stored(page);
    expect(saved).toHaveLength(1);
    expect(saved[0].client_operation_id).toBe(attempts.find(({ accepted }) => accepted).operation.client_operation_id);
    await expect.poll(async () => (await snapshot(page)).available).toBe(0);
    await expect.poll(async () => (await snapshot(second)).available).toBe(0);
    await screenshot(second, testInfo, 'atomic-storage-reservation');
    expect(server.requests).toEqual([]);
    expect(server.unexpectedWrites).toEqual([]);
});

for (const mismatch of ['price', 'tax']) {
    test(`F1 storage rejects a ${mismatch} that differs from the shared catalog`, async ({ page, context }) => {
        const server = await harness(context);
        await ready(page);
        await context.setOffline(true);
        const attempt = await directCheckout(page, mismatch === 'price'
            ? { cart_items: [{ id: 999001, quantity: 1, expected_unit_price: '9.00', expected_identity_version: identityVersion }] }
            : { expected_tax_basis_points: 1200 });
        expect(attempt.accepted).toBe(false);
        expect(attempt.error).toMatch(mismatch === 'price' ? /saved price.*changed/ : /tax setting changed/);
        expect(await stored(page)).toHaveLength(0);
        expect((await snapshot(page)).available).toBe(1);
        expect(server.requests).toEqual([]);
        expect(server.unexpectedWrites).toEqual([]);
    });
}

test('F1 sequential tabs reserve the last unit without reloading', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    const second = await context.newPage();
    await ready(second);
    await context.setOffline(true);
    await expect.poll(async () => (await snapshot(page)).online).toBe(false);
    await cart(page);
    await cart(second);
    await submit(page);
    await submit(second);
    await screenshot(second, testInfo, 'last-unit-second-tab');
    expect(await stored(second)).toHaveLength(1);
    expect((await snapshot(second)).cart).toHaveLength(1);
    expect((await snapshot(second)).error).not.toBe('');
    expect(server.unexpectedWrites).toEqual([]);
});

test('F1 simultaneous tabs atomically reserve only one last unit', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    const second = await context.newPage();
    await ready(second);
    await context.setOffline(true);
    await expect.poll(async () => (await snapshot(second)).online).toBe(false);
    await cart(page);
    await cart(second);
    await Promise.all([submit(page), submit(second)]);
    const firstState = await snapshot(page);
    const secondState = await snapshot(second);
    await screenshot(firstState.cart.length ? page : second, testInfo, 'simultaneous-last-unit');
    expect(await stored(page)).toHaveLength(1);
    expect(firstState.cart.length + secondState.cart.length).toBe(1);
    expect([firstState.error, secondState.error].filter(Boolean)).toHaveLength(1);
    expect(server.unexpectedWrites).toEqual([]);
});

test('F2 accepted sale survives catalog outage, removal attempts and reload', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    server.mode = 'accept';
    server.catalogStatus = 503;
    await cart(page);
    await submit(page);
    await expect.poll(async () => (await stored(page))[0]?.state).toBe('synced-awaiting-catalog');
    await cancelRetry(page);
    const queue = await openQueue(page);
    await screenshot(page, testInfo, 'accepted-catalog-outage');
    expect((await snapshot(page)).available).toBe(0);
    expect((await stored(page))[0].server_receipt).toBeTruthy();
    await expect(queue.getByRole('button', { name: 'Remove from queue', exact: true })).toHaveCount(0);
    // Invoke the former action directly as an additional guard against stale UI.
    await page.locator(root).evaluate(async (element) => {
        const state = window.Alpine.$data(element);
        window.confirm = () => true;
        if (state.discardQueuedSale) await state.discardQueuedSale(state.outbox[0]);
    });
    expect(await stored(page)).toHaveLength(1);
    const removalError = await page.evaluate(async () => {
        const database = await import('/__recovery-db.js');
        const state = window.Alpine.$data(document.querySelector('[x-data^="posSystem"]'));
        try {
            await database.removeOfflineSale(state.ownerKey, state.outbox[0].client_operation_id);
            return null;
        } catch (error) {
            return error.message;
        }
    });
    expect(removalError).toMatch(/cannot be removed|accepted sale/i);
    const acceptedOutbox = await stored(page);
    expect(acceptedOutbox).toHaveLength(1);
    expect(acceptedOutbox[0].state).toBe('synced-awaiting-catalog');
    expect(acceptedOutbox[0].server_receipt.client_operation_id).toBe(acceptedOutbox[0].client_operation_id);
    expect((await snapshot(page)).available).toBe(0);
    const failedCatalog = page.waitForResponse((response) => response.url().endsWith('/sales/offline-catalog') && response.status() === 503);
    await page.reload();
    await failedCatalog;
    await expect.poll(() => snapshot(page)).toMatchObject({
        ready: true,
        syncing: false,
        syncState: 'awaiting-catalog',
        retryScheduled: true,
        outbox: [{ state: 'synced-awaiting-catalog' }],
        available: 0,
    });
    expect(await stored(page)).toEqual(acceptedOutbox);
    await cancelRetry(page);
    expect((await snapshot(page)).message).toMatch(/Sale accepted.*catalog refresh/i);
    server.stock = 0;
    server.catalogStatus = 200;
    const reopened = await openQueue(page);
    await reopened.getByRole('button', { name: 'Refresh catalog', exact: true }).click();
    await expect.poll(async () => (await stored(page)).length).toBe(0);
    expect((await snapshot(page)).available).toBe(0);
    expect(server.requests).toHaveLength(1);
    expect(server.unexpectedWrites).toEqual([]);
});

for (const failure of ['review', 'blocked']) {
    test(`F3 ${failure} head retries unchanged after repair, then drains later sales`, async ({ page, context }, testInfo) => {
        const server = await harness(context, { stock: 3 });
        await ready(page);
        await context.setOffline(true);
        await expect.poll(async () => (await snapshot(page)).online).toBe(false);
        await cart(page);
        await submit(page);
        await cart(page);
        await submit(page);
        const original = await stored(page);
        expect(original).toHaveLength(2);
        server.mode = failure;
        await context.setOffline(false);
        await expect.poll(async () => (await stored(page))[0]?.state).toBe(failure);
        const queue = await openQueue(page);
        await queue.locator('summary').first().click();
        await screenshot(page, testInfo, `${failure}-saved-details`);
        const details = queue.locator('details').first();
        await expect(details.getByText(name, { exact: true })).toBeVisible();
        await expect(details).toContainText(original[0].client_operation_id);
        await expect(details).toContainText(original[0].created_at_local);
        await expect(details).toContainText('Quantity 1 × ₱10.00 = ₱10.00');
        await expect(details).toContainText('Cash received₱20.00');
        await expect(details).toContainText('Change₱10.00');
        const savedOperations = (await snapshot(page)).outbox;
        const exported = await exportedSale(page, queue.getByRole('button', { name: 'Backup saved data (JSON)', exact: true }));
        expect(exported.filename).toBe(`saved-sales-${exported.data.exported_at.slice(0, 10)}.json`);
        expect(exported.data.export_version).toBe(2);
        expect(exported.data.exported_at).toEqual(expect.any(String));
        expect(exported.data.owner_key).toBe(original[0].owner_key);
        expect(exported.data.saved_operations).toEqual(savedOperations);
        const csv = await exportedCsv(page, queue.getByRole('button', { name: 'Export saved sales (CSV)', exact: true }));
        expect(csv.filename).toMatch(/^saved-sales-export-\d{4}-\d{2}-\d{2}\.csv$/);
        expect(csv.text.startsWith('\uFEFF')).toBe(true);
        expect(csv.text).toContain('"Saved sale ID","Checkout time (Asia/Manila)","Sync status","Customer","Items","Units","Estimated subtotal (PHP)"');
        expect(csv.text).toContain('"Cash received (PHP)","Estimated change (PHP)","Server order reference","Last issue"\r\n');
        expect(csv.text).toContain(`${failure} — `);
        expect(csv.text).toContain('pending — saved on this device');
        expect(csv.text).toContain(name);
        expect(csv.text).toContain('10.00');
        for (const operation of savedOperations) {
            expect(csv.text.split(operation.client_operation_id)).toHaveLength(2);
        }
        expect((await snapshot(page)).outbox).toEqual(savedOperations);
        expect(server.requests).toHaveLength(1);
        expect((await stored(page))[1].state).toBe('pending');
        const firstPayload = server.requests[0];
        await page.reload();
        await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
        expect((await stored(page))[0].client_operation_id).toBe(original[0].client_operation_id);
        expect(server.requests).toHaveLength(1);
        server.mode = 'accept';
        server.stock = 1;
        const reopened = await openQueue(page);
        await reopened.getByRole('button', { name: 'Check and retry', exact: true }).first().click();
        await expect.poll(async () => (await stored(page)).length).toBe(0);
        expect(server.requests).toHaveLength(3);
        expect(server.requests[1]).toEqual(firstPayload);
        expect(server.requests[2].client_operation_id).toBe(original[1].client_operation_id);
        expect(server.requests[2].occurred_at).toBe(original[1].created_at_local);
        expect(server.accepted.size).toBe(2);
        await screenshot(page, testInfo, `${failure}-recovered`);
        expect(server.unexpectedWrites).toEqual([]);
    });
}

test('F2 delayed catalog in one tab cannot overwrite stock after another tab syncs', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    const second = await context.newPage();
    await ready(second);
    await cart(page);
    await submit(page);
    await expect.poll(async () => (await stored(page))[0]?.attempts).toBe(1);
    await cancelRetry(page);
    await cancelRetry(second);
    await expect.poll(async () => (await snapshot(page)).syncing).toBe(false);
    await expect.poll(async () => (await snapshot(second)).syncing).toBe(false);
    server.requests.length = 0;
    let releaseCatalog;
    let catalogHeld = false;
    const release = new Promise((resolve) => { releaseCatalog = resolve; });
    server.catalogHandler = async (route) => {
        if (catalogHeld) return false;
        catalogHeld = true;
        await release;
        await route.fulfill({ status: 200, json: {
            data: [{ id: 999001, name, sku: 'SAFE-RECOVERY', price: '10.00', uom: 'piece', identity_version: identityVersion, stock: 1, stock_deliveries: [{ id: 1, remaining_quantity: 1 }] }],
            meta: { version: 'delayed-before-acceptance', tax_basis_points: 0 },
        } });
        return true;
    };
    const refreshing = page.locator(root).evaluate((element) => window.Alpine.$data(element).refreshCatalog());
    await expect.poll(() => catalogHeld).toBe(true);
    server.mode = 'accept';
    server.stock = 0;
    const syncing = second.locator(root).evaluate((element) => window.Alpine.$data(element).syncQueue());
    try {
        await expect.poll(() => second.evaluate(async () => {
            const locks = await navigator.locks.query();
            return locks.pending.some(({ name }) => name.startsWith('magjp-pos-sync:'));
        })).toBe(true);
        expect(server.requests).toHaveLength(0);
        expect((await stored(page))[0].state).toBe('pending');
    } finally {
        releaseCatalog();
        await refreshing;
    }
    await syncing;
    await expect.poll(async () => (await stored(page)).length).toBe(0);
    await expect.poll(async () => (await snapshot(page)).available).toBe(0);
    expect((await snapshot(second)).available).toBe(0);
    expect(server.requests).toHaveLength(1);
    await screenshot(second, testInfo, 'catalog-sync-shared-lock');
    expect(server.unexpectedWrites).toEqual([]);
});

test('F3 built offline shell shows and exports retained review details', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    server.mode = 'review';
    await cart(page);
    await submit(page);
    await expect.poll(async () => (await stored(page))[0]?.state).toBe('review');
    const original = (await snapshot(page)).outbox[0];
    const ownerKey = await page.locator(root).evaluate((element) => window.Alpine.$data(element).ownerKey);
    // Load the built shell directly; this checks its UI, separately from the PWA fallback gate.
    await page.goto(tenantPath('/build/offline-pos.html'));
    await expect(page.locator('#offline-pos-root')).toBeVisible();
    await expect.poll(async () => (await snapshot(page)).ready).toBe(true);
    await context.setOffline(true);
    await expect.poll(async () => (await snapshot(page)).online).toBe(false);
    const section = page.getByRole('region', { name: 'Sales saved on this device' });
    await section.locator('summary').click();
    await expect(section.getByText(name, { exact: true })).toBeVisible();
    await expect(section).toContainText(original.client_operation_id);
    await expect(section).toContainText('Quantity 1 × ₱10.00 = ₱10.00');
    await expect(section.getByRole('button', { name: /Remove|retry/i })).toHaveCount(0);
    const exported = await exportedSale(page, section.getByRole('button', { name: 'Backup saved data (JSON)', exact: true }));
    expect(exported.filename).toBe(`saved-sales-${exported.data.exported_at.slice(0, 10)}.json`);
    expect(exported.data.export_version).toBe(2);
    expect(exported.data.owner_key).toBe(ownerKey);
    expect(exported.data.saved_operations).toEqual([original]);
    const csv = await exportedCsv(page, section.getByRole('button', { name: 'Export saved sales (CSV)', exact: true }));
    expect(csv.filename).toMatch(/^saved-sales-export-\d{4}-\d{2}-\d{2}\.csv$/);
    expect(csv.text.startsWith('\uFEFF')).toBe(true);
    expect(csv.text).toContain('"Saved sale ID","Checkout time (Asia/Manila)","Sync status"');
    expect(csv.text).toContain(original.client_operation_id);
    expect(csv.text).toContain('review — requires review');
    expect(csv.text).toContain(name);
    expect((await snapshot(page)).outbox).toEqual([original]);
    expect(await stored(page)).toHaveLength(1);
    expect((await snapshot(page)).available).toBe(0);
    expect(server.requests).toHaveLength(1);
    await screenshot(page, testInfo, 'offline-shell-review-export');
    expect(server.unexpectedWrites).toEqual([]);
});

test('F2 lost acceptance response remains reserved and replays the original operation', async ({ page, context }, testInfo) => {
    const server = await harness(context);
    await ready(page);
    server.mode = 'lost';
    await cart(page);
    await submit(page);
    await expect.poll(async () => (await stored(page))[0]?.attempts).toBe(1);
    await cancelRetry(page);
    const original = server.requests[0];
    const queue = await openQueue(page);
    await screenshot(page, testInfo, 'lost-response-reserved');
    await expect(queue.getByRole('button', { name: 'Remove from queue', exact: true })).toHaveCount(0);
    expect((await snapshot(page)).available).toBe(0);
    server.mode = 'accept';
    server.stock = 0;
    await queue.getByRole('button', { name: /^(Retry sync|Check and retry)$/ }).click();
    await expect.poll(async () => (await stored(page)).length).toBe(0);
    expect(server.requests).toHaveLength(2);
    expect(server.requests[1]).toEqual(original);
    expect(server.accepted.size).toBe(1);
    expect((await snapshot(page)).available).toBe(0);
    expect(server.unexpectedWrites).toEqual([]);
});
