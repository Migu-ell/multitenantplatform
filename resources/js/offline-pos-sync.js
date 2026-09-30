import {
    listOfflineSales,
    updateOfflineSale,
} from './offline-pos-db';

function requestBody(operation) {
    return {
        client_operation_id: operation.client_operation_id,
        occurred_at: operation.created_at_local,
        payment_method: 'cash',
        amount_paid: operation.amount_paid,
        discount: operation.discount ?? null,
        discount_type: operation.discount_type ?? 'amount',
        expected_tax_basis_points: operation.expected_tax_basis_points ?? 1200,
        cart_items: operation.cart_items.map((item) => ({
            id: item.id,
            quantity: item.quantity,
            expected_unit_price: item.expected_unit_price,
        })),
    };
}

async function responseJson(response) {
    const contentType = response.headers.get('content-type') ?? '';

    if (!contentType.includes('application/json')) {
        return null;
    }

    try {
        return await response.json();
    } catch {
        return null;
    }
}

function safeMessage(payload, fallback) {
    return typeof payload?.message === 'string' && payload.message.trim() !== ''
        ? payload.message
        : fallback;
}

async function syncOfflineSalesUnlocked({
    ownerKey,
    url,
    csrfToken,
    onProgress = () => {},
}) {
    const operations = await listOfflineSales(ownerKey);

    if (operations.length === 0) {
        return { status: 'complete', synced: 0 };
    }

    const operation = operations[0];

    if (operation.state === 'review') {
        return { status: 'review', synced: 0 };
    }

    if (operation.state === 'blocked') {
        return { status: 'blocked', synced: 0 };
    }

    if (operation.state === 'synced-awaiting-catalog') {
        return {
            status: 'awaiting-catalog',
            synced: 0,
            clientOperationId: operation.client_operation_id,
        };
    }

    if (operation.state !== 'pending') {
        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            state: 'review',
            review_code: 'invalid_local_state',
            last_error: 'This queued sale has an invalid local state and requires review.',
        });

        return { status: 'review', synced: 0 };
    }

    onProgress({ operation, synced: 0, total: operations.length });

    let response;
    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(requestBody(operation)),
        });
    } catch {
        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            attempts: Number(operation.attempts ?? 0) + 1,
            last_error: 'The connection was interrupted before this sale could sync.',
        });

        return { status: 'transient', synced: 0 };
    }

    const payload = await responseJson(response);

    if (
        response.status === 401
        || response.status === 419
        || response.redirected
    ) {
        return { status: 'auth-required', synced: 0 };
    }

    if ([200, 201].includes(response.status)) {
        const result = payload?.data ?? payload;

        if (result?.client_operation_id !== operation.client_operation_id) {
            await updateOfflineSale(ownerKey, operation.client_operation_id, {
                state: 'review',
                review_code: 'unexpected_response',
                last_error: 'The server response did not match this queued sale.',
            });

            return { status: 'review', synced: 0 };
        }

        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            state: 'synced-awaiting-catalog',
            review_code: null,
            conflicts: [],
            last_error: 'Sale accepted. Waiting for a fresh catalog before releasing reserved stock.',
            synced_at_local: new Date().toISOString(),
        });

        return {
            status: 'awaiting-catalog',
            synced: 1,
            clientOperationId: operation.client_operation_id,
        };
    }

    if (response.status === 403) {
        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            state: 'blocked',
            review_code: 'forbidden',
            last_error: safeMessage(
                payload,
                'Your account cannot submit this queued sale.',
            ),
        });

        return { status: 'blocked', synced: 0 };
    }

    if (response.status === 409 || response.status === 422) {
        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            state: 'review',
            review_code: payload?.code ?? (response.status === 409
                ? 'sale_conflict'
                : 'validation_failed'),
            conflicts: Array.isArray(payload?.conflicts) ? payload.conflicts : [],
            last_error: safeMessage(
                payload,
                response.status === 409
                    ? 'This queued sale requires review.'
                    : 'The saved sale data could not be accepted.',
            ),
        });

        return { status: 'review', synced: 0 };
    }

    if (response.status === 429 || response.status >= 500) {
        await updateOfflineSale(ownerKey, operation.client_operation_id, {
            attempts: Number(operation.attempts ?? 0) + 1,
            last_error: safeMessage(
                payload,
                'The server is temporarily unavailable. This sale remains queued.',
            ),
        });

        const retryAfter = Number(response.headers.get('Retry-After'));
        return {
            status: 'transient',
            synced: 0,
            retryAfterSeconds: Number.isInteger(retryAfter) && retryAfter > 0
                ? Math.min(retryAfter, 300)
                : null,
        };
    }

    await updateOfflineSale(ownerKey, operation.client_operation_id, {
        state: 'review',
        review_code: `http_${response.status}`,
        last_error: safeMessage(
            payload,
            'This queued sale received an unexpected response and requires review.',
        ),
    });

    return { status: 'review', synced: 0 };
}

export async function syncOfflineSales(options) {
    if (navigator.locks?.request) {
        return navigator.locks.request(
            `magjp-pos-sync:${options.ownerKey}`,
            { mode: 'exclusive' },
            () => syncOfflineSalesUnlocked(options),
        );
    }

    // The server deduplicates client_operation_id when the browser has no Web Locks API.
    return syncOfflineSalesUnlocked(options);
}
