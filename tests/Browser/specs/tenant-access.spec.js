import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

for (const width of [390, 1440]) {
    test(`tenant access actions and confirmation cards at ${width}px`, async ({ page }, testInfo) => {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        const html = (await readFile('storage/framework/testing/tenant-access-20261031/preview.html', 'utf8'))
            .replaceAll('localhost:18084', 'localhost');
        const writes = [];
        const statuses = ['active', 'inactive'].map(status => ({ id: `access-${status}`, name: `Synthetic ${status} shop`, status, requested_status: status, terminal: true }));
        await page.route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            if (!['GET', 'HEAD'].includes(request.method())) {
                writes.push({ method: request.method(), path: url.pathname, body: new URLSearchParams(request.postData()) });
                return route.fulfill({ contentType: 'text/html', body: html });
            }
            if (url.pathname === '/__tenant-access-preview') {
                return route.fulfill({ contentType: 'text/html', body: html });
            }
            if (url.pathname.endsWith('/provisioning-snapshot')) {
                return route.fulfill({ json: { data: statuses, meta: { snapshot_at: new Date().toISOString() } } });
            }
            return route.continue();
        });
        const runtime = watchRuntime(page);
        for (const [status, action, path, method] of [
            ['active', 'Deactivate', '/admin/tenants/access-active', 'DELETE'],
            ['inactive', 'Activate', '/admin/tenants/access-inactive/activate', 'POST'],
        ]) {
            await page.goto('http://localhost/__tenant-access-preview');
            const opener = page.getByRole('button', { name: `View details for Synthetic ${status} shop` });
            await opener.click();
            const details = page.getByRole('dialog', { name: `Synthetic ${status} shop`, exact: true });
            await expect(details.getByRole('button', { name: `${action} tenant`, exact: true })).toBeVisible();
            await expect(details.getByRole('button', { name: `${action === 'Activate' ? 'Deactivate' : 'Activate'} tenant`, exact: true })).toBeHidden();
            await details.getByRole('button', { name: `${action} tenant`, exact: true }).click();
            const dialog = page.getByRole('dialog', { name: `${action} tenant?`, exact: true });
            await expect(dialog).toBeVisible();
            await expect(details).toBeHidden();
            await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused();
            if (status === 'active') await expect(dialog).toContainText('stay in the tenant list as Inactive');
            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            await dialog.screenshot({ path: testInfo.outputPath(`${action.toLowerCase()}-${width}.png`) });
            const before = writes.length;
            await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(dialog).toBeHidden();
            await expect(opener).toBeFocused();
            expect(writes).toHaveLength(before);
            await opener.click();
            await details.getByRole('button', { name: `${action} tenant`, exact: true }).click();
            await dialog.getByRole('button', { name: `${action} tenant`, exact: true }).click();
            await expect.poll(() => writes.length).toBe(before + 1);
            expect(writes.at(-1).path).toBe(path);
            expect(writes.at(-1).body.get('_method')).toBe(method);
        }

        await page.goto('http://localhost/__tenant-access-preview');
        await page.getByRole('button', { name: 'View details for Synthetic inactive shop' }).click();
        await page.getByRole('dialog', { name: 'Synthetic inactive shop', exact: true }).getByRole('button', { name: 'Delete tenant', exact: true }).click();
        const deletion = page.getByRole('dialog', { name: 'Delete tenant?', exact: true });
        await expect(deletion).toContainText('database and activity history will be retained');
        await expect(deletion).toContainText('restore it from Deleted tenants');
        await deletion.getByRole('button', { name: 'Cancel', exact: true }).click();
        runtime.assert();
    });
}
