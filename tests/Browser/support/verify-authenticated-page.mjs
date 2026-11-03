import assert from 'node:assert/strict';
import { installAuthenticatedPageGuard } from '../../../resources/js/authenticated-page.js';

async function restored({ identity = 'same', offline = false, prepared = false, logout = false, malformed = false, status = 200, fresh = false, history = false, logoutDuringFetch = false } = {}) {
    const listeners = {};
    const attributes = new Set();
    const meta = { content: 'same', dataset: { loginUrl: '/login', verifyUrl: '/auth/page-session', offlinePos: 'true' } };
    let marker = null;
    let destination = null;
    let fetches = 0;
    globalThis.localStorage = { getItem: () => marker, setItem: (_key, value) => { marker = value; } };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { onLine: !offline } });
    Object.defineProperty(globalThis, 'performance', { configurable: true, value: { getEntriesByType: () => [{ type: history ? 'back_forward' : 'navigate' }] } });
    globalThis.document = {
        addEventListener: () => {},
        documentElement: {
            setAttribute: (name) => attributes.add(name),
            removeAttribute: (name) => attributes.delete(name),
            hasAttribute: (name) => attributes.has(name),
        },
        querySelector: (selector) => selector.startsWith('meta') ? meta : (prepared ? {} : null),
    };
    globalThis.window = {
        addEventListener: (name, handler) => { listeners[name] = handler; },
        location: { replace: (url) => { destination = url; } },
        Alpine: { $data: () => ({ storageReady: true, catalogVersion: 'v1' }) },
    };
    globalThis.fetch = async () => {
        fetches += 1;
        if (logoutDuringFetch) listeners.storage({ key: 'magjp:page-logout', newValue: 'signed-out' });
        if (offline && !malformed) throw new TypeError('offline');
        return { ok: status === 200, status, json: async () => { if (malformed) throw new SyntaxError(); return { identity }; } };
    };
    installAuthenticatedPageGuard();
    if (!fresh && !history) {
        listeners.pagehide();
        assert(attributes.has('data-auth-page-hidden'));
    }
    if (history) assert(attributes.has('data-auth-page-hidden'));
    if (logout) marker = 'signed-out';
    await listeners.pageshow({ persisted: !fresh && !history });
    return { hidden: attributes.has('data-auth-page-hidden'), destination, fetches };
}

assert.deepEqual(await restored({ fresh: true }), { hidden: false, destination: null, fetches: 0 });
assert.deepEqual(await restored({ history: true }), { hidden: false, destination: null, fetches: 1 });
assert.deepEqual(await restored({ history: true, identity: 'changed' }), { hidden: true, destination: '/login', fetches: 1 });
assert.deepEqual(await restored(), { hidden: false, destination: null, fetches: 1 });
assert.deepEqual(await restored({ identity: 'changed' }), { hidden: true, destination: '/login', fetches: 1 });
assert.deepEqual(await restored({ identity: null }), { hidden: true, destination: '/login', fetches: 1 });
for (const status of [401, 403, 500]) {
    assert.deepEqual(await restored({ status, offline: true, prepared: true, malformed: true }), { hidden: true, destination: '/login', fetches: 1 });
}
assert.deepEqual(await restored({ offline: true, prepared: true }), { hidden: false, destination: null, fetches: 1 });
assert.deepEqual(await restored({ offline: true }), { hidden: true, destination: '/login', fetches: 1 });
assert.deepEqual(await restored({ offline: true, prepared: true, logout: true }), { hidden: true, destination: '/login', fetches: 0 });
assert.deepEqual(await restored({ offline: true, prepared: true, malformed: true }), { hidden: true, destination: '/login', fetches: 1 });
assert.deepEqual(await restored({ logoutDuringFetch: true }), { hidden: true, destination: '/login', fetches: 1 });
console.log('Authenticated page restoration checks passed.');
