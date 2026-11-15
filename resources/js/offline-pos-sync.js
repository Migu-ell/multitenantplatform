import {
    listOfflineSales,
    updateOfflineSale,
} from './offline-pos-db';

function requestBody(operation) {
    return {
        client_operation_id: operation.client_operation_id,
        occurred_at: operation.created_at_local,
        payment_method: 'cash',
        customer_name: operation.customer_name ?? null,
        amount_paid: operation.amount_paid,
        discount: operation.discount ?? null,
        discount_type: operation.discount_type ?? 'amount',
        expected_tax_basis_points: operation.expected_tax_basis_points ?? 1200,
        cart_items: operation.cart_items.map((item) => ({
            id: item.id,
            quantity: item.quantity,
            expected_unit_price: item.expected_unit_price,
            ...(Object.hasOwn(item, 'delivery_allocations') ? { delivery_allocations: item.delivery_allocations.map((pick) => ({ ...pick })) } : {}),
            ...(Object.hasOwn(item, 'expected_identity_version')
                ? { expected_identity_version: item.expected_identity_version } : {}),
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

function retryAfterSeconds(response) {
    const seconds = Number(response.headers.get('Retry-After'));
    return Number.isInteger(seconds) && seconds > 0 ? Math.min(seconds, 300) : null;
}

export async function refreshOfflineSession({ ownerKey, url }) {
    let endpoint;
    try {
        const syncUrl = new URL(url, window.location.href);
        if (syncUrl.origin !== window.location.origin || !ownerKey) {
            return { status: 'blocked', message: 'The saved sale account or sync address could not be verified.' };
        }
        endpoint = new URL('/sales/offline-session', syncUrl.origin);
    } catch {
        return { status: 'blocked', message: 'The sale sync address could not be verified.' };
    }

    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 15_000);
    try {
        const response = await fetch(endpoint, {
            signal: controller.signal,
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if ([401, 419, 428].includes(response.status) || response.redirected || response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
            return { status: 'auth-required' };
        }
        if (response.status === 403) {
            return { status: 'blocked', message: 'Your account cannot sync saved sales.' };
        }
        if (response.status === 429 || response.status >= 500) {
            return { status: 'transient', retryAfterSeconds: retryAfterSeconds(response) };
        }
        if (!response.ok) {
            return { status: 'blocked', message: 'The account verification response was not recognized.' };
        }
        const payload = await responseJson(response);
        const data = payload?.data;
        if (typeof data?.owner_key !== 'string' || typeof data?.csrf_token !== 'string' || data.csrf_token.trim() === '') {
            return { status: 'blocked', message: 'The account verification response was incomplete.' };
        }
        if (data.owner_key !== ownerKey) {
            return { status: 'blocked', message: 'The signed-in account changed. Pending sales have been kept. Sign in with the original account to recover them.' };
        }
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.content = data.csrf_token;
        return { status: 'ready', csrfToken: data.csrf_token };
    } catch {
        return { status: 'transient' };
    } finally {
        window.clearTimeout(timeout);
    }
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
    let payload;
    const body = JSON.stringify(requestBody(operation));
    let token = csrfToken;
    for (let attempt = 0; attempt < 2; attempt += 1) {
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 15_000);
        try {
            response = await fetch(url, {
                signal: controller.signal,
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body,
            });
            payload = await responseJson(response);
        } catch {
            await updateOfflineSale(ownerKey, operation.client_operation_id, {
                attempts: Number(operation.attempts ?? 0) + 1,
                last_error: 'The connection was interrupted before this sale could sync.',
            });
            return { status: 'transient', synced: 0 };
        } finally {
            window.clearTimeout(timeout);
        }
        if (response.status !== 419 || attempt === 1) break;
        const session = await refreshOfflineSession({ ownerKey, url });
        if (session.status !== 'ready') return { ...session, synced: 0 };
        token = session.csrfToken;
    }

    if (
        response.status === 401
        || response.status === 419
        || response.status === 428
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
            last_error: 'Sale recorded. Refresh the product list to update available stock.',
            synced_at_local: new Date().toISOString(),
            server_sale_id: result.sale_id ?? null,
            server_receipt: result,
        });

        return {
            status: 'awaiting-catalog',
            synced: 1,
            clientOperationId: operation.client_operation_id,
            serverReceipt: result,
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

        return {
            status: 'transient',
            synced: 0,
            retryAfterSeconds: retryAfterSeconds(response),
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

export async function withOfflinePosSyncLock(ownerKey, callback) {
    if (!navigator.locks?.request) {
        throw new Error('This browser cannot coordinate sale sync safely. Open the POS in a supported browser over HTTPS. Saved sales remain on this device.');
    }

    return navigator.locks.request(
        `magjp-pos-sync:${ownerKey}`,
        { mode: 'exclusive' },
        callback,
    );
}

export async function syncOfflineSales(options) {
    return options.lockHeld
        ? syncOfflineSalesUnlocked(options)
        : withOfflinePosSyncLock(options.ownerKey, () => syncOfflineSalesUnlocked(options));
}
