import { test, expect } from '@playwright/test';
import { authState, tenantPath } from '../support/environment.js';

const root = '[x-data^="posSystem"]';
const itemName = 'Synthetic receipt item';
const reference = 'ORD-20261021-0D6B01';
const saleId = 880001;

test.use({ storageState: process.env.BROWSER_DELIVERY_AUTH ?? authState('shop_admin') });

async function state(page) {
    return page.locator(root).evaluate((element) => {
        const pos = window.Alpine.$data(element);
        return {
            ready: pos.storageReady && !pos.catalogRefreshing && Boolean(pos.catalogVersion),
            queuedReference: pos.queuedReference,
            confirmedReceiptUrl: pos.confirmedReceiptUrl,
            confirmedReceiptReference: pos.confirmedReceiptReference,
            outbox: pos.outbox.map(({ client_operation_id, state }) => ({ client_operation_id, state })),
            syncing: pos.syncing,
        };
    });
}

async function setup(context) {
    const server = { mode: 'unavailable', catalogStatus: 200, requests: [], unexpectedWrites: [] };
    await context.route('**/*', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (pathname === '/sales/offline-catalog') {
            return route.fulfill({
                status: server.catalogStatus,
                json: server.catalogStatus === 200 ? {
                    data: [{ id: 999010, name: itemName, sku: 'RECEIPT-TEST', price: '10.00', uom: 'piece', identity_version: `v1:${'a'.repeat(64)}`, stock: 3, tracks_stock: true, tracks_expiry: false, stock_deliveries: [{ id: 1, remaining_quantity: 3 }], updated_at: '2026-10-21T00:00:00Z' }],
                    meta: { version: 'synthetic-receipt-catalog', tax_basis_points: 0, generated_at: new Date().toISOString() },
                } : { message: 'Synthetic catalog outage' },
            });
        }
        if (pathname === '/sales/offline-sync' && request.method() === 'POST') {
            const payload = request.postDataJSON();
            server.requests.push(payload);
            if (server.mode === 'review') {
                return route.fulfill({ status: 409, json: { code: 'sale_conflict', message: 'Synthetic stock conflict', conflicts: [{ type: 'insufficient_stock', product_id: 999010, available_stock: 0 }] } });
            }
            if (server.mode === 'accept') {
                return route.fulfill({ status: 201, json: { data: { client_operation_id: payload.client_operation_id, sale_id: saleId, order_reference: reference, replayed: false } } });
            }
            return route.fulfill({ status: 503, headers: { 'Retry-After': '300' }, json: { message: 'Synthetic sync unavailable' } });
        }
        if (!['GET', 'HEAD'].includes(request.method())) {
            server.unexpectedWrites.push({ method: request.method(), pathname });
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    return server;
}

async function ready(page) {
    await page.goto(tenantPath('/sales/create'));
    await expect(page.getByRole('heading', { name: 'New sale', exact: true })).toBeVisible();
    await expect.poll(async () => (await state(page)).ready).toBe(true);
    await expect(page.getByRole('button', { name: new RegExp(itemName) })).toBeVisible();
}

async function checkout(page) {
    await page.getByRole('button', { name: new RegExp(itemName) }).click();
    await page.getByRole('button', { name: 'Suggest oldest received' }).click();
    await page.getByLabel('I checked these delivery quantities against the goods picked.').check();
    await page.getByLabel('Amount paid').fill('20.00');
    await page.getByRole('button', { name: /^(Save offline sale|Complete sale)$/ }).click();
    await page.locator('#decision-confirmation[open] [data-decision="yes"]').click();
    await expect.poll(async () => (await state(page)).queuedReference).not.toBe('');
    await expect.poll(async () => (await state(page)).syncing).toBe(false);
}

test('pending and conflicted sales expose no final receipt', async ({ context, page }) => {
    const server = await setup(context);
    await ready(page);
    await checkout(page);
    await expect.poll(async () => (await state(page)).outbox[0]?.state).toBe('pending');
    expect((await state(page)).confirmedReceiptUrl).toBe('');
    await expect(page.getByText('Cash sale saved on this device', { exact: true })).toBeVisible();
    await expect(page.locator('[x-show="confirmedReceiptUrl"] a')).toBeHidden();

    server.mode = 'review';
    await page.getByRole('button', { name: /Offline queue:/ }).click();
    await page.getByRole('dialog', { name: 'Offline sale queue' })
        .getByRole('button', { name: /^(Retry sync|Check and retry)$/ }).click();
    await expect.poll(async () => (await state(page)).outbox[0]?.state).toBe('review');
    expect((await state(page)).confirmedReceiptUrl).toBe('');
    await expect(page.locator('[x-show="confirmedReceiptUrl"] a')).toBeHidden();
    await expect(page.getByRole('dialog', { name: 'Offline sale queue' }).locator('a[x-show="online && receiptUrlForOperation(operation)"]')).toBeHidden();
    expect(server.requests).toHaveLength(2);
    expect(server.unexpectedWrites).toEqual([]);
});

test('matched server acceptance exposes stable receipt, retains queue link, then next checkout clears it', async ({ context, page }) => {
    const server = await setup(context);
    await ready(page);
    server.mode = 'accept';
    server.catalogStatus = 503;
    await checkout(page);

    const confirmed = await state(page);
    expect(confirmed.outbox[0]?.state).toBe('synced-awaiting-catalog');
    expect(confirmed.confirmedReceiptReference).toBe(reference);
    expect(confirmed.confirmedReceiptUrl).toBe(tenantPath(`/sales/${saleId}/receipt`));
    expect(server.requests[0].client_operation_id).toBe(confirmed.queuedReference);
    const receiptLink = page.getByRole('link', { name: 'View receipt / Print' });
    await expect(receiptLink).toBeVisible();
    await expect(receiptLink).toHaveAttribute('href', tenantPath(`/sales/${saleId}/receipt`));

    await page.getByRole('button', { name: /Offline queue:/ }).click();
    const queue = page.getByRole('dialog', { name: 'Offline sale queue' });
    await expect(queue.getByRole('link', { name: 'View receipt / Print' })).toHaveAttribute('href', tenantPath(`/sales/${saleId}/receipt`));
    await queue.getByRole('button', { name: 'Close offline queue', exact: true }).click();
    server.mode = 'unavailable';
    await checkout(page);
    expect((await state(page)).confirmedReceiptUrl).toBe('');
    await expect(page.getByText('Cash sale saved on this device', { exact: true })).toBeVisible();

    expect(server.unexpectedWrites).toEqual([]);
});
