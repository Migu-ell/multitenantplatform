import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: ['receipt-export-layout.spec.js', 'receipt-confirmation.spec.js', 'offline-pos-recovery.spec.js'],
    globalSetup: './tests/Browser/global-setup.js',
    outputDir: './storage/framework/testing/receipt-review-results',
    workers: 1,
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        viewport: { width: 1440, height: 900 },
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        serviceWorkers: 'block',
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
});
