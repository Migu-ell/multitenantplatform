import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'pilot-readonly.spec.js',
    globalSetup: './tests/Browser/global-setup.js',
    outputDir: './storage/framework/testing/pilot-readonly-results',
    workers: 1,
    fullyParallel: false,
    timeout: 45_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        viewport: { width: 1440, height: 1000 },
        locale: 'en-PH', timezoneId: 'Asia/Manila',
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'on',
        launchOptions: chromiumLaunchOptions,
    },
});
