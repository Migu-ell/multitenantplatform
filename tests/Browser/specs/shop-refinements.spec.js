import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const fixture = JSON.parse(await readFile('storage/framework/testing/shop-refinements/fixture-private.json', 'utf8'));
const url = path => `http://${fixture.domain}${path}`;
const authPath = 'storage/framework/testing/shop-refinements/auth.json';

test('tenant reads scrollable policies and completes inventory quotation and warranty workflows', async ({ browser }, testInfo) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const page = await context.newPage();
    const runtime = watchRuntime(page);
    await page.goto(url('/login'));
    await page.getByLabel('Email address').fill(fixture.email);
    await page.getByLabel('Password', { exact: true }).fill(fixture.password);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    const policiesRequired = page.url().endsWith('/legal/accept');
    if (!policiesRequired) {
        const preview = (await readFile('storage/framework/testing/legal-pages/tenant-accept-preview.html', 'utf8')).replaceAll('http://localhost:18084', url('')).replaceAll('http://browser-e2e.localhost:18084', url(''));
        await page.route('**/legal/accept', route => route.fulfill({ contentType: 'text/html', body: preview }));
        await page.goto(url('/legal/accept'));
    }
    const reader = page.getByRole('region', { name: 'Terms and Privacy Policy', exact: true });
    await expect(reader).toBeVisible();
    expect(await reader.evaluate(el => el.scrollHeight > el.clientHeight && getComputedStyle(el).overflowY === 'auto')).toBe(true);
    await reader.evaluate(el => { el.scrollTop = el.scrollHeight; });
    await expect(page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions.' })).not.toBeChecked();
    await assertNoHorizontalOverflow(page);
    await page.screenshot({ path: testInfo.outputPath('desktop-policies.png'), fullPage: true });
    await page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions.' }).check();
    if (policiesRequired) {
        await page.getByRole('button', { name: 'Agree and continue' }).click();
    } else {
        await page.unroute('**/legal/accept');
        await page.goto(url('/dashboard'));
    }
    await expect(page).toHaveURL(/\/dashboard$/);
    await context.storageState({ path: authPath });

    await page.goto(url('/products?page=2&sort=name&direction=asc'));
    const search = page.getByRole('searchbox', { name: 'Search products', exact: true });
    await search.fill('WARRANTY-001');
    await expect(page.locator('#inventory-results')).toContainText('Warranty device');
    await expect(page.locator('#inventory-results tbody tr')).toHaveCount(1);
    await expect(search).toBeFocused();
    expect(new URL(page.url()).searchParams.has('page')).toBe(false);
    expect(new URL(page.url()).searchParams.get('sort')).toBe('name');
    await search.fill('no-matching-item');
    await expect(page.getByRole('heading', { name: 'No matching products' })).toBeVisible();
    await page.getByRole('button', { name: 'Clear search' }).click();
    await expect(page.locator('#inventory-results tbody tr')).toHaveCount(10);

    await page.goto(url('/import'));
    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Download shop inventory format' }).click();
    expect((await download).suggestedFilename()).toContain('inventory-template.csv');
    await page.locator('summary').filter({ hasText: 'Shop inventory columns' }).click();
    await expect(page.getByRole('region', { name: 'Inventory format columns' })).toContainText('opening_stock');

    await page.goto(url('/quotations/create'));
    await page.locator('[name="customer_name"]').fill('Returning Customer');
    await page.getByRole('combobox', { name: 'Product or service', exact: true }).fill('WARRANTY-001');
    await page.getByRole('option', { name: /Warranty device/ }).click();
    await page.locator('[name="discount_type"]').selectOption('percent');
    await page.locator('[name="discount"]').fill('10');
    await page.getByRole('button', { name: 'Save quotation', exact: true }).click();
    await expect(page).toHaveURL(/\/quotations\/\d+$/);
    await expect(page.locator('main')).toContainText('Returning Customer');
    await expect(page.locator('main')).toContainText('90.00');
    await expect(page.locator('main')).not.toContainText('VAT');
    await page.goto(url('/quotations?name=Returning%20Customer'));
    await expect(page.locator('main')).toContainText('Returning Customer');

    await page.goto(url('/rma?q='+fixture.receipt_id));
    await expect(page.locator('main')).toContainText('Demo Purchaser');
    await expect(page.locator('main')).toContainText('Under warranty');
    await page.locator('[name="reason"]').fill('Screen failure');
    await page.getByRole('button', { name: 'File claim' }).click();
    await expect(page).toHaveURL(/\/rma\/\d+$/);
    await page.getByLabel('Decision').selectOption('refunded');
    await page.getByLabel('Cash handed to customer (₱)').fill('90.00');
    await page.getByLabel('Resolution notes').fill('Synthetic cash refund handed to purchaser');
    await page.getByRole('button', { name: 'Save resolution' }).click();
    await expect(page.getByRole('heading', { name: 'Resolution', exact: true })).toBeVisible();
    await expect(page.locator('main')).toContainText('Refunded');
    await assertNoHorizontalOverflow(page);
    await page.screenshot({ path: testInfo.outputPath('desktop-rma.png'), fullPage: true });
    runtime.assert();
    await context.close();
});

test('updated tenant screens remain usable on mobile and policies scroll in their panel', async ({ browser }, testInfo) => {
    const context = await browser.newContext({ storageState: authPath, viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const page = await context.newPage();
    const runtime = watchRuntime(page);
    for (const path of ['/products', '/import', '/quotations/create', '/rma']) {
        expect((await page.goto(url(path))).status()).toBe(200);
        await assertNoHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath('mobile-'+path.replaceAll('/', '-')+'.png'), fullPage: true });
    }
    const preview = (await readFile('storage/framework/testing/legal-pages/tenant-accept-preview.html', 'utf8')).replaceAll('http://localhost:18084', url('')).replaceAll('http://browser-e2e.localhost:18084', url(''));
    await page.route('**/legal/accept', route => route.fulfill({ contentType: 'text/html', body: preview }));
    await page.goto(url('/legal/accept'));
    const reader = page.getByRole('region', { name: 'Terms and Privacy Policy', exact: true });
    await expect(reader).toBeVisible();
    expect(await reader.evaluate(el => el.scrollHeight > el.clientHeight)).toBe(true);
    await assertNoHorizontalOverflow(page);
    await page.screenshot({ path: testInfo.outputPath('mobile-policies.png'), fullPage: true });
    runtime.assert();
    await context.close();
});
