import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'rollout-review.spec.js',
    outputDir: './storage/framework/testing/rollout-review-20261031/browser-results',
    workers: 1,
    timeout: 30_000,
    reporter: [['list']],
    use: {
        browserName: 'chromium', locale: 'en-PH', timezoneId: 'Asia/Manila',
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'retain-on-failure',
    },
});
