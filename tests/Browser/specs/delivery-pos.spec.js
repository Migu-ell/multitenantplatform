import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import AxeBuilder from '@axe-core/playwright';
import { authState, tenantPath } from '../support/environment.js';

const root = '[x-data^="posSystem"]';
const identity = 'v1:' + 'a'.repeat(64);
const product = { id: 999001, name: 'Synthetic delivery ink', sku: 'DELIVERY-TEST', price: '10.00', uom: 'piece', identity_version: identity, tracks_stock: true, tracks_expiry: true, stock: 23, stock_deliveries: [
    { id: 901, received_on: '2026-07-01', expires_on: '2099-01-01', lot_code: 'JULY', remaining_quantity: 3 },
    { id: 902, received_on: '2026-11-01', expires_on: '2099-02-01', lot_code: 'NOV', remaining_quantity: 20 },
] };
test.use({ storageState: process.env.BROWSER_DELIVERY_AUTH ?? authState('shop_admin') });

async function harness(context, catalogProduct = product) {
    const requests = [];
    const writes = [];
    const db = (await readFile('resources/js/offline-pos-db.js', 'utf8')).replace("'./delivery-picks'", "'/__delivery-picks.js'");
    const helper = await readFile('resources/js/delivery-picks.js', 'utf8');
    await context.route('**/*', async (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        if (path === '/__delivery-db.js') return route.fulfill({ contentType: 'application/javascript', body: db });
        if (path === '/__delivery-picks.js') return route.fulfill({ contentType: 'application/javascript', body: helper });
        if (path === '/sales/offline-catalog') return route.fulfill({ json: { data: [catalogProduct], meta: { version: 'delivery-test', tax_basis_points: 0, generated_at: new Date().toISOString() } } });
        if (path === '/sales/offline-sync') {
            requests.push(request.postDataJSON());
            return route.fulfill({ status: 409, json: { code: 'sale_conflict', message: 'Delivery #901 was used by another device. Keep the actual picks for manager review.', conflicts: [{ type: 'delivery_stock_changed', product_id: product.id, delivery_id: 901, message: 'Selected delivery exhausted. Original picks retained.' }] } });
        }
        if (!['GET', 'HEAD'].includes(request.method())) { writes.push(path); return route.abort('blockedbyclient'); }
        return route.continue();
    });
    return { requests, writes };
}

async function ready(page) {
    await page.goto(tenantPath('/sales/create'));
    await expect.poll(() => page.locator(root).evaluate((el) => { const s = Alpine.$data(el); return s.storageReady && !s.catalogRefreshing && s.products.some((p) => p.id === 999001); })).toBe(true);
}
async function prepare(page, quantity = 4) {
    await page.getByRole('button', { name: /Synthetic delivery ink/ }).click();
    await page.locator(root).evaluate((el, quantity) => { const s = Alpine.$data(el); s.setQuantity(999001, quantity); s.suggestPicks(s.cart[0]); s.amountPaid = '100.00'; }, quantity);
}
async function cart(page) { return page.locator(root).evaluate((el) => JSON.parse(JSON.stringify(Alpine.$data(el).cart))); }

test('split picks need physical confirmation and survive refresh', async ({ page, context }) => {
    const server = await harness(context);
    await ready(page);
    await prepare(page);
    await expect(page.getByLabel('I checked these delivery quantities against the goods picked.')).not.toBeChecked();
    expect((await cart(page))[0].delivery_allocations).toEqual([{ delivery_id: 901, quantity: 3 }, { delivery_id: 902, quantity: 1 }]);
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    await expect.poll(() => page.evaluate(async () => { const db = await import('/__delivery-db.js'); return (await db.readOfflineCart(Alpine.$data(document.querySelector('[x-data^="posSystem"]')).ownerKey))?.[0]?.deliveriesConfirmed; })).toBe(true);
    await page.reload();
    await expect.poll(async () => (await cart(page))[0]?.delivery_allocations).toEqual([{ delivery_id: 901, quantity: 3 }, { delivery_id: 902, quantity: 1 }]);
    expect(server.writes).toEqual([]);
});

test('conflict retry preserves exact delivery picks and quantities', async ({ page, context }) => {
    const server = await harness(context);
    await ready(page); await prepare(page);
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    await page.locator(root).evaluate(async (el) => { const s = Alpine.$data(el); await s.persistCashSale(); s.cancelScheduledRetry(); });
    await expect.poll(() => server.requests.length).toBeGreaterThan(0);
    const first = JSON.parse(JSON.stringify(server.requests[0]));
    await page.locator(root).evaluate(async (el) => { const s = Alpine.$data(el); const db = await import('/__delivery-db.js'); await db.retryOfflineSale(s.ownerKey, s.outbox[0].client_operation_id); await s.refreshOutbox(); await s.syncQueue(); s.cancelScheduledRetry(); });
    await expect.poll(() => server.requests.length).toBe(2);
    expect(server.requests[1]).toEqual(first);
    expect(first.cart_items[0].delivery_allocations).toEqual([{ delivery_id: 901, quantity: 3 }, { delivery_id: 902, quantity: 1 }]);
    expect(server.writes).toEqual([]);
});

test('atomic outbox blocks another tab picking the same remaining delivery', async ({ page, context }) => {
    const server = await harness(context);
    await ready(page);
    const result = await page.evaluate(async ({ identity }) => {
        const db = await import('/__delivery-db.js');
        const owner = Alpine.$data(document.querySelector('[x-data^="posSystem"]')).ownerKey;
        const sale = (id) => ({ client_operation_id: id, payment_method: 'cash', expected_tax_basis_points: 0, amount_paid: '30.00', discount: null, discount_type: 'amount', cart_items: [{ id: 999001, quantity: 3, expected_unit_price: '10.00', expected_identity_version: identity, delivery_allocations: [{ delivery_id: 901, quantity: 3 }] }] });
        const results = await Promise.allSettled([db.enqueueOfflineSale(owner, sale('11111111-1111-4111-8111-111111111111')), db.enqueueOfflineSale(owner, sale('22222222-2222-4222-8222-222222222222'))]);
        return results.map((r) => ({ status: r.status, message: r.reason?.message }));
    }, { identity });
    expect(result.filter((r) => r.status === 'fulfilled')).toHaveLength(1);
    expect(result.find((r) => r.status === 'rejected').message).toContain('Delivery #901');
    expect(server.writes).toEqual([]);
});

for (const width of [1440, 390]) {
    for (const surface of ['online', 'offline-shell']) {
        test('delivery quantity buttons support bounded split picks on ' + surface + ' at ' + width, async ({ page, context }, testInfo) => {
            await page.setViewportSize({ width, height: 1000 });
            const server = await harness(context);
            const pageErrors = [];
            page.on('pageerror', error => pageErrors.push(error.message));
            await ready(page);
            if (surface === 'offline-shell') {
                await page.goto(tenantPath('/build/offline-pos.html'));
                await expect(page.locator('#offline-pos-root')).toBeVisible();
                await expect.poll(() => page.locator(root).evaluate(element => Alpine.$data(element).storageReady)).toBe(true);
            }
            await page.getByRole('button', { name: /Synthetic delivery ink/ }).click();
            const increment = page.getByRole('button', { name: 'Increase quantity of Synthetic delivery ink', exact: true });
            for (let count = 1; count < 4; count += 1) await increment.click();
            const picked = id => page.getByLabel('Quantity picked from delivery ' + id + ' for Synthetic delivery ink', { exact: true });
            const increase = id => page.getByRole('button', { name: 'Increase quantity picked from delivery ' + id + ' for Synthetic delivery ink', exact: true });
            const decrease = id => page.getByRole('button', { name: 'Decrease quantity picked from delivery ' + id + ' for Synthetic delivery ink', exact: true });
            const confirmed = page.getByLabel('I checked these delivery quantities against the goods picked.');
            for (const id of [901, 902]) {
                await picked(id).fill('0');
                await picked(id).blur();
                await expect(decrease(id)).toBeDisabled();
            }
            await expect(confirmed).toBeDisabled();
            await increase(901).click();
            await expect(picked(901)).toHaveValue('1');
            await expect(decrease(901)).toBeEnabled();
            await increase(901).click();
            await increase(901).click();
            await expect(picked(901)).toHaveValue('3');
            await expect(increase(901)).toBeDisabled();
            await expect(confirmed).toBeDisabled();
            await increase(902).click();
            await expect(picked(902)).toHaveValue('1');
            await expect(confirmed).toBeEnabled();
            await confirmed.check();
            await decrease(901).click();
            await expect(picked(901)).toHaveValue('2');
            await expect(confirmed).not.toBeChecked();
            await expect(confirmed).toBeDisabled();
            await increase(901).click();
            await expect(confirmed).toBeEnabled();
            await expect(confirmed).not.toBeChecked();
            expect((await cart(page))[0].delivery_allocations).toEqual(expect.arrayContaining([
                { delivery_id: 901, quantity: 3 }, { delivery_id: 902, quantity: 1 },
            ]));
            expect((await cart(page))[0].delivery_allocations).toHaveLength(2);
            for (const button of [increase(901), decrease(901), increase(902), decrease(902)]) {
                const bounds = await button.boundingBox();
                expect(bounds.width).toBeGreaterThanOrEqual(44);
                expect(bounds.height).toBeGreaterThanOrEqual(44);
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            const scope = 'div[x-show="item.tracksStock"]';
            const violations = (await new AxeBuilder({ page }).include(scope).analyze()).violations;
            expect(violations.filter(({ impact }) => ['serious', 'critical'].includes(impact))).toEqual([]);
            await picked(901).scrollIntoViewIfNeeded();
            await page.screenshot({ path: testInfo.outputPath('delivery-buttons-' + surface + '-' + width + '.png') });
            expect(server.requests).toEqual([]);
            expect(server.writes).toEqual([]);
            expect(pageErrors).toEqual([]);
        });
    }
}

test('delivery buttons disable expired and exhausted batches', async ({ page, context }) => {
    const server = await harness(context, {
        ...product,
        stock_deliveries: [
            { ...product.stock_deliveries[0], expires_on: '2000-01-01' },
            { ...product.stock_deliveries[1], remaining_quantity: 0 },
            { ...product.stock_deliveries[1], id: 903 },
        ],
    });
    await ready(page);
    await page.getByRole('button', { name: /Synthetic delivery ink/ }).click();
    for (const id of [901, 902]) {
        await expect(page.getByRole('button', { name: 'Increase quantity picked from delivery ' + id + ' for Synthetic delivery ink', exact: true })).toBeDisabled();
        await expect(page.getByRole('button', { name: 'Decrease quantity picked from delivery ' + id + ' for Synthetic delivery ink', exact: true })).toBeDisabled();
        await expect(page.getByLabel('Quantity picked from delivery ' + id + ' for Synthetic delivery ink', { exact: true })).toBeDisabled();
    }
    expect(server.requests).toEqual([]);
    expect(server.writes).toEqual([]);
});
