import { test, expect } from '@playwright/test';
import { authState, tenantPath } from '../support/environment.js';

test.use({ storageState: authState('shop_admin') });

test('staff creation shows minimum length and catches password confirmation mistakes', async ({ page }) => {
    const submissions = [];
    await page.route('**/staff', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        submissions.push(route.request().postData());
        await route.fulfill({ status: 200, contentType: 'text/plain', body: 'Synthetic submission intercepted.' });
    });
    await page.goto(tenantPath('/staff/create'));
    const password = page.locator('input[name="password"]');
    const confirmation = page.locator('input[name="password_confirmation"]');
    const length = page.locator('[data-password-length-status]');
    await expect(length).toContainText('At least 12 characters');
    await password.fill('abcdefghijk');
    await expect(length).toHaveAttribute('data-met', 'false');
    await password.fill('abcdefghijkl');
    await expect(length).toHaveAttribute('data-met', 'true');
    await confirmation.fill('differentpassword');
    await confirmation.blur();
    await expect(page.locator('[data-password-confirmation-error]')).toBeVisible();
    await page.locator('input[name="name"]').fill('Synthetic password review');
    await page.locator('input[name="username"]').fill('synthetic.password.review');
    await page.locator('select[name="role"]').selectOption('cashier');
    await page.getByRole('button', { name: 'Create Staff' }).click();
    expect(submissions).toHaveLength(0);
    await confirmation.fill('abcdefghijkl');
    await expect(page.locator('[data-password-confirmation-error]')).toBeHidden();
    await page.getByRole('button', { name: 'Create Staff' }).click();
    await expect.poll(() => submissions.length).toBe(1);
    expect(new URLSearchParams(submissions[0]).get('password_confirmation')).toBe('abcdefghijkl');
});
