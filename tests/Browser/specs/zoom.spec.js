import { test, expect } from '@playwright/test';
import {
    authState,
    centralPath,
    tenantPath,
} from '../support/environment.js';
import { assertNoHorizontalOverflow } from '../support/quality.js';

test.describe('200 percent reflow proxy', () => {
    test.describe('central dashboard', () => {
        test.use({ storageState: authState('super_admin') });

        test('keeps central content and actions reachable', async ({
            page,
        }, testInfo) => {
            test.skip(
                testInfo.project.name !== 'desktop',
                'Desktop viewport is halved to emulate 200% browser zoom.',
            );

            await page.setViewportSize({ width: 720, height: 450 });
            await page.goto(centralPath('/admin/dashboard'));

            await assertNoHorizontalOverflow(page);
            await expect(
                page.getByRole('heading', { level: 1 }).first(),
            ).toBeVisible();
            await expect(
                page.getByRole('button', { name: 'Open navigation' }),
            ).toBeVisible();
        });
    });

    test.describe('shop dashboard', () => {
        test.use({ storageState: authState('shop_admin') });

        test('keeps tenant content and actions reachable', async ({
            page,
        }, testInfo) => {
            test.skip(
                testInfo.project.name !== 'desktop',
                'Desktop viewport is halved to emulate 200% browser zoom.',
            );

            await page.setViewportSize({ width: 720, height: 450 });
            await page.goto(tenantPath('/dashboard'));

            await assertNoHorizontalOverflow(page);
            await expect(
                page.getByRole('heading', { level: 1 }).first(),
            ).toBeVisible();
            await expect(
                page.getByRole('button', { name: 'Open navigation' }),
            ).toBeVisible();
        });
    });

    test.describe('POS fallback', () => {
        test.use({ storageState: authState('cashier') });

        test('preserves the sales-history action at effective 200% zoom', async ({
            page,
        }, testInfo) => {
            test.skip(
                testInfo.project.name !== 'desktop',
                'Desktop viewport is halved to emulate 200% browser zoom.',
            );

            await page.setViewportSize({ width: 720, height: 450 });
            await page.goto(tenantPath('/sales/create'));

            await assertNoHorizontalOverflow(page);
            await expect(
                page.getByRole('heading', {
                    name: 'POS requires desktop or tablet landscape',
                }),
            ).toBeVisible();
            await expect(
                page.getByRole('link', { name: 'View sales history' }),
            ).toBeVisible();
        });
    });
});
