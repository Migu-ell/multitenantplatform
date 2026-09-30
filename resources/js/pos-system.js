import {
    enqueueOfflineSale,
    finalizeSyncedOfflineSales,
    initializeOfflinePosOwner,
    listOfflineSales,
    readCatalogSnapshot,
    removeOfflineSale,
    saveCatalogSnapshot,
    saveOfflineWorkstation,
} from './offline-pos-db';
import { syncOfflineSales } from './offline-pos-sync';

const MAX_MONEY_CENTS = 9_999_999_999;
const SUPPORTED_PAYMENT_METHODS = new Set(['cash', 'gcash', 'card']);
const currencyFormatter = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function moneyToCents(value, allowBlank = false) {
    const normalized = String(value ?? '').trim();

    if (normalized === '' && allowBlank) {
        return 0;
    }

    const match = normalized.match(/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/);

    if (!match) {
        return null;
    }

    const whole = Number(match[1]);
    const fraction = Number((match[2] ?? '').padEnd(2, '0'));
    const cents = (whole * 100) + fraction;

    return Number.isSafeInteger(cents) && cents <= MAX_MONEY_CENTS ? cents : null;
}

function centsToInput(cents) {
    return `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`;
}

function normalizeTaxBasisPoints(value) {
    const rate = Number(value ?? 1200);
    if (!Number.isInteger(rate) || rate < 0 || rate > 10_000) {
        throw new Error('The shop tax setting could not be verified.');
    }
    return rate;
}

function createOperationId() {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }

    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    return [...bytes].map((value, index) => {
        const separator = [4, 6, 8, 10].includes(index) ? '-' : '';
        return separator + value.toString(16).padStart(2, '0');
    }).join('');
}

function normalizeProducts(products) {
    if (!Array.isArray(products)) {
        return [];
    }

    return products
        .map((product) => {
            const id = Number(product?.id);
            const priceCents = moneyToCents(product?.price);
            const stock = Math.max(0, Math.trunc(Number(product?.stock) || 0));

            if (!Number.isInteger(id) || id < 1 || priceCents === null) {
                return null;
            }

            return {
                id,
                name: String(product?.name ?? 'Unnamed product'),
                sku: product?.sku == null ? '' : String(product.sku),
                priceCents,
                stock,
                updatedAt: product?.updated_at == null
                    ? null
                    : String(product.updated_at),
            };
        })
        .filter(Boolean);
}

function catalogProductsForStorage(products) {
    return products.map((product) => ({
        id: product.id,
        name: product.name,
        sku: product.sku,
        price: centsToInput(product.priceCents),
        stock: product.stock,
        updated_at: product.updatedAt,
    }));
}

function restoreCart(initialCart, products) {
    if (!Array.isArray(initialCart)) {
        return [];
    }

    const productsById = new Map(products.map((product) => [product.id, product]));
    const quantities = new Map();

    initialCart.forEach((row) => {
        const id = Number(row?.id);
        const quantity = Math.trunc(Number(row?.quantity));
        const product = productsById.get(id);

        if (!product || !Number.isInteger(quantity) || quantity < 1) {
            return;
        }

        quantities.set(id, Math.min(product.stock, (quantities.get(id) ?? 0) + quantity));
    });

    return Array.from(quantities.entries())
        .filter(([, quantity]) => quantity > 0)
        .map(([id, quantity]) => ({
            ...productsById.get(id),
            quantity,
        }));
}

export default function posSystem(config = {}) {
    const products = normalizeProducts(config.products);

    return {
        products,
        ownerKey: String(config.ownerKey ?? '').trim(),
        catalogUrl: String(config.catalogUrl ?? ''),
        syncUrl: String(config.syncUrl ?? ''),
        offlineShell: Boolean(config.offlineShell),
        taxBasisPoints: normalizeTaxBasisPoints(config.taxBasisPoints),
        searchQuery: '',
        cart: restoreCart(config.initialCart, products),
        discount: String(config.discount ?? ''),
        discountType: config.discountType === 'percent' ? 'percent' : 'amount',
        paymentMethod: SUPPORTED_PAYMENT_METHODS.has(config.paymentMethod)
            ? config.paymentMethod
            : 'cash',
        amountPaid: String(config.amountPaid ?? ''),
        submitting: false,
        clientError: '',
        online: window.navigator.onLine,
        catalogRefreshing: false,
        catalogLastSyncedAt: null,
        catalogVersion: null,
        catalogCartNotice: '',
        outbox: [],
        storageReady: false,
        queueOpen: false,
        queueOpener: null,
        syncing: false,
        syncState: window.navigator.onLine ? 'online' : 'offline',
        syncMessage: '',
        queuedReference: '',
        retryTimer: null,
        onlineListener: null,
        offlineListener: null,
        visibilityListener: null,
        logoutBlockedListener: null,
        ownerChangedListener: null,

        async init() {
            this.ownerChangedListener = (event) => {
                if (event.detail?.ownerKey === this.ownerKey) {
                    return;
                }
                this.cancelScheduledRetry();
                this.storageReady = false;
                this.products = [];
                this.cart = [];
                this.outbox = [];
                this.queuedReference = '';
                this.amountPaid = '';
                this.discount = '';
                this.discountType = 'amount';
                this.catalogCartNotice = '';
                this.clientError = '';
                this.catalogLastSyncedAt = null;
                this.catalogVersion = null;
                this.queueOpen = false;
                this.syncState = 'blocked';
                this.syncMessage = 'The signed-in account changed. Pending sales have been kept. Sign in with the original account to recover them.';
            };
            this.onlineListener = () => {
                this.cancelScheduledRetry();
                this.online = true;
                this.syncState = 'online';
                if (this.offlineShell) {
                    this.syncState = 'auth-required';
                    this.syncMessage = 'Connection restored. Open the online POS or sign in to sync saved sales. Pending sales stay on this PC.';
                    return;
                }
                if (!this.storageReady) {
                    this.syncMessage = 'Offline storage is unavailable. Reload before saving or syncing offline sales.';
                    return;
                }

                this.syncMessage = 'Connection restored. Checking the catalog and queued sales.';
                this.refreshCatalog().then(() => this.syncQueue());
            };
            this.offlineListener = () => {
                this.cancelScheduledRetry();
                this.online = false;
                this.syncState = 'offline';
                this.syncMessage = 'Offline cash sales will stay on this device until they sync.';
            };
            this.visibilityListener = () => {
                if (document.hidden) {
                    this.cancelScheduledRetry();
                } else if (window.navigator.onLine) {
                    this.onlineListener();
                }
            };
            this.logoutBlockedListener = (event) => {
                event.preventDefault();
                this.syncMessage = 'Resolve every queued sale before logging out.';
                this.openQueue(event.detail?.opener);
            };

            window.addEventListener('online', this.onlineListener);
            window.addEventListener('offline', this.offlineListener);
            window.addEventListener('magjp:offline-owner-changed', this.ownerChangedListener);
            document.addEventListener('visibilitychange', this.visibilityListener);
            window.addEventListener(
                'magjp:offline-logout-blocked',
                this.logoutBlockedListener,
            );

            try {
                const ownership = await initializeOfflinePosOwner(this.ownerKey, { requireActive: this.offlineShell });
                if (!this.offlineShell) {
                    await saveOfflineWorkstation(this.ownerKey, {
                        catalogUrl: this.catalogUrl,
                        syncUrl: this.syncUrl,
                    });
                }
                this.storageReady = true;

                if (ownership.purgedMismatchedData) {
                    this.syncMessage = 'Offline data from another signed-in account was removed from this device.';
                }

                const snapshot = await readCatalogSnapshot(this.ownerKey);
                this.catalogLastSyncedAt = snapshot.meta?.generated_at
                    ?? snapshot.meta?.saved_at
                    ?? null;
                this.catalogVersion = snapshot.meta?.version ?? null;
                if (this.offlineShell) {
                    this.taxBasisPoints = normalizeTaxBasisPoints(snapshot.meta?.tax_basis_points);
                }

                if (this.products.length === 0 && snapshot.products.length > 0) {
                    this.products = normalizeProducts(snapshot.products);
                }
            } catch (error) {
                this.storageReady = false;
                this.syncMessage = error?.name === 'OfflinePosOwnershipError'
                    ? 'Pending sales belong to another account or cannot be verified. They have been kept. Sign in with the original account to recover them.'
                    : 'Offline storage ownership could not be verified. Offline sales are disabled.';
            }

            if (this.storageReady) {
                await this.refreshOutbox();
                this.rebindCartToCatalog(this.products);
            }

            if (this.online && this.storageReady && !this.offlineShell) {
                await this.refreshCatalog();
                await this.syncQueue();
            } else if (this.online && this.storageReady && this.offlineShell) {
                this.syncState = 'auth-required';
                this.syncMessage = 'Open the online POS or sign in to sync saved sales. Pending sales stay on this PC.';
            }
        },

        destroy() {
            this.cancelScheduledRetry();
            window.removeEventListener('online', this.onlineListener);
            window.removeEventListener('offline', this.offlineListener);
            window.removeEventListener('magjp:offline-owner-changed', this.ownerChangedListener);
            document.removeEventListener('visibilitychange', this.visibilityListener);
            window.removeEventListener(
                'magjp:offline-logout-blocked',
                this.logoutBlockedListener,
            );
        },

        get filteredProducts() {
            const query = this.searchQuery.trim().toLocaleLowerCase('en-PH');

            if (query === '') {
                return this.products;
            }

            return this.products.filter((product) => (
                product.name.toLocaleLowerCase('en-PH').includes(query)
                || product.sku.toLocaleLowerCase('en-PH').includes(query)
            ));
        },

        get pendingCount() {
            return this.outbox.filter(({ state }) => (
                state === 'pending' || state === 'synced-awaiting-catalog'
            )).length;
        },

        get reviewCount() {
            return this.outbox.filter(({ state }) => (
                state === 'review' || state === 'blocked'
            )).length;
        },

        get queueCount() {
            return this.outbox.length;
        },

        get firstQueuedSale() {
            return this.outbox[0] ?? null;
        },

        get canSyncHead() {
            return ['pending', 'synced-awaiting-catalog']
                .includes(this.firstQueuedSale?.state);
        },

        get connectivityLabel() {
            if (this.syncing) {
                return 'Syncing';
            }

            if (!this.online) {
                return 'Offline';
            }

            if (this.offlineShell && this.storageReady) {
                return 'Local checkout';
            }

            if (this.syncState === 'auth-required') {
                return 'Sign-in required';
            }

            if (this.syncState === 'blocked') {
                return 'Sync blocked';
            }

            if (this.syncState === 'transient') {
                return 'Connection unstable';
            }

            if (this.reviewCount > 0) {
                return 'Review needed';
            }

            return 'Online';
        },

        get connectivityClass() {
            if (!this.online || this.syncState === 'transient' || (this.offlineShell && this.storageReady)) {
                return 'status-warning';
            }

            if (['auth-required', 'blocked'].includes(this.syncState)) {
                return 'status-danger';
            }

            if (this.syncing) {
                return 'status-info';
            }

            return this.reviewCount > 0 ? 'status-warning' : 'status-success';
        },

        get subtotalCents() {
            return this.cart.reduce(
                (sum, item) => sum + (item.priceCents * item.quantity),
                0,
            );
        },

        get parsedDiscountCents() {
            return moneyToCents(this.discount, true);
        },

        get discountCents() {
            const parsed = this.parsedDiscountCents;

            if (parsed === null) {
                return 0;
            }
            return this.discountType === 'percent'
                ? Math.floor(((this.subtotalCents * Math.min(parsed, 10_000)) + 5000) / 10_000)
                : Math.min(parsed, this.subtotalCents);
        },

        get discountInvalid() {
            return this.parsedDiscountCents === null
                || this.parsedDiscountCents > (this.discountType === 'percent' ? 10_000 : this.subtotalCents);
        },

        get discountErrorMessage() {
            return this.discountType === 'percent'
                ? 'Enter a percentage from 0 to 100 with at most two decimal places.'
                : 'Enter a valid discount that does not exceed the subtotal.';
        },

        get taxCents() {
            const taxableCents = this.subtotalCents - this.discountCents;

            return Math.floor(((taxableCents * this.taxBasisPoints) + 5000) / 10_000);
        },

        get taxLabel() {
            return `Tax (${this.taxBasisPoints / 100}%)`;
        },

        get totalCents() {
            return this.subtotalCents - this.discountCents + this.taxCents;
        },

        get parsedAmountPaidCents() {
            return moneyToCents(this.amountPaid);
        },

        get changeCents() {
            if (this.paymentMethod !== 'cash' || this.parsedAmountPaidCents === null) {
                return 0;
            }

            return Math.max(0, this.parsedAmountPaidCents - this.totalCents);
        },

        get amountPaidForSubmission() {
            if (this.paymentMethod === 'cash') {
                return this.amountPaid;
            }

            return centsToInput(this.totalCents);
        },

        formatMoney(cents) {
            return currencyFormatter.format(cents / 100);
        },

        async refreshCatalog({ quiet = false } = {}) {
            if (!this.online || !this.catalogUrl || this.catalogRefreshing) {
                return false;
            }

            this.catalogRefreshing = true;

            try {
                const response = await fetch(this.catalogUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (response.status === 401 || response.status === 419 || response.redirected) {
                    this.syncState = 'auth-required';
                    this.syncMessage = 'Sign in again before catalog or sale sync can continue.';
                    return false;
                }

                if (response.status === 403) {
                    this.syncState = 'blocked';
                    this.syncMessage = 'Your account cannot refresh the offline POS catalog.';
                    return false;
                }

                if (!response.ok) {
                    throw new Error(`Catalog request failed with HTTP ${response.status}.`);
                }

                const payload = await response.json();
                if (!Array.isArray(payload?.data)) {
                    throw new Error('Catalog response did not contain a product list.');
                }

                const refreshedProducts = normalizeProducts(payload.data);
                const refreshedTaxBasisPoints = normalizeTaxBasisPoints(payload.meta?.tax_basis_points);
                await saveCatalogSnapshot(
                    this.ownerKey,
                    catalogProductsForStorage(refreshedProducts),
                    payload.meta ?? {},
                );
                if (!this.storageReady) {
                    return false;
                }
                window.navigator.storage?.persist?.().catch(() => {});
                this.rebindCartToCatalog(refreshedProducts);
                if (this.cart.length > 0 && refreshedTaxBasisPoints !== this.taxBasisPoints) {
                    this.catalogCartNotice += ' The shop tax setting changed. Review the total before completing the sale.';
                }
                this.taxBasisPoints = refreshedTaxBasisPoints;
                this.products = refreshedProducts;
                this.catalogLastSyncedAt = payload.meta?.generated_at
                    ?? new Date().toISOString();
                this.catalogVersion = payload.meta?.version ?? null;

                if (!quiet) {
                    this.syncState = 'online';
                    this.syncMessage = 'Offline catalog is up to date.';
                }

                return true;
            } catch {
                this.syncState = 'transient';
                this.syncMessage = 'Catalog refresh failed. The last saved catalog remains available.';
                return false;
            } finally {
                this.catalogRefreshing = false;
            }
        },

        async refreshOutbox() {
            try {
                this.outbox = await listOfflineSales(this.ownerKey);
            } catch {
                this.storageReady = false;
                this.outbox = [];
                this.syncMessage = 'Offline sale storage ownership could not be verified. Offline sales are disabled.';
            }
        },

        reservedQuantity(productId, { includeSynced = true } = {}) {
            return this.outbox.reduce((reserved, operation) => (
                reserved + (
                    !includeSynced && operation.state === 'synced-awaiting-catalog'
                        ? 0
                        : (Array.isArray(operation.cart_items) ? operation.cart_items : [])
                    .filter((item) => item.id === productId)
                    .reduce((sum, item) => sum + item.quantity, 0)
                )
            ), 0);
        },

        availableStock(product) {
            if (!this.storageReady) {
                return Math.max(0, product.stock);
            }

            return Math.max(0, product.stock - this.reservedQuantity(product.id));
        },

        rebindCartToCatalog(refreshedProducts) {
            const productsById = new Map(
                refreshedProducts.map((product) => [product.id, product]),
            );
            const notices = [];

            this.cart = this.cart.flatMap((item) => {
                const current = productsById.get(item.id);

                if (!current) {
                    notices.push(`${item.name} was removed from the cart because it is no longer available.`);
                    return [];
                }

                const effectiveAvailable = Math.max(
                    0,
                    current.stock - this.reservedQuantity(current.id, { includeSynced: false }),
                );

                if (effectiveAvailable < 1) {
                    notices.push(`${current.name} was removed from the cart because no stock remains after queued sales.`);
                    return [];
                }

                const quantity = Math.min(item.quantity, effectiveAvailable);
                if (quantity < item.quantity) {
                    notices.push(
                        `${current.name} was reduced from ${item.quantity} to ${quantity} because only ${effectiveAvailable} remain after queued sales.`,
                    );
                }

                if (current.priceCents !== item.priceCents) {
                    notices.push(
                        `${current.name} now uses the current price of ${this.formatMoney(current.priceCents)}.`,
                    );
                }

                return [{ ...current, quantity }];
            });

            this.catalogCartNotice = notices.join(' ');
        },

        formatCatalogSync() {
            if (!this.catalogLastSyncedAt) {
                return 'Catalog has not been saved for offline use.';
            }

            const date = new Date(this.catalogLastSyncedAt);
            if (Number.isNaN(date.getTime())) {
                return 'Catalog sync time is unavailable.';
            }

            return `Catalog synced ${new Intl.DateTimeFormat('en-PH', {
                dateStyle: 'medium',
                timeStyle: 'short',
            }).format(date)}`;
        },

        formatQueuedAt(value) {
            const date = new Date(value);
            return Number.isNaN(date.getTime())
                ? 'Saved on this device'
                : new Intl.DateTimeFormat('en-PH', {
                    dateStyle: 'medium',
                    timeStyle: 'short',
                }).format(date);
        },

        shortReference(operation) {
            return operation.client_operation_id.slice(0, 8).toUpperCase();
        },

        queuedItemCount(operation) {
            return (Array.isArray(operation.cart_items) ? operation.cart_items : [])
                .reduce((sum, item) => sum + item.quantity, 0);
        },

        queuedAmount(operation) {
            const cents = moneyToCents(operation.amount_paid);
            return cents === null ? operation.amount_paid : this.formatMoney(cents);
        },

        conflictMessage(conflict) {
            if (conflict.type === 'tax_changed') {
                return 'The shop tax setting changed after this sale was saved. Review it before recording the sale.';
            }
            const product = this.products.find(({ id }) => id === conflict.product_id);
            const productName = product?.name ?? `Product ${conflict.product_id}`;

            if (conflict.type === 'price_changed') {
                return `${productName}: price changed after this sale was saved.`;
            }

            if (conflict.type === 'insufficient_stock') {
                return `${productName}: only ${conflict.available_stock ?? 0} remain in stock.`;
            }

            if (conflict.type === 'product_inactive') {
                return `${productName}: product is no longer active.`;
            }

            return `${productName}: product is no longer available.`;
        },

        openQueue(opener = document.activeElement) {
            this.queueOpener = opener instanceof HTMLElement ? opener : null;
            this.queueOpen = true;
            this.$nextTick(() => this.$refs.queueClose?.focus());
        },

        closeQueue() {
            this.queueOpen = false;
            const opener = this.queueOpener;
            this.queueOpener = null;
            this.$nextTick(() => {
                if (opener?.isConnected) {
                    opener.focus();
                    return;
                }

                this.$refs.queueButton?.focus();
            });
        },

        async syncQueue() {
            if (
                !this.online
                || this.syncing
                || !this.syncUrl
                || !this.storageReady
                || !this.canSyncHead
            ) {
                return;
            }

            this.cancelScheduledRetry();

            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!csrfToken) {
                this.syncState = 'auth-required';
                this.syncMessage = 'Reload and sign in again before syncing queued sales.';
                return;
            }

            this.syncing = true;
            this.syncState = 'syncing';
            this.syncMessage = 'Syncing queued sales in the order they were recorded.';

            let finalStatus = 'complete';
            let syncedCount = 0;
            let retryAfterSeconds = null;
            try {
                while (this.online) {
                    const operation = this.firstQueuedSale;

                    if (!operation) {
                        finalStatus = 'complete';
                        break;
                    }

                    if (operation.state === 'review' || operation.state === 'blocked') {
                        finalStatus = operation.state;
                        break;
                    }

                    if (operation.state === 'synced-awaiting-catalog') {
                        const refreshed = await this.refreshCatalog({ quiet: true });

                        if (!refreshed) {
                            finalStatus = 'awaiting-catalog';
                            break;
                        }

                        await finalizeSyncedOfflineSales(this.ownerKey);
                        await this.refreshOutbox();
                        continue;
                    }

                    const result = await syncOfflineSales({
                        ownerKey: this.ownerKey,
                        url: this.syncUrl,
                        csrfToken,
                        onProgress: () => {
                            this.syncMessage = `Syncing sale ${syncedCount + 1} of ${this.queueCount}.`;
                        },
                    });
                    syncedCount += result.synced;
                    finalStatus = result.status;
                    retryAfterSeconds = result.retryAfterSeconds ?? null;
                    await this.refreshOutbox();

                    if (result.status === 'awaiting-catalog') {
                        continue;
                    }

                    break;
                }
            } catch {
                this.syncing = false;
                this.syncState = 'transient';
                this.syncMessage = 'Queued sales could not be read or synced. They remain on this device.';
                return;
            }

            this.syncing = false;
            this.syncState = finalStatus;

            if (finalStatus === 'complete') {
                this.syncState = 'online';
                this.syncMessage = syncedCount > 0
                    ? `${syncedCount} queued sale${syncedCount === 1 ? '' : 's'} synced.`
                    : 'No queued sales are waiting to sync.';
                return;
            }

            const messages = {
                'auth-required': 'Sign in again before queued sales can sync.',
                blocked: 'Sync is blocked for this account. Review the first queued sale.',
                review: 'The first queued sale needs review before later sales can sync.',
                transient: 'Sync paused. The queued sale remains safely stored on this device.',
                'awaiting-catalog': 'Sale accepted. Reserved stock stays unavailable until the catalog refresh succeeds.',
            };
            this.syncMessage = messages[finalStatus]
                ?? 'Queued sales could not be synced.';

            if (finalStatus === 'transient' || finalStatus === 'awaiting-catalog') {
                this.scheduleRetry(retryAfterSeconds);
            }
        },

        cancelScheduledRetry() {
            if (this.retryTimer) {
                window.clearTimeout(this.retryTimer);
                this.retryTimer = null;
            }
        },

        scheduleRetry(retryAfterSeconds = null) {
            if (!this.online || document.hidden || !this.canSyncHead) {
                return;
            }

            const attempts = this.outbox.find(({ state }) => state === 'pending')?.attempts ?? 1;
            const delaySeconds = Math.max(
                retryAfterSeconds ?? 0,
                Math.min(60, 5 * (2 ** Math.max(0, attempts - 1))),
            );
            this.syncMessage = `Sync paused. Retrying in ${delaySeconds} seconds; the sale remains on this device.`;
            this.retryTimer = window.setTimeout(() => {
                this.retryTimer = null;
                this.syncQueue();
            }, delaySeconds * 1000);
        },

        async retryQueuedSale(operation) {
            if (!this.online || this.syncing || !this.canRetryOperation(operation)) {
                return;
            }

            await this.syncQueue();
        },

        canRetryOperation(operation) {
            return operation?.client_operation_id === this.firstQueuedSale?.client_operation_id
                && (
                    (operation.state === 'pending' && Boolean(operation.last_error))
                    || operation.state === 'synced-awaiting-catalog'
                );
        },

        async discardQueuedSale(operation) {
            const confirmed = window.confirm(
                `Remove offline sale ${this.shortReference(operation)}? `
                + 'It will not be recorded in MAGJP and cannot be recovered.',
            );

            if (!confirmed) {
                return;
            }

            try {
                await removeOfflineSale(this.ownerKey, operation.client_operation_id);
                await this.refreshOutbox();
                this.syncMessage = 'The selected offline sale was removed from this device.';
            } catch {
                this.syncMessage = 'The queued sale could not be removed from this device.';
            }
        },

        productCartQuantity(productId) {
            return this.cart.find((item) => item.id === productId)?.quantity ?? 0;
        },

        canAddProduct(product) {
            return this.availableStock(product) > this.productCartQuantity(product.id);
        },

        productAvailability(product) {
            const available = this.availableStock(product);

            if (available < 1) {
                return 'Out of stock';
            }

            if (!this.canAddProduct(product)) {
                return 'Maximum stock in cart';
            }

            return this.reservedQuantity(product.id) > 0
                ? `${available} available after queued sales`
                : `${available} available`;
        },

        addToCart(product) {
            this.clearClientError();

            if (!this.canAddProduct(product)) {
                return;
            }

            const existing = this.cart.find((item) => item.id === product.id);

            if (existing) {
                existing.quantity += 1;
                return;
            }

            this.cart.push({
                ...product,
                quantity: 1,
            });
        },

        removeFromCart(productId) {
            this.clearClientError();
            this.cart = this.cart.filter((item) => item.id !== productId);
        },

        incrementQuantity(productId) {
            this.clearClientError();
            const item = this.cart.find((entry) => entry.id === productId);

            if (item && item.quantity < this.availableStock(item)) {
                item.quantity += 1;
            }
        },

        decrementQuantity(productId) {
            this.clearClientError();
            const item = this.cart.find((entry) => entry.id === productId);

            if (item && item.quantity > 1) {
                item.quantity -= 1;
            }
        },

        setQuantity(productId, value) {
            this.clearClientError();
            const item = this.cart.find((entry) => entry.id === productId);

            if (!item) {
                return;
            }

            const quantity = Math.trunc(Number(value));
            item.quantity = Number.isInteger(quantity)
                ? Math.min(this.availableStock(item), Math.max(1, quantity))
                : 1;
        },

        clearCart() {
            if (this.cart.length === 0) {
                return;
            }

            if (window.confirm('Remove all items from the cart?')) {
                this.cart = [];
                this.amountPaid = '';
                this.clearClientError();
                this.$nextTick(() => this.$refs.productSearch?.focus());
            }
        },

        clearClientError() {
            this.clientError = '';
            this.catalogCartNotice = '';
        },

        failSubmission(message, focusTarget = null) {
            this.submitting = false;
            this.clientError = message;

            this.$nextTick(() => {
                if (focusTarget && this.$refs[focusTarget]) {
                    this.$refs[focusTarget].focus();
                    return;
                }

                this.$refs.clientError?.focus();
            });
        },

        async persistCashSale() {
            const clientOperationId = createOperationId();
            const operation = {
                client_operation_id: clientOperationId,
                payment_method: 'cash',
                expected_tax_basis_points: this.taxBasisPoints,
                discount_type: this.discountType,
                amount_paid: centsToInput(this.parsedAmountPaidCents),
                discount: this.discount.trim() === ''
                    ? null
                    : centsToInput(this.parsedDiscountCents),
                cart_items: this.cart.map((item) => ({
                    id: item.id,
                    quantity: item.quantity,
                    expected_unit_price: centsToInput(item.priceCents),
                })),
            };

            let persisted = false;

            try {
                await enqueueOfflineSale(this.ownerKey, operation);
                persisted = true;
                await this.refreshOutbox();
                if (!this.storageReady) {
                    this.submitting = false;
                    return;
                }

                // Clear the working sale only after IndexedDB confirms persistence.
                this.cart = [];
                this.discount = '';
                this.discountType = 'amount';
                this.amountPaid = '';
                this.queuedReference = clientOperationId;
                this.clientError = '';
                this.syncState = this.online ? 'online' : 'offline';
                this.syncMessage = `Cash sale saved on this device. Reference ${clientOperationId}.`;

                if (this.online && !this.offlineShell) {
                    await this.syncQueue();
                }

                this.submitting = false;
                this.$nextTick(() => this.$refs.productSearch?.focus());
            } catch {
                if (persisted && !this.storageReady) {
                    this.submitting = false;
                    return;
                }
                if (persisted) {
                    this.cart = [];
                    this.discount = '';
                    this.discountType = 'amount';
                    this.amountPaid = '';
                    this.queuedReference = clientOperationId;
                    this.submitting = false;
                    this.clientError = '';
                    this.syncState = 'transient';
                    this.syncMessage = 'Cash sale saved on this device, but the queue could not be refreshed. Reload the POS before retrying sync.';
                    return;
                }

                this.failSubmission(
                    'This sale could not be saved on the device. Keep the cart open and try again.',
                );
            }
        },

        async beforeSubmit(event) {
            if (this.submitting) {
                event.preventDefault();
                return;
            }

            if (this.cart.length === 0) {
                event.preventDefault();
                this.failSubmission('Add at least one product before completing the sale.', 'productSearch');
                return;
            }

            if (this.paymentMethod === 'cash' && !this.storageReady) {
                event.preventDefault();
                this.failSubmission(
                    'Cash checkout requires verified device storage. Reload the POS and try again.',
                );
                return;
            }

            if (!this.online && !this.catalogVersion) {
                event.preventDefault();
                this.failSubmission('Reconnect to finish saving the catalog before selling offline.', 'productSearch');
                return;
            }

            if (this.cart.some((item) => item.quantity > this.availableStock(item))) {
                event.preventDefault();
                this.failSubmission(
                    'Review the cart. A queued sale already reserves some of this stock.',
                    'productSearch',
                );
                return;
            }

            if (this.discountInvalid) {
                event.preventDefault();
                this.failSubmission(this.discountErrorMessage, 'discount');
                return;
            }

            if (!this.online && this.paymentMethod !== 'cash') {
                event.preventDefault();
                this.failSubmission(
                    'Offline sales must use Cash. Choose Cash to save this sale on the device.',
                );
                return;
            }

            if (
                this.paymentMethod === 'cash'
                && (
                    this.parsedAmountPaidCents === null
                    || this.parsedAmountPaidCents < this.totalCents
                )
            ) {
                event.preventDefault();
                this.failSubmission('Enter a cash amount that covers the total.', 'amountPaid');
                return;
            }

            this.clientError = '';
            this.submitting = true;

            if (this.paymentMethod === 'cash') {
                event.preventDefault();
                await this.persistCashSale();
            }
        },
    };
}
