import { test, expect } from '@playwright/test';
import { authState, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

async function readonlyPage(browser, role = 'shop_admin', mobile = false) {
    const context = await browser.newContext({ storageState: authState(role), viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const writes = [];
    await context.route('**/*', async route => {
        if (!['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
            writes.push(route.request().url());
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    return { context, page: await context.newPage(), writes };
}

async function capture(page, testInfo, label) {
    if (page.viewportSize().width < 1024) {
        await expect.poll(() => page.locator('aside').evaluate(element => element.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
    }
    await page.screenshot({ path: testInfo.outputPath(label + '.png'), fullPage: true });
    await assertNoHorizontalOverflow(page);
    await assertAxeSeriousCritical(page);
}

test('inventory desktop and mobile preserve finite stock presentation', async ({ browser }, testInfo) => {
    for (const mobile of [false, true]) {
        const { context, page, writes } = await readonlyPage(browser, 'shop_admin', mobile);
        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/products'));
        await expect(page.getByRole('heading', { name: 'Products Inventory' })).toBeVisible();
        await expect(page.getByRole('columnheader', { name: 'Stock', exact: true })).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();
        await capture(page, testInfo, mobile ? 'inventory-mobile' : 'inventory-desktop');
        runtime.assert(); expect(writes).toEqual([]); await context.close();
    }
});

test('stock movement form names inputs and keeps product editing separate', async ({ browser }, testInfo) => {
    const { context, page, writes } = await readonlyPage(browser);
    await page.goto(tenantPath('/products'));
    await page.getByRole('link', { name: 'Edit', exact: true }).first().click();
    await expect(page.getByRole('heading', { name: 'Record stock movement' })).toBeVisible();
    await expect(page.getByLabel('Inventory type')).toHaveValue('1');
    await expect(page.getByLabel('Movement', { exact: true })).toBeVisible();
    await expect(page.getByLabel('Units received / verified count')).toBeVisible();
    await expect(page.getByLabel('Reason or delivery reference')).toBeVisible();
    await expect(page.locator('input[name="stock"]')).toHaveCount(0);
    await expect(page.locator('input[name="expected_stock"]')).toHaveCount(1);
    await capture(page, testInfo, 'stock-edit-desktop');
    await page.setViewportSize({ width: 390, height: 844 });
    await capture(page, testInfo, 'stock-edit-mobile');
    expect(writes).toEqual([]); await context.close();
});

test('quotation item controls reindex names and browser validates without posting', async ({ browser }, testInfo) => {
    const { context, page, writes } = await readonlyPage(browser);
    const runtime = watchRuntime(page);
    await page.goto(tenantPath('/quotations/create'));
    await expect(page.getByRole('heading', { name: 'New quotation' })).toBeVisible();
    const lines = page.locator('#quotation-lines > div');
    await expect(lines).toHaveCount(1);
    await page.getByRole('button', { name: 'Add another item' }).click();
    await expect(lines).toHaveCount(2);
    await expect(page.locator('select[name="cart_items[1][id]"]')).toHaveCount(1);
    await page.getByRole('button', { name: 'Remove item' }).first().click();
    await expect(lines).toHaveCount(1);
    await expect(page.locator('select[name="cart_items[0][id]"]')).toHaveCount(1);
    await expect(page.getByLabel('Labor charge (₱)')).toBeVisible();
    expect(await page.locator('form[action$="/quotations"]').evaluate(form => form.checkValidity())).toBe(false);
    await capture(page, testInfo, 'quotation-create-desktop');
    await page.setViewportSize({ width: 390, height: 844 });
    await capture(page, testInfo, 'quotation-create-mobile');
    runtime.assert(); expect(writes).toEqual([]); await context.close();
});

test('quotation list opens for manager and cashier without checkout writes', async ({ browser }, testInfo) => {
    for (const role of ['shop_admin', 'cashier']) {
        const { context, page, writes } = await readonlyPage(browser, role);
        await page.goto(tenantPath('/quotations'));
        await expect(page.getByRole('heading', { name: 'Quotations', exact: true })).toBeVisible();
        await capture(page, testInfo, 'quotation-list-' + role);
        expect(writes).toEqual([]); await context.close();
    }
});

test('analytics forecast shows the disabled pilot placeholder', async ({ browser }, testInfo) => {
    const { context, page, writes } = await readonlyPage(browser);
    await page.goto(tenantPath('/analytics'));
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
    await expect(page.getByText(/disabled|not enabled|unavailable/i).first()).toBeVisible();
    await capture(page, testInfo, 'forecast-disabled');
    expect(writes).toEqual([]); await context.close();
});

test('technician phone shows repair navigation and denies manager pages', async ({ browser }, testInfo) => {
    const { context, page, writes } = await readonlyPage(browser, 'technician', true);
    await page.goto(tenantPath('/repair-jobs'));
    await expect(page.getByRole('heading', { name: /Repair Jobs/i })).toBeVisible();
    await capture(page, testInfo, 'technician-repairs-mobile');
    for (const path of ['/sales/create', '/products', '/quotations', '/analytics/forecast']) {
        const response = await page.goto(tenantPath(path));
        expect(response.status(), path).toBe(403);
    }
    expect(writes).toEqual([]); await context.close();
});
