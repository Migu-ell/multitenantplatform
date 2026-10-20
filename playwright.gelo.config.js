import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: ['gelo-ui-integration.spec.js', 'gelo-appearance-review.spec.js'],
    globalSetup: './tests/Browser/global-setup.js',
    outputDir: './storage/framework/testing/gelo-ui-results',
    workers: 1,
    fullyParallel: false,
    timeout: 90_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium', locale: 'en-PH', timezoneId: 'Asia/Manila',
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'on',
        launchOptions: chromiumLaunchOptions,
    },
});
