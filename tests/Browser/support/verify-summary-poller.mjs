import assert from 'node:assert/strict';
import shopDashboardPoller from '../../../resources/js/shop-dashboard-poller.js';
import inventoryImportStatus from '../../../resources/js/inventory-import-status.js';
import provisioningPoller from '../../../resources/js/provisioning-poller.js';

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
assert.equal(poller.repairStatusLabel('released'), 'For release');
assert.equal(poller.repairStatusLabel('completed'), 'Completed');
assert.equal(poller.summaryLabel('Sales This Month'), 'Transactions this month');
assert.equal(poller.summaryLabel('Revenue Today'), 'Revenue today');
assert.equal(poller.summaryLabel('Active Products'), 'Active Products');
assert.equal(poller.paymentLabel(null), 'Not Recorded');
assert.equal(poller.paymentLabel('cash'), 'Cash');
assert.equal(poller.mobileStatusText, poller.freshnessText);
assert.equal(poller.statusText, poller.freshnessText);
assert.equal(poller.statusText.includes('Auto-refresh on'), false);
const importStatus = inventoryImportStatus();
assert.equal(importStatus.freshnessLabel(), 'Checking for updates…');
importStatus.updatedAt = '2026-10-31T04:00:00.000Z';
assert.match(importStatus.freshnessLabel(), /^Updated /);
assert.equal(importStatus.freshnessLabel().includes('Auto-refresh on'), false);
importStatus.offline = true;
assert.match(importStatus.freshnessLabel(), /^Offline\./);
importStatus.offline = false;
importStatus.delayed = true;
assert.match(importStatus.freshnessLabel(), /^Update delayed\./);
const provisioning = provisioningPoller({
    tenants: [{ id: 'test-shop', status: 'provisioning' }],
    initialUpdatedAt: new Date().toISOString(),
});
assert.equal(provisioning.freshnessText(), 'Last updated just now.');
assert.equal(provisioning.freshnessText().includes('Auto-refresh on'), false);
provisioning.online = false;
assert.match(provisioning.freshnessText(), /^Offline\./);
provisioning.online = true;
provisioning.updateError = 'temporary';
assert.match(provisioning.freshnessText(), /^Update delayed\./);
provisioning.updateError = null;
provisioning.inFlight = true;
assert.match(provisioning.freshnessText(), /^Refreshing status\./);
provisioning.inFlight = false;
provisioning.records['test-shop'].status = 'active';
provisioning.records['test-shop'].terminal = true;
assert.match(provisioning.freshnessText(), /^Automatic updates stopped\./);
for (const state of ['offline', 'paused', 'retrying', 'session-ended']) {
    poller.visualState = state;
    poller.failureCount = state === 'retrying' ? 1 : 0;
    assert.equal(poller.mobileStatusText, poller.statusText, `${state} must retain the full status message on mobile`);
}
poller.visualState = 'healthy';
poller.failureCount = 0;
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
