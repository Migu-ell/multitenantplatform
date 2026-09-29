import { test, expect } from '@playwright/test';
import {
    authState,
    centralPath,
    tenantPath,
} from '../support/environment.js';
import { signIn } from '../support/auth.js';
import {
    assertAxeSeriousCritical,
    assertNoHorizontalOverflow,
    watchRuntime,
} from '../support/quality.js';

const posRootSelector = '[x-data^="posSystem"]';
const syncRoute = '**/sales/offline-sync';

function posRoot(page) {
    return page.locator(posRootSelector);
}

async function posSnapshot(page) {
    return posRoot(page).evaluate((element) => {
        const state = window.Alpine?.$data(element);

        if (!state) {
            return null;
        }

        return {
            online: state.online,
            catalogRefreshing: state.catalogRefreshing,
            catalogVersion: state.catalogVersion,
            cartLength: state.cart.length,
            queueCount: state.queueCount,
            pendingCount: state.pendingCount,
            reviewCount: state.reviewCount,
            syncState: state.syncState,
            syncMessage: state.syncMessage,
            queuedReference: state.queuedReference,
            products: state.products.map((product) => ({
                id: product.id,
                name: product.name,
                priceCents: product.priceCents,
                stock: product.stock,
            })),
            outbox: state.outbox.map((operation) => ({
                clientOperationId: operation.client_operation_id,
                state: operation.state,
                attempts: operation.attempts,
                reviewCode: operation.review_code,
                conflicts: operation.conflicts ?? [],
            })),
        };
    });
}

async function waitForPosReady(page) {
    await page.goto(tenantPath('/sales/create'));
    await expect(
        page.getByRole('heading', { name: 'New sale', exact: true }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            const state = await posSnapshot(page);

            return Boolean(
                state
                && state.online
                && !state.catalogRefreshing
                && state.catalogVersion,
            );
        })
        .toBe(true);
}

async function setOffline(page) {
    await page.context().setOffline(true);
    await expect
        .poll(async () => (await posSnapshot(page))?.online)
        .toBe(false);
    await expect(page.getByText('Offline', { exact: true })).toBeVisible();
}

async function queueCashSale(page, productName) {
    const initialState = await posSnapshot(page);
    const product = initialState.products.find(({ name }) => name === productName);
    const expectedQueueCount = initialState.queueCount + 1;

    expect(product, `Missing fixture product: ${productName}`).toBeTruthy();
    expect(product.stock).toBeGreaterThan(0);

    await page
        .getByRole('button', { name: new RegExp(productName) })
        .click();
    await page.getByLabel('Amount paid').fill('5000.00');
    await page
        .getByRole('button', { name: 'Save offline sale', exact: true })
        .click();

    await expect(
        page.getByText('Cash sale saved on this device', { exact: true }),
    ).toBeVisible();
    await expect
        .poll(async () => (await posSnapshot(page))?.queueCount)
        .toBe(expectedQueueCount);

    const queuedState = await posSnapshot(page);
    const queuedOperation = queuedState.outbox.find(({ clientOperationId }) => (
        clientOperationId === queuedState.queuedReference
    ));

    expect(queuedState.cartLength).toBe(0);
    expect(queuedState.outbox).toHaveLength(expectedQueueCount);
    expect(queuedOperation).toMatchObject({ state: 'pending' });

    return {
        operationId: queuedOperation.clientOperationId,
        product,
    };
}

async function waitForStock(page, productId, expectedStock) {
    await expect
        .poll(async () => {
            const state = await posSnapshot(page);

            return state.products.find(({ id }) => id === productId)?.stock;
        })
        .toBe(expectedStock);
}

async function readOfflineDatabase(page) {
    return page.evaluate(async () => {
        const databases = await window.indexedDB.databases();
        const name = databases
            .map((database) => database.name)
            .find((databaseName) => databaseName === 'magjp-pos-offline');

        if (!name) {
            return null;
        }

        const database = await new Promise((resolve, reject) => {
            const request = window.indexedDB.open(name);
            request.addEventListener('success', () => resolve(request.result), { once: true });
            request.addEventListener('error', () => reject(request.error), { once: true });
        });
        const transaction = database.transaction(['catalog', 'meta', 'outbox'], 'readonly');
        const completed = new Promise((resolve, reject) => {
            transaction.addEventListener('complete', resolve, { once: true });
            transaction.addEventListener('abort', () => reject(transaction.error), { once: true });
            transaction.addEventListener('error', () => reject(transaction.error), { once: true });
        });
        const readAll = (store) => new Promise((resolve, reject) => {
            const request = transaction.objectStore(store).getAll();
            request.addEventListener('success', () => resolve(request.result), { once: true });
            request.addEventListener('error', () => reject(request.error), { once: true });
        });
        const [catalog, meta, outbox] = await Promise.all([
            readAll('catalog'),
            readAll('meta'),
            readAll('outbox'),
            completed,
        ]);

        database.close();

        return { catalog, meta, outbox };
    });
}

test.describe('offline POS release gate', () => {
    test.use({ storageState: authState('cashier') });

    test.beforeEach(async ({}, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'Stateful offline checkout runs once in the desktop project.',
        );
    });

    test('is installable and activates the tenant-scoped service worker', async ({
        page,
    }) => {
        const runtime = watchRuntime(page);

        await waitForPosReady(page);
        await assertNoHorizontalOverflow(page);

        const serviceWorker = await page.evaluate(async () => {
            const registration = await navigator.serviceWorker.ready;
            const worker = registration.active
                || registration.waiting
                || registration.installing;

            return {
                secureContext: window.isSecureContext,
                scope: registration.scope,
                state: worker?.state ?? null,
            };
        });

        expect(serviceWorker).toEqual({
            secureContext: true,
            scope: tenantPath('/'),
            state: 'activated',
        });

        await page.reload();
        await expect
            .poll(() => page.evaluate(() => Boolean(navigator.serviceWorker.controller)))
            .toBe(true);

        const storedCatalog = await readOfflineDatabase(page);
        expect(storedCatalog?.catalog).toEqual(expect.arrayContaining([
            expect.objectContaining({ name: 'Universal phone screen' }),
            expect.objectContaining({ name: 'USB-C charging cable' }),
        ]));

        const session = await page.context().newCDPSession(page);

        try {
            await session.send('Page.enable');
            const appManifest = await session.send('Page.getAppManifest');
            const installability = await session.send(
                'Page.getInstallabilityErrors',
            );
            const manifest = JSON.parse(appManifest.data);

            expect(appManifest.errors ?? []).toEqual([]);
            expect(manifest).toMatchObject({
                id: '/sales/create',
                start_url: '/sales/create',
                scope: '/',
                display: 'standalone',
                orientation: 'landscape',
            });
            expect(installability.installabilityErrors).toEqual([]);
        } finally {
            await session.detach();
        }

        const cachedPaths = await page.evaluate(async () => {
            const cacheNames = await window.caches.keys();
            const entries = await Promise.all(cacheNames.map(async (cacheName) => {
                const requests = await (await window.caches.open(cacheName)).keys();

                return requests.map((request) => new URL(request.url).pathname);
            }));

            return entries.flat();
        });

        expect(cachedPaths).not.toEqual([]);
        expect(cachedPaths.every((pathname) => (
            /^\/(?:offline\.html|manifest\.webmanifest|icons\/magjp\.svg|build\/assets\/)/.test(pathname)
        ))).toBe(true);

        await assertAxeSeriousCritical(page);
        runtime.assert();
    });

    test('keeps the cart until IndexedDB persists an offline cash sale', async ({
        page,
    }) => {
        const runtime = watchRuntime(page);

        await waitForPosReady(page);
        await setOffline(page);
        await assertNoHorizontalOverflow(page);
        const offlineSyncRequests = [];
        page.on('request', (request) => {
            if (request.url().endsWith('/sales/offline-sync')) {
                offlineSyncRequests.push(request);
            }
        });
        await page
            .getByRole('button', { name: /USB-C charging cable/ })
            .click();
        await page.getByLabel('Amount paid').fill('5000.00');

        await page.evaluate(() => {
            window.__magjpOriginalIdbAdd = IDBObjectStore.prototype.add;
            IDBObjectStore.prototype.add = function (...parameters) {
                if (this.name === 'outbox') {
                    throw new DOMException(
                        'Injected offline persistence failure.',
                        'AbortError',
                    );
                }

                return window.__magjpOriginalIdbAdd.apply(this, parameters);
            };
        });

        await page
            .getByRole('button', { name: 'Save offline sale', exact: true })
            .click();
        await expect(
            page.getByText(
                'This sale could not be saved on the device. Keep the cart open and try again.',
                { exact: true },
            ),
        ).toBeVisible();

        let state = await posSnapshot(page);

        expect(state.cartLength).toBe(1);
        expect(state.queueCount).toBe(0);
        expect(offlineSyncRequests).toEqual([]);

        await page.evaluate(() => {
            IDBObjectStore.prototype.add = window.__magjpOriginalIdbAdd;
            delete window.__magjpOriginalIdbAdd;
        });

        await page
            .getByRole('button', { name: 'Save offline sale', exact: true })
            .click();
        await expect
            .poll(async () => (await posSnapshot(page))?.queueCount)
            .toBe(1);

        state = await posSnapshot(page);
        expect(state.cartLength).toBe(0);
        expect(state.outbox).toHaveLength(1);
        expect(state.outbox[0].state).toBe('pending');

        await page
            .getByRole('button', { name: /Offline queue: 1 pending/ })
            .click();
        await expect(
            page.getByRole('dialog', { name: 'Offline sale queue' }),
        ).toBeVisible();
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        runtime.assert();
    });

    test('syncs a queued sale with 201 when the connection returns', async ({
        page,
    }) => {
        const runtime = watchRuntime(page);

        await waitForPosReady(page);
        await setOffline(page);
        const queued = await queueCashSale(page, 'USB-C charging cable');
        const responsePromise = page.waitForResponse((response) => (
            response.url().endsWith('/sales/offline-sync')
            && response.request().method() === 'POST'
        ));

        await page.context().setOffline(false);

        const response = await responsePromise;
        const payload = await response.json();

        expect(response.status()).toBe(201);
        expect(payload.data).toMatchObject({
            client_operation_id: queued.operationId,
            replayed: false,
        });
        await expect
            .poll(async () => (await posSnapshot(page))?.queueCount)
            .toBe(0);
        await waitForStock(page, queued.product.id, queued.product.stock - 1);
        await expect(
            page.getByText('1 queued sale synced.', { exact: true }),
        ).toBeVisible();

        runtime.assert();
    });

    test('persists an online cash operation before a failed sync attempt', async ({
        page,
    }) => {
        const runtime = watchRuntime(page, {
            expectedConsoleErrors: [/Failed to load resource: net::ERR_FAILED/],
        });

        await waitForPosReady(page);
        let attemptedPayload = null;
        let persistedBeforeRequest = false;

        await page.route(syncRoute, async (route) => {
            attemptedPayload = route.request().postDataJSON();
            persistedBeforeRequest = await page.evaluate(async (operationId) => {
                const database = await new Promise((resolve, reject) => {
                    const request = indexedDB.open('magjp-pos-offline');
                    request.addEventListener('success', () => resolve(request.result), { once: true });
                    request.addEventListener('error', () => reject(request.error), { once: true });
                });
                const transaction = database.transaction('outbox', 'readonly');
                const record = await new Promise((resolve, reject) => {
                    const request = transaction.objectStore('outbox').get(operationId);
                    request.addEventListener('success', () => resolve(request.result), { once: true });
                    request.addEventListener('error', () => reject(request.error), { once: true });
                });
                database.close();

                return record?.client_operation_id === operationId
                    && record?.state === 'pending';
            }, attemptedPayload.client_operation_id);
            await route.abort('failed');
        });

        await page
            .getByRole('button', { name: /USB-C charging cable/ })
            .click();
        await page.getByLabel('Amount paid').fill('5000.00');
        await page
            .getByRole('button', { name: 'Complete sale', exact: true })
            .click();

        await expect
            .poll(async () => (await posSnapshot(page))?.syncState)
            .toBe('transient');

        const state = await posSnapshot(page);

        expect(state.online).toBe(true);
        expect(persistedBeforeRequest).toBe(true);
        expect(attemptedPayload.client_operation_id).toBe(
            state.outbox[0].clientOperationId,
        );
        expect(state.outbox[0]).toMatchObject({
            state: 'pending',
            attempts: 1,
        });
        expect(state.cartLength).toBe(0);

        runtime.assert();
    });

    test('replays the same committed operation after its first response is lost', async ({
        page,
    }) => {
        const runtime = watchRuntime(page, {
            expectedConsoleErrors: [/Failed to load resource: net::ERR_FAILED/],
        });

        await waitForPosReady(page);
        await setOffline(page);
        const queued = await queueCashSale(page, 'Universal phone screen');
        let committedResponse = null;

        const dropCommittedResponse = async (route) => {
            const upstreamUrl = new URL(route.request().url());
            upstreamUrl.hostname = '127.0.0.1';
            const response = await route.fetch({
                url: upstreamUrl.toString(),
                headers: {
                    ...route.request().headers(),
                    host: 'browser-e2e.localhost',
                },
            });

            committedResponse = {
                status: response.status(),
                payload: await response.json(),
            };
            await route.abort('failed');
        };

        await page.route(syncRoute, dropCommittedResponse);
        await page.context().setOffline(false);
        await expect
            .poll(() => committedResponse?.status ?? null)
            .toBe(201);
        await expect
            .poll(async () => (await posSnapshot(page))?.syncState)
            .toBe('transient');

        expect(committedResponse.payload.data).toMatchObject({
            client_operation_id: queued.operationId,
            replayed: false,
        });
        expect((await posSnapshot(page)).outbox[0]).toMatchObject({
            clientOperationId: queued.operationId,
            state: 'pending',
            attempts: 1,
        });

        await page.unroute(syncRoute, dropCommittedResponse);
        const replayResponsePromise = page.waitForResponse((response) => (
            response.url().endsWith('/sales/offline-sync')
            && response.request().method() === 'POST'
        ));

        await page
            .getByRole('button', { name: 'Sync now', exact: true })
            .click();

        const replayResponse = await replayResponsePromise;
        const replayPayload = await replayResponse.json();

        expect(replayResponse.status()).toBe(200);
        expect(replayPayload.data).toMatchObject({
            client_operation_id: queued.operationId,
            sale_id: committedResponse.payload.data.sale_id,
            replayed: true,
        });
        await expect
            .poll(async () => (await posSnapshot(page))?.queueCount)
            .toBe(0);
        await waitForStock(page, queued.product.id, queued.product.stock - 1);

        runtime.assert();
    });

    test('keeps a server conflict in review without a partial sale', async ({
        browser,
        page,
    }) => {
        const runtime = watchRuntime(page, {
            expectedConsoleErrors: [
                /Failed to load resource: the server responded with a status of 409 \(Conflict\)/,
            ],
        });

        await waitForPosReady(page);
        await setOffline(page);
        const queued = await queueCashSale(page, 'Replacement battery');
        const secondQueued = await queueCashSale(page, 'Universal phone screen');
        const changedPrice = ((queued.product.priceCents + 100) / 100).toFixed(2);
        const adminContext = await browser.newContext({
            storageState: authState('shop_admin'),
            viewport: { width: 1440, height: 900 },
            colorScheme: 'light',
            locale: 'en-PH',
            timezoneId: 'Asia/Manila',
        });

        try {
            const adminPage = await adminContext.newPage();

            await adminPage.goto(tenantPath(`/products/${queued.product.id}/edit`));
            await adminPage.getByLabel('Price (₱)').fill(changedPrice);
            await adminPage
                .getByRole('button', { name: 'Update Product', exact: false })
                .click();
            await expect(adminPage).toHaveURL(/\/products$/);
        } finally {
            await adminContext.close();
        }

        const responsePromise = page.waitForResponse((response) => (
            response.url().endsWith('/sales/offline-sync')
            && response.request().method() === 'POST'
        ));
        await page.context().setOffline(false);

        const response = await responsePromise;
        const payload = await response.json();

        expect(response.status()).toBe(409);
        expect(payload).toMatchObject({
            code: 'sale_conflict',
            client_operation_id: queued.operationId,
        });
        expect(payload.conflicts).toEqual(
            expect.arrayContaining([
                expect.objectContaining({
                    type: 'price_changed',
                    product_id: queued.product.id,
                }),
            ]),
        );
        await expect
            .poll(async () => (await posSnapshot(page))?.reviewCount)
            .toBe(1);

        const state = await posSnapshot(page);
        expect(state.outbox).toEqual([
            expect.objectContaining({
                clientOperationId: queued.operationId,
                state: 'review',
                reviewCode: 'sale_conflict',
            }),
            expect.objectContaining({
                clientOperationId: secondQueued.operationId,
                state: 'pending',
                attempts: 0,
            }),
        ]);

        await page
            .getByRole('button', { name: /Offline queue: 1 pending, 1 need review/ })
            .click();
        const queue = page.getByRole('dialog', { name: 'Offline sale queue' });

        await expect(queue).toBeVisible();
        await expect(queue.getByText('Needs review', { exact: true })).toBeVisible();
        await expect(queue.getByText(/price changed after this sale was saved/)).toBeVisible();
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        runtime.assert();
    });

    test('purges a previous account’s catalog and queue before a new owner can use this device', async ({
        page,
    }) => {
        const runtime = watchRuntime(page, {
            expectedConsoleErrors: [
                /Failed to load resource: the server responded with a status of 401 \(Unauthorized\)/,
            ],
        });

        await waitForPosReady(page);
        await setOffline(page);
        await queueCashSale(page, 'Replacement battery');
        await page.context().clearCookies();
        await page.context().setOffline(false);
        await signIn(page, 'shop_admin');
        await waitForPosReady(page);

        const currentOwner = await page
            .locator('[data-offline-owner-key]')
            .getAttribute('data-offline-owner-key');
        const database = await readOfflineDatabase(page);

        expect(currentOwner).toMatch(/^[a-f0-9]{64}$/);
        expect(database?.outbox).toEqual([]);
        expect(database?.catalog).toEqual(expect.arrayContaining([
            expect.objectContaining({ owner_key: currentOwner }),
        ]));
        expect(database?.meta).toEqual(expect.arrayContaining([
            expect.objectContaining({ key: 'owner', owner_key: currentOwner }),
        ]));
        runtime.assert();
    });

    test('blocks logout with queued work and purges device data after it is cleared', async ({
        page,
    }) => {
        const runtime = watchRuntime(page);

        // This test ends its session; keep the shared storage state valid for later tests.
        await page.context().clearCookies();
        await signIn(page, 'cashier');

        await waitForPosReady(page);
        await setOffline(page);
        await queueCashSale(page, 'Replacement battery');
        await page
            .getByRole('button', { name: /Logout/ })
            .first()
            .click();

        await expect(page).toHaveURL(tenantPath('/sales/create'));
        const queue = page.getByRole('dialog', { name: 'Offline sale queue' });

        await expect(queue).toBeVisible();
        await expect(
            queue.getByText(/Log out stays blocked until every entry is synced or removed/),
        ).toBeVisible();
        await expect(
            page.getByText('Resolve every queued sale before logging out.', {
                exact: true,
            }),
        ).toBeVisible();
        await assertAxeSeriousCritical(page);

        page.once('dialog', (dialog) => dialog.accept());
        await queue
            .getByRole('button', { name: 'Remove from queue', exact: true })
            .click();
        await expect
            .poll(async () => (await posSnapshot(page))?.queueCount)
            .toBe(0);
        await queue
            .getByRole('button', { name: 'Close offline queue', exact: true })
            .click();

        await page.context().setOffline(false);
        await expect
            .poll(async () => (await posSnapshot(page))?.online)
            .toBe(true);
        const logoutResponsePromise = page.waitForResponse((response) => (
            response.url().endsWith('/logout')
            && response.request().method() === 'POST'
        ));
        await page
            .getByRole('button', { name: /Logout/ })
            .first()
            .click();
        const logoutResponse = await logoutResponsePromise;
        const logoutPayload = await logoutResponse.json();

        expect(logoutResponse.status()).toBe(200);
        expect(new URL(logoutPayload.redirect_to).toString()).toBe(centralPath('/'));
        await expect(page).toHaveURL(centralPath('/'));

        await page.goto(tenantPath('/login'));
        const remainingDeviceData = await page.evaluate(async () => ({
            caches: (await window.caches.keys()).filter((name) => (
                name.startsWith('magjp-pos-')
            )),
            databases: (await window.indexedDB.databases())
                .map(({ name }) => name)
                .filter((name) => name?.startsWith('magjp-pos-offline')),
        }));

        expect(remainingDeviceData).toEqual({ caches: [], databases: [] });
        runtime.assert();
    });
});

test.describe('shop administrator offline checkout', () => {
    test.use({ storageState: authState('shop_admin') });

    test('persists and syncs a cash sale made without a connection', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Stateful checkout runs once.');

        const runtime = watchRuntime(page);
        await waitForPosReady(page);
        await setOffline(page);
        const queued = await queueCashSale(page, 'Universal phone screen');
        const responsePromise = page.waitForResponse((response) => (
            response.url().endsWith('/sales/offline-sync')
            && response.request().method() === 'POST'
        ));

        await page.context().setOffline(false);

        const response = await responsePromise;
        expect(response.status()).toBe(201);
        expect((await response.json()).data).toMatchObject({
            client_operation_id: queued.operationId,
            replayed: false,
        });
        await expect
            .poll(async () => (await posSnapshot(page))?.queueCount)
            .toBe(0);
        await waitForStock(page, queued.product.id, queued.product.stock - 1);
        runtime.assert();
    });
});

for (const role of ['cashier', 'shop_admin']) {
    test.describe(`${role} online checkout`, () => {
        test.use({ storageState: authState(role) });

        test('completes a cash sale and updates stock', async ({ page }, testInfo) => {
            test.skip(testInfo.project.name !== 'desktop', 'Stateful checkout runs once.');

            const runtime = watchRuntime(page);
            await waitForPosReady(page);
            const initialState = await posSnapshot(page);
            const product = initialState.products.find(({ name }) => (
                name === 'Universal phone screen'
            ));
            expect(product?.stock).toBeGreaterThan(0);

            await page.getByRole('button', { name: /Universal phone screen/ }).click();
            await page.getByLabel('Amount paid').fill('5000.00');
            const responsePromise = page.waitForResponse((response) => (
                response.url().endsWith('/sales/offline-sync')
                && response.request().method() === 'POST'
            ));
            await page.getByRole('button', { name: 'Complete sale', exact: true }).click();

            const response = await responsePromise;
            expect(response.status()).toBe(201);
            expect((await response.json()).data).toMatchObject({ replayed: false });
            await expect
                .poll(async () => (await posSnapshot(page))?.cartLength)
                .toBe(0);
            await expect
                .poll(async () => (await posSnapshot(page))?.queueCount)
                .toBe(0);
            await waitForStock(page, product.id, product.stock - 1);
            runtime.assert();
        });
    });
}
