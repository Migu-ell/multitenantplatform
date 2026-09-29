import { test, expect } from '@playwright/test';
import {
    authState,
    tenantPath,
} from '../support/environment.js';
import {
    assertAxeSeriousCritical,
    assertMinimumTouchTargets,
    assertNoHorizontalOverflow,
    watchRuntime,
} from '../support/quality.js';

const supportedViewports = new Set([
    'mobile-360',
    'mobile-390',
    'tablet-portrait',
    'tablet-landscape',
    'desktop',
]);

function fixtureSku(testInfo, suffix) {
    return `BROWSER-${testInfo.project.name.toUpperCase()}-${suffix}`.replace(
        /[^A-Z0-9-]/g,
        '-',
    );
}

function csvFixture(sku) {
    return [
        'Item Code,Description,Retail Price,Group,Cost,QOH',
        `${sku},Browser import item,49.50,Test inventory,30.00,5`,
    ].join('\n');
}

// This deliberately tiny, invented export exercises the verified adapter without
// embedding, reading, or uploading any customer-provided CESSNET data.
function cessnetFixture() {
    return [
        'BEGIN TRANSACTION;',
        'CREATE TABLE IF NOT EXISTS "categories" (',
        '    "id" INTEGER,',
        '    "name" TEXT NOT NULL UNIQUE,',
        '    PRIMARY KEY("id" AUTOINCREMENT)',
        ');',
        'CREATE TABLE IF NOT EXISTS "products" (',
        '    "id" INTEGER,',
        '    "sku" TEXT UNIQUE,',
        '    "name" TEXT,',
        '    "price" REAL,',
        '    "stock" INTEGER,',
        '    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,',
        '    "category" TEXT,',
        '    "uom" TEXT,',
        '    "alt_uom" TEXT DEFAULT NULL,',
        '    "alt_factor" REAL DEFAULT 1,',
        '    "alt_price" REAL DEFAULT NULL,',
        '    "cost" REAL DEFAULT 0,',
        '    "critical_stock" REAL DEFAULT 10,',
        '    PRIMARY KEY("id" AUTOINCREMENT)',
        ');',
        "INSERT INTO \"categories\" VALUES (1,'Test inventory');",
        "INSERT INTO \"products\" VALUES (1,'BROWSER-CESSNET-1','Adapter fixture item',99.00,4,'2026-01-01 00:00:00','Test inventory','piece',NULL,1.0,NULL,70.00,2.0);",
        "INSERT INTO \"users\" VALUES (1,'Ignored fixture user');",
        'INSERT INTO "sales" VALUES (1,99.00);',
        'COMMIT;',
    ].join('\n');
}

async function upload(page, file) {
    await page.getByLabel(/Inventory file/).setInputFiles(file);
    await page.getByRole('button', { name: 'Upload and continue' }).click();
    await expect(page).toHaveURL(/\/import\/[^/]+\/mapping$/);
}

async function assertImportPageQuality(page, runtime) {
    await assertNoHorizontalOverflow(page);
    await assertMinimumTouchTargets(page);
    await assertAxeSeriousCritical(page);
    runtime.assert();
}

test.describe('shop-admin inventory import wizard', () => {
    test.use({ storageState: authState('shop_admin') });

    test('form meets the responsive accessibility gate before any import is submitted', async ({
        page,
    }, testInfo) => {
        test.skip(
            !supportedViewports.has(testInfo.project.name),
            'Release coverage is limited to the documented supported viewports.',
        );

        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/import'));

        await expect(
            page.getByRole('heading', { name: 'Import inventory' }),
        ).toBeVisible();
        await expect(
            page.getByText('CESSNET validates and previews the file before it writes any inventory records.'),
        ).toBeVisible();
        await assertImportPageQuality(page, runtime);
    });

    test('uploads, maps, previews without a write, and confirms a synthetic CSV', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'A single state-changing CSV workflow preserves the production upload limit.',
        );

        const runtime = watchRuntime(page);
        const sku = fixtureSku(testInfo, 'CSV');

        await page.goto(tenantPath('/import'));
        const fileInput = page.getByLabel(/Inventory file/);
        await fileInput.focus();
        await expect(fileInput).toBeFocused();
        await upload(page, {
            name: 'browser-import.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(csvFixture(sku)),
        });

        await expect(
            page.getByRole('heading', { name: 'Source column mapping' }),
        ).toBeVisible();
        await expect(
            page.getByText('Product data is not written during this step.'),
        ).toBeVisible();
        await assertImportPageQuality(page, runtime);

        const requiredSelects = [
            page.locator('#mapping-sku'),
            page.locator('#mapping-name'),
            page.locator('#mapping-price'),
        ];
        for (const select of requiredSelects) {
            await select.focus();
            await expect(select).toBeFocused();
            await page.keyboard.press('ArrowDown');
            await page.keyboard.press('ArrowUp');
        }
        await page.locator('#mapping-sku').selectOption('Item Code');
        await page.locator('#mapping-name').selectOption('Description');
        await page.locator('#mapping-price').selectOption('Retail Price');

        await page.getByRole('button', { name: 'Validate and review' }).click();
        await expect(page).toHaveURL(/\/import\/[^/]+$/);
        await expect(
            page.getByRole('heading', { name: 'Ready for confirmation' }),
        ).toBeVisible();
        await expect(page.getByText('Valid rows')).toBeVisible();
        await expect(page.getByText('New products')).toBeVisible();
        await expect(page.getByText('Created products')).toHaveCount(0);
        await assertImportPageQuality(page, runtime);

        const confirmation = page.getByLabel(/I reviewed the counts/i);
        await confirmation.focus();
        await page.keyboard.press('Space');
        await expect(confirmation).toBeChecked();
        const submit = page.getByRole('button', {
            name: 'Confirm inventory import',
        });
        await submit.focus();
        await page.keyboard.press('Enter');

        await expect(
            page.getByRole('heading', { name: 'Completed result' }),
        ).toBeVisible();
        await expect(page.getByText('Created products')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Download result report' })).toBeVisible();
        await assertImportPageQuality(page, runtime);

        const statusPanel = page.locator('[x-data="inventoryImportStatus"]');
        await expect(statusPanel).toHaveAttribute('data-poll', 'false');
        const statusResult = await statusPanel.evaluate(async (element) => {
            const response = await fetch(element.dataset.statusUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            return {
                status: response.status,
                payload: await response.json(),
            };
        });
        expect(statusResult.status).toBe(200);
        const statusPayload = statusResult.payload;
        expect(statusPayload.data).toMatchObject({
            status: 'completed',
            status_label: 'Completed',
            terminal: true,
        });
        expect(statusPayload.data).not.toHaveProperty('source_path');
        expect(statusPayload.data).not.toHaveProperty('source_sha256');

        const statusResponsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                /\/import\/[^/]+\/status$/.test(response.url()),
        );
        const reloadPromise = page.waitForEvent('load');
        await statusPanel.evaluate((element) => {
            window.Alpine.$data(element).refresh();
        });

        expect((await statusResponsePromise).status()).toBe(200);
        await reloadPromise;
        await expect(
            page.getByRole('heading', { name: 'Completed result' }),
        ).toBeVisible();
    });

    test('keeps the CESSNET adapter read-only and explicitly scoped', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'tablet-landscape',
            'A single verified legacy upload preserves the production upload limit.',
        );

        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/import'));
        await upload(page, {
            name: 'browser-cessnet.sql',
            mimeType: 'text/plain',
            buffer: Buffer.from(cessnetFixture()),
        });

        await expect(
            page.getByRole('heading', { name: 'Verified CESSNET mapping' }),
        ).toBeVisible();
        await expect(
            page.getByText('CESSNET mapping is read-only. Users, customers, sales, repairs, and other legacy tables are ignored.'),
        ).toBeVisible();
        await expect(page.getByText('Product identity')).toBeVisible();
        await expect(page.getByText('Catalog values')).toBeVisible();
        await expect(page.getByText('Stock values')).toBeVisible();
        await assertImportPageQuality(page, runtime);
    });

    test('keeps the required file error keyboard-reachable before submission', async ({
        page,
    }, testInfo) => {
        test.skip(
            !supportedViewports.has(testInfo.project.name),
            'Release coverage is limited to the documented supported viewports.',
        );

        const runtime = watchRuntime(page);
        await page.goto(tenantPath('/import'));
        const fileInput = page.getByLabel(/Inventory file/);
        await fileInput.focus();
        await expect(fileInput).toBeFocused();
        await expect(fileInput).toHaveAttribute('required', '');
        expect(
            await fileInput.evaluate((input) => input.validity.valueMissing),
        ).toBe(true);
        await expect(fileInput).toHaveAttribute(
            'aria-describedby',
            /inventory-file-help/,
        );
        await assertImportPageQuality(page, runtime);
    });

    test('retains import access and reflow at an effective 200 percent zoom', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'Desktop viewport is halved to emulate 200% browser zoom.',
        );

        await page.setViewportSize({ width: 720, height: 450 });
        await page.goto(tenantPath('/import'));

        await assertNoHorizontalOverflow(page);
        await expect(
            page.getByRole('heading', { name: 'Import inventory' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Upload and continue' }),
        ).toBeVisible();
    });
});

for (const role of ['cashier', 'technician']) {
    test.describe(`${role} cannot access shop-admin import batches`, () => {
        test.use({ storageState: authState(role) });

        test('is denied the import entry route', async ({ page }) => {
            const response = await page.goto(tenantPath('/import'));

            expect(response?.status()).toBe(403);
            await expect(page.getByText('403')).toBeVisible();
        });
    });
}
