import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: ['forecast-failure.spec.js', 'forecast-seven-day.spec.js'],
    outputDir: './storage/framework/testing/forecast-seven-day-20261030/browser-results',
    workers: 1,
    timeout: 30_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        viewport: { width: 1440, height: 1000 },
        locale: 'en-PH', timezoneId: 'Asia/Manila', serviceWorkers: 'block',
        screenshot: 'only-on-failure', trace: 'on', launchOptions: chromiumLaunchOptions,
    },
});
