import { eligibleDeliveries, suggestDeliveries, validateDeliveries, deliveryLabel } from './delivery-picks';
import {
    enqueueOfflineSale,
    readOfflineCart,
    saveOfflineCart,
    initializeOfflinePosOwner,
    listOfflineSales,
    readCatalogSnapshot,
    retryOfflineSale,
    saveCatalogSnapshot,
    saveOfflineWorkstation,
} from './offline-pos-db';
import { refreshOfflineSession, syncOfflineSales, withOfflinePosSyncLock } from './offline-pos-sync';
import { confirmDecision } from './decision-confirmation';
import { buildOfflineSalesCsv } from './offline-sales-export';

const MAX_MONEY_CENTS = 9_999_999_999;
const SUPPORTED_PAYMENT_METHODS = new Set(['cash']);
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
    const rate = Number(value ?? 0);
    if (!Number.isInteger(rate) || rate < 0 || rate > 10_000) {
        throw new Error('The shop tax setting could not be verified.');
    }
    return 0;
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
                uom: product?.uom == null ? '' : String(product.uom),
                identityVersion: product?.identity_version ?? null,
                warrantyDays: Math.max(0, Math.trunc(Number(product?.warranty_days) || 0)),
                priceCents,
                tracksStock: product?.tracks_stock !== false,
                tracksExpiry: product?.tracks_expiry === true,
                stockDeliveries: Array.isArray(product?.stock_deliveries) ? product.stock_deliveries : null,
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
        uom: product.uom,
        identity_version: product.identityVersion,
        price: centsToInput(product.priceCents),
        stock: product.stock,
        tracks_stock: product.tracksStock,
        tracks_expiry: product.tracksExpiry,
        stock_deliveries: product.stockDeliveries,
        warranty_days: product.warrantyDays,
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

        quantities.set(id, Math.min(product.tracksStock ? product.stock : 100000, (quantities.get(id) ?? 0) + quantity));
    });

    return Array.from(quantities.entries())
        .filter(([, quantity]) => quantity > 0)
        .map(([id, quantity]) => ({
            ...productsById.get(id),
            quantity,
            delivery_allocations: initialCart.find((row) => Number(row.id) === id)?.delivery_allocations ?? [],
            deliveriesConfirmed: false,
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
        customerName: String(config.customerName ?? ''),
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
        storageIssue: null,
        discardingPreviousCarts: false,
        queueOpen: false,
        queueOpener: null,
        syncing: false,
        exporting: false,
        syncState: window.navigator.onLine ? 'online' : 'offline',
        syncMessage: '',
        queuedReference: '',
        lastCashReceipt: null,
        confirmedReceipt: null,
        retryTimer: null,
        onlineListener: null,
        offlineListener: null,
        visibilityListener: null,
        logoutBlockedListener: null,
        ownerChangedListener: null,
        localChangedListener: null,

        async init() {
            this.ownerChangedListener = (event) => {
                if (event.detail?.ownerKey === this.ownerKey) {
                    return;
                }
                this.cancelScheduledRetry();
                this.storageReady = false;
                this.storageIssue = null;
                this.products = [];
                this.cart = [];
                this.outbox = [];
                this.queuedReference = '';
                this.confirmedReceipt = null;
                this.amountPaid = '';
                this.discount = '';
                this.discountType = 'amount';
                this.customerName = '';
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
                if (!this.storageReady) {
                    this.syncMessage = 'Offline storage is unavailable. Reload before saving or syncing offline sales.';
                    return;
                }

                this.syncMessage = 'Connection restored. Checking the catalog and queued sales.';
                if (this.offlineShell) {
                    this.recoverOfflineShell();
                } else {
                    this.refreshCatalog().then(() => this.syncQueue());
                }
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
            this.localChangedListener = (event) => {
                if (event.detail?.ownerKey === this.ownerKey && this.storageReady) {
                    this.refreshLocalSnapshot().catch(() => {
                        this.syncMessage = 'Saved sales changed in another tab. Reload the POS to verify local stock.';
                    });
                }
            };

            window.addEventListener('online', this.onlineListener);
            window.addEventListener('offline', this.offlineListener);
            window.addEventListener('magjp:offline-owner-changed', this.ownerChangedListener);
            window.addEventListener('magjp:offline-pos-changed', this.localChangedListener);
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
                    this.syncMessage = 'Refreshing the catalog for your account.';
                }

                const snapshot = await readCatalogSnapshot(this.ownerKey);
                this.catalogLastSyncedAt = snapshot.meta?.generated_at
                    ?? snapshot.meta?.saved_at
                    ?? null;
                this.catalogVersion = snapshot.meta?.version ?? null;
                if (snapshot.meta) {
                    this.taxBasisPoints = normalizeTaxBasisPoints(snapshot.meta?.tax_basis_points);
                    this.products = normalizeProducts(snapshot.products);
                }
            } catch (error) {
                this.storageReady = false;
                this.storageIssue = error?.code ?? null;
                this.syncMessage = error?.name === 'OfflinePosOwnershipError'
                    ? error.message
                    : 'Offline storage ownership could not be verified. Offline sales are disabled.';
            }

            if (this.storageReady) {
                await this.refreshOutbox();
                const draft = await readOfflineCart(this.ownerKey);
                if (this.cart.length === 0 && Array.isArray(draft)) this.cart = draft;
                this.rebindCartToCatalog(this.products);
                this.$watch('cart', () => {
                    if (this.storageReady) saveOfflineCart(this.ownerKey, this.cart).catch(() => {
                        this.clientError = 'Your cart could not be saved for reopening. Keep this page open until checkout is saved.';
                    });
                });
            }

            if (this.online && this.storageReady) {
                if (this.offlineShell) {
                    await this.recoverOfflineShell();
                } else {
                    await this.refreshCatalog();
                    await this.syncQueue();
                }
            }
        },

        async recoverOfflineShell() {
            if (!this.online || !this.storageReady || !this.syncUrl) return;
            if (this.canSyncHead) {
                await this.syncQueue();
                return;
            }
            const session = await refreshOfflineSession({ ownerKey: this.ownerKey, url: this.syncUrl });
            if (!this.storageReady) return;
            if (session.status !== 'ready') {
                this.syncState = session.status;
                this.syncMessage = session.message ?? (session.status === 'auth-required'
                    ? 'Sign in again before catalog or saved sales can sync.'
                    : 'The connection is unavailable. Saved sales remain on this device.');
                if (session.status === 'transient') this.scheduleRetry(session.retryAfterSeconds ?? null);
                return;
            }
            await this.refreshCatalog();
        },

        async discardPreviousCarts() {
            if (this.storageIssue !== 'foreign-drafts' || !this.online
                || this.offlineShell || this.discardingPreviousCarts) return;

            this.discardingPreviousCarts = true;
            try {
                const confirmed = await confirmDecision({
                    title: 'Discard previous carts?',
                    message: 'All unfinished carts saved by the previous account in this browser will be removed. Continue only if those carts are no longer needed.',
                });
                if (!confirmed) return;
                const session = await refreshOfflineSession({ ownerKey: this.ownerKey, url: this.syncUrl });
                if (session.status !== 'ready') {
                    this.syncMessage = session.message ?? 'Sign in again before discarding previous carts.';
                    return;
                }
                await initializeOfflinePosOwner(this.ownerKey, { discardForeignDrafts: true });
                window.location.reload();
            } catch (error) {
                this.syncMessage = error?.message ?? 'The saved data changed. Reload the POS to review it.';
                this.storageIssue = error?.code ?? null;
            } finally {
                this.discardingPreviousCarts = false;
            }
        },

        destroy() {
            this.cancelScheduledRetry();
            window.removeEventListener('online', this.onlineListener);
            window.removeEventListener('offline', this.offlineListener);
            window.removeEventListener('magjp:offline-owner-changed', this.ownerChangedListener);
            window.removeEventListener('magjp:offline-pos-changed', this.localChangedListener);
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

            if (this.syncState === 'auth-required') {
                return 'Sign-in required';
            }

            if (this.syncState === 'blocked') {
                return 'Sync blocked';
            }

            if (this.syncState === 'transient') {
                return 'Connection unstable';
            }

            if (this.offlineShell && this.storageReady && this.catalogLastSyncedAt === null) {
                return 'Local checkout';
            }

            if (this.reviewCount > 0) {
                return 'Review needed';
            }

            return 'Online';
        },

        get connectivityClass() {
            if (['auth-required', 'blocked'].includes(this.syncState)) {
                return 'status-danger';
            }

            if (!this.online || this.syncState === 'transient' || (this.offlineShell && this.storageReady && this.catalogLastSyncedAt === null)) {
                return 'status-warning';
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

        async refreshCatalog({ quiet = false, lockHeld = false } = {}) {
            if (!this.online || !this.catalogUrl || this.catalogRefreshing) {
                return false;
            }

            if (!lockHeld) {
                try {
                    return await withOfflinePosSyncLock(this.ownerKey, () => (
                        this.refreshCatalog({ quiet, lockHeld: true })
                    ));
                } catch (error) {
                    this.syncState = 'transient';
                    this.syncMessage = error?.message ?? 'Catalog refresh could not be coordinated across tabs.';
                    return false;
                }
            }

            this.catalogRefreshing = true;
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 15_000);

            try {
                const previousSnapshot = await readCatalogSnapshot(this.ownerKey);
                const expectedRevision = previousSnapshot.meta?.revision ?? 0;
                const reconciledOperationIds = previousSnapshot.operations
                    .filter(({ state }) => state === 'synced-awaiting-catalog')
                    .map(({ client_operation_id }) => client_operation_id);
                const response = await fetch(this.catalogUrl, {
                    signal: controller.signal,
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
                    { reconciledOperationIds, expectedRevision },
                );
                await this.refreshOutbox();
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
                window.clearTimeout(timeout);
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

        async refreshLocalSnapshot() {
            const snapshot = await readCatalogSnapshot(this.ownerKey);
            if (!this.storageReady) {
                return;
            }
            this.outbox = snapshot.operations;
            if (snapshot.meta) {
                const products = normalizeProducts(snapshot.products);
                const taxBasisPoints = normalizeTaxBasisPoints(snapshot.meta.tax_basis_points);
                const cartChanged = this.cart.some((item) => {
                    const current = products.find(({ id }) => id === item.id);
                    return !current || current.priceCents !== item.priceCents
                        || current.identityVersion !== item.identityVersion
                        || (current.tracksStock && item.quantity > Math.max(0, current.stock - this.reservedQuantity(item.id)));
                });
                if (!this.submitting && this.cart.length > 0 && (cartChanged || taxBasisPoints !== this.taxBasisPoints)) {
                    this.catalogCartNotice = 'Stock or pricing changed in another tab. Your cart details are kept. Review the cart and refresh the catalog before completing the sale.';
                }
                if (this.cart.length === 0) {
                    this.taxBasisPoints = taxBasisPoints;
                }
                this.products = products;
                this.catalogLastSyncedAt = snapshot.meta.generated_at ?? snapshot.meta.saved_at ?? null;
                this.catalogVersion = snapshot.meta.version ?? null;
            }
        },

        reservedQuantity(productId, { includeSynced = true } = {}) {
            if (this.products.find(({ id }) => id === productId)?.tracksStock === false) {
                return 0;
            }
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
            const current = this.products.find(({ id }) => id === product.id) ?? product;
            if (!current.tracksStock) {
                return 100000;
            }
            const eligible = this.deliveryChoices(current).reduce((total, delivery) => (
                total + (delivery.blocked ? 0 : delivery.available)
            ), 0);
            return Math.min(eligible, Math.max(0, current.stock - this.reservedQuantity(product.id)));
        },

        rebindCartToCatalog(refreshedProducts) {
            const productsById = new Map(
                refreshedProducts.map((product) => [product.id, product]),
            );
            const notices = [];

            this.cart = this.cart.map((item) => {
                const current = productsById.get(item.id);
                if (!current) {
                    notices.push(`${item.name} is no longer in the catalog. Your actual picks are retained for review.`);
                    return item;
                }
                const error = validateDeliveries(current, item.quantity, item.delivery_allocations, this.outbox);
                if (error) notices.push(`${item.name}: ${error}`);
                return { ...current, quantity: item.quantity, delivery_allocations: item.delivery_allocations ?? [], deliveriesConfirmed: !error && (item.deliveriesConfirmed ?? false) };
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
            return String(operation.client_operation_id ?? 'Unknown').slice(0, 8).toUpperCase();
        },

        queuedItemCount(operation) {
            return (Array.isArray(operation.cart_items) ? operation.cart_items : [])
                .reduce((sum, item) => sum + (Number.isInteger(item?.quantity) && item.quantity > 0 ? item.quantity : 0), 0);
        },

        queuedAmount(operation) {
            const cents = moneyToCents(operation.amount_paid);
            return cents === null ? operation.amount_paid : this.formatMoney(cents);
        },

        savedSaleLines(operation) {
            const names = new Map((Array.isArray(operation.local_metadata?.lines)
                ? operation.local_metadata.lines : []).filter((line) => line && typeof line === 'object')
                .map((line) => [line.id, line]));
            return (Array.isArray(operation.cart_items) ? operation.cart_items : []).map((savedLine) => {
                const line = savedLine && typeof savedLine === 'object' ? savedLine : {};
                const metadata = names.get(line.id);
                const priceCents = moneyToCents(line.expected_unit_price);
                const validQuantity = Number.isInteger(line.quantity) && line.quantity > 0;
                return {
                    ...line,
                    name: metadata?.name || `Product ${line.id ?? 'unknown'}`,
                    sku: metadata?.sku || '',
                    uom: metadata?.uom || 'Unit not saved',
                    unitPrice: priceCents === null ? 'Unavailable' : this.formatMoney(priceCents),
                    lineTotal: priceCents === null || !validQuantity || !Number.isSafeInteger(priceCents * line.quantity)
                        ? 'Unavailable' : this.formatMoney(priceCents * line.quantity),
                };
            });
        },

        savedSaleTotals(operation, raw = false) {
            const items = Array.isArray(operation.cart_items) ? operation.cart_items : [];
            const prices = items.map((item) => moneyToCents(item?.expected_unit_price));
            const discount = moneyToCents(operation.discount, true);
            const cash = moneyToCents(operation.amount_paid);
            const rate = Number(operation.expected_tax_basis_points ?? 1200);
            const discountType = operation.discount_type ?? 'amount';
            const available = items.length > 0 && prices.every((price) => price !== null)
                && items.every((item) => Number.isInteger(item?.quantity) && item.quantity > 0)
                && discount !== null && cash !== null && Number.isInteger(rate) && rate >= 0 && rate <= 10_000
                && ['amount', 'percent'].includes(discountType);
            const unavailable = raw ? null : 'Unavailable — export the saved data';
            if (!available) {
                const totals = { subtotal: unavailable, discount: unavailable, tax: unavailable, total: unavailable, change: unavailable };
                return raw ? { ...totals, amountPaid: cash } : totals;
            }
            const subtotal = items.reduce((sum, item, index) => sum + prices[index] * item.quantity, 0);
            if (!Number.isSafeInteger(subtotal) || discount > (discountType === 'percent' ? 10_000 : subtotal)) {
                const totals = {
                    subtotal: raw ? (Number.isSafeInteger(subtotal) ? subtotal : null) : this.formatMoney(subtotal),
                    discount: unavailable, tax: unavailable, total: unavailable, change: unavailable,
                };
                return raw ? { ...totals, amountPaid: cash } : totals;
            }
            if (raw && discountType === 'percent' && !Number.isSafeInteger((subtotal * discount) + 5000)) {
                return { subtotal, discount: null, tax: null, total: null, amountPaid: cash, change: null };
            }
            const discountCents = discountType === 'percent'
                ? Math.floor(((subtotal * discount) + 5000) / 10_000) : discount;
            if (raw && !Number.isSafeInteger(((subtotal - discountCents) * rate) + 5000)) {
                return { subtotal, discount: discountCents, tax: null, total: null, amountPaid: cash, change: null };
            }
            const tax = Math.floor((((subtotal - discountCents) * rate) + 5000) / 10_000);
            const total = subtotal - discountCents + tax;
            if (raw) {
                return { subtotal, discount: discountCents, tax, total, amountPaid: cash, change: Math.max(0, cash - total) };
            }
            return {
                subtotal: this.formatMoney(subtotal),
                discount: discountType === 'percent'
                    ? `${centsToInput(discount)}% (${this.formatMoney(discountCents)})`
                    : this.formatMoney(discountCents),
                tax: `${this.formatMoney(tax)} (${rate / 100}%)`,
                total: this.formatMoney(total),
                change: this.formatMoney(Math.max(0, cash - total)),
            };
        },

        savedReceiptId(operation) {
            return this.receiptUrlForOperation(operation)
                ? operation.server_receipt.order_reference
                : 'Awaiting server confirmation';
        },

        receiptUrlForSaleId(saleId) {
            const id = Number(saleId);
            return Number.isSafeInteger(id) && id > 0
                ? new URL(`/sales/${id}/receipt`, window.location.origin).href
                : '';
        },

        receiptUrlForOperation(operation) {
            const receipt = operation?.server_receipt;
            return operation?.state === 'synced-awaiting-catalog'
                && receipt?.client_operation_id === operation.client_operation_id
                && typeof receipt?.order_reference === 'string'
                && receipt.order_reference !== ''
                ? this.receiptUrlForSaleId(receipt.sale_id)
                : '';
        },

        get confirmedReceiptUrl() {
            return this.confirmedReceipt?.client_operation_id === this.queuedReference
                && typeof this.confirmedReceipt?.order_reference === 'string'
                && this.confirmedReceipt.order_reference !== ''
                ? this.receiptUrlForSaleId(this.confirmedReceipt.sale_id)
                : '';
        },

        get confirmedReceiptReference() {
            return this.confirmedReceiptUrl ? this.confirmedReceipt.order_reference : '';
        },

        async exportQueuedSales(format = 'json') {
            if (!this.storageReady || this.exporting || this.queueCount === 0) return;
            if (!['csv', 'json'].includes(format)) return;
            this.exporting = true;
            try {
                const ownerKey = this.ownerKey;
                const operations = await listOfflineSales(ownerKey);
                if (!this.storageReady || this.ownerKey !== ownerKey) return;
                if (operations.length === 0) {
                    await this.refreshOutbox();
                    return;
                }
                const exportedAt = new Date().toISOString();
                const exportData = {
                    export_version: 2,
                    exported_at: exportedAt,
                    owner_key: ownerKey,
                    saved_operations: operations,
                };
                const csv = format === 'csv';
                const content = csv ? buildOfflineSalesCsv(operations, {
                    linesFor: (operation) => this.savedSaleLines(operation),
                    totalsFor: (operation) => this.savedSaleTotals(operation, true),
                }) : JSON.stringify(exportData, null, 2);
                const url = URL.createObjectURL(new Blob([content], { type: csv ? 'text/csv;charset=utf-8' : 'application/json' }));
                const link = document.createElement('a');
                link.href = url;
                if (csv) {
                    const parts = new Intl.DateTimeFormat('en-GB', {
                        timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit',
                    }).formatToParts(new Date(exportedAt));
                    const date = ['year', 'month', 'day'].map((key) => parts.find(({ type }) => type === key).value).join('-');
                    link.download = `saved-sales-export-${date}.csv`;
                } else {
                    link.download = `saved-sales-${exportedAt.slice(0, 10)}.json`;
                }
                link.click();
                window.setTimeout(() => URL.revokeObjectURL(url), 0);
            } catch {
                this.syncMessage = 'Saved sales could not be exported. They remain on this device. Try again.';
            } finally {
                this.exporting = false;
            }
        },

        conflictMessage(conflict) {
            if (conflict.type === 'tax_changed') {
                return 'The shop tax setting changed after this sale was saved. Review it before recording the sale.';
            }
            const product = this.products.find(({ id }) => id === conflict.product_id);
            const productName = product?.name ?? `Product ${conflict.product_id}`;

            if (conflict.type === 'identity_unverified') {
                return `Product ${conflict.product_id}: this older saved sale has no verified name/unit snapshot. Keep it saved and export it for manager reconciliation.`;
            }

            if (conflict.type === 'identity_changed') {
                return `Product ${conflict.product_id}: the name or selling unit changed after checkout. Review the original saved sale details.`;
            }

            if (conflict.type === 'price_changed') {
                return `${productName}: price changed after this sale was saved.`;
            }

            if (String(conflict.type).includes('delivery') || String(conflict.type).includes('expiry') || String(conflict.type).includes('expired')) {
                return `${productName}${conflict.delivery_id ? ` · Delivery #${conflict.delivery_id}` : ''}: ${conflict.message ?? 'The actual saved delivery cannot be used. Keep the goods separate and ask a manager to reconcile this saved sale. Retry keeps the original picks.'}`;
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

        async syncQueue({ retryOperationId = null } = {}) {
            if (
                !this.online
                || this.syncing
                || !this.syncUrl
                || !this.storageReady
                || (!this.canSyncHead && !retryOperationId)
            ) {
                return;
            }

            this.cancelScheduledRetry();

            this.syncing = true;
            this.syncState = 'syncing';
            this.syncMessage = 'Syncing queued sales in the order they were recorded.';

            let finalStatus = 'complete';
            let syncedCount = 0;
            let retryAfterSeconds = null;
            let finalMessage = null;
            try {
                await withOfflinePosSyncLock(this.ownerKey, async () => {
                    const session = await refreshOfflineSession({ ownerKey: this.ownerKey, url: this.syncUrl });
                    if (session.status !== 'ready') {
                        finalStatus = session.status;
                        finalMessage = session.message ?? null;
                        retryAfterSeconds = session.retryAfterSeconds ?? null;
                        return;
                    }
                    const csrfToken = session.csrfToken;
                    if (!this.storageReady) {
                        finalStatus = 'blocked';
                        finalMessage = 'Offline storage ownership could not be verified.';
                        return;
                    }
                    if (retryOperationId) {
                        await retryOfflineSale(this.ownerKey, retryOperationId);
                    }
                    while (this.online) {
                        await this.refreshOutbox();
                        if (!this.storageReady) {
                            throw new Error('Offline storage ownership could not be verified.');
                        }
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
                            const refreshed = await this.refreshCatalog({ quiet: true, lockHeld: true });

                            if (!refreshed) {
                                finalStatus = 'awaiting-catalog';
                                break;
                            }

                            await this.refreshOutbox();
                            continue;
                        }

                        const result = await syncOfflineSales({
                            ownerKey: this.ownerKey,
                            url: this.syncUrl,
                            csrfToken,
                            lockHeld: true,
                            onProgress: () => {
                                this.syncMessage = `Syncing sale ${syncedCount + 1} of ${this.queueCount}.`;
                            },
                        });
                        syncedCount += result.synced;
                        if (result.serverReceipt?.client_operation_id === this.queuedReference) {
                            this.confirmedReceipt = result.serverReceipt;
                        }
                        finalStatus = result.status;
                        retryAfterSeconds = result.retryAfterSeconds ?? null;
                        finalMessage = result.message ?? null;
                        await this.refreshOutbox();

                        if (result.status === 'awaiting-catalog') {
                            continue;
                        }

                        break;
                    }
                });
            } catch (error) {
                this.syncing = false;
                this.syncState = 'transient';
                this.syncMessage = error?.message ?? 'Queued sales could not be read or synced. They remain on this device.';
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
            this.syncMessage = finalMessage ?? messages[finalStatus]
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
            this.syncMessage = this.syncState === 'awaiting-catalog'
                ? `${this.syncMessage} Retrying in ${delaySeconds} seconds.`
                : `Sync paused. Retrying in ${delaySeconds} seconds; the sale remains on this device.`;
            this.retryTimer = window.setTimeout(() => {
                this.retryTimer = null;
                this.syncQueue();
            }, delaySeconds * 1000);
        },

        async retryQueuedSale(operation) {
            if (!this.online || this.syncing || !this.canRetryOperation(operation)) {
                return;
            }

            await this.syncQueue({
                retryOperationId: ['review', 'blocked'].includes(operation.state)
                    ? operation.client_operation_id : null,
            });
        },

        canRetryOperation(operation) {
            return operation?.client_operation_id === this.firstQueuedSale?.client_operation_id
                && (
                    (operation.state === 'pending' && Boolean(operation.last_error))
                    || operation.state === 'synced-awaiting-catalog'
                    || operation.state === 'review'
                    || operation.state === 'blocked'
                );
        },

        async discardQueuedSale(operation) {
            this.syncMessage = `Saved sale ${this.shortReference(operation)} must be retained until sync and stock refresh complete. Export its details for manager review.`;
            return false;
        },

        deliveryChoices(item) {
            const current = this.products.find((product) => product.id === item.id) ?? item;
            return eligibleDeliveries(current, this.outbox);
        },

        deliveryDescription(item, delivery) { return deliveryLabel(item, delivery); },

        pickedQuantity(item, id) {
            return (item.delivery_allocations ?? []).find((pick) => Number(pick.delivery_id) === Number(id))?.quantity ?? 0;
        },

        adjustDeliveryQuantity(item, id, change) {
            if (this.submitting || !this.storageReady || ![1, -1].includes(change)) return;
            const delivery = this.deliveryChoices(item).find((row) => Number(row.id) === Number(id));
            if (!delivery || delivery.blocked) return;
            const current = Number(this.pickedQuantity(item, id));
            const quantity = Number.isSafeInteger(current) && current >= 0 ? current : 0;
            const next = Math.max(0, Math.min(delivery.available, quantity + change));
            if (next !== current) this.setDeliveryQuantity(item, id, next);
        },

        setDeliveryQuantity(item, id, value) {
            const quantity = Number(value);
            item.delivery_allocations = (item.delivery_allocations ?? []).filter((pick) => Number(pick.delivery_id) !== Number(id));
            if (quantity !== 0) item.delivery_allocations.push({ delivery_id: Number(id), quantity });
            item.deliveriesConfirmed = false;
        },

        suggestPicks(item) {
            item.delivery_allocations = suggestDeliveries(this.products.find((p) => p.id === item.id) ?? item, item.quantity, this.outbox);
            item.deliveriesConfirmed = false;
        },

        deliveryError(item) {
            return validateDeliveries(this.products.find((p) => p.id === item.id) ?? item, item.quantity, item.delivery_allocations, this.outbox);
        },

        productCartQuantity(productId) {
            return this.cart.find((item) => item.id === productId)?.quantity ?? 0;
        },

        canAddProduct(product) {
            return this.availableStock(product) > this.productCartQuantity(product.id);
        },

        productAvailability(product) {
            if (!product.tracksStock) {
                return 'Service · stock not tracked';
            }
            if (!Array.isArray(product.stockDeliveries)) return 'Reconnect and refresh catalog for delivery details';
            const available = this.availableStock(product);

            if (available < 1) {
                return product.stock < 1 ? 'Out of stock' : 'No eligible delivery · review stock or saved sales';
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
                existing.deliveriesConfirmed = false;
                return;
            }

            this.cart.push({
                ...product,
                quantity: 1,
                delivery_allocations: [],
                deliveriesConfirmed: !product.tracksStock,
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
                item.deliveriesConfirmed = false;
            }
        },

        decrementQuantity(productId) {
            this.clearClientError();
            const item = this.cart.find((entry) => entry.id === productId);

            if (item && item.quantity > 1) {
                item.quantity -= 1;
                item.deliveriesConfirmed = false;
            }
        },

        setQuantity(productId, value) {
            this.clearClientError();
            const item = this.cart.find((entry) => entry.id === productId);

            if (!item) {
                return;
            }

            item.deliveriesConfirmed = false;
            const quantity = Math.trunc(Number(value));
            item.quantity = Number.isInteger(quantity)
                ? Math.max(1, Math.min(this.availableStock(item), quantity))
                : 1;
        },

        async clearCart() {
            if (this.cart.length === 0) {
                return;
            }

            if (await confirmDecision({ title: 'Clear this cart?', message: 'Remove the current items and cash amount? Saved sales on this device remain unchanged.' })) {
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

        handleInvalidSubmission(event) {
            this.submitting = false;
            if (this.cart.some((item) => item.quantity > this.availableStock(item))) {
                event.preventDefault();
                this.failSubmission('Review the cart. A queued sale already reserves some of this stock. Your cart has been kept.', 'productSearch');
            }
        },

        async persistCashSale() {
            const cashReceipt = {
                total: this.formatMoney(this.totalCents),
                paid: this.formatMoney(this.parsedAmountPaidCents),
                change: this.formatMoney(this.changeCents),
            };
            const clientOperationId = createOperationId();
            const operation = {
                client_operation_id: clientOperationId,
                payment_method: 'cash',
                customer_name: this.customerName.trim(),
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
                    expected_identity_version: item.identityVersion,
                    delivery_allocations: (item.delivery_allocations ?? []).map((pick) => ({ ...pick })),
                })),
            };

            let persisted = false;

            try {
                await enqueueOfflineSale(this.ownerKey, operation, {
                    lines: this.cart.map(({ id, name, sku, uom }) => ({ id, name, sku, uom })),
                });
                persisted = true;
                this.lastCashReceipt = cashReceipt;
                this.confirmedReceipt = null;
                await this.refreshOutbox();
                if (!this.storageReady) {
                    this.submitting = false;
                    return;
                }

                // Clear the working sale only after IndexedDB confirms persistence.
                this.cart = [];
                this.discount = '';
                this.discountType = 'amount';
                this.customerName = '';
                this.amountPaid = '';
                this.queuedReference = clientOperationId;
                this.clientError = '';
                this.catalogCartNotice = '';
                this.syncState = this.online ? 'online' : 'offline';
                this.syncMessage = `Cash sale saved on this device. Reference ${clientOperationId}.`;

                if (this.online) {
                    await this.syncQueue();
                }

                this.submitting = false;
                this.$nextTick(() => this.$refs.productSearch?.focus());
            } catch (error) {
                if (persisted && !this.storageReady) {
                    this.submitting = false;
                    return;
                }
                if (persisted) {
                    this.cart = [];
                    this.discount = '';
                    this.discountType = 'amount';
                    this.customerName = '';
                    this.amountPaid = '';
                    this.queuedReference = clientOperationId;
                    this.submitting = false;
                    this.clientError = '';
                    this.syncState = 'transient';
                    this.syncMessage = 'Cash sale saved on this device, but the queue could not be refreshed. Reload the POS before retrying sync.';
                    return;
                }

                if (error?.name === 'OfflinePosCheckoutError') {
                    await this.refreshLocalSnapshot().catch(() => {});
                }
                this.failSubmission(error?.name === 'OfflinePosCheckoutError'
                    ? `${error.message} Your cart has been kept. Review it before trying again.`
                    : 'This sale could not be saved on the device. Keep the cart open and try again.');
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

            const deliveryIssue = this.cart.find((item) => this.deliveryError(item) || (item.tracksStock && !item.deliveriesConfirmed));
            if (deliveryIssue) {
                event.preventDefault();
                this.failSubmission(`${deliveryIssue.name}: ${this.deliveryError(deliveryIssue) || 'Confirm that the selected deliveries match the goods picked.'}`);
                return;
            }

            if (this.discountInvalid) {
                event.preventDefault();
                this.failSubmission(this.discountErrorMessage, 'discount');
                return;
            }

            if (this.paymentMethod !== 'cash') {
                event.preventDefault();
                this.failSubmission(
                    'Only cash payments are supported. Choose Cash to complete the sale.',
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
                const snapshot = JSON.stringify([this.cart, this.discount, this.discountType, this.customerName, this.amountPaid]);
                const accepted = await confirmDecision({
                    title: this.online ? 'Record this cash sale?' : 'Save this offline cash sale?',
                    message: `Customer: ${this.customerName.trim() || 'Walk-in'}\nTotal: ${this.formatMoney(this.totalCents)}\nCash received: ${this.formatMoney(this.parsedAmountPaidCents)}\nChange: ${this.formatMoney(this.changeCents)}\n\nConfirm only after receiving the cash.`,
                });
                if (!accepted) { this.submitting = false; return; }
                if (snapshot !== JSON.stringify([this.cart, this.discount, this.discountType, this.customerName, this.amountPaid])) {
                    this.failSubmission('The sale details changed. Review them before confirming again.');
                    return;
                }
                await this.persistCashSale();
            }
        },
    };
}
