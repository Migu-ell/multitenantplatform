import { test, expect } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import { authState, tenantPath } from '../support/environment.js';
import {
    watchRuntime,
    assertNoHorizontalOverflow,
} from '../support/quality.js';

const pages = [
    ['dashboard', '/dashboard'],
    ['sales', '/sales'],
    ['products', '/products'],
    ['quotations', '/quotations'],
    ['warranty', '/rma'],
    ['repairs', '/repair-jobs'],
    ['customers', '/customers'],
    ['staff', '/staff'],
    ['analytics', '/analytics'],
];
const screenshotRoot = 'storage/framework/testing/page-summary/screenshots';

test.describe('shared shop summaries', () => {
    test.use({ storageState: authState('shop_admin') });

    test('all sidebar pages have readable live summaries at desktop and mobile sizes', async ({
        page,
    }) => {
        const runtime = watchRuntime(page);
        await mkdir(screenshotRoot, { recursive: true });
        for (const [device, viewport] of [
            ['desktop', { width: 1440, height: 1000 }],
            ['mobile', { width: 375, height: 900 }],
        ]) {
            await page.setViewportSize(viewport);
            for (const [key, route] of pages) {
                await page.goto(tenantPath(route));
                const hero = page.locator(`[data-page-summary="${key}"]`);
                await expect(hero).toBeVisible();
                await expect(
                    hero.getByRole('button', { name: 'Refresh now' }),
                ).toBeEnabled();
                await expect(hero.getByRole('status')).toContainText(
                    'Auto-refresh on',
                );
                await expect
                    .poll(() =>
                        hero.evaluate(
                            (element) => window.Alpine?.$data(element)?.ready,
                        ),
                    )
                    .toBe(true);
                await assertNoHorizontalOverflow(page);
                await hero.screenshot({
                    path: `${screenshotRoot}/${key}-${device}.png`,
                });
            }
        }
        await page.goto(tenantPath('/settings'));
        await expect(page.locator('[data-page-summary]')).toHaveCount(0);
        runtime.assert();
    });

    test('refresh changes summaries and preserves their last value on retry or ended session', async ({
        page,
    }) => {
        await page.goto(tenantPath('/quotations'));
        const hero = page.locator('[data-page-summary="quotations"]');
        const response = await page.evaluate(async () => {
            const response = await fetch('/page-summary/quotations', {
                headers: { Accept: 'application/json' },
            });
            return { status: response.status, payload: await response.json() };
        });
        expect(response.status).toBe(200);
        const payload = response.payload;
        payload.data[0].value = '17';
        payload.data[1].value = '₱12,345.67';
        await page.route('**/page-summary/quotations', (route) =>
            route.fulfill({ json: payload }),
        );
        await hero.getByRole('button', { name: 'Refresh now' }).click();
        await expect(hero.getByText('17', { exact: true })).toBeVisible();
        await expect(
            hero.getByText('₱12,345.67', { exact: true }),
        ).toBeVisible();
        await page.unroute('**/page-summary/quotations');
        await page.route('**/page-summary/quotations', (route) =>
            route.fulfill({
                status: 503,
                json: { message: 'Synthetic temporary failure' },
            }),
        );
        await hero.getByRole('button', { name: 'Refresh now' }).click();
        await expect(hero.getByRole('status')).toContainText(
            /Retrying update|Update delayed/,
        );
        await expect(hero.getByText('17', { exact: true })).toBeVisible();
        await page.unroute('**/page-summary/quotations');
        await page.route('**/page-summary/quotations', (route) =>
            route.fulfill({
                status: 401,
                json: { message: 'Synthetic ended session' },
            }),
        );
        await hero.getByRole('button', { name: 'Refresh now' }).click();
        await expect(hero.getByRole('status')).toContainText('session ended');
        await expect(
            hero.getByRole('button', { name: 'Refresh now' }),
        ).toBeDisabled();
        await expect(hero.getByText('17', { exact: true })).toBeVisible();
    });

    test('dashboard month selection is used by the refresh request', async ({
        page,
    }) => {
        const requests = [];
        page.on('request', (request) => {
            if (request.url().includes('/page-summary/dashboard'))
                requests.push(request.url());
        });
        await page.goto(tenantPath('/dashboard?month=2026-03'));
        const hero = page.locator('[data-page-summary="dashboard"]');
        await expect(hero.getByLabel('Summary month')).toHaveValue('2026-03');
        await expect(hero.getByText('March 2026 transactions')).toBeVisible();
        await hero.getByRole('button', { name: 'Refresh now' }).click();
        await expect.poll(() => requests.length).toBeGreaterThan(0);
        expect(new URL(requests.at(-1)).searchParams.get('month')).toBe(
            '2026-03',
        );
    });
});

for (const [role, routes] of [
    [
        'cashier',
        [
            ['dashboard', '/dashboard'],
            ['sales', '/sales'],
            ['quotations', '/quotations'],
        ],
    ],
    [
        'technician',
        [
            ['dashboard', '/dashboard'],
            ['repairs', '/repair-jobs'],
        ],
    ],
]) {
    test.describe(`${role} summaries`, () => {
        test.use({ storageState: authState(role) });
        test('shows only allowed summaries and the assigned role scope', async ({
            page,
        }) => {
            const runtime = watchRuntime(page, {
                expectedConsoleErrors: [/403/],
            });
            for (const [key, route] of routes) {
                await page.goto(tenantPath(route));
                const hero = page.locator(`[data-page-summary="${key}"]`);
                await expect(hero).toBeVisible();
                const before = await hero.evaluate(
                    (element) => window.Alpine.$data(element).lastSuccessAt,
                );
                await hero.getByRole('button', { name: 'Refresh now' }).click();
                await expect
                    .poll(() =>
                        hero.evaluate(
                            (element) =>
                                window.Alpine.$data(element).lastSuccessAt,
                        ),
                    )
                    .toBeGreaterThan(before);
                await expect
                    .poll(() =>
                        hero.evaluate(
                            (element) =>
                                window.Alpine?.$data(element)?.failureCount,
                        ),
                    )
                    .toBe(0);
            }
            expect(
                await page.evaluate(
                    async () =>
                        (
                            await fetch('/page-summary/warranty', {
                                headers: { Accept: 'application/json' },
                            })
                        ).status,
                ),
            ).toBe(403);
            runtime.assert();
        });
    });
}
