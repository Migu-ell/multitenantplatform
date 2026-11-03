import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { tenantPath } from '../support/environment.js';
import { assertAxeSeriousCritical, assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const sizes = [
    ['desktop', { width: 1440, height: 1000 }],
    ['mobile', { width: 390, height: 844 }],
];

const previews = [
    ['forgot', 'Reset your password'],
    ['reset', 'Check your email'],
    ['staff', 'Reset Synthetic Staff\'s password'],
];
const previewUrl = name => {
    const url = new URL(tenantPath(`/__password-code-preview/${name}`));
    url.hostname = 'browser-shop-refinements-20261009.localhost';
    url.port = '';
    return url.toString();
};

for (const [name, heading] of previews) {
    test(`${name} preview presents the email-code flow on desktop and mobile`, async ({ browser }, testInfo) => {
        const html = (await readFile(`storage/framework/testing/password-code/${name}.html`, 'utf8'))
            .replaceAll('http://localhost:18084', 'http://browser-shop-refinements-20261009.localhost')
            .replaceAll('http://browser-shop-refinements-20261009.localhost:18084', 'http://browser-shop-refinements-20261009.localhost');
        for (const [size, viewport] of sizes) {
            const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
            const page = await context.newPage();
            const runtime = watchRuntime(page);

            // Render-only preview: even an accidental form submission cannot reach the app.
            await context.route('**/*', route => {
                if (!['GET', 'HEAD'].includes(route.request().method())) {
                    return route.fulfill({ status: 418, body: 'Synthetic preview: submission blocked.' });
                }
                if (new URL(route.request().url()).pathname === `/__password-code-preview/${name}`) {
                    return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
                }
                return route.continue();
            });

            expect((await page.goto(previewUrl(name))).status()).toBe(200);
            await expect(page.getByRole('heading', { name: heading, level: 1, exact: true })).toBeVisible();
            expect(await page.locator('[id]').evaluateAll(elements => {
                const ids = elements.map(element => element.id).filter(Boolean);
                return ids.length === new Set(ids).size;
            })).toBe(true);

            if (name === 'forgot') {
                await expect(page.getByText(/Staff members: ask your shop administrator/i)).toBeVisible();
                await expect(page.getByRole('button', { name: 'Send email code' })).toBeVisible();
                await expect(page.locator('input[name="code"]')).toHaveCount(0);
            } else {
                const code = page.getByRole('textbox', { name: 'Six-digit email code' });
                await expect(code).toHaveAttribute('inputmode', 'numeric');
                await expect(code).toHaveAttribute('pattern', '[0-9]{6}');
                await expect(code).toHaveAttribute('maxlength', '6');
                await expect(code).toHaveAttribute('autocomplete', 'one-time-code');
                await expect(page.locator('input[name="challenge_id"]')).toHaveCount(1);
                await code.fill('12345');
                expect(await code.evaluate(element => element.checkValidity())).toBe(false);
                await code.fill('000000');
                expect(await code.evaluate(element => element.checkValidity())).toBe(true);
                await code.fill('');
                const password = page.locator('input[name="password"]');
                const confirmation = page.locator('input[name="password_confirmation"]');
                await expect(password).toHaveAttribute('minlength', '12');
                await expect(confirmation).toHaveAttribute('minlength', '12');
                await password.fill('short');
                expect(await password.evaluate(element => element.checkValidity())).toBe(false);
                await password.fill('');
                await expect(page.getByRole('button', { name: 'Send another code' })).toBeVisible();
                if (name === 'reset') {
                    await expect(page.getByRole('textbox', { name: 'Email address', exact: true })).toHaveAttribute('readonly', /^(|readonly)$/);
                } else {
                    await expect(page.getByText(/preview-admin@example\.test/)).toBeVisible();
                    if (name === 'change') {
                        await expect(page.locator('form:has(input[name="code"]) input[name="current_password"]')).toHaveCount(0);
                        await expect(page.locator('form:has(input[name="code"])')).toHaveAttribute('method', 'POST');
                    } else {
                        await expect(page.getByText(/staff member does not receive this code/i)).toBeVisible();
                    }
                }
            }

            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            await page.screenshot({ path: testInfo.outputPath(`${size}-${name}.png`), fullPage: true });
            runtime.assert();
            await context.close();
        }
    });
}

test('synthetic tenant login reaches the actual password code form with no password change', async ({ browser }) => {
    const fixture = JSON.parse(await readFile('storage/framework/testing/shop-refinements/fixture-private.json', 'utf8'));
    if (fixture.synthetic !== true || fixture.domain !== 'browser-shop-refinements-20261009.localhost') {
        throw new Error('This login check requires the separate synthetic review shop.');
    }
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const page = await context.newPage();
    const runtime = watchRuntime(page);
    const url = path => `http://${fixture.domain}${path}`;
    await page.goto(url('/login'));
    await page.getByLabel('Email address').fill(fixture.email);
    await page.getByLabel('Password', { exact: true }).fill(fixture.password);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await page.goto(url('/profile'));
    await expect(page).toHaveURL(/\/settings$/);
    await expect(page.locator('#main-content').getByRole('link', { name: 'Change password', exact: true })).toHaveCount(0);
    await page.goto(url('/password/change'));
    await page.getByLabel('Current password', { exact: true }).fill(fixture.password);
    await page.getByRole('button', { name: 'Send email code', exact: true }).click();
    await expect(page.getByRole('textbox', { name: 'Six-digit email code' })).toBeVisible();
    await expect(page.locator('form:has(input[name="code"]) input[name="current_password"]')).toHaveCount(0);
    await expect(page.locator('input[name="password"]')).toHaveValue('');
    await page.goto(url('/dashboard'));
    await expect(page).toHaveURL(/\/dashboard$/);
    runtime.assert();
    await context.close();
});
