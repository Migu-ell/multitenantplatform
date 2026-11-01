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
            await expect(page.getByText(/draft/i).first()).toBeVisible();
            await expect(page.locator('article')).toContainText('Miguel Romero');
            await expect(page.locator('article')).toContainText('John Angelo Carandang');
            await expect(page.locator('article')).toContainText('Jarell Cyrus Paulite');
            await expect(page.locator('article')).toContainText('23-30094@g.batstate-u.edu.ph');
            if (path === '/privacy') {
                await expect(page.locator('article')).toContainText('Hosting has not yet been established');
                await expect(page.locator('article')).toContainText('questionnaires, consent forms and evaluation notes manually, separately from the Platform');
                await expect(page.locator('article')).toContainText('Manual study records have their own retention rule');
                await expect(page.locator('article table').first()).not.toContainText('Voluntary evaluation');
            }
            expect(await page.locator('a[href$="policy-draft.md"]').count()).toBe(0);
            const opposite = path === '/terms' ? '/privacy' : '/terms';
            await expect(page.locator(`a[href="${centralPath(opposite)}"]`).first()).toBeVisible();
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

test('landing, registration notice and both login screens link to central policies', async ({ page }) => {
    for (const url of [centralPath('/'), centralPath('/register'), centralPath('/admin/login'), tenantPath('/login')]) {
        expect((await page.goto(url)).status()).toBe(200);
        for (const path of ['/terms', '/privacy']) {
            await expect(page.locator(`a[href="${centralPath(path)}"]`).first()).toBeVisible();
        }
    }
});

test('synthetic first-login popup is accessible and cannot submit unchecked acceptance', async ({ browser }, testInfo) => {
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
        await expect(dialog).toBeVisible();
        const checkbox = page.getByRole('checkbox', { name: /^I agree to the Terms and Conditions\.?$/ });
        await expect(checkbox).not.toBeChecked();
        await expect(page.getByText(/Privacy (Policy|Notice)/).first()).toBeVisible();
        await assertNoHorizontalOverflow(page);
        await assertAxeSeriousCritical(page);
        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();
        await page.getByRole('button', { name: 'Sign out instead', exact: true }).focus();
        await page.keyboard.press('Tab');
        await expect(dialog.locator('a').first()).toBeFocused();
        await page.screenshot({ path: testInfo.outputPath(`${size}-acceptance.png`), fullPage: true });
        const submit = page.getByRole('button', { name: 'Agree and continue', exact: true });
        if (await submit.isEnabled()) await submit.click();
        expect(submissions).toHaveLength(0);
        await checkbox.check();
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
    const databaseSource = await readFile('resources/js/offline-pos-db.js', 'utf8');
    await context.route('**/__legal-db.js', route => route.fulfill({ contentType: 'application/javascript', body: databaseSource }));
    await context.route('**/legal/accept', route => route.fulfill({ status: 200, contentType: 'text/html', body: html }));
    const page = await context.newPage();
    await page.goto(tenantPath('/legal/accept'));
    await expect(page.getByRole('dialog')).toBeVisible();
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
        }], { version: 'synthetic-legal', tax_basis_points: 0 });
        if (hasPending) {
            await db.enqueueOfflineSale(owner, {
                client_operation_id: crypto.randomUUID(),
                expected_tax_basis_points: 0,
                cart_items: [{ id: 999001, quantity: 1, expected_unit_price: '10.00', expected_identity_version: 'v1:' + 'b'.repeat(64) }],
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
                await expect(page.getByRole('dialog')).toBeVisible();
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
