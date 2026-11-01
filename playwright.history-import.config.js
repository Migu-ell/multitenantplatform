import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'historical-import.spec.js',
    outputDir: './storage/framework/testing/history-entrypoint-retirement-20261028/browser-results',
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
        trace: 'retain-on-failure',
    },
});
