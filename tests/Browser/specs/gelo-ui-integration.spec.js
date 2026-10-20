import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { writeFile } from 'node:fs/promises';
import { authState, centralPath, tenantPath } from '../support/environment.js';
import { assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

async function recordAccessibility(page, testInfo, name) {
    // Keep the donor's design; report its accessibility debt separately from
    // functional integration assertions, without claiming an accessibility pass.
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const violations = results.violations.filter(({ impact }) => impact === 'serious' || impact === 'critical')
        .map(({ id, impact, help, nodes }) => ({ id, impact, help, nodes: nodes.map(({ target, failureSummary }) => ({ target, failureSummary })) }));
    await writeFile(testInfo.outputPath(`${name}-accessibility.json`), JSON.stringify(violations, null, 2));
}

async function readOnlyContext(browser, role, viewport) {
    const context = await browser.newContext({ storageState: authState(role), viewport, serviceWorkers: 'block' });
    const writes = [];
    await context.route('**/*', async route => {
        if (!['GET', 'HEAD', 'OPTIONS'].includes(route.request().method())) {
            writes.push(new URL(route.request().url()).pathname);
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    return { context, page: await context.newPage(), writes };
}

for (const [role, routes] of [
    ['super_admin', ['/admin/dashboard', '/admin/tenants', '/admin/reports']],
    ['shop_admin', ['/dashboard', '/staff', '/sales']],
    ['cashier', ['/dashboard', '/sales']],
    ['technician', ['/dashboard']],
]) {
    test(`${role} redesigned pages retain working role navigation and runtime`, async ({ browser }, testInfo) => {
        for (const [device, viewport] of [['desktop', { width: 1440, height: 1000 }], ['mobile', { width: 390, height: 844 }]]) {
            const { context, page, writes } = await readOnlyContext(browser, role, viewport);
            const runtime = watchRuntime(page);
            for (const path of routes) {
                const response = await page.goto(role === 'super_admin' ? centralPath(path) : tenantPath(path));
                expect(response.status()).toBe(200);
                await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
                if (role === 'cashier' && path === '/dashboard') {
                    const actionBottom = await page.getByRole('heading', { name: 'Sales actions', exact: true })
                        .locator('..').evaluate(el => el.getBoundingClientRect().bottom);
                    const recentTop = await page.getByRole('heading', { name: 'Recent Transactions', exact: true })
                        .evaluate(el => el.getBoundingClientRect().top);
                    expect(actionBottom, 'Cashier action card must not overlap recent transactions').toBeLessThanOrEqual(recentTop);
                }
                await assertNoHorizontalOverflow(page);
                await recordAccessibility(page, testInfo, `${device}-${path.replaceAll('/', '-')}`);
                if (device === 'mobile') {
                    await page.getByRole('button', { name: /^(Open|Toggle) navigation$/ }).click();
                    await expect.poll(() => page.locator('.app-sidebar-surface').evaluate(el => el.getBoundingClientRect().left)).toBeGreaterThanOrEqual(-1);
                    if (role === 'shop_admin' || role === 'cashier') {
                        const quotations = page.locator('.app-sidebar-surface a[href$="/quotations"]');
                        await expect(quotations).toBeVisible();
                        await quotations.click();
                        await expect(page.getByRole('heading', { name: 'Quotations', exact: true })).toBeVisible();
                    } else {
                        await page.locator('.app-sidebar-surface a').first().click();
                    }
                    // Existing navigation closes on route load; it has no Escape handler.
                    await expect.poll(() => page.locator('.app-sidebar-surface').evaluate(el => el.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
                    expect((await page.goto(role === 'super_admin' ? centralPath(path) : tenantPath(path))).status()).toBe(200);
                }
                await page.screenshot({ path: testInfo.outputPath(`${device}-${path.replaceAll('/', '-')}.png`), fullPage: true });
                runtime.assert();
            }
            expect(writes).toEqual([]);
            await context.close();
        }
    });
}

for (const role of ['shop_admin', 'cashier']) {
    test(`${role} POS retains usable checkout at selling-device widths`, async ({ browser }, testInfo) => {
        for (const [device, viewport] of [['desktop', { width: 1440, height: 900 }], ['tablet', { width: 1024, height: 768 }]]) {
            const { context, page, writes } = await readOnlyContext(browser, role, viewport);
            const runtime = watchRuntime(page);
            expect((await page.goto(tenantPath('/sales/create'))).status()).toBe(200);
            await expect(page.getByRole('heading', { name: 'Shopping Cart', exact: true })).toBeVisible();
            await expect(page.getByLabel('Amount paid')).toBeVisible();
            await expect(page.getByRole('button', { name: 'Complete sale', exact: true })).toBeVisible();
            await expect.poll(() => page.locator('[x-data^="posSystem"]').evaluate(el => {
                const state = window.Alpine?.$data(el);
                return Boolean(state?.online && !state.catalogRefreshing && state.catalogVersion);
            })).toBe(true);
            await assertNoHorizontalOverflow(page);
            await recordAccessibility(page, testInfo, `${device}-pos`);
            await page.screenshot({ path: testInfo.outputPath(`${device}-pos.png`), fullPage: true });
            runtime.assert();
            expect(writes).toEqual([]);
            await context.close();
        }
    });
}
