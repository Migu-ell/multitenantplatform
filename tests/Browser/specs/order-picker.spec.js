import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const fixture = JSON.parse(await readFile('storage/framework/testing/shop-refinements/fixture-private.json', 'utf8'));
if (fixture.synthetic !== true || !String(fixture.domain ?? '').startsWith('browser-shop-refinements-')) {
    throw new Error('Order picker review requires the separate synthetic shop fixture.');
}
const authPath = 'storage/framework/testing/shop-refinements/auth.json';
const url = path => `http://${fixture.domain}${path}`;

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    const device = viewport.width < 600 ? 'mobile' : 'desktop';

    test(`${device} quotation product picker supports visible search and keyboard selection`, async ({ browser }, testInfo) => {
        const context = await browser.newContext({ storageState: authPath, viewport, serviceWorkers: 'block' });
        const page = await context.newPage();
        const runtime = watchRuntime(page);
        expect((await page.goto(url('/quotations/create'))).status()).toBe(200);

        const search = page.getByRole('combobox', { name: 'Product or service' }).first();
        const firstId = page.locator('input[name="cart_items[0][id]"]');
        await search.fill('Warranty');
        await expect(search).toHaveAttribute('aria-expanded', 'true');
        const option = page.getByRole('option', { name: /Warranty device/ });
        await expect(option).toBeVisible();
        await expect(option).toContainText('WARRANTY-001');
        await expect(option).toContainText('₱100.00');
        await expect(option).toContainText('in stock');
        await assertNoHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`${device}-picker-open.png`), fullPage: true });

        await option.click();
        await expect(search).toHaveValue('Warranty device');
        await expect(search).toHaveAttribute('aria-expanded', 'false');
        const selectedId = await firstId.inputValue();
        expect(selectedId).toMatch(/^\d+$/);

        await search.fill('PRINT-001');
        const service = page.getByRole('option', { name: /Print service/ });
        await expect(service).toBeVisible();
        await expect(service).toContainText('₱5.00');
        await expect(service).toContainText('Service');

        await search.fill('WARRANTY-001');
        await expect(firstId).toHaveValue('');
        await expect(page.getByRole('option', { name: /Warranty device/ })).toBeVisible();
        await search.press('ArrowDown');
        await expect(search).toHaveAttribute('aria-activedescendant', /quotation-option-\d+-0/);
        await search.press('Enter');
        await expect(firstId).toHaveValue(selectedId);

        await search.fill('no-such-synthetic-item');
        await expect(firstId).toHaveValue('');
        await expect(page.getByText('No matching products or services. Try another name or SKU.')).toBeVisible();
        await search.press('Escape');
        await expect(search).toHaveAttribute('aria-expanded', 'false');
        await search.fill('Warranty');
        await page.getByRole('heading', { name: 'New quotation' }).click();
        await expect(search).toHaveAttribute('aria-expanded', 'false');
        await page.getByRole('button', { name: 'Save quotation' }).click();
        await expect(page.getByText('Choose a product or service from the suggestions.')).toBeVisible();
        await expect(page).toHaveURL(/\/quotations\/create$/);
        await search.press('Escape');

        await page.getByRole('button', { name: 'Add another item' }).click();
        const searches = page.getByRole('combobox', { name: 'Product or service' });
        await expect(searches).toHaveCount(2);
        const ids = await searches.evaluateAll(elements => elements.map(element => element.id));
        expect(new Set(ids).size).toBe(2);
        await expect(page.locator('input[name="cart_items[1][id]"]')).toHaveCount(1);
        await expect(page.locator('input[name="cart_items[1][quantity]"]')).toHaveValue('1');
        await searches.nth(1).fill('WARRANTY-001');
        await searches.nth(1).press('ArrowDown');
        await searches.nth(1).press('Enter');
        await expect(page.locator('input[name="cart_items[1][id]"]')).toHaveValue(selectedId);
        await page.getByRole('button', { name: 'Remove item 1' }).click();
        await expect(searches).toHaveCount(1);
        await expect(page.locator('input[name="cart_items[0][id]"]')).toHaveValue(selectedId);
        await expect(page.locator('input[name="cart_items[1][id]"]')).toHaveCount(0);
        await page.goto(url('/sales'));
        const orderReference = (await page.locator('main tbody tr').first().locator('td').first().textContent()).trim();
        expect(orderReference).toMatch(/^ORD-\d{8}-[0-9A-Z]{6,13}$/);
        await page.goto(url('/rma?q='+encodeURIComponent(orderReference.toLowerCase())));
        await expect(page.getByRole('heading', { name: orderReference, exact: true })).toBeVisible();
        await assertNoHorizontalOverflow(page);
        runtime.assert();
        await context.close();
    });
}

test('selected quotation items survive server validation and save through the existing form', async ({ browser }) => {
    const context = await browser.newContext({ storageState: authPath, serviceWorkers: 'block' });
    const page = await context.newPage();
    const runtime = watchRuntime(page);
    await page.goto(url('/quotations/create'));
    await page.locator('[name="customer_name"]').fill('Synthetic picker buyer');
    await page.getByRole('combobox', { name: 'Product or service' }).fill('PRINT-001');
    await page.getByRole('option', { name: /Print service/ }).click();
    const productId = await page.locator('[name="cart_items[0][id]"]').inputValue();
    await page.locator('[name="cart_items[0][quantity]"]').fill('2');
    await page.locator('[name="discount_type"]').selectOption('percent');
    await page.locator('[name="discount"]').fill('101');
    await page.getByRole('button', { name: 'Save quotation' }).click();
    await expect(page.getByRole('alert')).toContainText('may not exceed 100%');
    await expect(page.getByRole('combobox', { name: 'Product or service' })).toHaveValue('Print service');
    await expect(page.locator('[name="cart_items[0][id]"]')).toHaveValue(productId);
    await expect(page.locator('[name="cart_items[0][quantity]"]')).toHaveValue('2');
    await page.locator('[name="discount"]').fill('10');
    await page.getByRole('button', { name: 'Save quotation' }).click();
    await expect(page).toHaveURL(/\/quotations\/\d+$/);
    await expect(page.locator('main')).toContainText('Synthetic picker buyer');
    await expect(page.locator('main')).toContainText('Print service');
    await expect(page.locator('main')).toContainText('9.00');
    runtime.assert();
    await context.close();
});
