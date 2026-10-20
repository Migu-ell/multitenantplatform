import { randomUUID } from 'node:crypto';
import { mkdir } from 'node:fs/promises';
import { test, expect } from '@playwright/test';
import { assertAxeSeriousCritical, assertNoHorizontalOverflow, watchRuntime } from '../support/quality.js';

const tenantURL = process.env.HISTORY_IMPORT_TENANT_URL ?? 'http://browser-history-import-20261006.localhost:18084';
const reviewDir = '.impeccable/review/history-import';
const sizes = [
    ['desktop', { width: 1440, height: 1000 }],
    ['mobile', { width: 390, height: 844 }],
];

function tenantPath(path = '/') {
    return new URL(path, tenantURL).toString();
}

async function checkPage(page, screenshotPath) {
    await assertNoHorizontalOverflow(page);
    await assertAxeSeriousCritical(page);
    await mkdir(reviewDir, { recursive: true });
    await page.screenshot({ path: screenshotPath, fullPage: true });
}

function salesCsv(sourceIds, sku) {
    const dates = ['2026-08-01 09:00:00', '2026-08-08 09:00:00', '2026-08-15 09:00:00'];
    const lines = sourceIds.map((id, index) => `${id},${dates[index]},${sku},2,10.00,20.00,20.00`);
    return ['source_id,sold_at,sku,quantity,unit_price,total,paid', ...lines].join('\n') + '\n';
}

async function uploadCsv(page, sourceSystem, body) {
    await page.goto(tenantPath('/history-imports'));
    await expect(page.getByRole('heading', { name: 'Import history', level: 1 })).toBeVisible();
    await page.locator('#history_file').setInputFiles({ name: 'synthetic-sales.csv', mimeType: 'text/csv', buffer: Buffer.from(body) });
    await page.getByLabel('Source label').fill(sourceSystem);
    await page.getByRole('button', { name: 'Upload and continue' }).click();
    await expect(page.getByRole('heading', { name: 'Map sales history', level: 1 })).toBeVisible();
}

async function prepare(page) {
    for (const field of ['source_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'total', 'paid']) {
        await expect(page.locator(`#history-mapping-${field}`)).toHaveValue(field);
    }
    await page.getByRole('button', { name: 'Validate and review' }).click();
    await expect(page.getByRole('heading', { name: 'Sales history import', level: 1 })).toBeVisible();
}

for (const [size, viewport] of sizes) {
    test(`${size} sales history validates missing products and imports past sales without stock movement`, async ({ browser }) => {
        const authState = `storage/framework/testing/history-import/${size}-auth.json`;
        const context = await browser.newContext({ viewport, storageState: authState, serviceWorkers: 'block' });
        const page = await context.newPage();
        const runtime = watchRuntime(page);
        const run = randomUUID().slice(0, 8);
        const sourceSystem = `ui-${size}-${run}`;

        await page.goto(tenantPath('/products?q=HISTORY-USB'));
        const productRow = page.locator('tr', { hasText: 'HISTORY-USB' });
        await expect(productRow).toBeVisible();
        await expect(productRow).toContainText('200');
        await uploadCsv(page, `${sourceSystem}-bad`, salesCsv([`${run}-missing`], 'UNKNOWN-SKU'));
        await checkPage(page, `${reviewDir}/${size}-mapping.png`);
        await prepare(page);
        await expect(page.getByRole('heading', { name: 'Rows to correct' })).toBeVisible();
        await expect(page.getByText('Match this SKU to an existing product, or add a new product before importing.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Import history' })).toHaveCount(0);
        await checkPage(page, `${reviewDir}/${size}-errors.png`);

        await page.getByRole('link', { name: 'Upload a corrected file' }).click();
        await checkPage(page, `${reviewDir}/${size}-index.png`);
        const ids = [1, 2, 3].map(number => `${run}-sale-${number}`);
        await uploadCsv(page, sourceSystem, salesCsv(ids, 'HISTORY-USB'));
        await prepare(page);
        const summary = page.locator('.import-summary-rail');
        await expect(summary).toContainText('3');
        await expect(page.getByText('2026-08-01', { exact: false })).toBeVisible();
        await expect(page.getByText('2026-08-15', { exact: false })).toBeVisible();
        await expect(page.getByRole('checkbox', { name: /I reviewed the counts/ })).not.toBeChecked();
        await checkPage(page, `${reviewDir}/${size}-ready.png`);
        await page.getByRole('checkbox', { name: /I reviewed the counts/ }).check();
        await page.getByRole('button', { name: 'Import history' }).click();
        await expect.poll(async () => {
            await page.reload();
            return (await page.locator('.status-badge[aria-label^="Import status:"]').textContent())?.trim();
        }, { timeout: 30_000 }).toBe('Completed');
        await expect(page.getByText('Created records')).toBeVisible();
        await checkPage(page, `${reviewDir}/${size}-completed.png`);

        await page.goto(tenantPath('/products?q=HISTORY-USB'));
        await expect(page.locator('tr', { hasText: 'HISTORY-USB' })).toContainText('200');
        runtime.assert();
        await context.close();
    });
}
