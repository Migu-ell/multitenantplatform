import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';

export function watchRuntime(page, { expectedConsoleErrors = [] } = {}) {
    const errors = [];
    const matchedConsoleErrors = new Set();

    page.on('console', (message) => {
        if (message.type() === 'error') {
            const text = message.text();
            const expectedIndex = expectedConsoleErrors.findIndex((pattern, index) => {
                if (matchedConsoleErrors.has(index)) {
                    return false;
                }

                if (pattern instanceof RegExp) {
                    pattern.lastIndex = 0;
                    return pattern.test(text);
                }

                return text.includes(String(pattern));
            });

            if (expectedIndex >= 0) {
                matchedConsoleErrors.add(expectedIndex);
            } else {
                errors.push(`console: ${text}`);
            }
        }
    });

    page.on('pageerror', (error) => {
        errors.push(`page: ${error.message}`);
    });

    page.on('response', (response) => {
        if (response.status() >= 500) {
            errors.push(`http ${response.status()}: ${response.url()}`);
        }
    });

    return {
        errors,
        assert() {
            const missingExpectedConsoleErrors = expectedConsoleErrors
                .filter((_, index) => !matchedConsoleErrors.has(index))
                .map(String);

            expect(
                missingExpectedConsoleErrors,
                'Expected browser console errors were not observed.',
            ).toEqual([]);
            expect(
                errors,
                `Unexpected browser runtime errors:\n${errors.join('\n')}`,
            ).toEqual([]);
        },
    };
}

export async function assertNoHorizontalOverflow(page) {
    const overflow = await page.evaluate(() => {
        const root = document.documentElement;
        const body = document.body;

        return {
            rootClientWidth: root.clientWidth,
            rootScrollWidth: root.scrollWidth,
            bodyClientWidth: body.clientWidth,
            bodyScrollWidth: body.scrollWidth,
        };
    });

    expect(
        overflow.rootScrollWidth,
        `Page overflows horizontally: ${JSON.stringify(overflow)}`,
    ).toBeLessThanOrEqual(overflow.rootClientWidth + 1);
    expect(
        overflow.bodyScrollWidth,
        `Body overflows horizontally: ${JSON.stringify(overflow)}`,
    ).toBeLessThanOrEqual(overflow.bodyClientWidth + 1);
}

export async function assertMinimumTouchTargets(page) {
    const undersized = await page.locator('body').evaluate(() => {
        const selector = [
            'a[href]',
            'button',
            'input:not([type="hidden"])',
            'select',
            'textarea',
            'summary',
            '[role="button"]',
            '[role="link"]',
        ].join(',');

        const visible = (element) => {
            const style = getComputedStyle(element);
            const rect = element.getBoundingClientRect();

            return (
                style.display !== 'none' &&
                style.visibility !== 'hidden' &&
                Number.parseFloat(style.opacity) > 0 &&
                rect.width > 0 &&
                rect.height > 0 &&
                !element.closest('[hidden], [inert], [aria-hidden="true"]')
            );
        };

        const accessibleName = (element) =>
            element.getAttribute('aria-label') ||
            element.getAttribute('title') ||
            element.innerText?.trim() ||
            element.getAttribute('name') ||
            element.id ||
            element.tagName.toLowerCase();

        return [...document.querySelectorAll(selector)]
            .filter(visible)
            .map((element) => {
                const ownRect = element.getBoundingClientRect();
                const label = element.labels
                    ? [...element.labels].find(visible)
                    : null;
                const labelRect = label?.getBoundingClientRect();
                const width = Math.max(ownRect.width, labelRect?.width ?? 0);
                const height = Math.max(ownRect.height, labelRect?.height ?? 0);

                return {
                    tag: element.tagName.toLowerCase(),
                    name: accessibleName(element).slice(0, 100),
                    width: Math.round(width * 10) / 10,
                    height: Math.round(height * 10) / 10,
                };
            })
            .filter(({ width, height }) => width < 43.5 || height < 43.5)
            .slice(0, 30);
    });

    expect(
        undersized,
        `Visible controls smaller than 44×44 CSS px:\n${JSON.stringify(undersized, null, 2)}`,
    ).toEqual([]);
}

export async function assertAxeSeriousCritical(page) {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
        .analyze();
    const violations = results.violations
        .filter(({ impact }) => impact === 'serious' || impact === 'critical')
        .map(({ id, impact, help, nodes }) => ({
            id,
            impact,
            help,
            targets: nodes.slice(0, 5).map(({ target }) => target),
        }));

    expect(
        violations,
        `Axe serious/critical findings:\n${JSON.stringify(violations, null, 2)}`,
    ).toEqual([]);
}

export async function assertPageQuality(
    page,
    runtime,
    { touchTargets = true } = {},
) {
    await page.waitForLoadState('domcontentloaded');
    await page.waitForTimeout(300);

    const title = (await page.title()).trim();
    expect(title.length, 'Page title must be meaningful.').toBeGreaterThan(4);
    expect(title.toLowerCase()).not.toBe('laravel');
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();

    await assertNoHorizontalOverflow(page);
    if (touchTargets) {
        await assertMinimumTouchTargets(page);
    }
    await assertAxeSeriousCritical(page);
    runtime.assert();
}
