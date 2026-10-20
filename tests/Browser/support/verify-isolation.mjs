import assert from 'node:assert/strict';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { chromium } from '@playwright/test';
import { credentials } from './environment.js';

// Additive local rehearsal: reads A and writes one repeatable synthetic sale in B.
// Never prepares fixtures or changes existing A business records.
const fixture = JSON.parse(await readFile('storage/framework/testing/browser-isolation-fixture.json', 'utf8'));
assert.equal(fixture.synthetic, true);
assert.equal(fixture.central_database, 'magjp_browser');
assert.equal(fixture.tenant_id, 'browser-isolation-b');
assert.equal(fixture.domain, 'browser-isolation-b.localhost');
const aOrigin = 'http://browser-e2e.localhost';
const bOrigin = 'http://browser-isolation-b.localhost';
const output = 'storage/framework/testing/p0-two-tenant-live';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();

function databaseSnapshot() {
    // This Node harness runs inside Sail. The helper only reads tenant tables.
    // Browser URLs omit the published host port inside Docker; restore the
    // configured host URLs for the helper's existing safety guard.
    assert.match(process.env.BROWSER_APP_PORT, /^\d+$/);
    return JSON.parse(execFileSync('php', ['tests/Browser/support/isolation-fixture.php', 'snapshot'], {
        encoding: 'utf8',
        env: {
            ...process.env,
            BROWSER_BASE_URL: `http://localhost:${process.env.BROWSER_APP_PORT}`,
            BROWSER_TENANT_URL: `http://browser-e2e.localhost:${process.env.BROWSER_APP_PORT}`,
        },
    })).snapshots;
}

async function login(context, origin, email) {
    const page = await context.newPage();
    await page.goto(`${origin}/login`);
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password').fill(credentials.shop_admin.password);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.waitForURL('**/dashboard');
    return page;
}

async function request(page, path, payload) {
    return page.evaluate(async ({ path, payload }) => {
        const response = await fetch(path, {
            method: payload ? 'POST' : 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(payload ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } : {}),
            },
            ...(payload ? { body: JSON.stringify(payload) } : {}),
        });
        return { status: response.status, body: await response.json() };
    }, { path, payload });
}

try {
    const databaseBefore = databaseSnapshot();
    const a = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const b = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const pageA = await login(a, aOrigin, credentials.shop_admin.email);
    const pageB = await login(b, bOrigin, fixture.admin_email);
    const catalogA = await request(pageA, '/sales/offline-catalog');
    const reportA = await request(pageA, '/dashboard/snapshot');
    const catalogB = await request(pageB, '/sales/offline-catalog');
    assert.equal(catalogA.status, 200);
    assert.equal(catalogB.status, 200);
    assert.equal(reportA.status, 200);
    const productB = catalogB.body.data.find(({ id }) => id === fixture.matching_product_ids[0]);
    const productA = catalogA.body.data.find(({ id }) => id === productB.id);
    assert.ok(productA);
    assert.equal(productA.sku, productB.sku);
    assert.notEqual(productA.name, productB.name);

    const operationPath = `${output}/operation.json`;
    let operation;
    try {
        operation = JSON.parse(await readFile(operationPath, 'utf8'));
    } catch (error) {
        if (error.code !== 'ENOENT') throw error;
        operation = {
            client_operation_id: crypto.randomUUID(), occurred_at: new Date().toISOString(),
            payment_method: 'cash', amount_paid: '100.00', discount: '0.00', discount_type: 'amount',
            expected_tax_basis_points: catalogB.body.meta.tax_basis_points,
            cart_items: [{ id: productB.id, quantity: 1, expected_unit_price: productB.price,
                expected_identity_version: productB.identity_version }],
        };
        await writeFile(operationPath, JSON.stringify(operation, null, 2), { flag: 'wx' });
    }
    const first = await request(pageB, '/sales/offline-sync', operation);
    assert.ok([200, 201].includes(first.status), `B sale failed: ${first.status}`);
    const replay = await request(pageB, '/sales/offline-sync', operation);
    assert.equal(replay.status, 200);
    assert.equal(replay.body.data.replayed, true);
    assert.equal(replay.body.data.sale_id, first.body.data.sale_id);
    const afterB = await request(pageB, '/sales/offline-catalog');
    assert.equal(afterB.body.data.find(({ id }) => id === productB.id).stock,
        productB.stock - (first.status === 201 ? 1 : 0));
    assert.deepEqual((await request(pageA, '/sales/offline-catalog')).body.data, catalogA.body.data);
    const reportAfterA = await request(pageA, '/dashboard/snapshot');
    assert.deepEqual(reportAfterA.body.data.sales_today, reportA.body.data.sales_today);
    assert.deepEqual(reportAfterA.body.data.recent_sales, reportA.body.data.recent_sales);

    const mismatches = [];
    for (const [source, sourcePage, destination] of [[a, pageA, bOrigin], [b, pageB, aOrigin]]) {
        const destinationHost = new URL(destination).hostname;
        const copied = (await source.cookies()).filter((cookie) => cookie.domain.endsWith('.localhost') || cookie.domain.endsWith('localhost'))
            .map((cookie) => ({ ...cookie, domain: destinationHost }));
        const foreign = await browser.newContext();
        try {
            await foreign.addCookies(copied);
            assert.ok(copied.some(({ name }) => name.includes('session')), 'Expected a session cookie for cross-host probe');
            const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': await sourcePage.locator('meta[name="csrf-token"]').getAttribute('content') };
            // Chromium resolves .localhost here; Node's request client does not.
            // An intercepted blank document creates the destination origin without
            // contacting login or rotating the transferred session and CSRF token.
            const probePage = await foreign.newPage();
            await probePage.route(`${destination}/isolation-probe`, (route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Isolation probe</title>' }));
            await probePage.goto(`${destination}/isolation-probe`);
            const statuses = await probePage.evaluate(async ({ headers, operation }) => {
                const read = await fetch('/sales/offline-catalog', { credentials: 'same-origin', headers });
                const write = await fetch('/sales/offline-sync', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { ...headers, 'Content-Type': 'application/json' },
                    body: JSON.stringify(operation),
                });
                return { read_status: read.status, write_status: write.status };
            }, { headers, operation });
            assert.ok([401, 403, 419].includes(statuses.read_status), `Cross-host read unexpectedly returned ${statuses.read_status}`);
            assert.ok([401, 403, 419].includes(statuses.write_status), `Cross-host write unexpectedly returned ${statuses.write_status}`);
            mismatches.push({ destination: destinationHost, ...statuses });
        } finally {
            await foreign.close();
        }
    }
    const finalReplay = await request(pageB, '/sales/offline-sync', operation);
    assert.equal(finalReplay.status, 200);
    assert.equal(finalReplay.body.data.replayed, true);
    assert.equal(finalReplay.body.data.sale_id, first.body.data.sale_id);
    assert.deepEqual((await request(pageA, '/sales/offline-catalog')).body.data, catalogA.body.data);
    const finalReportA = await request(pageA, '/dashboard/snapshot');
    assert.deepEqual(finalReportA.body.data.sales_today, reportA.body.data.sales_today);
    assert.deepEqual(finalReportA.body.data.recent_sales, reportA.body.data.recent_sales);
    const databaseAfter = databaseSnapshot();
    assert.deepEqual(databaseAfter['browser-e2e'], databaseBefore['browser-e2e'], 'Original rehearsal database must remain unchanged');
    const bBefore = databaseBefore[fixture.tenant_id];
    const bAfter = databaseAfter[fixture.tenant_id];
    const expectedNewSales = first.status === 201 ? 1 : 0;
    for (const table of ['sales', 'sale_items', 'stock_logs']) {
        assert.equal(bAfter[table].count, bBefore[table].count + expectedNewSales, `Unexpected B ${table} change`);
        if (expectedNewSales === 0) assert.deepEqual(bAfter[table], bBefore[table]);
    }
    assert.equal(bAfter.products.count, bBefore.products.count);
    assert.deepEqual(bAfter.inventory_import_batches, bBefore.inventory_import_batches);
    if (expectedNewSales === 0) assert.deepEqual(bAfter.products, bBefore.products);
    await writeFile(`${output}/database-snapshots.json`, JSON.stringify({ before: databaseBefore, after: databaseAfter }, null, 2));
    for (const [page, origin, label] of [[pageA, aOrigin, 'shop-a'], [pageB, bOrigin, 'shop-b']]) {
        await page.goto(`${origin}/sales`);
        await page.screenshot({ path: `${output}/${label}-sales.png`, fullPage: true });
    }
    const summary = {
        checked_at: new Date().toISOString(), synthetic: true,
        original_tenant: 'browser-e2e', additional_tenant: fixture.tenant_id,
        matching_product_ids: fixture.matching_product_ids,
        original_catalog_unchanged: true, original_sales_report_unchanged: true,
        new_tenant_first_sync_status: first.status, replay_status: replay.status,
        server_sale_id: first.body.data.sale_id, operation_id: operation.client_operation_id,
        stock_decrease: first.status === 201 ? 1 : 0, cross_host_checks: mismatches,
        additional_tenant_stock_before_run: productB.stock,
        additional_tenant_stock_after_run: afterB.body.data.find(({ id }) => id === productB.id).stock,
        original_database_unchanged: true,
        additional_tenant_sale_count_before_run: bBefore.sales.count,
        additional_tenant_sale_count_after_run: bAfter.sales.count,
        final_replay_status: finalReplay.status,
    };
    await writeFile(`${output}/result.json`, JSON.stringify(summary, null, 2));
    console.log(JSON.stringify(summary, null, 2));
} catch (error) {
    // Playwright failures can include cookies and CSRF headers. Never retain or
    // print that raw call log; assertion messages contain only safe statuses.
    console.error(error instanceof assert.AssertionError ? error.message : `Isolation verifier failed (${error.name}); inspect the failing harness step without printing authentication artifacts.`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
