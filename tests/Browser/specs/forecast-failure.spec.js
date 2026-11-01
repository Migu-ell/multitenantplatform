import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { authState, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

const shift = (value, days) => new Date(Date.parse(`${value}T12:00:00Z`) + days * 86400000).toISOString().slice(0, 10);
const actuals = target => Array.from({ length: 30 }, (_, index) => ({
    date: shift(target, index - 30), quantity: index % 6 === 0 ? 0 : index % 4 + 1,
}));
const product = (id, status = 'complete', range = true, target = '2026-10-16') => ({
    id, name: `Synthetic forecast item ${id}`, sku: `SYNTHETIC-${id}`,
    units_sold_30d: 62 - id, actuals: actuals(target), status,
    forecasts: status === 'complete' ? Array.from({ length: 7 }, (_, index) => ({
        date: shift(target, index), predicted_qty: id + .6,
        ...(range ? { lower_bound: 1, upper_bound: 7 } : {}),
    })) : [],
});
const batch = (status, products, target = '2026-10-16') => ({
    status, batch_id: 'synthetic-batch', status_url: '/analytics/forecast/synthetic-batch/status',
    target_date: target, history_end: shift(target, -1), forecast_end_date: shift(target, 6), horizon: 7,
    generated_at: `${target}T09:00:00+08:00`,
    progress: { total: products.length, completed: products.filter(item => item.status === 'complete').length, unavailable: products.filter(item => item.status === 'unavailable').length },
    products,
});

async function preview(browser, mobile) {
    const html = (await readFile('storage/framework/testing/forecast-next-preview.html', 'utf8'))
        .replaceAll('http://localhost:18084', new URL(tenantPath('/')).origin);
    const context = await browser.newContext({
        storageState: authState('shop_admin'),
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
        serviceWorkers: 'block',
    });
    return { context, html };
}

async function newPreviewPage(context) {
    const page = await context.newPage();
    await page.clock.setFixedTime(new Date('2026-10-16T01:00:00Z'));
    return page;
}

for (const mobile of [false, true]) {
    test(`batch shortlist, actual history and partial result (${mobile ? 'mobile' : 'desktop'})`, async ({ browser }, testInfo) => {
        const { context, html } = await preview(browser, mobile);
        let posts = 0, polls = 0;
        const unexpectedWrites = [];
        await context.route('**/*', async route => {
            const request = route.request();
            const path = new URL(request.url()).pathname;
            if (path === '/analytics' && request.method() === 'GET')
                return route.fulfill({ contentType: 'text/html', body: html });
            if (path === '/analytics/forecast' && request.method() === 'POST') {
                posts++;
                expect(request.postDataJSON()).toEqual({});
                return route.fulfill({ status: 202, json: batch('pending', []) });
            }
            if (path === '/analytics/forecast/synthetic-batch/status' && request.method() === 'GET') {
                polls++;
                return route.fulfill({ status: polls === 1 ? 202 : 200, json: polls === 1
                    ? batch('pending', [product(1), product(2, 'pending', false)])
                    : batch('complete', [product(1), product(2, 'unavailable', false)]) });
            }
            if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
                unexpectedWrites.push(path);
                return route.abort('blockedbyclient');
            }
            return route.continue();
        });
        const page = await newPreviewPage(context);
        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/analytics'));
        await expect(page.locator('#product-list')).toBeHidden();
        await page.getByRole('button', { name: 'Generate forecasts' }).click();
        await expect.poll(() => polls).toBeGreaterThanOrEqual(1);
        await expect(page.locator('#product-list button')).toHaveCount(2);
        await page.locator('#forecast-product-search').fill('SYNTHETIC-2');
        await expect(page.locator('#product-list button')).toHaveCount(1);
        await page.locator('#forecast-product-search').fill('');
        await expect(page.locator('#forecast-status')).toContainText('unavailable');
        expect(posts).toBe(1);
        const beforeSelect = polls;
        await page.locator('#product-list button').nth(1).click();
        await expect(page.locator('#tomorrow-forecast')).toHaveText('Estimate unavailable');
        await expect(page.locator('#history-summary')).toContainText('days with sales');
        await page.locator('#daily-data summary').click();
        await expect(page.locator('#daily-table-body tr')).toHaveCount(30);
        await page.locator('#history-chart').focus();
        await page.keyboard.press('Home');
        await expect(page.locator('#chart-day')).toContainText('16 Sep');
        await page.keyboard.press('ArrowRight');
        await expect(page.locator('#chart-day')).toContainText('17 Sep');
        expect(polls).toBe(beforeSelect);
        await page.locator('#product-list button').first().click();
        await expect(page.locator('#tomorrow-forecast')).toContainText('units expected');
        await expect(page.locator('#tomorrow-range')).toHaveText('Possible sales range: 1–7 units');
        await expect(page.locator('#forecast-target-label')).toContainText('Today');
        await expect(page.locator('#forecast-target-label')).toContainText('16 Oct');
        await expect(page.locator('#demand-forecasting')).not.toContainText(/Prophet|SARIMA|MAE|winner/i);
        if (mobile) await expect.poll(() => page.locator('aside').evaluate(node => node.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
        await page.screenshot({ path: testInfo.outputPath(mobile ? 'mobile.png' : 'desktop.png'), fullPage: true });
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        expect(unexpectedWrites).toEqual([]);
        runtime.assert();
        await context.close();
    });
}

test('empty shortlist and failed batch remain actionable', async ({ browser }) => {
    const { context, html } = await preview(browser, false);
    let posts = 0;
    await context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
        if (path === '/analytics/forecast' && request.method() === 'POST') {
            posts++;
            return posts === 1
                ? route.fulfill({ status: 422, json: { error: 'Forecasting is currently unavailable.' } })
                : route.fulfill({ status: 200, json: batch('complete', []) });
        }
        return route.continue();
    });
    const page = await newPreviewPage(context);
    await page.goto(tenantPath('/analytics'));
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.locator('#forecast-error')).toContainText('unavailable');
    await expect(page.getByRole('button', { name: 'Generate forecasts' })).toBeEnabled();
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.locator('#forecast-status')).toContainText('No eligible recent sellers');
    expect(posts).toBe(2);
    await context.close();
});

test('limits the display to ten and explains a missing range', async ({ browser }) => {
    const { context, html } = await preview(browser, false);
    let posts = 0;
    await context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
        if (path === '/analytics/forecast' && request.method() === 'POST') {
            posts++;
            return route.fulfill({ status: 200, json: batch('complete', Array.from({ length: 11 }, (_, index) => product(index + 1, 'complete', false))) });
        }
        return route.continue();
    });
    const page = await newPreviewPage(context);
    await page.goto(tenantPath('/analytics'));
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.locator('#product-list button')).toHaveCount(10);
    await expect(page.locator('#tomorrow-range')).toHaveText('Range unavailable');
    await page.locator('#product-list button').nth(9).click();
    await expect(page.locator('#selected-rank')).toHaveText('#10 recent seller');
    expect(posts).toBe(1);
    await context.close();
});

test('pauses hidden and offline polling without duplicate POSTs', async ({ browser }) => {
    const { context, html } = await preview(browser, false);
    let posts = 0, polls = 0;
    await context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
        if (path === '/analytics/forecast' && request.method() === 'POST') {
            posts++;
            return route.fulfill({ status: 202, json: batch('pending', []) });
        }
        if (path === '/analytics/forecast/synthetic-batch/status' && request.method() === 'GET') {
            polls++;
            return route.fulfill({ status: 200, json: batch('complete', [product(1)]) });
        }
        return route.continue();
    });
    const page = await newPreviewPage(context);
    await page.goto(tenantPath('/analytics'));
    await page.evaluate(() => Object.defineProperty(document, 'hidden', { configurable: true, get: () => true }));
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.getByRole('button', { name: 'Preparing forecasts…' })).toBeDisabled();
    await expect(page.locator('#forecast-status')).toContainText('paused');
    expect(posts).toBe(1);
    expect(polls).toBe(0);
    await page.evaluate(() => {
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
        Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => false });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await expect(page.locator('#forecast-status')).toContainText('Offline');
    expect(polls).toBe(0);
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => true });
        window.dispatchEvent(new Event('online'));
    });
    await expect.poll(() => polls).toBe(1);
    expect(posts).toBe(1);
    await context.close();
});

test('session expiry stops polling and stale handle can generate again', async ({ browser }) => {
    const { context, html } = await preview(browser, false);
    let posts = 0, polls = 0;
    await context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
        if (path === '/analytics/forecast' && request.method() === 'POST') {
            posts++;
            return route.fulfill({ status: 202, json: batch('pending', []) });
        }
        if (path === '/analytics/forecast/synthetic-batch/status' && request.method() === 'GET') {
            polls++;
            return route.fulfill({ status: 404, json: { error: 'Not found' } });
        }
        return route.continue();
    });
    const page = await newPreviewPage(context);
    await page.goto(tenantPath('/analytics'));
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.locator('#forecast-error')).toContainText('expired or the sales day changed');
    await expect(page.getByRole('button', { name: 'Generate forecasts' })).toBeEnabled();
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect.poll(() => posts).toBe(2);
    await context.close();

    const second = await preview(browser, false);
    await second.context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: second.html });
        if (path === '/analytics/forecast' && request.method() === 'POST') return route.fulfill({ status: 419, json: { error: 'Page expired' } });
        return route.continue();
    });
    const expiredPage = await newPreviewPage(second.context);
    await expiredPage.goto(tenantPath('/analytics'));
    await expiredPage.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(expiredPage.locator('#forecast-error')).toContainText('session ended');
    await expect(expiredPage.getByRole('button', { name: 'Sign in again' })).toBeDisabled();
    await second.context.close();
});

test('Manila midnight marks the displayed estimate as dated and allows a fresh batch', async ({ browser }) => {
    const { context, html } = await preview(browser, false);
    let posts = 0;
    await context.route('**/*', route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/analytics' && request.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
        if (path === '/analytics/forecast' && request.method() === 'POST') {
            posts++;
            const target = posts === 1 ? '2026-10-16' : '2026-10-17';
            return route.fulfill({ status: 200, json: batch('complete', [product(1, 'complete', true, target)], target) });
        }
        return route.continue();
    });
    const page = await context.newPage();
    await page.clock.install({ time: new Date('2026-10-16T15:59:50Z') });
    await page.goto(tenantPath('/analytics'));
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    await expect(page.locator('#forecast-target-label')).toContainText('Today');
    await expect(page.locator('#forecast-target-label')).toContainText('16 Oct');
    await page.clock.fastForward(11_000);
    await expect(page.locator('#forecast-target-label')).toContainText('Previous forecast');
    await expect(page.locator('#forecast-target-label')).toContainText('16 Oct');
    await expect(page.locator('#forecast-status')).toContainText('A new day has started');
    await expect(page.getByRole('button', { name: 'Generate forecasts' })).toBeEnabled();
    await page.getByRole('button', { name: 'Generate forecasts' }).click();
    expect(posts).toBe(2);
    await expect(page.locator('#forecast-target-label')).toContainText('Today');
    await expect(page.locator('#forecast-target-label')).toContainText('17 Oct');
    await context.close();
});
