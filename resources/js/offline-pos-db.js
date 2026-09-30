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

const STORES = {
    catalog: 'catalog',
    meta: 'meta',
    outbox: 'outbox',
};

let databasePromise;

function announceActiveOwner(ownerKey) {
    window.dispatchEvent(new CustomEvent('magjp:offline-owner-changed', {
        detail: { ownerKey },
    }));
}

window.addEventListener('storage', (event) => {
    if (event.key === ACTIVE_OWNER_STORAGE_KEY || event.key === null) {
        announceActiveOwner(event.key === null ? null : event.newValue);
    }
});

export class OfflinePosOwnershipError extends Error {
    constructor(message = 'Offline POS data belongs to a different signed-in account.') {
        super(message);
        this.name = 'OfflinePosOwnershipError';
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

export async function saveCatalogSnapshot(ownerKey, products, meta = {}) {
    const taxBasisPoints = catalogTaxBasisPoints(meta.tax_basis_points);
    const owned = await assertDatabaseOwner(ownerKey);
    const transaction = owned.database.transaction(
        [STORES.catalog, STORES.meta],
        'readwrite',
    );
    const catalog = transaction.objectStore(STORES.catalog);
    const metadata = transaction.objectStore(STORES.meta);

    catalog.clear();
    products.forEach((product) => catalog.put({
        ...product,
        owner_key: owned.ownerKey,
    }));
    metadata.put({
        key: 'catalog',
        owner_key: owned.ownerKey,
        generated_at: meta.generated_at ?? null,
        version: meta.version ?? null,
        tax_basis_points: taxBasisPoints,
        saved_at: new Date().toISOString(),
    });

    await transactionComplete(transaction);
}

export async function readCatalogSnapshot(ownerKey) {
    const owned = await assertDatabaseOwner(ownerKey);
    const initialAuthContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    const transaction = owned.database.transaction(
        [STORES.catalog, STORES.meta],
        'readonly',
    );
    const catalog = transaction.objectStore(STORES.catalog);
    const productsRequest = catalog.index('owner_key').getAll(owned.ownerKey);
    const ownedCountRequest = catalog.index('owner_key').count(owned.ownerKey);
    const allCountRequest = catalog.count();
    const metaRequest = transaction.objectStore(STORES.meta).get('catalog');
    const [products, ownedCount, allCount, meta] = await Promise.all([
        requestResult(productsRequest),
        requestResult(ownedCountRequest),
        requestResult(allCountRequest),
        requestResult(metaRequest),
        transactionComplete(transaction),
    ]);

    if (
        ownedCount !== allCount
        || (allCount > 0 && !meta)
        || (meta && meta.owner_key !== owned.ownerKey)
    ) {
        throw new OfflinePosOwnershipError('Offline catalog ownership could not be verified.');
    }

    assertActiveOwner(owned.ownerKey);
    assertUnchangedAuthContext(owned.ownerKey, initialAuthContext);

    return {
        products: (Array.isArray(products) ? products : []).map(({ owner_key, ...product }) => product),
        meta: meta ? { ...meta, tax_basis_points: catalogTaxBasisPoints(meta.tax_basis_points) } : null,
    };
}

export async function enqueueOfflineSale(ownerKey, operation) {
    const owned = await assertDatabaseOwner(ownerKey);
    const initialAuthContext = window.localStorage.getItem(AUTH_CONTEXT_STORAGE_KEY);
    const transaction = owned.database.transaction([STORES.meta, STORES.outbox], 'readwrite');
    let rejectionReason = null;
    const ownerRequest = transaction.objectStore(STORES.meta).get(OWNER_META_KEY);
    ownerRequest.addEventListener('success', () => {
        try {
            assertActiveOwner(owned.ownerKey);
            assertUnchangedAuthContext(owned.ownerKey, initialAuthContext);
            if (ownerRequest.result?.owner_key !== owned.ownerKey) {
                throw new OfflinePosOwnershipError();
            }
            transaction.objectStore(STORES.outbox).add({
                ...operation,
                owner_key: owned.ownerKey,
                state: 'pending',
                attempts: 0,
                last_error: null,
                review_code: null,
                created_at_local: new Date().toISOString(),
                queued_order: window.performance.timeOrigin + window.performance.now(),
                updated_at_local: new Date().toISOString(),
            });
        } catch (error) {
            rejectionReason = error;
            transaction.abort();
        }
    }, { once: true });

    try {
        await transactionComplete(transaction);
    } catch (error) {
        throw rejectionReason ?? error;
    }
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

    return (Array.isArray(operations) ? operations : [])
        .map(({ owner_key, ...operation }) => operation)
        .sort((left, right) => (
            (left.queued_order ?? 0) - (right.queued_order ?? 0)
            || left.created_at_local.localeCompare(right.created_at_local)
            || left.client_operation_id.localeCompare(right.client_operation_id)
        ));
}

export async function updateOfflineSale(ownerKey, clientOperationId, changes) {
    const owned = await assertDatabaseOwner(ownerKey);
    const transaction = owned.database.transaction(STORES.outbox, 'readwrite');
    const completed = transactionComplete(transaction);
    const store = transaction.objectStore(STORES.outbox);
    const existing = await requestResult(store.get(clientOperationId));

    if (existing && existing.owner_key !== owned.ownerKey) {
        transaction.abort();
        await completed.catch(() => {});
        throw new OfflinePosOwnershipError(
            'Queued sale ownership could not be verified. Saved data is preserved.',
        );
    }

    if (existing) {
        store.put({
            ...existing,
            ...changes,
            owner_key: owned.ownerKey,
            updated_at_local: new Date().toISOString(),
        });
    }

    await completed;
}

export async function removeOfflineSale(ownerKey, clientOperationId) {
    const owned = await assertDatabaseOwner(ownerKey);
    const transaction = owned.database.transaction(STORES.outbox, 'readwrite');
    const completed = transactionComplete(transaction);
    const store = transaction.objectStore(STORES.outbox);
    const existing = await requestResult(store.get(clientOperationId));

    if (existing && existing.owner_key !== owned.ownerKey) {
        transaction.abort();
        await completed.catch(() => {});
        throw new OfflinePosOwnershipError(
            'Queued sale ownership could not be verified. Saved data is preserved.',
        );
    }

    if (existing) {
        store.delete(clientOperationId);
    }

    await completed;
}

export async function finalizeSyncedOfflineSales(ownerKey) {
    const operations = await listOfflineSales(ownerKey);
    const completedIds = [];

    for (const operation of operations) {
        if (operation.state !== 'synced-awaiting-catalog') {
            break;
        }

        completedIds.push(operation.client_operation_id);
    }

    for (const clientOperationId of completedIds) {
        await removeOfflineSale(ownerKey, clientOperationId);
    }

    return completedIds.length;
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
                throw new Error('Offline sales must be synced or reviewed before cleanup.');
            }
            throw error;
        }
    }

    forgetOfflineOwnerKey();
}
