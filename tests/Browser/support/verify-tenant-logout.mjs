import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';

// Exercise the shipped handler with an isolated offline-store adapter and browser.
const adapter = `
const state = () => globalThis.tenantLogoutTest;
export function forgetOfflineOwnerKey() {}
export function invalidateOfflineWorkstationForAuthenticatedOwner() {}
export function noteAuthenticatedOfflineOwner() {}
export function noteOfflineOwnerSignedOut() { state().signedOut = true; }
export async function offlinePosDatabaseOwnerMatches() { return true; }
export function recalledOfflineOwnerKey() { return 'synthetic-owner'; }
export async function summarizeOfflineSales() { return state().summary; }
export async function purgeOfflinePosData() {
    state().events.push('purge');
    if (state().cleanupFails) throw new Error('Device store is busy');
}
`;
const adapterUrl = `data:text/javascript,${encodeURIComponent(adapter)}`;
const source = (await readFile(new URL('../../../resources/js/tenant-pwa.js', import.meta.url), 'utf8'))
    .replace("'./offline-pos-db'", JSON.stringify(adapterUrl))
    .replace("'./authenticated-page'", JSON.stringify(new URL('../../../resources/js/authenticated-page.js', import.meta.url).href));
const { installOfflineLogoutGuard } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

class Element {
    children = [];
    listeners = new Map();
    attributes = new Map();
    append(...children) { this.children.push(...children); }
    setAttribute(name, value) { this.attributes.set(name, value); }
    addEventListener(name, callback) { this.listeners.set(name, callback); }
    querySelector(name) {
        for (const child of this.children) {
            if (child.tag === name) return child;
            const found = child.querySelector(name);
            if (found) return found;
        }
        return null;
    }
    focus() { this.focused = true; }
    showModal() { this.open = true; }
}

function setup({ origin = 'https://shop.example.test', pending = 0, response, cleanupFails = false } = {}) {
    const state = {
        events: [], navigation: [], alerts: [], signedOut: false, cleanupFails,
        summary: { total: pending, pending, review: 0 },
        caches: ['magjp-pos-shell', 'unrelated-cache'],
    };
    globalThis.tenantLogoutTest = state;
    globalThis.localStorage = { setItem(key) { if (key === 'magjp:page-logout') state.events.push('logout-marker'); } };
    const body = new Element();
    const listeners = new Map();
    globalThis.document = {
        body,
        querySelector(selector) {
            if (selector.includes('magjp-pwa')) return {};
            if (selector === '[data-offline-owner-key]') {
                return { dataset: { offlineOwnerKey: 'synthetic-owner' } };
            }
            return null;
        },
        addEventListener(name, callback) { listeners.set(name, callback); },
        createElement(tag) { return Object.assign(new Element(), { tag }); },
        getElementById(id) { return body.children.find(child => child.id === id); },
    };
    globalThis.window = {
        location: {
            origin, href: `${origin}/sales/create`,
            assign(value) { state.events.push('navigate'); state.navigation.push(value); },
        },
        addEventListener() {},
        dispatchEvent() { return true; },
        alert(message) { state.alerts.push(message); },
        caches: {
            async keys() { return [...state.caches]; },
            async delete(name) { state.caches = state.caches.filter(value => value !== name); return true; },
        },
    };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: {} });
    globalThis.FormData = class { constructor(form) { this.form = form; } };
    globalThis.fetch = async (_url, options) => {
        state.events.push('fetch');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.redirect, 'manual');
        assert.equal(options.headers['X-MAGJP-PWA-Logout'], '1');
        return response ?? new Response(JSON.stringify({ redirect_to: `${origin}/login` }), {
            headers: { 'content-type': 'application/json' },
        });
    };
    const button = new Element();
    button.disabled = false;
    const form = { dataset: {}, action: `${origin}/logout`, querySelector: () => button };
    installOfflineLogoutGuard();
    state.submit = () => listeners.get('submit')({
        target: { closest: () => form }, submitter: button, preventDefault() {},
    });
    state.cleanupDialog = () => document.getElementById('offline-logout-cleanup-blocked');
    return state;
}

for (const origin of ['https://shop.example.test', 'http://shop.localhost:18085']) {
    test(`successful logout returns to the same shop login at ${origin}`, async () => {
        const state = setup({ origin });
        await state.submit();
        assert.deepEqual(state.navigation, [`${origin}/login`]);
        assert.deepEqual(state.events, ['fetch', 'logout-marker', 'purge', 'navigate']);
        assert.deepEqual(state.caches, ['unrelated-cache']);
        assert.equal(state.signedOut, true);
        assert.equal(state.cleanupDialog(), undefined);
    });
}

test('pending sales block the logout request and remain available', async () => {
    const state = setup({ pending: 2 });
    await state.submit();
    assert.deepEqual(state.events, []);
    assert.equal(state.summary.total, 2);
    assert.equal(state.signedOut, false);
    assert.match(state.alerts[0], /2 sales remain/);
});

test('blocked cleanup stays on the page until retry succeeds, then returns to tenant login', async () => {
    const state = setup({ cleanupFails: true });
    await state.submit();
    assert.equal(state.signedOut, true);
    assert.deepEqual(state.navigation, []);
    const dialog = state.cleanupDialog();
    assert.equal(dialog.open, true);
    state.cleanupFails = false;
    await dialog.querySelector('button').listeners.get('click')();
    assert.deepEqual(state.navigation, ['https://shop.example.test/login']);
    assert.deepEqual(state.caches, ['unrelated-cache']);
});

for (const redirectTo of [
    'https://central.example.test/',
    'https://another-shop.example.test/login',
    'https://user:password@shop.example.test/login',
    '/login?next=https://another-shop.example.test',
    'javascript:alert(1)',
]) {
    test(`untrusted logout destination requires cleanup before a safe tenant return: ${redirectTo}`, async () => {
        const state = setup({ response: new Response(JSON.stringify({ redirect_to: redirectTo }), {
            headers: { 'content-type': 'application/json' },
        }) });
        await state.submit();
        assert.deepEqual(state.navigation, []);
        assert.equal(state.signedOut, true);
        await state.cleanupDialog().querySelector('button').listeners.get('click')();
        assert.deepEqual(state.navigation, ['https://shop.example.test/login']);
    });
}

for (const status of [401, 419]) {
    test(`expired-session HTTP ${status} cleanup returns to tenant login`, async () => {
        const state = setup({ response: new Response(null, { status }) });
        await state.submit();
        assert.deepEqual(state.navigation, []);
        assert.equal(state.signedOut, true);
        await state.cleanupDialog().querySelector('button').listeners.get('click')();
        assert.deepEqual(state.navigation, ['https://shop.example.test/login']);
    });
}
