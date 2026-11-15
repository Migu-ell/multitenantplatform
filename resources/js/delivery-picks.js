// Date-only shop policy: an expiry on today's Manila date remains eligible.
export function shopDay(now = new Date()) {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}

export function deliveryBlock(product, delivery, day = shopDay()) {
    if (delivery.received_on && delivery.received_on > day) return 'Not yet received · cannot sell';
    if (delivery.expires_on && delivery.expires_on < day) return 'Expired · cannot sell';
    if ((product.tracks_expiry || product.tracksExpiry) && !delivery.expires_on) return 'Expiry date missing';
    return '';
}

export function deliveryLabel(product, delivery) {
    return [`Delivery #${delivery.id}`, delivery.lot_code ? `Lot ${delivery.lot_code}` : '',
        delivery.received_on ? `Received ${delivery.received_on}` : 'Received date unknown',
        delivery.expires_on ? `Expires ${delivery.expires_on}` : ((product.tracks_expiry || product.tracksExpiry) ? 'Expiry date missing' : 'Expiry not tracked')].filter(Boolean).join(' · ');
}

export function reservedDeliveries(operations) {
    const reserved = new Map();
    for (const operation of operations) for (const item of operation.cart_items ?? []) {
        for (const pick of item.delivery_allocations ?? []) {
            const key = `${Number(item.id)}:${Number(pick.delivery_id)}`;
            reserved.set(key, (reserved.get(key) ?? 0) + Number(pick.quantity));
        }
    }
    return reserved;
}

export function eligibleDeliveries(product, operations = [], day = shopDay()) {
    const reserved = reservedDeliveries(operations);
    // A legacy sale has no trustworthy delivery provenance. Do not guess which
    // delivery it consumed while it still reserves this product on the device.
    const unknownReservation = operations.some((operation) => (operation.cart_items ?? []).some((item) => Number(item.id) === Number(product.id) && !Array.isArray(item.delivery_allocations)));

    return (product.stock_deliveries ?? product.stockDeliveries ?? []).map((delivery) => ({
        ...delivery,
        available: unknownReservation ? 0 : Math.max(0, Number(delivery.remaining_quantity) - (reserved.get(`${product.id}:${delivery.id}`) ?? 0)),
        blocked: deliveryBlock(product, delivery, day),
    })).sort((a, b) => {
        const expiry = product.tracks_expiry || product.tracksExpiry;
        return (expiry ? String(a.expires_on ?? '9999').localeCompare(String(b.expires_on ?? '9999')) : 0)
            || String(a.received_on ?? '9999').localeCompare(String(b.received_on ?? '9999')) || a.id - b.id;
    });
}

export function suggestDeliveries(product, quantity, operations = []) {
    const picks = [];
    for (const delivery of eligibleDeliveries(product, operations)) {
        if (delivery.blocked || !delivery.available || quantity <= 0) continue;
        const take = Math.min(quantity, delivery.available);
        picks.push({ delivery_id: Number(delivery.id), quantity: take });
        quantity -= take;
    }
    return picks;
}

export function validateDeliveries(product, quantity, picks, operations = [], day = shopDay()) {
    if (product.tracks_stock === false || product.tracksStock === false) return '';
    if (!Array.isArray(product.stock_deliveries ?? product.stockDeliveries)) return 'Delivery information is missing. Reconnect and refresh the catalog before selling this product.';
    if (operations.some((operation) => (operation.cart_items ?? []).some((item) => Number(item.id) === Number(product.id) && !Array.isArray(item.delivery_allocations)))) return 'An older saved sale reserves this product without delivery details. Sync or ask a manager to reconcile it before picking more stock.';
    if (!Array.isArray(picks) || !picks.length) return 'Select the actual deliveries picked from the shelf.';
    const deliveries = new Map(eligibleDeliveries(product, operations, day).map((delivery) => [Number(delivery.id), delivery]));
    const seen = new Set();
    let total = 0;
    for (const pick of picks) {
        const delivery = deliveries.get(Number(pick.delivery_id));
        if (!delivery || seen.has(Number(pick.delivery_id))) return `Delivery #${pick.delivery_id} cannot be verified. Refresh the catalog and review the actual picks.`;
        seen.add(Number(pick.delivery_id));
        if (!Number.isSafeInteger(pick.quantity) || pick.quantity < 1) return `Delivery #${pick.delivery_id}: enter a whole quantity greater than zero.`;
        if (delivery.blocked) return `Delivery #${delivery.id}: ${delivery.blocked}. Separate these goods for review.`;
        if (pick.quantity > delivery.available) return `Delivery #${delivery.id}: only ${delivery.available} remain after saved sales. Review the actual picks; saved sales are unchanged.`;
        total += pick.quantity;
    }
    return total === quantity ? '' : `Delivery quantities must add up to ${quantity}. Confirm the actual quantities picked.`;
}
