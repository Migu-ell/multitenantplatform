import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'page-summary.spec.js',
    globalSetup: './tests/Browser/support/page-summary-global-setup.js',
    outputDir: './storage/framework/testing/page-summary/results',
    workers: 1,
    timeout: 120_000,
    expect: { timeout: 10_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        serviceWorkers: 'block',
        trace: 'retain-on-failure',
        launchOptions: chromiumLaunchOptions,
    },
});
