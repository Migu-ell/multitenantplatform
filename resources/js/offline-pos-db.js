const DATABASE_VERSION = 2;
const DATABASE_NAME = 'magjp-pos-offline';
const OBSOLETE_DATABASE_NAMES = [
    `magjp-pos-offline:${window.location.origin}`,
    `magjp-pos-offline-v1:${window.location.origin}`,
];
const OWNER_META_KEY = 'owner';
const OWNER_SESSION_KEY = 'magjp:offline-pos-owner';
const ACTIVE_OWNER_STORAGE_KEY = 'magjp:offline-pos-active-owner';
const AUTH_CONTEXT_STORAGE_KEY = 'magjp:offline-pos-auth-context';
const WORKSTATION_STORAGE_KEY = 'magjp:offline-pos-workstation:v1';
const MUTATION_STORAGE_KEY = 'magjp:offline-pos-changed';

const STORES = {
    catalog: 'catalog',
    meta: 'meta',
    outbox: 'outbox',
};

let databasePromise;
const mutationChannel = typeof window.BroadcastChannel === 'function'
    ? new window.BroadcastChannel(MUTATION_STORAGE_KEY)
    : null;

function announceMutation(ownerKey, broadcast = true) {
    window.dispatchEvent(new CustomEvent(MUTATION_STORAGE_KEY, { detail: { ownerKey } }));
    if (broadcast) {
        try {
            if (mutationChannel) {
                mutationChannel.postMessage({ ownerKey });
            } else {
                window.localStorage.setItem(MUTATION_STORAGE_KEY, JSON.stringify({
                    ownerKey,
                    nonce: window.crypto?.randomUUID?.() ?? `${Date.now()}:${Math.random()}`,
                }));
            }
        } catch {
            // A notification failure cannot undo a committed cash sale.
        }
    }
}

mutationChannel?.addEventListener('message', ({ data }) => {
    if (/^[a-f0-9]{64}$/.test(data?.ownerKey ?? '')) {
        announceMutation(data.ownerKey, false);
    }
});

function announceActiveOwner(ownerKey) {
    window.dispatchEvent(new CustomEvent('magjp:offline-owner-changed', {
        detail: { ownerKey },
    }));
}

window.addEventListener('storage', (event) => {
    if (event.key === ACTIVE_OWNER_STORAGE_KEY || event.key === null) {
        announceActiveOwner(event.key === null ? null : event.newValue);
    }
    if (event.key === MUTATION_STORAGE_KEY && event.newValue) {
        try {
            const { ownerKey } = JSON.parse(event.newValue);
            if (/^[a-f0-9]{64}$/.test(ownerKey ?? '')) {
                announceMutation(ownerKey, false);
            }
        } catch { /* Ignore unrelated or malformed storage notifications. */ }
    }
});

export class OfflinePosOwnershipError extends Error {
    constructor(message = 'Offline POS data belongs to a different signed-in account.') {
        super(message);
        this.name = 'OfflinePosOwnershipError';
    }
}

export class OfflinePosCheckoutError extends Error {
    constructor(message) {
        super(message);
        this.name = 'OfflinePosCheckoutError';
    }
}

function assertOwnerKey(ownerKey) {
    const normalized = String(ownerKey ?? '').trim();

    if (!/^[a-f0-9]{64}$/.test(normalized)) {
        throw new OfflinePosOwnershipError(
            'Offline POS ownership could not be verified for this signed-in account.',
        );
    }

    return normalized;
}

function assertActiveOwner(ownerKey) {
    if (window.localStorage.getItem(ACTIVE_OWNER_STORAGE_KEY) !== ownerKey) {
        throw new OfflinePosOwnershipError('This account is not the active offline workstation owner.');
    }
}

function assertUnchangedAuthContext(ownerKey, initialContext) {
    const currentContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    if (currentContext !== initialContext
        || (currentContext && !currentContext.startsWith(`${ownerKey}:`))) {
        throw new OfflinePosOwnershipError('The signed-in account changed while offline storage was opening.');
    }
}

function requestResult(request) {
    return new Promise((resolve, reject) => {
        request.addEventListener('success', () => resolve(request.result), { once: true });
        request.addEventListener('error', () => reject(request.error), { once: true });
    });
}

function transactionComplete(transaction) {
    return new Promise((resolve, reject) => {
        transaction.addEventListener('complete', () => resolve(), { once: true });
        transaction.addEventListener('abort', () => reject(transaction.error), { once: true });
        transaction.addEventListener('error', () => reject(transaction.error), { once: true });
    });
}

function ensureIndex(store, name, keyPath) {
    if (!store.indexNames.contains(name)) {
        store.createIndex(name, keyPath);
    }
}

function runMigrations(request, event) {
    const database = request.result;
    const transaction = request.transaction;

    if (event.oldVersion < 1) {
        database.createObjectStore(STORES.catalog, { keyPath: 'id' });
        database.createObjectStore(STORES.meta, { keyPath: 'key' });
        const outbox = database.createObjectStore(STORES.outbox, {
            keyPath: 'client_operation_id',
        });
        outbox.createIndex('created_at_local', 'created_at_local');
        outbox.createIndex('state', 'state');
    }

    if (event.oldVersion < 2) {
        ensureIndex(transaction.objectStore(STORES.catalog), 'owner_key', 'owner_key');
        ensureIndex(transaction.objectStore(STORES.meta), 'owner_key', 'owner_key');
        ensureIndex(transaction.objectStore(STORES.outbox), 'owner_key', 'owner_key');
    }
}

function openDatabase() {
    if (!('indexedDB' in window)) {
        return Promise.reject(new Error('Offline storage is not supported by this browser.'));
    }

    if (!databasePromise) {
        databasePromise = new Promise((resolve, reject) => {
            const request = window.indexedDB.open(DATABASE_NAME, DATABASE_VERSION);

            request.addEventListener('upgradeneeded', (event) => {
                runMigrations(request, event);
            });

            request.addEventListener('success', () => {
                const database = request.result;
                database.addEventListener('versionchange', () => {
                    database.close();
                    databasePromise = undefined;
                });
                resolve(database);
            }, { once: true });

            request.addEventListener('blocked', () => {
                databasePromise = undefined;
                reject(new Error('Offline storage is open in another tab.'));
            }, { once: true });

            request.addEventListener('error', () => {
                databasePromise = undefined;
                reject(request.error);
            }, { once: true });
        });
    }

    return databasePromise;
}

async function databaseNames() {
    if (!('indexedDB' in window)) {
        return [];
    }

    if (typeof window.indexedDB.databases !== 'function') {
        throw new Error('This browser cannot verify offline storage cleanup.');
    }

    const databases = await window.indexedDB.databases();
    return databases.map(({ name }) => name).filter(Boolean);
}

async function readOwnerRecord(database) {
    const transaction = database.transaction(STORES.meta, 'readonly');
    const request = transaction.objectStore(STORES.meta).get(OWNER_META_KEY);
    const [owner] = await Promise.all([
        requestResult(request),
        transactionComplete(transaction),
    ]);

    return owner ?? null;
}

async function assertDatabaseOwner(ownerKey, requireActive = true) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    const initialAuthContext = requireActive
        ? window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY)
        : null;
    if (requireActive) {
        assertActiveOwner(normalizedOwnerKey);
        assertUnchangedAuthContext(normalizedOwnerKey, initialAuthContext);
    }
    const database = await openDatabase();
    const transaction = database.transaction(Object.values(STORES), 'readonly');
    const metadataRequest = transaction.objectStore(STORES.meta).getAll();
    const catalog = transaction.objectStore(STORES.catalog);
    const outbox = transaction.objectStore(STORES.outbox);
    const catalogOwnedRequest = catalog.index('owner_key').count(normalizedOwnerKey);
    const catalogTotalRequest = catalog.count();
    const outboxOwnedRequest = outbox.index('owner_key').count(normalizedOwnerKey);
    const outboxTotalRequest = outbox.count();
    const [metadata, catalogOwned, catalogTotal, outboxOwned, outboxTotal] = await Promise.all([
        requestResult(metadataRequest),
        requestResult(catalogOwnedRequest),
        requestResult(catalogTotalRequest),
        requestResult(outboxOwnedRequest),
        requestResult(outboxTotalRequest),
        transactionComplete(transaction),
    ]);
    const owner = metadata.find(({ key }) => key === OWNER_META_KEY);

    if (
        owner?.owner_key !== normalizedOwnerKey
        || catalogOwned !== catalogTotal
        || outboxOwned !== outboxTotal
        || metadata.some(({ owner_key: recordOwnerKey }) => (
            recordOwnerKey !== normalizedOwnerKey
        ))
    ) {
        throw new OfflinePosOwnershipError(
            'Offline POS ownership could not be verified. Saved data is preserved for its owner.',
        );
    }

    if (requireActive) {
        assertActiveOwner(normalizedOwnerKey);
        assertUnchangedAuthContext(normalizedOwnerKey, initialAuthContext);
    }

    return { database, ownerKey: normalizedOwnerKey };
}

async function writeOwnerRecord(database, ownerKey) {
    const transaction = database.transaction(STORES.meta, 'readwrite');
    transaction.objectStore(STORES.meta).put({
        key: OWNER_META_KEY,
        owner_key: ownerKey,
        schema_version: DATABASE_VERSION,
        initialized_at: new Date().toISOString(),
    });
    await transactionComplete(transaction);
}

export function rememberOfflineOwnerKey(ownerKey) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    window.sessionStorage.setItem(OWNER_SESSION_KEY, normalizedOwnerKey);
    window.localStorage.setItem(ACTIVE_OWNER_STORAGE_KEY, normalizedOwnerKey);
    announceActiveOwner(normalizedOwnerKey);
}

export function recalledOfflineOwnerKey() {
    const ownerKey = window.sessionStorage.getItem(OWNER_SESSION_KEY);

    try {
        return assertOwnerKey(ownerKey);
    } catch {
        return null;
    }
}

export function forgetOfflineOwnerKey() {
    window.sessionStorage.removeItem(OWNER_SESSION_KEY);
    window.localStorage.removeItem(ACTIVE_OWNER_STORAGE_KEY);
    window.localStorage.removeItem(WORKSTATION_STORAGE_KEY);
    announceActiveOwner(null);
}

export function clearOfflineWorkstation() {
    forgetOfflineOwnerKey();
}

export function noteAuthenticatedOfflineOwner(ownerKey) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    if (window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY)?.startsWith(`${normalizedOwnerKey}:`)) {
        return;
    }
    const nonce = window.crypto?.randomUUID?.()
        ?? `${Date.now()}:${Math.random()}`;
    window.localStorage.setItem(AUTH_CONTEXT_STORAGE_KEY, `${normalizedOwnerKey}:${nonce}`);
}

export function noteOfflineOwnerSignedOut() {
    window.localStorage.setItem(AUTH_CONTEXT_STORAGE_KEY, `signed-out:${Date.now()}:${Math.random()}`);
}

export function invalidateOfflineWorkstationForAuthenticatedOwner(ownerKey) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    const activeOwner = window.localStorage.getItem(ACTIVE_OWNER_STORAGE_KEY);
    if (activeOwner && activeOwner !== normalizedOwnerKey) {
        clearOfflineWorkstation();
    }
}

function sameOriginEndpoint(value, expectedPath) {
    if (typeof value !== 'string' || value.trim() === '') {
        throw new Error('Offline workstation endpoints could not be verified.');
    }

    const url = new URL(value, window.location.href);
    if (url.origin !== window.location.origin || !['http:', 'https:'].includes(url.protocol)
        || url.pathname !== expectedPath || url.username || url.password
        || url.search || url.hash) {
        throw new Error('Offline workstation endpoints could not be verified.');
    }

    return url.href;
}

function catalogTaxBasisPoints(value) {
    if (value == null) {
        return 1200;
    }

    if (!Number.isInteger(value) || value < 0 || value > 10000) {
        throw new Error('Offline catalog tax settings could not be verified.');
    }

    return value;
}

export async function saveOfflineWorkstation(ownerKey, setup) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    await assertDatabaseOwner(normalizedOwnerKey);

    if (window.localStorage.getItem(ACTIVE_OWNER_STORAGE_KEY) !== normalizedOwnerKey) {
        throw new OfflinePosOwnershipError();
    }

    const workstation = {
        ownerKey: normalizedOwnerKey,
        catalogUrl: sameOriginEndpoint(setup?.catalogUrl, '/sales/offline-catalog'),
        syncUrl: sameOriginEndpoint(setup?.syncUrl, '/sales/offline-sync'),
        savedAt: new Date().toISOString(),
    };
    window.localStorage.setItem(WORKSTATION_STORAGE_KEY, JSON.stringify(workstation));
    return workstation;
}

export async function readOfflineWorkstation() {
    const saved = window.localStorage.getItem(WORKSTATION_STORAGE_KEY);
    const activeOwner = window.localStorage.getItem(ACTIVE_OWNER_STORAGE_KEY);
    if (!saved || !activeOwner) {
        return null;
    }

    let workstation;
    try {
        workstation = JSON.parse(saved);
        if (assertOwnerKey(workstation?.ownerKey) !== assertOwnerKey(activeOwner)) {
            throw new OfflinePosOwnershipError();
        }
        workstation.catalogUrl = sameOriginEndpoint(workstation.catalogUrl, '/sales/offline-catalog');
        workstation.syncUrl = sameOriginEndpoint(workstation.syncUrl, '/sales/offline-sync');
    } catch {
        clearOfflineWorkstation();
        throw new OfflinePosOwnershipError('Offline workstation ownership could not be verified.');
    }

    try {
        await assertDatabaseOwner(activeOwner);
    } catch (error) {
        if (error instanceof OfflinePosOwnershipError) {
            clearOfflineWorkstation();
        }
        throw error;
    }

    return workstation;
}

export async function offlinePosDatabaseExists() {
    const names = await databaseNames();
    return [DATABASE_NAME, ...OBSOLETE_DATABASE_NAMES].some((name) => names.includes(name));
}

export async function offlinePosDatabaseOwnerMatches(ownerKey) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    const names = await databaseNames();
    if (!names.includes(DATABASE_NAME)) {
        return false;
    }

    const database = await openDatabase();
    const owner = await readOwnerRecord(database);
    if (owner?.owner_key !== normalizedOwnerKey) {
        return false;
    }

    await assertDatabaseOwner(normalizedOwnerKey, false);
    return true;
}

export async function initializeOfflinePosOwner(ownerKey, { requireActive = false } = {}) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    const initialAuthContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    assertUnchangedAuthContext(normalizedOwnerKey, initialAuthContext);
    if (requireActive) {
        assertActiveOwner(normalizedOwnerKey);
    }
    const names = await databaseNames();

    for (const obsoleteName of OBSOLETE_DATABASE_NAMES) {
        if (names.includes(obsoleteName)) {
            clearOfflineWorkstation();
            throw new OfflinePosOwnershipError(
                'Older offline storage requires review before this device can be used.',
            );
        }
    }

    const database = await openDatabase();
    const owner = await readOwnerRecord(database);

    if (owner?.owner_key === normalizedOwnerKey) {
        try {
            await assertDatabaseOwner(normalizedOwnerKey, false);
        } catch (error) {
            if (error instanceof OfflinePosOwnershipError) {
                clearOfflineWorkstation();
            }
            throw error;
        }
        if (requireActive) {
            assertActiveOwner(normalizedOwnerKey);
        }
        assertUnchangedAuthContext(normalizedOwnerKey, initialAuthContext);
        rememberOfflineOwnerKey(normalizedOwnerKey);
        return { purgedMismatchedData: false };
    }

    const transaction = database.transaction(Object.values(STORES), 'readonly');
    const counts = await Promise.all([
        requestResult(transaction.objectStore(STORES.catalog).count()),
        requestResult(transaction.objectStore(STORES.meta).count()),
        requestResult(transaction.objectStore(STORES.outbox).count()),
        transactionComplete(transaction),
    ]);
    if (counts.some((count) => count > 0)) {
        clearOfflineWorkstation();
        throw new OfflinePosOwnershipError(
            'Offline data belongs to another account or cannot be verified. Saved data is preserved.',
        );
    }

    await writeOwnerRecord(database, normalizedOwnerKey);
    if (requireActive) {
        assertActiveOwner(normalizedOwnerKey);
    }
    assertUnchangedAuthContext(normalizedOwnerKey, initialAuthContext);
    rememberOfflineOwnerKey(normalizedOwnerKey);

    return { purgedMismatchedData: false };
}

// Every write decision reads shared owner/catalog/outbox state inside the same
// transaction. Network requests must finish before opening this transaction.
async function writeOwnedData(ownerKey, mutate) {
    const owned = await assertDatabaseOwner(ownerKey);
    const initialAuthContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    const transaction = owned.database.transaction(Object.values(STORES), 'readwrite');
    const completed = transactionComplete(transaction);
    const stores = Object.fromEntries(Object.entries(STORES).map(([key, name]) => (
        [key, transaction.objectStore(name)]
    )));
    const records = {};
    let remaining = Object.keys(stores).length;
    let rejectionReason;
    let result;

    Object.entries(stores).forEach(([key, store]) => {
        const request = store.getAll();
        request.addEventListener('success', () => {
            records[key] = request.result;
            remaining -= 1;
            if (remaining !== 0) return;
            try {
                assertActiveOwner(owned.ownerKey);
                assertUnchangedAuthContext(owned.ownerKey, initialAuthContext);
                if (records.meta.find(({ key: metaKey }) => metaKey === OWNER_META_KEY)
                    ?.owner_key !== owned.ownerKey
                    || Object.values(records).some((rows) => rows.some((row) => (
                        row.owner_key !== owned.ownerKey
                    )))) {
                    throw new OfflinePosOwnershipError();
                }
                result = mutate(stores, records, owned.ownerKey);
            } catch (error) {
                rejectionReason = error;
                transaction.abort();
            }
        }, { once: true });
    });

    try {
        await completed;
    } catch (error) {
        throw rejectionReason ?? error;
    }
    announceMutation(owned.ownerKey);
    return result;
}

function sortOperations(operations) {
    return [...operations].sort((left, right) => (
        (left.queued_order ?? 0) - (right.queued_order ?? 0)
        || left.created_at_local.localeCompare(right.created_at_local)
        || left.client_operation_id.localeCompare(right.client_operation_id)
    ));
}

export async function saveCatalogSnapshot(ownerKey, products, meta = {}, {
    reconciledOperationIds = [],
    expectedRevision,
} = {}) {
    const taxBasisPoints = catalogTaxBasisPoints(meta.tax_basis_points);
    return writeOwnedData(ownerKey, (stores, records, normalizedOwnerKey) => {
        const currentMeta = records.meta.find(({ key }) => key === 'catalog');
        if (expectedRevision !== undefined && expectedRevision !== (currentMeta?.revision ?? 0)) {
            throw new OfflinePosCheckoutError('The saved catalog changed. Refresh it again before continuing.');
        }
        const reconciledIds = new Set(reconciledOperationIds);
        for (const operation of records.outbox) {
            if (reconciledIds.has(operation.client_operation_id)
                && operation.state !== 'synced-awaiting-catalog') {
                throw new Error('Only accepted sales can be reconciled with a fresh catalog.');
            }
        }
        stores.catalog.clear();
        products.forEach((product) => stores.catalog.put({
            ...product,
            owner_key: normalizedOwnerKey,
        }));
        stores.meta.put({
            key: 'catalog',
            owner_key: normalizedOwnerKey,
            generated_at: meta.generated_at ?? null,
            version: meta.version ?? null,
            tax_basis_points: taxBasisPoints,
            revision: (currentMeta?.revision ?? 0) + 1,
            saved_at: new Date().toISOString(),
        });
        records.outbox.forEach((operation) => {
            if (reconciledIds.has(operation.client_operation_id)) {
                stores.outbox.delete(operation.client_operation_id);
            }
        });
        return reconciledIds.size;
    });
}

export async function readCatalogSnapshot(ownerKey) {
    const owned = await assertDatabaseOwner(ownerKey);
    const initialAuthContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    const transaction = owned.database.transaction(
        Object.values(STORES),
        'readonly',
    );
    const catalog = transaction.objectStore(STORES.catalog);
    const productsRequest = catalog.index('owner_key').getAll(owned.ownerKey);
    const ownedCountRequest = catalog.index('owner_key').count(owned.ownerKey);
    const allCountRequest = catalog.count();
    const metaRequest = transaction.objectStore(STORES.meta).get('catalog');
    const outbox = transaction.objectStore(STORES.outbox);
    const operationsRequest = outbox.index('owner_key').getAll(owned.ownerKey);
    const allOperationsRequest = outbox.count();
    const [products, ownedCount, allCount, meta, operations, allOperations] = await Promise.all([
        requestResult(productsRequest),
        requestResult(ownedCountRequest),
        requestResult(allCountRequest),
        requestResult(metaRequest),
        requestResult(operationsRequest),
        requestResult(allOperationsRequest),
        transactionComplete(transaction),
    ]);

    if (
        ownedCount !== allCount
        || (allCount > 0 && !meta)
        || (meta && meta.owner_key !== owned.ownerKey)
        || operations.length !== allOperations
    ) {
        throw new OfflinePosOwnershipError('Offline catalog ownership could not be verified.');
    }

    assertActiveOwner(owned.ownerKey);
    assertUnchangedAuthContext(owned.ownerKey, initialAuthContext);

    return {
        products: (Array.isArray(products) ? products : []).map(({ owner_key, ...product }) => product),
        meta: meta ? { ...meta, tax_basis_points: catalogTaxBasisPoints(meta.tax_basis_points) } : null,
        operations: sortOperations(operations).map(({ owner_key, ...operation }) => operation),
    };
}

function priceInCents(value) {
    const match = String(value ?? '').match(/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/);
    if (!match) return null;
    const cents = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
    return Number.isSafeInteger(cents) ? cents : null;
}

export async function enqueueOfflineSale(ownerKey, operation, localMetadata = {}) {
    return writeOwnedData(ownerKey, (stores, records, normalizedOwnerKey) => {
        const catalogMeta = records.meta.find(({ key }) => key === 'catalog');
        if (!catalogMeta) {
            throw new OfflinePosCheckoutError('Save a verified catalog before completing an offline sale.');
        }
        if (catalogTaxBasisPoints(operation.expected_tax_basis_points)
            !== catalogTaxBasisPoints(catalogMeta.tax_basis_points)) {
            throw new OfflinePosCheckoutError('The shop tax setting changed in another tab. Refresh the catalog and review the total. Your cart is retained.');
        }
        const catalog = new Map(records.catalog.map((product) => [Number(product.id), product]));
        const reservations = new Map();
        records.outbox.forEach((saved) => saved.cart_items.forEach((item) => {
            const id = Number(item.id);
            if (catalog.get(id)?.tracks_stock === false) {
                return;
            }
            reservations.set(id, (reservations.get(id) ?? 0) + Number(item.quantity));
        }));
        if (!Array.isArray(operation.cart_items) || operation.cart_items.length === 0) {
            throw new OfflinePosCheckoutError('Add at least one product before completing the sale.');
        }
        const quantities = new Map();
        operation.cart_items.forEach((item) => {
            const id = Number(item.id);
            const product = catalog.get(id);
            if (!product || !Number.isInteger(item.quantity) || item.quantity < 1) {
                throw new OfflinePosCheckoutError('A cart product or quantity is no longer valid. Refresh the catalog and review your retained cart.');
            }
            if (priceInCents(item.expected_unit_price) === null
                || priceInCents(item.expected_unit_price) !== priceInCents(product.price)) {
                throw new OfflinePosCheckoutError(`The saved price for ${product.name} changed in another tab. Refresh the catalog and review your retained cart.`);
            }
            if (!/^v1:[a-f0-9]{64}$/.test(item.expected_identity_version ?? '')
                || item.expected_identity_version !== product.identity_version) {
                throw new OfflinePosCheckoutError(`The name or selling unit for ${product.name} could not be verified. Reconnect, refresh the catalog and review your retained cart.`);
            }
            quantities.set(id, (quantities.get(id) ?? 0) + item.quantity);
        });
        quantities.forEach((quantity, id) => {
            if (quantity > 100000) {
                throw new OfflinePosCheckoutError('A product quantity exceeds the supported limit. Your cart is retained.');
            }
            const product = catalog.get(id);
            if (product.tracks_stock === false) {
                return;
            }
            const available = Number(product.stock) - (reservations.get(id) ?? 0);
            if (!Number.isSafeInteger(available) || quantity > available) {
                throw new OfflinePosCheckoutError(`${product.name} has only ${Math.max(0, available || 0)} available after saved sales. Another tab may have sold it. Your cart is retained.`);
            }
        });
        const now = new Date().toISOString();
        stores.outbox.add({
            ...operation,
            local_metadata: {
                lines: operation.cart_items.map((item) => {
                    const product = catalog.get(Number(item.id));
                    const supplied = localMetadata.lines?.find((line) => Number(line.id) === Number(item.id));
                    return { id: item.id, name: String(supplied?.name ?? product.name ?? ''), sku: String(supplied?.sku ?? product.sku ?? ''), uom: String(supplied?.uom ?? product.uom ?? '') };
                }),
            },
            owner_key: normalizedOwnerKey,
            state: 'pending',
            attempts: 0,
            recovery_attempts: 0,
            recovery_history: [],
            last_error: null,
            review_code: null,
            created_at_local: now,
            queued_order: window.performance.timeOrigin + window.performance.now(),
            updated_at_local: now,
        });
    });
}

export async function listOfflineSales(ownerKey, requireActive = true) {
    const owned = await assertDatabaseOwner(ownerKey, requireActive);
    const initialAuthContext = requireActive
        ? window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY)
        : null;
    const transaction = owned.database.transaction(STORES.outbox, 'readonly');
    const store = transaction.objectStore(STORES.outbox);
    const request = store.index('owner_key').getAll(owned.ownerKey);
    const ownedCountRequest = store.index('owner_key').count(owned.ownerKey);
    const allCountRequest = store.count();
    const [operations, ownedCount, allCount] = await Promise.all([
        requestResult(request),
        requestResult(ownedCountRequest),
        requestResult(allCountRequest),
        transactionComplete(transaction),
    ]);

    if (ownedCount !== allCount) {
        throw new OfflinePosOwnershipError('Offline queue ownership could not be verified.');
    }

    if (requireActive) {
        assertActiveOwner(owned.ownerKey);
        assertUnchangedAuthContext(owned.ownerKey, initialAuthContext);
    }

    return sortOperations(Array.isArray(operations) ? operations : [])
        .map(({ owner_key, ...operation }) => operation);
}

export async function updateOfflineSale(ownerKey, clientOperationId, changes) {
    const permittedFields = new Set([
        'state', 'attempts', 'last_error', 'review_code', 'conflicts',
        'synced_at_local', 'server_receipt', 'server_sale_id',
    ]);
    if (Object.keys(changes).some((key) => !permittedFields.has(key))) {
        throw new Error('Saved sale details are immutable. Retry the original operation after correcting its cause.');
    }
    return writeOwnedData(ownerKey, (stores, records, normalizedOwnerKey) => {
        const existing = records.outbox.find(({ client_operation_id }) => client_operation_id === clientOperationId);
        if (!existing) return;
        if (existing.state === 'synced-awaiting-catalog') {
            throw new Error('An accepted sale must be reconciled with a fresh catalog.');
        }
        if (changes.state === 'pending') {
            throw new Error('Use the supported recovery action to retry a saved sale.');
        }
        stores.outbox.put({
            ...existing,
            ...changes,
            updated_at_local: new Date().toISOString(),
        });
        if (changes.state === 'synced-awaiting-catalog') {
            const catalogMeta = records.meta.find(({ key }) => key === 'catalog');
            stores.meta.put({
                ...catalogMeta,
                key: 'catalog',
                owner_key: normalizedOwnerKey,
                revision: (catalogMeta?.revision ?? 0) + 1,
            });
        }
    });
}

export async function removeOfflineSale(ownerKey, clientOperationId) {
    return writeOwnedData(ownerKey, (_stores, records) => {
        if (records.outbox.some(({ client_operation_id }) => client_operation_id === clientOperationId)) {
            throw new Error('Saved cash sales cannot be removed. Retry the original sale or reconcile its accepted receipt with a fresh catalog.');
        }
    });
}

export async function finalizeSyncedOfflineSales() {
    throw new Error('Accepted sales must be reconciled atomically when saving a fresh catalog.');
}

export async function retryOfflineSale(ownerKey, clientOperationId) {
    return writeOwnedData(ownerKey, (stores, records) => {
        const operation = sortOperations(records.outbox)[0];
        if (!operation || operation.client_operation_id !== clientOperationId
            || !['review', 'blocked'].includes(operation.state)) {
            throw new Error('Only the first sale requiring review or restored permission can be retried.');
        }
        const now = new Date().toISOString();
        stores.outbox.put({
            ...operation,
            state: 'pending',
            recovery_attempts: Number(operation.recovery_attempts ?? 0) + 1,
            recovery_history: [...(operation.recovery_history ?? []), {
                retried_at_local: now,
                previous_state: operation.state,
                review_code: operation.review_code ?? null,
                last_error: operation.last_error ?? null,
                conflicts: operation.conflicts ?? [],
            }],
            review_code: null,
            conflicts: [],
            last_error: null,
            updated_at_local: now,
        });
    });
}

export async function summarizeOfflineSales(ownerKey) {
    const operations = await listOfflineSales(ownerKey, false);
    const pending = operations.filter(({ state }) => (
        state === 'pending' || state === 'synced-awaiting-catalog'
    )).length;
    const review = operations.filter(({ state }) => ['review', 'blocked'].includes(state)).length;

    return {
        total: operations.length,
        pending,
        review,
    };
}

export async function purgeOfflinePosData(ownerKey) {
    const normalizedOwnerKey = assertOwnerKey(ownerKey);
    const namesBefore = await databaseNames();

    if (namesBefore.includes(DATABASE_NAME)) {
        const owned = await assertDatabaseOwner(normalizedOwnerKey, false);
        const transaction = owned.database.transaction(Object.values(STORES), 'readwrite');
        let hasPendingSales = false;
        const countRequest = transaction.objectStore(STORES.outbox).count();
        countRequest.addEventListener('success', () => {
            if (countRequest.result > 0) {
                hasPendingSales = true;
                transaction.abort();
                return;
            }

            transaction.objectStore(STORES.catalog).clear();
            transaction.objectStore(STORES.meta).clear();
        }, { once: true });

        try {
            await transactionComplete(transaction);
        } catch (error) {
            if (hasPendingSales) {
                throw new Error('Offline sales must be synced and reconciled before cleanup.');
            }
            throw error;
        }
    }

    forgetOfflineOwnerKey();
}
