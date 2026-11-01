import { test, expect } from '@playwright/test';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

for (const width of [390, 1440]) {
    for (const role of ['cashier', 'technician', 'owner']) {
        test(`${role} profile and password access at ${width}px`, async ({ page }, testInfo) => {
            await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            const runtime = watchRuntime(page);
            await page.goto('http://review.localhost/login');
            await page.locator('#email').fill(`${role}@review.test`);
            await page.locator('#password').fill('ReviewOnly-2026!');
            await page.getByRole('button', { name: 'Log in', exact: true }).click();
            await expect(page).toHaveURL(/\/dashboard$/);
            await page.goto('http://review.localhost/profile');
            await expect(page.getByRole('heading', { name: 'My profile', exact: true })).toBeVisible();
            await expect(page.getByRole('button', { name: /delete account/i })).toHaveCount(0);
            await expect(page.getByRole('button', { name: 'Notifications', exact: true })).toHaveCount(0);
            if (role === 'owner') {
                await expect(page.locator('input[name="name"]')).toBeVisible();
                await expect(page.locator('input[name="email"]')).toBeVisible();
                await expect(page.getByRole('link', { name: 'Change password', exact: true })).toHaveAttribute('href', /\/password\/change$/);
            } else {
                await expect(page.locator('input[name="name"], input[name="email"], input[name="username"]')).toHaveCount(0);
                await expect(page.getByText('Your shop administrator manages these details.', { exact: false })).toHaveCount(0);
                await expect(page.locator('input[name="current_password"]')).toBeVisible();
                await expect(page.locator('form[action$="/staff-password"]')).toHaveCount(1);
                await expect(page.getByRole('button', { name: 'Save new password', exact: true })).toBeVisible();
            }
            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            await page.screenshot({ path: testInfo.outputPath(`${role}-profile-${width}.png`), fullPage: true });
            if (role !== 'owner') {
                await page.goto('http://review.localhost/staff-password/change');
                await expect(page.getByRole('heading', { name: 'Change password', exact: true })).toBeVisible();
                await expect(page.locator('input[name="current_password"]')).toHaveAttribute('autocomplete', 'current-password');
                await expect(page.locator('input[name="code"], input[name="email"]')).toHaveCount(0);
                await expect(page.locator('meta[name="magjp-offline-owner-key"]')).toHaveAttribute('content', /^[a-f0-9]{64}$/);
                await expect(page.locator('form[data-offline-logout]')).toHaveCount(1);
                await assertNoHorizontalOverflow(page);
                await assertAxeSeriousCritical(page);
                await page.screenshot({ path: testInfo.outputPath(`${role}-password-${width}.png`), fullPage: true });
            }
            runtime.assert();
        });
    }
}
