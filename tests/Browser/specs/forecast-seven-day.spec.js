import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { authState, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

const iso = index => new Date(Date.UTC(2026, 8, 29 + index)).toISOString().slice(0, 10);
const actuals = Array.from({ length: 30 }, (_, index) => ({ date: iso(index), quantity: index + 1 }));
const forecasts = Array.from({ length: 7 }, (_, index) => ({
    date: iso(30 + index), predicted_qty: 12 + index + .4,
    ...(index === 2 ? {} : { lower_bound: 8 + index, upper_bound: 17 + index }),
}));
const product = (id, bounded = true) => ({
    id, name: `Synthetic cable ${id}`, sku: `SYNTHETIC-${id}`, units_sold_30d: 465,
    status: 'complete', actuals,
    forecasts: bounded ? forecasts : forecasts.map(({ date, predicted_qty }) => ({ date, predicted_qty })),
});
const batch = products => ({
    status: 'complete', batch_id: 'synthetic-seven-day',
    target_date: '2026-10-29', history_end: '2026-10-28', forecast_end_date: '2026-11-04',
    horizon: 7, generated_at: '2026-10-29T06:00:00+08:00', products,
});

for (const viewport of [{ name: 'desktop', width: 1440, height: 1000 }, { name: 'mobile', width: 390, height: 844 }, { name: 'small-mobile', width: 320, height: 740 }]) {
    test(`seven-day chart, inspector and table on ${viewport.name}`, async ({ browser }, testInfo) => {
        const html = (await readFile('storage/framework/testing/forecast-next-preview.html', 'utf8'))
            .replaceAll('http://localhost:18084', new URL(tenantPath('/')).origin);
        const context = await browser.newContext({
            storageState: authState('shop_admin'),
            viewport: { width: viewport.width, height: viewport.height },
            serviceWorkers: 'block',
        });
        let posts = 0;
        await context.route('**/*', route => {
            const path = new URL(route.request().url()).pathname;
            if (path === '/analytics' && route.request().method() === 'GET')
                return route.fulfill({ contentType: 'text/html', body: html });
            if (path === '/analytics/forecast' && route.request().method() === 'POST') {
                posts++;
                return route.fulfill({ json: batch([product(1), product(2, false)]) });
            }
            return route.continue();
        });
        const page = await context.newPage();
        await page.clock.setFixedTime(new Date('2026-10-28T23:00:00Z'));
        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/analytics'));
        await page.getByRole('button', { name: 'Generate forecasts' }).click();
        await expect(page.locator('#forecast-day-select option')).toHaveCount(37);
        await expect(page.locator('#forecast-target-label')).toContainText('Today');
        await expect(page.locator('#forecast-target-label')).toContainText('29 Oct');
        await expect(page.locator('#forecast-window')).toContainText('4 Nov 2026');
        await expect(page.locator('#history-chart [data-series="actual"]')).toHaveCount(1);
        await expect(page.locator('#history-chart [data-series="forecast"]')).toHaveCount(1);
        await expect(page.locator('#history-chart [data-forecast-divider]')).toHaveCount(1);
        await expect(page.locator('#history-chart [data-range-band]')).toHaveCount(2);
        await expect(page.locator('#tomorrow-forecast')).toContainText('12 units');
        await expect(page.locator('#chart-day')).toContainText('estimated 12 units');
        const screenFontSize = await page.locator('#history-chart').evaluate(node => {
            const label = node.querySelector('text');
            return parseFloat(getComputedStyle(label).fontSize) * node.getBoundingClientRect().width / node.viewBox.baseVal.width;
        });
        expect(screenFontSize).toBeGreaterThanOrEqual(10.8);
        await page.evaluate(() => document.fonts.ready);
        const dateLabels = await page.locator('#history-chart [data-date-tick]').evaluateAll(nodes => nodes.map(node => {
            const rect = node.getBoundingClientRect();
            return { left: rect.left, right: rect.right };
        }));
        for (let index = 1; index < dateLabels.length; index++) {
            expect(dateLabels[index].left - dateLabels[index - 1].right).toBeGreaterThanOrEqual(3.5);
        }
        await page.locator('#forecast-detail').screenshot({ path: testInfo.outputPath(`implemented-${viewport.name}.png`) });
        await page.locator('#daily-data summary').click();
        await expect(page.locator('#daily-table-body tr')).toHaveCount(37);
        await expect(page.locator('#daily-table-body tr').nth(29)).toContainText('Actual');
        await expect(page.locator('#daily-table-body tr').nth(30)).toContainText('Estimate');
        await expect(page.locator('#daily-table-body tr').nth(32)).toContainText('Range unavailable');
        await page.locator('#forecast-day-select').selectOption('2026-10-31');
        await expect(page.locator('#forecast-target-label')).toContainText('31 Oct');
        await expect(page.locator('#tomorrow-range')).toHaveText('Range unavailable');
        await page.locator('#history-chart').focus();
        await page.keyboard.press('ArrowRight');
        await expect(page.locator('#forecast-target-label')).toContainText('1 Nov');
        await page.locator('#forecast-day-select').selectOption('2026-10-28');
        await expect(page.locator('#tomorrow-forecast')).toHaveText('30 units sold');
        await page.locator('#product-list button').nth(1).click();
        await expect(page.locator('#forecast-day-select option')).toHaveCount(37);
        await expect(page.locator('#tomorrow-range')).toHaveText('Range unavailable');
        await expect(page.locator('#history-chart [data-range-band]')).toHaveCount(0);
        expect(posts).toBe(1);
        await expect(page.locator('#demand-forecasting')).not.toContainText(/Prophet|SARIMA|MAE|winner/i);
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        runtime.assert();
        await context.close();
    });
}
