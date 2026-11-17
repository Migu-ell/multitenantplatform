import { expect } from '@playwright/test';
import {
    centralPath,
    credentials,
    tenantPath,
} from './environment.js';

export async function signIn(page, role) {
    const central = role === 'super_admin';
    const destination = central
        ? centralPath('/admin/login')
        : tenantPath('/login');

    await page.goto(destination);
    const dialog = page.getByRole('dialog');
    if (!central && await dialog.isVisible()) {
        await dialog.getByRole('button', { name: 'Agree', exact: true }).click();
    }
    await page.locator('input[name="email"]').fill(credentials[role].email);
    await page.getByLabel('Password', { exact: true }).fill(credentials[role].password);
    const agreement = page.getByRole('button', { name: 'Review Terms and Conditions', exact: true });
    if (!central && await agreement.isVisible()) {
        await agreement.click();
        await page.getByRole('dialog').getByRole('button', { name: 'Agree', exact: true }).click();
    }
    await page.getByRole('button', { name: 'Log in', exact: true }).click();

    await expect(page).toHaveURL(/\/(?:admin\/)?dashboard$/);
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
}
