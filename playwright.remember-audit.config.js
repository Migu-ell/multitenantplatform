import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'remember-offline-audit.spec.js',
    outputDir: './storage/framework/testing/shop-refinements/remember-audit-results',
    workers: 1,
    fullyParallel: false,
    timeout: 90_000,
    expect: { timeout: 10_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium', locale: 'en-PH', timezoneId: 'Asia/Manila',
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'retain-on-failure',
        launchOptions: { args: [`--host-resolver-rules=MAP *.localhost ${process.env.BROWSER_APP_IP},MAP localhost ${process.env.BROWSER_APP_IP}`] },
    },
});
