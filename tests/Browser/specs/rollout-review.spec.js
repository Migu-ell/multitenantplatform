import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { assertNoHorizontalOverflow, assertAxeSeriousCritical, watchRuntime } from '../support/quality.js';

// Rendered by RolloutPresentationTest using disposable testing_ schemas.
// Requests never reach an existing shop or submit business data.
for (const width of [390, 1440]) {
    for (const name of ['tenant-dashboard', 'tenant-products', 'tenant-sales', 'tenant-analytics', 'admin-tenants', 'admin-reports']) {
        test(`${name} at ${width}px`, async ({ page }, testInfo) => {
            await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            const html = (await readFile(`storage/framework/testing/rollout-review-20261031/previews/${name}.html`, 'utf8'))
                .replaceAll('http://localhost:18084', 'http://localhost')
                .replace(/http:\/\/rollout-[a-z0-9]+\.test/g, 'http://localhost');
            await page.route('**/*', route => {
                const request = route.request();
                if (!['GET', 'HEAD'].includes(request.method())) {
                    throw new Error('Unexpected write from read-only rollout preview');
                }
                if (new URL(request.url()).pathname === `/__rollout/${name}`) {
                    return route.fulfill({ contentType: 'text/html', body: html });
                }
                if (['fetch', 'xhr'].includes(request.resourceType())) {
                    return route.fulfill({ json: { data: { summary: [] }, meta: { poll_after_seconds: 60 } } });
                }
                return route.continue();
            });
            const runtime = watchRuntime(page);
            await page.goto(`http://localhost/__rollout/${name}`);
            await expect(page.locator('h1').first()).toBeVisible();
            await page.evaluate(() => document.fonts.ready);
            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            await page.screenshot({ path: testInfo.outputPath(`${name}-${width}.png`), fullPage: true });
            runtime.assert();
        });
    }
}
