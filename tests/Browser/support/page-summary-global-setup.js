import { chromium, expect } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import {
    authState,
    centralPath,
    tenantPath,
    tenantURL,
    credentials,
    chromiumLaunchOptions,
} from './environment.js';

export default async function globalSetup() {
    if (
        new URL(tenantURL).hostname !== 'browser-e2e.localhost' ||
        Object.values(credentials).some(
            (credential) => !credential.email.endsWith('.test'),
        )
    ) {
        throw new Error(
            'Summary browser checks require the existing synthetic browser-e2e fixture.',
        );
    }
    await mkdir('storage/framework/testing/browser-auth', { recursive: true });
    const browser = await chromium.launch(chromiumLaunchOptions);
    try {
        for (const role of [
            'super_admin',
            'shop_admin',
            'cashier',
            'technician',
        ]) {
            const context = await browser.newContext({
                locale: 'en-PH',
                timezoneId: 'Asia/Manila',
            });
            const page = await context.newPage();
            await page.goto(
                role === 'super_admin'
                    ? centralPath('/admin/login')
                    : tenantPath('/login'),
            );
            await page
                .locator('input[name="email"]')
                .fill(credentials[role].email);
            await page.getByLabel('Password').fill(credentials[role].password);
            await page
                .getByRole('button', { name: 'Log in', exact: true })
                .click();
            await expect(page).toHaveURL(
                /\/(?:admin\/)?dashboard$|\/legal\/accept$/,
            );
            if (new URL(page.url()).pathname.endsWith('/legal/accept')) {
                // Fictional fixture accounts acknowledge the test policy; no client accounts are used.
                await page
                    .getByRole('checkbox', {
                        name: 'I agree to the Terms and Conditions.',
                    })
                    .check();
                await page
                    .getByRole('button', { name: 'Agree and continue' })
                    .click();
            }
            await expect(page).toHaveURL(/\/(?:admin\/)?dashboard$/);
            await context.storageState({ path: authState(role) });
            await context.close();
        }
    } finally {
        await browser.close();
    }
}
