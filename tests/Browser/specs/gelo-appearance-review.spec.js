import { test, expect } from '@playwright/test';
import { authState, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

test('appearance and sorted inventory remain usable on desktop and mobile', async ({ browser }, testInfo) => {
    for (const [device, viewport] of [
        ['desktop', { width: 1440, height: 1000 }],
        ['mobile', { width: 390, height: 844 }],
    ]) {
        const context = await browser.newContext({
            storageState: authState('shop_admin'), viewport, serviceWorkers: 'block',
        });
        const writes = [];
        await context.route('**/*', async route => {
            if (!['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
                writes.push(route.request().url());
                return route.abort('blockedbyclient');
            }
            return route.continue();
        });
        const page = await context.newPage();
        const runtime = watchRuntime(page);
        expect((await page.goto(tenantPath('/settings'))).status()).toBe(200);
        await expect(page.getByRole('heading', { name: 'Appearance', exact: true })).toBeVisible();
        for (const name of ['Classic', 'Evergreen', 'Graphite']) {
            await expect(page.getByRole('radio', { name: new RegExp(name) })).toHaveCount(1);
        }
        await expect(page.getByRole('button', { name: 'Save appearance', exact: true })).toBeVisible();
        await assertNoHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`${device}-appearance.png`), fullPage: true });

        expect((await page.goto(tenantPath('/products?sort=price&direction=desc'))).status()).toBe(200);
        const priceHeader = page.getByRole('columnheader', { name: /^Sort by Price/ });
        await expect(priceHeader).toHaveAttribute('aria-sort', 'descending');
        const nextOrder = priceHeader.getByRole('link');
        await expect(nextOrder).toHaveAttribute('href', /sort=price/);
        await expect(nextOrder).toHaveAttribute('href', /direction=asc/);
        await nextOrder.click();
        await expect(page).toHaveURL(/sort=price.*direction=asc/);
        await expect(priceHeader).toHaveAttribute('aria-sort', 'ascending');
        await assertNoHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`${device}-sorted-products.png`), fullPage: true });
        runtime.assert();
        expect(writes).toEqual([]);
        await context.close();
    }
});
