import { mkdir, readFile } from 'node:fs/promises';
import { test, expect } from '@playwright/test';
import { assertAxeSeriousCritical, assertNoHorizontalOverflow } from '../support/quality.js';

const evidence = 'storage/framework/testing/history-entrypoint-retirement-20261028';
const variants = ['empty-index', 'index', 'uploaded', 'ready', 'queued', 'importing', 'completed', 'failed'];
const sizes = [['desktop', { width: 1440, height: 1000 }], ['mobile', { width: 390, height: 844 }]];
let css;

test.beforeAll(async () => {
    const manifest = JSON.parse(await readFile('public/build/manifest.json', 'utf8'));
    const entry = manifest['resources/css/app.css'];
    const files = entry?.css ?? (entry?.file?.endsWith('.css') ? [entry.file] : []);
    if (files.length === 0 || files.some(file => !file.startsWith('assets/') || !file.endsWith('.css') || file.includes('..'))) {
        throw new Error('Build the local stylesheet before UI verification.');
    }
    css = (await Promise.all(files.map(file => readFile(`public/build/${file}`, 'utf8')))).join('\n');
    if (css.length < 1000) throw new Error('Compiled styles are missing.');
    await mkdir(`${evidence}/screenshots`, { recursive: true });
});

for (const [size, viewport] of sizes) {
    test(`${size} retained history records are readable without upload or confirmation controls`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.route('**/*', route => route.abort());
        for (const variant of variants) {
            const html = await readFile(`${evidence}/rendered/${variant}.html`, 'utf8');
            const content = await page.evaluate(markup => {
                const document = new DOMParser().parseFromString(markup, 'text/html');
                const workspace = document.querySelector('.import-workspace');
                if (!workspace) throw new Error('Missing synthetic history surface; run HISTORY_RETIREMENT_CAPTURE tests first.');
                return workspace.outerHTML;
            }, html);
            await page.setContent(`<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Import record preview</title></head><body data-tenant-theme="classic" class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased"><main class="mx-auto max-w-7xl p-4 sm:p-6">${content}</main></body></html>`);
            await page.addStyleTag({ content: css });
            await expect(page.locator('main')).toHaveCSS('padding-left', size === 'desktop' ? '24px' : '16px');
            await expect(page.locator('h1')).toBeVisible();
            await expect(page.locator('.import-workspace form, .import-workspace input, .import-workspace select')).toHaveCount(0);
            await expect(page.locator('a[href*="/mapping"], a[href*="/template"], [name="confirmation_token"]')).toHaveCount(0);
            if (variant === 'empty-index') {
                await expect(page.getByText('No past import records are saved for this shop.')).toBeVisible();
            } else if (variant === 'index') {
                await expect(page.locator('.import-history-row')).toHaveCount(6);
            } else {
                await expect(page.getByText('Saved dates, counts and results. This page is read-only.')).toBeVisible();
                await expect(page.locator('[aria-label^="Import status:"]')).toBeVisible();
            }
            if (['uploaded', 'ready'].includes(variant)) await expect(page.getByText(/This saved preview cannot be started here/)).toBeVisible();
            if (['queued', 'importing'].includes(variant)) await expect(page.getByRole('link', { name: 'Refresh status' })).toBeVisible();
            if (variant === 'failed') await expect(page.getByRole('heading', { name: 'Recorded issues' })).toBeVisible();
            await assertNoHorizontalOverflow(page);
            await assertAxeSeriousCritical(page);
            await page.keyboard.press('Tab');
            await expect(page.locator('a').first()).toBeFocused();
            await page.screenshot({ path: `${evidence}/screenshots/${size}-${variant}.png`, fullPage: true });
        }
    });
}
