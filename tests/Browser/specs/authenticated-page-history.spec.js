import { test, expect } from '@playwright/test';
import { authState, tenantPath } from '../support/environment.js';

test.use({ storageState: authState('shop_admin') });

test('history does not reveal the previous shop page after logout', async ({ page }) => {
    await page.goto(tenantPath('/dashboard'));
    await expect(page.locator('meta[name="magjp-authenticated-page"]')).toHaveCount(1);
    await page.locator('form[data-offline-logout]').first().evaluate((form) => form.requestSubmit());
    await page.waitForURL('**/login');
    await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
    await expect.poll(async () => {
        const path = new URL(page.url()).pathname;
        if (path === '/login') return true;
        return page.evaluate(() => document.documentElement.hasAttribute('data-auth-page-hidden'));
    }).toBe(true);
});
