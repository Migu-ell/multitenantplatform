import { chromium } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import { signIn } from './support/auth.js';
import {
    authState,
    chromiumLaunchOptions,
} from './support/environment.js';

export default async function globalSetup() {
    await mkdir('storage/framework/testing/browser-auth', {
        recursive: true,
    });

    const browser = await chromium.launch(chromiumLaunchOptions);

    try {
        for (const role of [
            'super_admin',
            'shop_admin',
            'cashier',
            'technician',
        ]) {
            const context = await browser.newContext({
                colorScheme: 'light',
                locale: 'en-PH',
                timezoneId: 'Asia/Manila',
            });
            const page = await context.newPage();

            await signIn(page, role);
            await context.storageState({ path: authState(role) });
            await context.close();
        }
    } finally {
        await browser.close();
    }
}
