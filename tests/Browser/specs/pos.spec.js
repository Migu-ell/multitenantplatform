import { test, expect } from '@playwright/test';
import {
    authState,
    tenantPath,
} from '../support/environment.js';
import {
    assertPageQuality,
    watchRuntime,
} from '../support/quality.js';

test.describe('cashier POS breakpoint and keyboard use', () => {
    test.use({ storageState: authState('cashier') });

    test('blocks below 1024px and is usable at 1024px or wider', async ({
        page,
    }, testInfo) => {
        const runtime = watchRuntime(page);
        const width = testInfo.project.use.viewport?.width ?? 0;

        await page.goto(tenantPath('/sales/create'));

        const blockedHeading = page.getByRole('heading', {
            name: 'POS requires desktop or tablet landscape',
        });
        const catalogHeading = page.getByRole('heading', {
            name: 'New sale',
            exact: true,
        });

        if (width < 1024) {
            await expect(blockedHeading).toBeVisible();
            await expect(
                page.getByRole('link', { name: 'View sales history' }),
            ).toBeVisible();
            await expect(catalogHeading).toBeHidden();
        } else {
            await expect(blockedHeading).toBeHidden();
            await expect(catalogHeading).toBeVisible();

            const product = page
                .getByRole('button', {
                    name: /Universal phone screen/,
                })
                .first();
            await product.focus();
            await page.keyboard.press('Enter');

            await expect(
                page.getByRole('heading', {
                    name: 'Universal phone screen',
                    exact: true,
                }),
            ).toBeVisible();
            await expect(
                page.getByText('1 product', { exact: true }),
            ).toBeVisible();
        }

        await assertPageQuality(page, runtime);
    });
});
