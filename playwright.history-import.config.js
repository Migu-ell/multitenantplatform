import { defineConfig } from '@playwright/test';

const tenantURL = process.env.HISTORY_IMPORT_TENANT_URL ?? 'http://browser-history-import-20261006.localhost:18084';
const publicPort = new URL(tenantURL).port || '80';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'historical-import.spec.js',
    globalSetup: './tests/Browser/support/history-import-global-setup.js',
    outputDir: './storage/framework/testing/history-import/browser-results-current',
    workers: 1,
    fullyParallel: false,
    timeout: 90_000,
    expect: { timeout: 10_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        serviceWorkers: 'block',
        screenshot: 'only-on-failure',
        trace: 'on',
        launchOptions: process.env.LARAVEL_SAIL === '1'
            ? { args: [`--host-resolver-rules=MAP *.localhost:${publicPort} 127.0.0.1:80`] }
            : {},
    },
});
