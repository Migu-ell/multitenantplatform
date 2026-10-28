import { test, expect } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { authState, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

// Uses an existing rehearsal login state. Do not run with the default global setup.
const reviewDir = path.resolve('.impeccable/review');

async function readOnlyContext(browser, viewport, javaScriptEnabled = true) {
    const context = await browser.newContext({
        storageState: authState('shop_admin'), viewport, javaScriptEnabled, serviceWorkers: 'block',
        locale: 'en-PH', timezoneId: 'Asia/Manila',
    });
    const writes = [];
    await context.route('**/*', route => {
        if (['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) return route.continue();
        writes.push(`${route.request().method()} ${route.request().url()}`);
        return route.abort('blockedbyclient');
    });
    return { context, page: await context.newPage(), writes };
}

async function shot(page, name, { fullPage = false } = {}) {
    await mkdir(reviewDir, { recursive: true });
    await page.screenshot({ path: path.join(reviewDir, `${name}.png`), fullPage });
}

async function cartWithSyntheticItems(page, count) {
    await page.locator('[x-data^="posSystem("]').evaluate((element, amount) => {
        const pos = window.Alpine.$data(element);
        pos.cart = Array.from({ length: amount }, (_, index) => ({
            id: `layout-only-${index}`, name: `Synthetic layout item ${index + 1}`,
            sku: `LAYOUT-${index + 1}`, uom: 'piece', priceCents: 1234567,
            quantity: 1, tracksStock: false,
        }));
        pos.amountPaid = '999999.99';
    }, count);
    await expect(page.locator('[aria-labelledby="checkout-heading"] article')).toHaveCount(count);
}

test('sidebar paints before Alpine and mobile drawer opens and closes', async ({ browser }) => {
    for (const [name, viewport, visible] of [
        ['desktop', { width: 1440, height: 900 }, true],
        ['mobile', { width: 390, height: 844 }, false],
    ]) {
        const { context, page, writes } = await readOnlyContext(browser, viewport, false);
        expect((await page.goto(tenantPath('/products'))).status()).toBe(200);
        const aside = page.locator('aside.app-sidebar-surface');
        await expect(aside).toHaveAttribute('x-cloak', '');
        if (visible) await expect(aside).toBeVisible();
        else await expect(aside).toBeHidden();
        const position = await aside.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return { left: rect.left, right: rect.right, display: getComputedStyle(el).display };
        });
        if (visible) {
            expect(position.display).not.toBe('none');
            expect(position.left).toBeGreaterThanOrEqual(-1);
        } else {
            expect(position.display).toBe('none');
            expect(position.right).toBeLessThanOrEqual(1);
        }
        await shot(page, `${name}-pre-js`);
        expect(writes).toEqual([]);
        await context.close();
    }

    const { context, page, writes } = await readOnlyContext(browser, { width: 390, height: 844 });
    const runtime = watchRuntime(page);
    await page.goto(tenantPath('/products'));
    const aside = page.locator('aside.app-sidebar-surface');
    await expect.poll(() => aside.evaluate(el => el.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
    await page.getByRole('button', { name: 'Open navigation' }).click();
    await expect.poll(() => aside.evaluate(el => el.getBoundingClientRect().left)).toBeGreaterThanOrEqual(-1);
    await shot(page, 'mobile-drawer-open');
    await page.locator('div.fixed.inset-0.z-40').click({ position: { x: 380, y: 300 } });
    await expect.poll(() => aside.evaluate(el => el.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
    await assertNoHorizontalOverflow(page);
    runtime.assert(); expect(writes).toEqual([]);
    await context.close();
});

test('short POS viewports keep three and many item checkout reachable', async ({ browser }) => {
    for (const [name, viewport] of [
        ['desktop', { width: 1440, height: 900 }],
        ['user-1536', { width: 1536, height: 760 }],
        ['user-1280', { width: 1280, height: 620 }],
        ['mobile', { width: 390, height: 844 }],
    ]) {
        const { context, page, writes } = await readOnlyContext(browser, viewport);
        const runtime = watchRuntime(page);
        expect((await page.goto(tenantPath('/sales/create'))).status()).toBe(200);
        await cartWithSyntheticItems(page, 3);
        const cart = page.locator('[aria-labelledby="checkout-heading"]');
        const scroll = cart.locator('.overflow-y-auto').first();
        const complete = cart.getByRole('button', { name: /Complete sale|Save offline sale/ });
        await scroll.hover();
        await page.mouse.wheel(0, 2400);
        await expect(complete).toBeInViewport();
        await expect(cart.getByLabel('Amount paid')).toBeInViewport();
        await expect(cart.getByText('Change', { exact: true })).toBeVisible();
        await shot(page, name);

        await cartWithSyntheticItems(page, 12);
        if (viewport.width < 1024) {
            await page.evaluate(() => {
                window.scrollTo(0, 0);
                document.body.tabIndex = 0;
                document.body.focus();
            });
        } else {
            await scroll.evaluate(el => { el.scrollTop = 0; el.tabIndex = 0; el.focus(); });
        }
        await page.keyboard.press('End');
        if (viewport.width < 1024) {
            await expect.poll(() => page.evaluate(() => document.scrollingElement.scrollTop)).toBeGreaterThan(0);
        } else {
            await expect.poll(() => scroll.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
        }
        await cart.getByLabel('Amount paid').focus();
        await page.keyboard.press('Tab'); // Clear cart.
        await page.keyboard.press('Tab'); // Complete sale.
        await expect(complete).toBeFocused();
        await expect(complete).toBeInViewport();
        await assertNoHorizontalOverflow(page);
        runtime.assert(); expect(writes).toEqual([]);
        await context.close();
    }
});

test('inventory AJAX search keeps Export CSV query and reports adapt', async ({ browser }) => {
    for (const [name, viewport] of [
        ['desktop', { width: 1440, height: 900 }],
        ['mobile', { width: 390, height: 844 }],
    ]) {
        const { context, page, writes } = await readOnlyContext(browser, viewport);
        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/products'));
        await page.locator('#product-search').fill('layout-query-absent');
        await expect(page).toHaveURL(/q=layout-query-absent/);
        const exportLink = page.getByRole('link', { name: 'Export CSV' });
        await expect(exportLink).toHaveAttribute('href', /q=layout-query-absent/);
        const download = page.waitForEvent('download');
        await exportLink.click();
        expect((await download).suggestedFilename()).toMatch(/\.csv$/);
        await assertNoHorizontalOverflow(page);

        for (const period of ['day', 'month', 'year']) {
            expect((await page.goto(tenantPath(`/sales/reports?period=${period}`))).status()).toBe(200);
            await expect(page.locator('#report-period')).toHaveValue(period);
            await expect(page.locator(`#report-${period === 'day' ? 'date' : period}`)).toBeVisible();
            await expect(page.getByRole('link', { name: 'Print / Save as PDF' })).toBeVisible();
            const refunds = page.getByRole('checkbox', { name: 'Include cash refunds' });
            await expect(refunds).not.toBeChecked();
            await expect(page.getByText('After refunds', { exact: true })).toHaveCount(0);
            await expect(page.getByRole('link', { name: 'Export CSV', exact: true })).toHaveAttribute('href', /include_refunds=0/);
            if (period !== 'day') await expect(page.getByRole('columnheader')).toHaveCount(3);
            await assertNoHorizontalOverflow(page);
            if (period === 'month') await shot(page, `${name}-report-sales-only`);

            await refunds.focus();
            await page.keyboard.press('Space');
            await page.getByRole('button', { name: 'View report', exact: true }).click();
            await expect(page).toHaveURL(/include_refunds=1/);
            await expect(refunds).toBeChecked();
            await expect(page.getByRole('link', { name: 'Print / Save as PDF' })).toHaveAttribute('href', /include_refunds=1/);
            await expect(page.getByRole('link', { name: 'Export CSV', exact: true })).toHaveAttribute('href', /include_refunds=1/);
            await expect(page.getByRole('columnheader')).toHaveCount(6);
            await page.getByText('About this report', { exact: true }).click();
            await expect(page.locator('details[open]')).toContainText('Warranty & RMA');
            await assertNoHorizontalOverflow(page);
            if (period === 'month') await shot(page, `${name}-report-refunds-included`);
        }
        await shot(page, `${name}-report`);
        runtime.assert(); expect(writes).toEqual([]);
        await context.close();
    }
});

test('persisted receipt and print pages fit mobile money columns and long synthetic print content', async ({ browser }) => {
    const { context, page, writes } = await readOnlyContext(browser, { width: 390, height: 844 });
    const runtime = watchRuntime(page);
    expect((await page.goto(tenantPath('/sales'))).status()).toBe(200);
    const receiptHref = await page.getByRole('link', { name: 'View receipt' }).first().getAttribute('href');
    expect(receiptHref, 'A persisted rehearsal sale is required for this read-only review').toBeTruthy();
    expect((await page.goto(new URL(receiptHref, page.url()).toString())).status()).toBe(200);
    await assertNoHorizontalOverflow(page);
    await shot(page, 'receipt-mobile');
    await page.evaluate(() => {
        document.querySelectorAll('tbody td:nth-child(3), tbody td:nth-child(4), .receipt-totals dd').forEach(el => {
            el.textContent = '₱99,999,999.99';
        });
    });
    await assertNoHorizontalOverflow(page);
    await shot(page, 'receipt-mobile-money-synthetic');
    await page.setViewportSize({ width: 794, height: 1123 }); // A4 at 96 CSS px/in.
    await page.emulateMedia({ media: 'print' });
    await expect(page.locator('.print-controls')).toBeHidden();
    await page.evaluate(() => {
        const body = document.querySelector('tbody');
        const row = body.querySelector('tr');
        for (let index = 0; index < 45; index++) body.append(row.cloneNode(true));
        document.querySelectorAll('main > dl dd')[2].textContent = `SyntheticLongCustomerToken${'X'.repeat(100)}`;
        document.querySelectorAll('tbody td:nth-child(3), tbody td:nth-child(4), .receipt-totals dd').forEach(el => {
            el.textContent = '₱99,999,999.99';
        });
    });
    await assertNoHorizontalOverflow(page);
    await shot(page, 'receipt-print-synthetic', { fullPage: true });
    await page.pdf({ path: path.join(reviewDir, 'receipt-print-synthetic.pdf'), format: 'A4', printBackground: true });

    expect((await page.goto(tenantPath('/sales/reports/print?period=day&include_refunds=1'))).status()).toBe(200);
    await expect(page.locator('.print-controls')).toBeHidden();
    await page.evaluate(() => {
        const body = document.querySelector('tbody');
        body.innerHTML = Array.from({ length: 80 }, (_, index) => `
            <tr class="border-b border-slate-200 align-top">
                <td class="py-2 pr-2">10:${String(index % 60).padStart(2, '0')}:00</td>
                <td class="py-2 pr-2">Sale</td>
                <td class="py-2 pr-2">SYNTH-${index + 1}</td>
                <td class="py-2 pr-2 break-words">SyntheticLongCustomerToken${'X'.repeat(100)}</td>
                <td class="money py-2 pr-2">₱99,999,999.99</td>
                <td class="money py-2">—</td>
            </tr>`).join('');
    });
    await assertNoHorizontalOverflow(page);
    await shot(page, 'report-print-synthetic', { fullPage: true });
    await page.pdf({ path: path.join(reviewDir, 'report-print-synthetic.pdf'), format: 'A4', printBackground: true });
    runtime.assert(); expect(writes).toEqual([]);
    await context.close();
});
