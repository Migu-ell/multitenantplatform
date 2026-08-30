import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

const baseURL = process.env.BROWSER_BASE_URL ?? 'http://localhost:18080';

const projects = [
    ['mobile-360', { width: 360, height: 800 }],
    ['mobile-390', { width: 390, height: 844 }],
    ['tablet-portrait', { width: 768, height: 1024 }],
    ['tablet-landscape', { width: 1024, height: 768 }],
    ['desktop', { width: 1440, height: 900 }],
];

export default defineConfig({
    testDir: './tests/Browser/specs',
    globalSetup: './tests/Browser/global-setup.js',
    outputDir: './storage/framework/testing/playwright-results',
    fullyParallel: false,
    workers: 1,
    forbidOnly: Boolean(process.env.CI),
    retries: process.env.CI ? 1 : 0,
    timeout: 45_000,
    expect: {
        timeout: 8_000,
    },
    reporter: [
        ['list'],
        [
            'html',
            {
                outputFolder: './storage/framework/testing/playwright-report',
                open: 'never',
            },
        ],
    ],
    use: {
        baseURL,
        browserName: 'chromium',
        colorScheme: 'light',
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        actionTimeout: 10_000,
        navigationTimeout: 20_000,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        video: 'retain-on-failure',
        launchOptions: chromiumLaunchOptions,
    },
    projects: projects.map(([name, viewport]) => ({
        name,
        use: { viewport },
        metadata: { viewport },
    })),
});
