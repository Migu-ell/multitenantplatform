import { defineConfig } from '@playwright/test';
import { chromiumLaunchOptions } from './tests/Browser/support/environment.js';

// This gate signs in only. It never prepares/reset fixtures. Each test intercepts
// all sale writes and catalog reads before opening the rendered POS.
export default defineConfig({
    testDir: './tests/Browser/specs',
    testMatch: 'offline-pos-recovery.spec.js',
    globalSetup: './tests/Browser/global-setup.js',
    outputDir: process.env.RECOVERY_OUTPUT_DIR ?? './storage/framework/testing/offline-recovery-results',
    workers: 1,
    fullyParallel: false,
    timeout: 45_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        browserName: 'chromium',
        viewport: { width: 1440, height: 1000 },
        locale: 'en-PH',
        timezoneId: 'Asia/Manila',
        serviceWorkers: 'block',
        screenshot: 'only-on-failure',
        trace: 'on',
        launchOptions: chromiumLaunchOptions,
    },
});
