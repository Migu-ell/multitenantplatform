const HEADERS = [
    'Saved sale ID', 'Checkout time (Asia/Manila)', 'Sync status', 'Customer',
    'Items', 'Units', 'Estimated subtotal (PHP)', 'Estimated discount (PHP)',
    'Estimated tax (PHP)', 'Estimated total (PHP)', 'Cash received (PHP)',
    'Estimated change (PHP)', 'Server order reference', 'Last issue',
];

const manilaTime = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
});

function plainText(value, fallback = 'Unavailable') {
    return typeof value === 'string' && value.trim() !== '' ? value : fallback;
}

function statusText(value) {
    switch (value) {
        case 'pending': return 'pending — saved on this device';
        case 'review': return 'review — requires review';
        case 'blocked': return 'blocked — sync blocked';
        case 'synced-awaiting-catalog': return 'synced-awaiting-catalog — server accepted; catalog refresh pending';
        default: return `Unknown state: ${plainText(value)}`;
    }
}

function checkoutTime(value) {
    if (typeof value !== 'string' || value.trim() === '') return 'Unavailable';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return 'Unavailable';
    const parts = Object.fromEntries(manilaTime.formatToParts(date).map(({ type, value: part }) => [type, part]));
    return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second} PHT`;
}

function money(cents) {
    if (!Number.isSafeInteger(cents)) return 'Unavailable';
    const sign = cents < 0 ? '-' : '';
    const magnitude = Math.abs(cents);
    return `${sign}${Math.floor(magnitude / 100)}.${String(magnitude % 100).padStart(2, '0')}`;
}

function units(lines) {
    if (!Array.isArray(lines) || lines.length === 0) return 'Unavailable';
    let total = 0;
    for (const line of lines) {
        if (!Number.isSafeInteger(line?.quantity) || line.quantity <= 0) return 'Unavailable';
        total += line.quantity;
        if (!Number.isSafeInteger(total)) return 'Unavailable';
    }
    return String(total);
}

function itemText(lines) {
    if (!Array.isArray(lines) || lines.length === 0) return 'Unavailable';
    return lines.map((line) => {
        const name = plainText(line?.name, 'Unnamed item');
        const sku = plainText(line?.sku, 'Unavailable');
        const uom = plainText(line?.uom);
        const quantity = Number.isSafeInteger(line?.quantity) && line.quantity > 0
            ? String(line.quantity) : 'Unavailable';
        const price = plainText(line?.unitPrice);
        return `${name} (SKU: ${sku}; qty: ${quantity} ${uom}; expected unit price: ${price})`;
    }).join('\n');
}

function confirmedReference(operation) {
    const receipt = operation?.server_receipt;
    return operation?.state === 'synced-awaiting-catalog'
        && typeof operation.client_operation_id === 'string'
        && operation.client_operation_id !== ''
        && receipt?.client_operation_id === operation.client_operation_id
        && Number.isSafeInteger(Number(receipt.sale_id))
        && Number(receipt.sale_id) > 0
        ? plainText(receipt.order_reference, '') : '';
}

function csvCell(value) {
    const string = String(value ?? '');
    // Spreadsheet applications can interpret text beginning with a formula marker.
    const safe = /^[\s\x00-\x1f\x7f]*[=+\-@]/u.test(string) ? `'${string}` : string;
    return `"${safe.replaceAll('"', '""')}"`;
}

export function buildOfflineSalesCsv(operations, { linesFor, totalsFor }) {
    if (!Array.isArray(operations) || typeof linesFor !== 'function' || typeof totalsFor !== 'function') {
        throw new TypeError('Offline sales CSV requires saved sales, linesFor, and totalsFor.');
    }

    const rows = operations.map((operation) => {
        const lines = linesFor(operation);
        const totals = totalsFor(operation) ?? {};
        return [
            plainText(operation?.client_operation_id),
            checkoutTime(operation?.created_at_local),
            statusText(operation?.state),
            plainText(operation?.customer_name, 'Walk-in'),
            itemText(lines),
            units(lines),
            money(totals.subtotal),
            money(totals.discount),
            money(totals.tax),
            money(totals.total),
            money(totals.amountPaid),
            money(totals.change),
            confirmedReference(operation),
            plainText(operation?.last_error, ''),
        ];
    });

    return `\uFEFF${[HEADERS, ...rows].map((row) => row.map(csvCell).join(',')).join('\r\n')}\r\n`;
}
