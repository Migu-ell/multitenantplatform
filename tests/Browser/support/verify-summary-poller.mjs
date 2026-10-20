import assert from 'node:assert/strict';
import shopDashboardPoller from '../../../resources/js/shop-dashboard-poller.js';

const timers = new Map();
let nextTimer = 0;
let finishRequest;
globalThis.document = { hidden: false, removeEventListener() {} };
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true });
globalThis.window = {
    axios: {
        get: () =>
            new Promise((resolve) => {
                finishRequest = resolve;
            }),
    },
    setTimeout(callback) {
        const id = ++nextTimer;
        timers.set(id, callback);
        return id;
    },
    clearTimeout(id) {
        timers.delete(id);
    },
    clearInterval() {},
    removeEventListener() {},
};

const poller = shopDashboardPoller({
    summaryEndpoint: '/page-summary/products',
});
const inFlight = poller.refresh();
assert.equal(poller.isFetching, true);
poller.destroy();
finishRequest({
    data: {
        data: [
            { label: 'Active Products', value: '4', description: 'Synthetic' },
        ],
        meta: { poll_after_seconds: 30 },
    },
});
await inFlight;
assert.equal(poller.stopped, true);
assert.equal(poller.pollTimer, null);
assert.equal(
    timers.size,
    0,
    'A removed header must not revive its polling timer after an in-flight response.',
);
console.log('Summary poller removal during an in-flight request: passed');
