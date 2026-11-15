import test from 'node:test';
import assert from 'node:assert/strict';
import { eligibleDeliveries, suggestDeliveries, validateDeliveries, deliveryLabel, shopDay } from '../../resources/js/delivery-picks.js';

const product = { id: 4, tracks_stock: true, tracks_expiry: true, stock_deliveries: [
    { id: 10, received_on: '2026-07-01', expires_on: '2099-12-31', remaining_quantity: 3 },
    { id: 11, received_on: '2026-11-01', expires_on: '2099-01-01', remaining_quantity: 20 },
    { id: 12, received_on: null, expires_on: null, remaining_quantity: 2 },
    { id: 13, received_on: '2026-01-01', expires_on: '2026-01-02', remaining_quantity: 8 },
] };

test('FEFO suggests eligible deliveries and splits, FIFO keeps July balance separate', () => {
    assert.deepEqual(suggestDeliveries(product, 22), [{ delivery_id: 11, quantity: 20 }, { delivery_id: 10, quantity: 2 }]);
    assert.deepEqual(suggestDeliveries({ ...product, tracks_expiry: false }, 10), [{ delivery_id: 10, quantity: 3 }, { delivery_id: 11, quantity: 7 }]);
});

test('pending and accepted-awaiting-catalog reservations are delivery-specific', () => {
    const operations = [{ state: 'synced-awaiting-catalog', cart_items: [{ id: 4, quantity: 19, delivery_allocations: [{ delivery_id: 11, quantity: 19 }] }] }];
    assert.equal(eligibleDeliveries(product, operations).find((d) => d.id === 11).available, 1);
    assert.deepEqual(suggestDeliveries(product, 4, operations), [{ delivery_id: 11, quantity: 1 }, { delivery_id: 10, quantity: 3 }]);
    assert.match(validateDeliveries(product, 2, [{ delivery_id: 11, quantity: 2 }], operations), /only 1 remain/);
});

test('unsafe or stale picks are blocked without changing original payload', () => {
    const picks = [{ delivery_id: 10, quantity: 4 }];
    const original = JSON.stringify(picks);
    assert.match(validateDeliveries(product, 4, picks), /Delivery #10/);
    assert.equal(JSON.stringify(picks), original);
    assert.match(validateDeliveries(product, 1, [{ delivery_id: 12, quantity: 1 }]), /Expiry date missing/);
    assert.match(validateDeliveries(product, 1, [{ delivery_id: 13, quantity: 1 }]), /Expired/);
    assert.match(validateDeliveries({ ...product, tracks_expiry: false }, 1, [{ delivery_id: 13, quantity: 1 }]), /Expired/);
    assert.match(validateDeliveries({ ...product, stock_deliveries: [{ id: 1, received_on: '2099-01-01', expires_on: '2099-02-01', remaining_quantity: 1 }] }, 1, [{ delivery_id: 1, quantity: 1 }]), /Not yet received/);
    assert.match(validateDeliveries({ id: 4 }, 1, []), /Reconnect and refresh/);
    assert.match(validateDeliveries(product, 1, [{ delivery_id: 10, quantity: 1 }], [{ cart_items: [{ id: 4, quantity: 1 }] }]), /older saved sale/);
    assert.match(validateDeliveries(product, 2, [{ delivery_id: 10, quantity: 1 }]), /add up to 2/);
    assert.match(validateDeliveries(product, 2, [{ delivery_id: 10, quantity: 1 }, { delivery_id: 10, quantity: 1 }]), /cannot be verified/);
});

test('expiry today eligible, date labels honest, services exempt', () => {
    assert.equal(shopDay(new Date('2026-11-07T16:00:00Z')), '2026-11-08');
    assert.equal(validateDeliveries({ ...product, stock_deliveries: [{ id: 1, expires_on: '2026-11-08', remaining_quantity: 1 }] }, 1, [{ delivery_id: 1, quantity: 1 }], [], '2026-11-08'), '');
    assert.match(deliveryLabel({ tracks_expiry: false }, { id: 1 }), /Received date unknown.*Expiry not tracked/);
    assert.equal(validateDeliveries({ tracks_stock: false }, 100, []), '');
});
