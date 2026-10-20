import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'password-code-ui.spec.js',
    outputDir: './storage/framework/testing/password-code/browser-results',
    workers: 1,
    fullyParallel: false,
    timeout: 60_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        serviceWorkers: 'block',
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        launchOptions: process.env.BROWSER_APP_IP
            ? { args: [`--host-resolver-rules=MAP *.localhost ${process.env.BROWSER_APP_IP},MAP localhost ${process.env.BROWSER_APP_IP}`] }
            : chromiumLaunchOptions,
    },
});
