import { test, expect } from '@playwright/test';
import {
    centralPath,
    tenantPath,
} from '../support/environment.js';
import {
    assertPageQuality,
    watchRuntime,
} from '../support/quality.js';

for (const [name, url] of [
    ['public landing', centralPath('/')],
    ['central administrator sign-in', centralPath('/admin/login')],
    ['tenant staff sign-in', tenantPath('/login')],
]) {
    test(`${name} passes release quality gates`, async ({ page }) => {
        const runtime = watchRuntime(page);

        await page.goto(url);
        await assertPageQuality(page, runtime);
    });
}

test('skip link moves keyboard focus to main content', async ({ page }) => {
    await page.goto(centralPath('/'));

    await page.keyboard.press('Tab');
    const skipLink = page.getByRole('link', {
        name: 'Skip to main content',
    });
    await expect(skipLink).toBeVisible();
    await expect(skipLink).toBeFocused();

    await page.keyboard.press('Enter');
    await expect(page.locator('#main-content')).toBeFocused();
});
