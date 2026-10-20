import { chromium } from '@playwright/test';
import { chmod, readFile } from 'node:fs/promises';

const fixture = JSON.parse(await readFile('storage/framework/testing/history-import/review-managers-private.json', 'utf8'));
if (fixture.synthetic !== true || fixture.tenant_id !== 'browser-history-import-20261006'
    || fixture.domain !== 'browser-history-import-20261006.localhost') {
    throw new Error('Synthetic history fixture identity could not be verified.');
}
const origin = `http://${fixture.domain}:${process.env.BROWSER_APP_PORT ?? '18084'}`;
const port = new URL(origin).port;
const browser = await chromium.launch({ args: [`--host-resolver-rules=MAP *.localhost:${port} 127.0.0.1:80`] });
try {
    for (const size of ['desktop', 'mobile']) {
        const manager = fixture.managers?.[size];
        if (!manager?.email || !manager?.password) {
            throw new Error(`Missing private ${size} history review manager.`);
        }
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const page = await context.newPage();
        await page.goto(`${origin}/login`);
        await page.getByLabel('Email address').fill(manager.email);
        await page.getByLabel('Password', { exact: true }).fill(manager.password);
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await page.waitForURL(`${origin}/dashboard`);
        const statePath = `storage/framework/testing/history-import/${size}-auth.json`;
        await context.storageState({ path: statePath });
        await chmod(statePath, 0o600);
        await context.close();
    }
    process.stdout.write('Prepared private synthetic desktop and mobile manager authentication.\n');
} finally {
    await browser.close();
}
