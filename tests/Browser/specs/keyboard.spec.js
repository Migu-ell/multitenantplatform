import { test, expect } from '@playwright/test';
import { signIn } from '../support/auth.js';
import {
    authState,
    centralPath,
    tenantPath,
} from '../support/environment.js';

test.describe('responsive navigation keyboard behavior', () => {
    test.use({ storageState: authState('shop_admin') });

    test('mobile and tablet drawer traps focus, closes, and restores focus', async ({
        page,
    }, testInfo) => {
        test.skip(
            (testInfo.project.use.viewport?.width ?? 0) >= 1024,
            'Desktop uses persistent navigation.',
        );

        await page.goto(tenantPath('/dashboard'));
        const trigger = page.getByRole('button', {
            name: 'Open navigation',
        });

        await trigger.focus();
        await page.keyboard.press('Enter');

        const drawer = page.locator('#primary-navigation');
        await expect(drawer).toBeVisible();
        await expect(drawer).toHaveAttribute('role', 'dialog');
        await expect(
            drawer.getByRole('button', { name: 'Close navigation' }),
        ).toBeFocused();

        for (let index = 0; index < 8; index += 1) {
            await page.keyboard.press('Tab');
            expect(
                await drawer.evaluate(
                    (element) => element.contains(document.activeElement),
                ),
            ).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(drawer).toBeHidden();
        await expect(trigger).toBeFocused();
    });
});

test.describe('dialog keyboard behavior', () => {
    test.use({ storageState: authState('super_admin') });

    test('deactivation dialog traps focus, escapes, and restores the opener', async ({
        page,
    }) => {
        await page.goto(centralPath('/admin/tenants'));
        const opener = page
            .getByRole('button', { name: 'Deactivate', exact: true })
            .first();

        await opener.focus();
        await page.keyboard.press('Enter');

        const dialog = page.getByRole('dialog', {
            name: /Deactivate CircuitCare Electronics/,
        });
        await expect(dialog).toBeVisible();
        expect(
            await dialog.evaluate((element) =>
                element.contains(document.activeElement),
            ),
        ).toBe(true);

        for (let index = 0; index < 8; index += 1) {
            await page.keyboard.press('Tab');
            expect(
                await dialog.evaluate(
                    (element) => element.contains(document.activeElement),
                ),
            ).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(opener).toBeFocused();
    });
});

test('keyboard logout completes without a pointer', async ({ page }) => {
    await signIn(page, 'super_admin');
    const logout = page.getByRole('button', { name: 'Log out' }).first();

    await logout.focus();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(centralPath('/'));
    await expect(
        page.getByRole('heading', {
            name: 'Keep daily retail and repair work in one clear system.',
        }),
    ).toBeVisible();
});

for (const workflow of [
    {
        role: 'super_admin',
        label: 'Tenant management',
        start: centralPath('/admin/dashboard'),
        destination: /\/admin\/tenants$/,
    },
    {
        role: 'shop_admin',
        label: 'Inventory',
        start: tenantPath('/dashboard'),
        destination: /\/products$/,
    },
    {
        role: 'cashier',
        label: 'My sales',
        start: tenantPath('/dashboard'),
        destination: /\/sales$/,
    },
    {
        role: 'technician',
        label: 'My repair jobs',
        start: tenantPath('/dashboard'),
        destination: /\/repair-jobs$/,
    },
]) {
    test.describe(`${workflow.role} keyboard workflow`, () => {
        test.use({ storageState: authState(workflow.role) });

        test(`opens ${workflow.label}`, async ({ page }) => {
            await page.goto(workflow.start);

            const desktopLink = page
                .getByRole('link', {
                    name: workflow.label,
                    exact: true,
                })
                .first();

            if (await desktopLink.isVisible()) {
                await desktopLink.focus();
                await page.keyboard.press('Enter');
            } else {
                const trigger = page.getByRole('button', {
                    name: 'Open navigation',
                });
                await trigger.focus();
                await page.keyboard.press('Enter');
                const drawerLink = page
                    .locator('#primary-navigation')
                    .getByRole('link', {
                        name: workflow.label,
                        exact: true,
                    });
                await drawerLink.focus();
                await page.keyboard.press('Enter');
            }

            await expect(page).toHaveURL(workflow.destination);
        });
    });
}
