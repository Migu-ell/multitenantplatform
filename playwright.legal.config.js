import { defineConfig } from '@playwright/test';
import { centralURL, chromiumLaunchOptions } from './tests/Browser/support/environment.js';

const publicPort = new URL(centralURL).port || '80';
const launchOptions = process.env.LARAVEL_SAIL === '1'
    ? { args: [`--host-resolver-rules=MAP localhost:${publicPort} 127.0.0.1:80,MAP *.localhost:${publicPort} 127.0.0.1:80`] }
    : chromiumLaunchOptions;

export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'legal-pages.spec.js',
    outputDir: './storage/framework/testing/legal-pages/browser-results',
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
        trace: 'on',
        launchOptions,
    },
});
