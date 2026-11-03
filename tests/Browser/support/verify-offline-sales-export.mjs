import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildOfflineSalesCsv } from '../../../resources/js/offline-sales-export.js';

function parseCsv(csv) {
    assert.ok(csv.startsWith('\uFEFF'));
    assert.ok(csv.endsWith('\r\n'));
    const rows = [];
    let row = [];
    let cell = '';
    let quoted = false;
    const source = csv.slice(1);
    for (let i = 0; i < source.length; i += 1) {
        const character = source[i];
        if (character === '"') {
            if (quoted && source[i + 1] === '"') { cell += '"'; i += 1; }
            else quoted = !quoted;
        } else if (!quoted && character === ',') {
            row.push(cell); cell = '';
        } else if (!quoted && character === '\r' && source[i + 1] === '\n') {
            row.push(cell); rows.push(row); row = []; cell = ''; i += 1;
        } else {
            cell += character;
        }
    }
    assert.equal(quoted, false);
    return rows;
}

const linesFor = ({ lines }) => lines;
const totalsFor = ({ totals }) => totals;

test('one row per saved sale keeps distinct states, Manila dates, line details, and cent totals', () => {
    const operations = [
        {
            client_operation_id: 'sale-one', created_at_local: '2026-10-31T15:30:00.000Z',
            state: 'pending', customer_name: 'Ana', last_error: null,
            lines: [
                { id: 1, name: 'Mouse', sku: 'M-1', uom: 'pcs', quantity: 2, unitPrice: '₱12.34' },
                { id: 2, name: 'Cable', sku: 'C-2', uom: 'pcs', quantity: 1, unitPrice: '₱10.00' },
            ],
            totals: { subtotal: 3468, discount: 100, tax: 404, total: 3772, amountPaid: 4000, change: 228 },
        },
        {
            client_operation_id: 'sale-two', created_at_local: '2026-11-02T00:01:00.000Z',
            state: 'review', customer_name: '', last_error: 'Stock needs review',
            lines: [{ id: 3, name: 'Screen', sku: 'S-3', uom: 'pcs', quantity: 1, unitPrice: '₱0.00' }],
            totals: { subtotal: 0, discount: 0, tax: 0, total: 0, amountPaid: 0, change: 0 },
        },
    ];
    const original = structuredClone(operations);
    const rows = parseCsv(buildOfflineSalesCsv(operations, { linesFor, totalsFor }));
    assert.equal(rows.length, 3);
    assert.equal(rows[0].length, 14);
    assert.equal(rows[1][0], 'sale-one');
    assert.equal(rows[1][1], '2026-10-31 23:30:00 PHT');
    assert.match(rows[1][2], /^pending/);
    assert.match(rows[1][4], /Mouse.*\nCable/s);
    assert.equal(rows[1][5], '3');
    assert.deepEqual(rows[1].slice(6, 12), ['34.68', '1.00', '4.04', '37.72', '40.00', '2.28']);
    assert.equal(rows[2][1], '2026-11-02 08:01:00 PHT');
    assert.match(rows[2][2], /^review/);
    assert.equal(rows[2][3], 'Walk-in');
    assert.deepEqual(rows[2].slice(6, 12), Array(6).fill('0.00'));
    assert.deepEqual(operations, original);
});

test('missing, malformed, and unsafe amounts and quantities stay unavailable', () => {
    const [header, row] = parseCsv(buildOfflineSalesCsv([{
        state: 'blocked', created_at_local: 'bad date', lines: [
            { name: 'Bad quantity', quantity: 0, unitPrice: 'Unavailable' },
        ], totals: { subtotal: null, discount: 0, tax: Number.MAX_SAFE_INTEGER + 1,
            total: undefined, amountPaid: NaN, change: 0 },
    }], { linesFor, totalsFor }));
    assert.equal(header.length, row.length);
    assert.equal(row[0], 'Unavailable');
    assert.equal(row[1], 'Unavailable');
    assert.match(row[2], /^blocked/);
    assert.equal(row[5], 'Unavailable');
    assert.deepEqual(row.slice(6, 12), ['Unavailable', '0.00', 'Unavailable', 'Unavailable', 'Unavailable', '0.00']);
    assert.equal(row[12], '');
});

test('CSV quotes commas, Unicode, newlines and neutralizes leading formula text', () => {
    const rows = parseCsv(buildOfflineSalesCsv([{
        client_operation_id: '=2+2', created_at_local: '2026-11-01T00:00:00Z',
        state: 'pending', customer_name: '  +SUM(1,2)', last_error: '\t@cmd',
        lines: [{ name: '=Click,"now"\nMañana', sku: 'SKU,1', uom: '箱', quantity: 1, unitPrice: '₱1.00' }],
        totals: { subtotal: 100, discount: 0, tax: 0, total: 100, amountPaid: 100, change: 0 },
    }], { linesFor, totalsFor }));
    assert.equal(rows[1][0], "'=2+2");
    assert.equal(rows[1][3], "'  +SUM(1,2)");
    assert.match(rows[1][4], /^'=Click,"now"\nMañana \(SKU: SKU,1/);
    assert.equal(rows[1][13], "'\t@cmd");
    assert.equal(rows[1][6], '1.00');
});

test('server reference appears only for a matching, accepted sale with a valid sale ID', () => {
    const base = { client_operation_id: 'sale-x', created_at_local: '2026-11-01T00:00:00Z',
        lines: [{ name: 'Item', quantity: 1, unitPrice: '₱1.00' }], totals: {} };
    const receipt = { client_operation_id: 'sale-x', sale_id: 7, order_reference: 'ORD-7' };
    const operations = [
        { ...base, state: 'pending', server_receipt: receipt },
        { ...base, state: 'review', server_receipt: receipt },
        { ...base, state: 'synced-awaiting-catalog', server_receipt: { ...receipt, client_operation_id: 'wrong' } },
        { ...base, state: 'synced-awaiting-catalog', server_receipt: { ...receipt, sale_id: null } },
        { ...base, state: 'synced-awaiting-catalog', server_receipt: receipt },
    ];
    const rows = parseCsv(buildOfflineSalesCsv(operations, { linesFor, totalsFor })).slice(1);
    assert.deepEqual(rows.map((row) => row[12]), ['', '', '', '', 'ORD-7']);
    assert.match(rows[4][2], /server accepted; catalog refresh pending/);
});
