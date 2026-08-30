import { test, expect } from '@playwright/test';
import {
    authState,
    centralPath,
    tenantPath,
} from '../support/environment.js';
import {
    assertAxeSeriousCritical,
    assertPageQuality,
    watchRuntime,
} from '../support/quality.js';

test.describe('central superadmin pages', () => {
    test.use({ storageState: authState('super_admin') });

    for (const [name, path] of [
        ['dashboard', '/admin/dashboard'],
        ['tenant management', '/admin/tenants'],
        ['reports', '/admin/reports'],
    ]) {
        test(`${name} passes release quality gates`, async ({ page }) => {
            const runtime = watchRuntime(page);

            await page.goto(centralPath(path));
            await assertPageQuality(page, runtime);
        });
    }

    test('tenant management exposes truthful polling status', async ({
        page,
    }) => {
        await page.goto(centralPath('/admin/tenants'));

        const status = page.getByRole('region', {
            name: 'Provisioning status updates',
        });
        await expect(status).toBeVisible();
        await expect(
            status.getByText('Provisioning status', { exact: true }),
        ).toBeVisible();
        await expect(
            status.getByRole('button', { name: /Refresh(?:ing)? status/ }),
        ).toBeVisible();
        await expect(status.locator('p').nth(1)).not.toHaveText('');
    });
});

test.describe('shop admin pages', () => {
    test.use({ storageState: authState('shop_admin') });

    for (const [name, path] of [
        ['dashboard', '/dashboard'],
        ['inventory', '/products'],
        ['customers', '/customers'],
        ['staff', '/staff'],
        ['repairs', '/repair-jobs'],
        ['forecast', '/analytics'],
    ]) {
        test(`${name} passes release quality gates`, async ({ page }) => {
            const runtime = watchRuntime(page);

            await page.goto(tenantPath(path));
            await assertPageQuality(page, runtime);
        });
    }

    test('dashboard exposes auto-refresh freshness', async ({ page }) => {
        const runtime = watchRuntime(page);

        await page.goto(tenantPath('/dashboard'));

        const dashboardPoller = page.locator(
            '[x-data^="shopDashboardPoller"]',
        );

        await expect(dashboardPoller).toBeVisible();
        await expect(dashboardPoller).toHaveAttribute(
            'x-data',
            /initialSnapshot:/,
        );
        await expect
            .poll(() =>
                dashboardPoller.evaluate(
                    (element) => {
                        const poller = window.Alpine?.$data(element);

                        return (
                            poller?.ready === true &&
                            typeof poller.manualRefresh === 'function'
                        );
                    },
                ),
            )
            .toBe(true);
        await expect(page.getByText(/Auto-refresh (?:on|paused)/)).toBeVisible();
        await expect(page.getByText(/Updated|Waiting for/)).toBeVisible();
        runtime.assert();
    });

    test('dashboard summaries use accessible controls and list semantics', async ({
        page,
    }) => {
        await page.goto(tenantPath('/dashboard'));

        await expect(
            page.getByRole('button', { name: 'Refresh dashboard data' }),
        ).toBeVisible();
        await expect(
            page
                .getByRole('region', { name: 'Current operations' })
                .getByRole('list'),
        ).toBeVisible();
        await expect(
            page
                .getByRole('region', { name: 'Shop records' })
                .getByRole('list'),
        ).toBeVisible();
        await expect(
            page.getByRole('region', {
                name: 'Recent sales table',
                exact: true,
            }),
        ).toHaveAttribute('tabindex', '0');
        await assertAxeSeriousCritical(page);
    });
});

test.describe('cashier pages', () => {
    test.use({ storageState: authState('cashier') });

    for (const [name, path] of [
        ['dashboard', '/dashboard'],
        ['sales history', '/sales'],
    ]) {
        test(`${name} passes release quality gates`, async ({ page }) => {
            const runtime = watchRuntime(page);

            await page.goto(tenantPath(path));
            await assertPageQuality(page, runtime);
        });
    }
});

test.describe('technician pages', () => {
    test.use({ storageState: authState('technician') });

    for (const [name, path] of [
        ['dashboard', '/dashboard'],
        ['assigned repairs', '/repair-jobs'],
    ]) {
        test(`${name} passes release quality gates`, async ({ page }) => {
            const runtime = watchRuntime(page);

            await page.goto(tenantPath(path));
            await assertPageQuality(page, runtime);
        });
    }
});
