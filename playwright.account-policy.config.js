import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'account-policy.spec.js',
    outputDir: './storage/framework/testing/account-policy-browser-20261031',
    workers: 1,
    timeout: 30_000,
    reporter: [['list']],
    use: {
        browserName: 'chromium', locale: 'en-PH', timezoneId: 'Asia/Manila',
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'retain-on-failure',
        launchOptions: { args: ['--host-resolver-rules=MAP review.localhost 172.30.34.11'] },
    },
});
