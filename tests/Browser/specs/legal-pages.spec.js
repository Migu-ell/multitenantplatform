import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { centralPath, tenantPath } from '../support/environment.js';
import { assertAxeSeriousCritical, assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const sizes = [
    ['desktop', { width: 1440, height: 1000 }],
    ['mobile', { width: 390, height: 844 }],
];

for (const [path, title, sectionCount] of [
    ['/terms', 'Terms and Conditions', 7],
    ['/privacy', 'Privacy Policy', 7],
]) {
    test(`${title} is readable with working navigation on desktop and mobile`, async ({ browser }, testInfo) => {
        for (const [size, viewport] of sizes) {
            const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
            const page = await context.newPage();
            const runtime = watchRuntime(page);
            expect((await page.goto(centralPath(path))).status()).toBe(200);
            await expect(page.getByRole('heading', { name: title, level: 1, exact: true })).toBeVisible();
            await expect(page.locator('h1')).toHaveCount(1);
            await expect(page.locator('article h2')).toHaveCount(sectionCount);
            await expect(page.locator('.legal-draft-pill')).toHaveCount(0);
            await expect(page.locator('a.legal-back')).toHaveAttribute('href', '/');
            await expect(page.locator('article')).toContainText('Miguel Romero');
            await expect(page.locator('article')).toContainText('John Angelo Carandang');
            await expect(page.locator('article')).toContainText('Jarell Cyrus Paulite');
            await expect(page.locator('article')).toContainText('23-30094@g.batstate-u.edu.ph');
            if (path === '/privacy') {
                await expect(page.locator('article')).toContainText('team-managed rehearsal infrastructure');
                await expect(page.locator('article')).not.toContainText('5 professionals and 5 end users');
                await expect(page.locator('article')).not.toContainText('Business and customer examples must be fictional');
                await expect(page.locator('article')).not.toContainText('Fictional shop, customer');
                await expect(page.locator('article')).not.toContainText('Avoid real customer data and unnecessary sensitive information');
                await expect(page.locator('article')).not.toContainText('Defense materials use fictional examples');
                await expect(page.locator('article')).toContainText('Shop, customer, product, sale, quotation and repair entries');
                await expect(page.locator('article')).toContainText('These grounds do not give blanket permission to collect sensitive information');
                await expect(page.locator('article')).toContainText('No fixed automatic deletion date is currently configured');
                await expect(page.locator('article')).toContainText('questionnaires, consent forms and evaluation notes manually, separately from the Platform');
                await expect(page.locator('article')).toContainText('Manual study records have their own retention rule');
                await expect(page.locator('article table').first()).not.toContainText('Voluntary evaluation');
            }
            if (path === '/terms') {
                await expect(page.locator('article')).not.toContainText('5 professional evaluators and 5 end users');
                await expect(page.locator('article')).not.toContainText('Shop, customer, staff and business examples must be fictional');
                await expect(page.locator('article')).not.toContainText('Test sales, reports and printouts are simulated records');
                await expect(page.getByRole('heading', { name: '1. Project and shop access', exact: true })).toBeVisible();
                await expect(page.locator('article')).toContainText('Accepting these Terms does not give permission to make audio/video recordings or publish identifiable comments');
            }
            expect(await page.locator('a[href$="policy-draft.md"]').count()).toBe(0);
            const opposite = path === '/terms' ? '/privacy' : '/terms';
            await expect(page.locator(`a[href="${opposite}"]`).first()).toBeVisible();
            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            const toc = page.locator(size === 'mobile' ? '.legal-mobile-toc nav' : '.legal-toc nav');
            if (size === 'mobile') {
                const summary = page.locator('summary');
                if (await summary.count()) await summary.first().click();
            }
            const firstSection = toc.locator('a[href^="#"]').first();
            const sectionId = await firstSection.getAttribute('href');
            await firstSection.click();
            await expect(page.locator(`[id="${sectionId.slice(1)}"]`)).toBeInViewport();
            await page.goto(centralPath(path));
            await page.screenshot({ path: testInfo.outputPath(`${size}-${path.slice(1)}.png`), fullPage: true });
            runtime.assert();
            await context.close();
        }
    });
}

test('landing, registration notice and both login screens link to policies on their own host', async ({ page }) => {
    for (const url of [centralPath('/'), centralPath('/register'), centralPath('/admin/login'), tenantPath('/login')]) {
        expect((await page.goto(url)).status()).toBe(200);
        if (url === tenantPath('/login')) await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
        for (const path of ['/terms', '/privacy']) {
            await expect(page.locator(`a[href="${path}"]`).first()).toBeVisible();
        }
    }
});

test('tenant login previews Terms immediately and keeps server consent account-specific', async ({ browser }, testInfo) => {
    for (const [size, viewport] of sizes) {
        const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
        const page = await context.newPage();
        const pageErrors = [];
        page.on('pageerror', error => pageErrors.push(error.message));
        const submissions = [];
        const accepted = new Set();
        await context.route('**/login', async route => {
            if (route.request().method() !== 'POST') return route.continue();
            const fields = Object.fromEntries([...route.request().postData().matchAll(/name="([^"]+)"\r\n\r\n([^\r]*)/g)].map(match => [match[1], match[2]]));
            submissions.push(fields);
            expect(route.request().headers().accept).toBe('application/json');
            if (fields.password === 'Synthetic wrong password') {
                return route.fulfill({ status: 422, json: { errors: { email: ['These credentials do not match our records.'] } } });
            }
            if (!accepted.has(fields.email) && fields.terms_accepted !== '1') {
                return route.fulfill({ status: 422, json: { errors: { terms_accepted: ['Read and agree to the Terms to continue.'] } } });
            }
            accepted.add(fields.email);
            return route.fulfill({ json: { redirect_to: tenantPath('/__synthetic-dashboard') } });
        });
        await context.route('**/__synthetic-dashboard', route => route.fulfill({
            contentType: 'text/html',
            body: '<main><h1>Synthetic signed-in dashboard</h1><a href="/login">Sign out of synthetic session</a></main>',
        }));
        await page.goto(tenantPath('/login'));
        const open = page.getByRole('button', { name: 'Review Terms and Conditions', exact: true });
        const login = page.getByRole('button', { name: 'Log in', exact: true });
        const agreement = page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions', exact: true, includeHidden: true });
        const password = page.getByLabel('Password', { exact: true });
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(agreement).not.toBeChecked();
        await dialog.getByRole('button', { name: 'Agree', exact: true }).click();
        await expect(agreement).toBeChecked();
        await expect(login).toBeEnabled();
        await page.getByLabel('Email or staff username', { exact: true }).fill('synthetic-intercepted-user');
        await expect(agreement).toBeChecked();
        await agreement.uncheck();
        await password.fill('Synthetic wrong password');
        await login.click();
        await expect(page.getByText('These credentials do not match our records.', { exact: true })).toBeVisible();
        await expect(password).toHaveValue('');
        await expect(agreement).toBeVisible();
        await expect(dialog).not.toBeVisible();

        await password.fill('Synthetic accepted password');
        await login.click();
        await expect(dialog).toBeVisible();
        expect(submissions).toHaveLength(2);
        await expect(password).toHaveValue('Synthetic accepted password');
        await expect(dialog.locator('.legal-prose').first()).toContainText('Access is free and planned for one calendar month');
        await expect(dialog.locator('.legal-prose').last()).toContainText('team-managed rehearsal infrastructure');
        await dialog.getByRole('button', { name: 'Agree', exact: true }).focus();
        await page.keyboard.press('Tab');
        expect(await dialog.evaluate(node => node.contains(document.activeElement))).toBe(true);
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        await page.screenshot({ path: testInfo.outputPath(size + '-login-policies.png'), fullPage: true });
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(dialog).not.toBeVisible();
        await expect(login).toBeFocused();
        await expect(agreement).not.toBeChecked();

        await agreement.click();
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).not.toBeVisible();
        await expect(agreement).toBeFocused();
        await expect(agreement).not.toBeChecked();
        await login.click();
        await expect(dialog).toBeVisible();
        const beforeAgree = submissions.length;
        await dialog.getByRole('button', { name: 'Agree', exact: true }).click();
        await expect(agreement).toBeChecked();
        await expect(password).toHaveValue('Synthetic accepted password');
        expect(submissions).toHaveLength(beforeAgree);
        await page.getByLabel('Email or staff username', { exact: true }).fill('another-synthetic-user');
        await expect(agreement).toBeVisible();
        await expect(agreement).not.toBeChecked();
        await login.click();
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Agree', exact: true }).click();
        await login.click();
        await expect(page.getByRole('heading', { name: 'Synthetic signed-in dashboard' })).toBeVisible();
        expect(submissions.at(-1).terms_accepted).toBe('1');
        expect(submissions.at(-1).terms_version).toBeTruthy();

        await page.getByRole('link', { name: 'Sign out of synthetic session' }).click();
        await expect(agreement).not.toBeVisible();
        await expect(open).not.toBeVisible();
        await page.getByLabel('Email or staff username', { exact: true }).fill('another-synthetic-user');
        await password.fill('Synthetic accepted password');
        await login.click();
        await expect(page.getByRole('heading', { name: 'Synthetic signed-in dashboard' })).toBeVisible();
        expect(submissions.at(-1).terms_accepted).toBeUndefined();
        await page.getByRole('link', { name: 'Sign out of synthetic session' }).click();
        await expect(dialog).not.toBeVisible();
        await page.getByLabel('Email or staff username', { exact: true }).fill('unaccepted-third-user');
        await password.fill('Synthetic accepted password');
        await login.click();
        await expect(dialog).toBeVisible();
        await expect(agreement).not.toBeChecked();
        expect(pageErrors).toEqual([]);
        await context.close();
    }
});

test('tenant login explains a changed Terms version without accepting it', async ({ page }) => {
    let submissions = 0;
    await page.route('**/login', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        submissions += 1;
        return route.fulfill({ status: 422, json: { errors: { terms_version: ['The Terms changed. Refresh this page and review the current version.'] } } });
    });
    await page.goto(tenantPath('/login'));
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.getByLabel('Email or staff username', { exact: true }).fill('synthetic-intercepted-user');
    await page.getByLabel('Password', { exact: true }).fill('Synthetic accepted password');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page.getByText('The Terms changed. Refresh this page and review the current version.', { exact: true })).toBeVisible();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    await expect(page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions', exact: true })).toBeVisible();
    expect(submissions).toBe(1);
});

test('tenant login can retry a network failure after cancelling the preview', async ({ page }) => {
    let posts = 0;
    await page.route('**/login', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        posts += 1;
        if (posts === 1) return route.abort('failed');
        return route.fulfill({ json: { redirect_to: tenantPath('/__synthetic-dashboard') } });
    });
    await page.route('**/__synthetic-dashboard', route => route.fulfill({
        contentType: 'text/html', body: '<h1>Synthetic successful retry</h1>',
    }));
    await page.goto(tenantPath('/login'));
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.getByLabel('Email or staff username', { exact: true }).fill('synthetic-retry-user');
    await page.getByLabel('Password', { exact: true }).fill('Synthetic unsent password');
    const login = page.getByRole('button', { name: 'Log in', exact: true });
    await login.click();
    await expect(page.getByRole('alert')).toContainText('Could not connect.');
    await expect(login).toBeEnabled();
    await expect(page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions', exact: true })).toBeVisible();
    await login.click();
    await expect(page.getByRole('heading', { name: 'Synthetic successful retry' })).toBeVisible();
    expect(posts).toBe(2);
});

test('tenant login waits for the server agreement prompt without JavaScript', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false, serviceWorkers: 'block' });
    const page = await context.newPage();
    await page.goto(tenantPath('/login'));
    await expect(page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions.', exact: true })).not.toBeVisible();
    await expect(page.getByText('Read Terms and Conditions and Privacy Notice', { exact: true })).not.toBeVisible();
    await expect(page.getByRole('button', { name: 'Log in', exact: true })).toBeEnabled();
    const fallback = await readFile('storage/framework/testing/legal-pages/login-agreement-error-preview.html', 'utf8');
    let posts = 0;
    await context.route('**/login', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        posts += 1;
        return route.fulfill({ contentType: 'text/html', body: fallback });
    });
    await page.getByLabel('Email or staff username', { exact: true }).fill('synthetic-intercepted-user');
    await page.getByLabel('Password', { exact: true }).fill('Synthetic accepted password');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page.getByText('Read and agree to the Terms to continue.', { exact: true })).toBeVisible();
    await page.getByText('Read Terms and Conditions and Privacy Notice', { exact: true }).click();
    await expect(page.getByRole('checkbox', { name: 'I agree to the Terms and Conditions.', exact: true })).toBeVisible();
    expect(posts).toBe(1);
    await context.close();
});

test('same-shell policy renewal requires an explicit agreement and supports keyboard cancellation', async ({ browser }, testInfo) => {
    const html = await readFile('storage/framework/testing/legal-pages/accept-preview.html', 'utf8');
    for (const [size, viewport] of sizes) {
        const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
        const page = await context.newPage();
        const runtime = watchRuntime(page);
        const submissions = [];
        await page.route('**/legal/accept', async route => {
            if (route.request().method() === 'GET') {
                return route.fulfill({ status: 200, contentType: 'text/html', body: html });
            }
            submissions.push(route.request().postData());
            return route.fulfill({ status: 200, contentType: 'text/html', body: '<main><h1>Accepted in synthetic preview</h1></main>' });
        });
        await page.goto(centralPath('/legal/accept'));
        const dialog = page.getByRole('dialog');
        const open = page.getByRole('button', { name: 'Review Terms and Conditions', exact: true });
        const submit = page.getByRole('button', { name: 'Continue to workspace', exact: true });
        await expect(submit).toBeDisabled();
        await expect(page.locator('input[name="password"]')).toHaveCount(0);
        await open.click();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('heading', { name: 'Privacy Notice', exact: true })).toBeVisible();
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        await page.keyboard.press('Escape');
        await expect(dialog).not.toBeVisible();
        await expect(open).toBeFocused();
        await expect(submit).toBeDisabled();
        await open.click();
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(submit).toBeDisabled();
        await open.click();
        await page.screenshot({ path: testInfo.outputPath(`${size}-acceptance.png`), fullPage: true });
        expect(submissions).toHaveLength(0);
        await dialog.getByRole('button', { name: 'Agree', exact: true }).click();
        await expect(submit).toBeEnabled();
        await submit.click();
        await expect(page.getByRole('heading', { name: 'Accepted in synthetic preview' })).toBeVisible();
        expect(submissions).toHaveLength(1);
        expect(submissions[0]).toContain('terms_accepted');
        runtime.assert();
        await context.close();
    }
});

async function tenantAcceptancePreview(context) {
    const html = await readFile('storage/framework/testing/legal-pages/tenant-accept-preview.html', 'utf8');
    const databaseSource = (await readFile('resources/js/offline-pos-db.js', 'utf8')).replace("'./delivery-picks'", "'/__legal-delivery.js'");
    const deliverySource = await readFile('resources/js/delivery-picks.js', 'utf8');
    await context.route('**/__legal-delivery.js', route => route.fulfill({ contentType: 'application/javascript', body: deliverySource }));
    await context.route('**/__legal-db.js', route => route.fulfill({ contentType: 'application/javascript', body: databaseSource }));
    await context.route('**/legal/accept', route => route.fulfill({ status: 200, contentType: 'text/html', body: html }));
    const page = await context.newPage();
    await page.goto(tenantPath('/legal/accept'));
    await expect(page.getByRole('button', { name: 'Review Terms and Conditions', exact: true })).toBeVisible();
    await expect.poll(() => page.evaluate(() => Boolean(window.Alpine))).toBe(true);
    return page;
}

async function prepareOfflineStorage(page, pending) {
    return page.evaluate(async hasPending => {
        const db = await import('/__legal-db.js');
        const owner = document.querySelector('meta[name="magjp-offline-owner-key"]').content;
        db.rememberOfflineOwnerKey(owner);
        await db.initializeOfflinePosOwner(owner);
        await db.saveCatalogSnapshot(owner, [{
            id: 999001, name: 'Synthetic legal logout item', sku: 'LEGAL-LOGOUT',
            price: '10.00', stock: 5, tracks_stock: true, uom: 'piece',
            identity_version: 'v1:' + 'b'.repeat(64),
            tracks_expiry: false,
            stock_deliveries: [{ id: 1, remaining_quantity: 5 }],
        }], { version: 'synthetic-legal', tax_basis_points: 0 });
        if (hasPending) {
            await db.enqueueOfflineSale(owner, {
                client_operation_id: crypto.randomUUID(),
                expected_tax_basis_points: 0,
                cart_items: [{ id: 999001, quantity: 1, expected_unit_price: '10.00', expected_identity_version: 'v1:' + 'b'.repeat(64), delivery_allocations: [{ delivery_id: 1, quantity: 1 }] }],
            });
        }
        return await db.listOfflineSales(owner);
    }, pending);
}

test('tenant acceptance sign-out preserves pending sales and signs out only with an empty outbox', async ({ browser }, testInfo) => {
    for (const [size, viewport] of sizes) {
        for (const pending of [true, false]) {
            const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
            const posts = [];
            await context.route('**/logout', async route => {
                posts.push({ headers: route.request().headers(), method: route.request().method() });
                return route.fulfill({ status: 200, json: { redirect_to: tenantPath('/login') } });
            });
            const page = await tenantAcceptancePreview(context);
            const runtime = watchRuntime(page);
            const originalSales = await prepareOfflineStorage(page, pending);
            const dialogs = [];
            page.on('dialog', async dialog => { dialogs.push(dialog.message()); await dialog.accept(); });
            await page.getByRole('button', { name: 'Sign out instead', exact: true }).click();
            if (pending) {
                await expect.poll(() => dialogs.length).toBe(1);
                expect(dialogs[0]).toContain('1 sale remain in the offline queue');
                expect(posts).toHaveLength(0);
                const retainedSales = await page.evaluate(async () => {
                    const db = await import('/__legal-db.js');
                    return await db.listOfflineSales(document.querySelector('meta[name="magjp-offline-owner-key"]').content);
                });
                expect(retainedSales).toEqual(originalSales);
                await expect(page.getByRole('heading', { name: 'Review updated terms', exact: true })).toBeVisible();
                await assertNoHorizontalOverflow(page);
                await assertAxeSeriousCritical(page);
                await page.screenshot({ path: testInfo.outputPath(`${size}-tenant-acceptance.png`), fullPage: true });
            } else {
                await expect(page).toHaveURL(tenantPath('/login'));
                expect(posts).toHaveLength(1);
                expect(posts[0].headers['x-magjp-pwa-logout']).toBe('1');
                expect(posts[0].headers.accept).toBe('application/json');
                expect(dialogs).toEqual([]);
            }
            runtime.assert();
            await context.close();
        }
    }
});

