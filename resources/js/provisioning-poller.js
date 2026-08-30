const MAX_TENANT_IDS = 50;
const DEFAULT_INTERVAL_MS = 3_000;
const DEFAULT_STALE_AFTER_MS = 15_000;
const MAX_BACKOFF_MS = 60_000;

const STATUS_LABELS = Object.freeze({
    active: 'Active',
    inactive: 'Inactive',
    pending: 'Pending',
    provisioning: 'Provisioning',
    failed: 'Failed',
    unknown: 'Status unavailable',
});

const STAGE_LABELS = Object.freeze({
    pending: 'Waiting for a worker',
    claimed: 'Worker claimed',
    database_created: 'Database created',
    migrated: 'Schema migrated',
    runtime_granted: 'Runtime access granted',
    admin_created: 'Shop administrator created',
    data_copied: 'Legacy data copied',
    verified: 'Verification complete',
});

const ATTEMPT_STATE_LABELS = Object.freeze({
    pending: 'Waiting',
    running: 'In progress',
    succeeded: 'Completed',
    failed: 'Failed',
});

const VALID_TENANT_ID = /^[a-z0-9][a-z0-9_-]{0,63}$/;

const boundedString = (value, maximumLength = 255) => {
    if (typeof value !== 'string') {
        return null;
    }

    const normalized = value.trim();

    return normalized === '' ? null : normalized.slice(0, maximumLength);
};

const knownValue = (value, values) => (
    typeof value === 'string' && Object.hasOwn(values, value) ? value : null
);

export const normalizeProvisioningSnapshot = (value, previous = null) => {
    if (!value || typeof value !== 'object') {
        return null;
    }

    const id = boundedString(value.id, 64);

    if (!id || !VALID_TENANT_ID.test(id)) {
        return null;
    }

    const status = knownValue(value.status, STATUS_LABELS) ?? 'unknown';
    const attemptState = knownValue(value.attempt_state, ATTEMPT_STATE_LABELS);
    const currentStage = knownValue(value.current_stage, STAGE_LABELS);
    const errorMessage = boundedString(value.error?.message, 320);
    const errorCode = boundedString(value.error?.code, 80);

    return {
        id,
        name: boundedString(value.name, 160) ?? previous?.name ?? id,
        status,
        requested_status: ['active', 'inactive'].includes(value.requested_status)
            ? value.requested_status
            : null,
        attempt_state: attemptState,
        current_stage: currentStage,
        error: errorMessage ? { code: errorCode, message: errorMessage } : null,
        terminal: typeof value.terminal === 'boolean'
            ? value.terminal
            : !['pending', 'provisioning'].includes(status),
        unavailable: value.unavailable === true,
    };
};

const initialRecords = (tenants) => {
    const records = {};

    for (const candidate of Array.isArray(tenants) ? tenants : []) {
        if (Object.keys(records).length >= MAX_TENANT_IDS) {
            break;
        }

        const snapshot = normalizeProvisioningSnapshot(candidate);

        if (snapshot && !Object.hasOwn(records, snapshot.id)) {
            records[snapshot.id] = snapshot;
        }
    }

    return records;
};

const parsedTime = (value) => {
    const milliseconds = Date.parse(value);

    return Number.isFinite(milliseconds) ? milliseconds : null;
};

export default function provisioningPoller(options = {}) {
    const records = initialRecords(options.tenants);
    const configuredInterval = Number(options.intervalMs);
    const configuredStaleAfter = Number(options.staleAfterMs);

    return {
        endpoint: boundedString(options.endpoint, 2_048),
        records,
        tenantIds: Object.keys(records),
        intervalMs: Number.isFinite(configuredInterval) && configuredInterval >= 1_000
            ? configuredInterval
            : DEFAULT_INTERVAL_MS,
        staleAfterMs: Number.isFinite(configuredStaleAfter) && configuredStaleAfter >= DEFAULT_STALE_AFTER_MS
            ? configuredStaleAfter
            : DEFAULT_STALE_AFTER_MS,
        now: Date.now(),
        lastSuccessfulAt: parsedTime(options.initialUpdatedAt),
        nextAttemptAt: null,
        failureCount: 0,
        updateError: null,
        announcement: '',
        inFlight: false,
        online: true,
        timerId: null,
        clockId: null,
        controller: null,
        destroyed: false,
        refreshQueued: false,
        queuedManualRefresh: false,
        visibilityHandler: null,
        onlineHandler: null,
        offlineHandler: null,

        init() {
            this.online = navigator.onLine;
            this.visibilityHandler = () => {
                if (document.hidden) {
                    this.pause();

                    return;
                }

                this.now = Date.now();

                if (this.hasTransitionalTenant()) {
                    this.requestNow(false);
                }
            };
            this.onlineHandler = () => {
                this.online = true;
                this.updateError = null;
                this.announcement = 'Connection restored. Checking provisioning status.';

                if (this.hasTransitionalTenant()) {
                    this.requestNow(false);
                }
            };
            this.offlineHandler = () => {
                this.online = false;
                this.updateError = 'offline';
                this.announcement = 'You are offline. On-screen provisioning status may be outdated.';
                this.pause();
            };

            document.addEventListener('visibilitychange', this.visibilityHandler);
            window.addEventListener('online', this.onlineHandler);
            window.addEventListener('offline', this.offlineHandler);

            this.clockId = window.setInterval(() => {
                this.now = Date.now();
            }, 1_000);

            if (this.hasTransitionalTenant() && this.online && !document.hidden) {
                this.schedule(0);
            }
        },

        destroy() {
            this.destroyed = true;
            this.clearTimer();

            if (this.clockId !== null) {
                window.clearInterval(this.clockId);
                this.clockId = null;
            }

            if (this.controller) {
                this.controller.abort();
                this.controller = null;
            }

            document.removeEventListener('visibilitychange', this.visibilityHandler);
            window.removeEventListener('online', this.onlineHandler);
            window.removeEventListener('offline', this.offlineHandler);
        },

        tenant(id) {
            return this.records[String(id)] ?? {
                id: String(id),
                name: String(id),
                status: 'unknown',
                requested_status: null,
                attempt_state: null,
                current_stage: null,
                error: null,
                terminal: true,
                unavailable: true,
            };
        },

        hasTransitionalTenant() {
            return this.tenantIds.some((id) => {
                const snapshot = this.records[id];

                return snapshot?.terminal === false
                    && ['pending', 'provisioning'].includes(snapshot.status);
            });
        },

        statusLabel(status) {
            return STATUS_LABELS[status] ?? STATUS_LABELS.unknown;
        },

        requestedStatusLabel(status) {
            return status === 'active' ? 'Active' : status === 'inactive' ? 'Inactive' : 'Not recorded';
        },

        stageLabel(stage) {
            return STAGE_LABELS[stage] ?? null;
        },

        stageText(snapshot) {
            const stage = this.stageLabel(snapshot?.current_stage);

            return stage ? `Current stage: ${stage}.` : '';
        },

        errorText(snapshot) {
            return snapshot?.error?.message ?? '';
        },

        statusClassMap(status) {
            return {
                'status-success': status === 'active',
                'status-info': status === 'provisioning',
                'status-warning': status === 'pending',
                'status-danger': status === 'failed',
                'status-neutral': !['active', 'provisioning', 'pending', 'failed'].includes(status),
            };
        },

        alertClassMap(status) {
            return {
                'alert-success': status === 'active',
                'alert-info': ['pending', 'provisioning'].includes(status),
                'alert-warning': ['inactive', 'unknown'].includes(status),
                'alert-danger': status === 'failed',
            };
        },

        statusHeading(snapshot) {
            return {
                active: 'Workspace is active',
                inactive: 'Workspace access is inactive',
                pending: 'Provisioning is queued',
                provisioning: 'Provisioning is in progress',
                failed: 'Provisioning needs attention',
                unknown: 'Workspace status is unavailable',
            }[snapshot?.status] ?? 'Workspace status is unavailable';
        },

        statusSummary(snapshot) {
            if (!snapshot) {
                return 'Workspace status is unavailable.';
            }

            return {
                active: 'Provisioning is verified and workspace access is available.',
                inactive: 'The tenant database is retained, but tenant users cannot access this workspace.',
                pending: 'Workspace access remains unavailable until a worker begins provisioning.',
                provisioning: 'Workspace access remains unavailable until verification completes.',
                failed: 'Workspace access remains unavailable until provisioning is repaired.',
                unknown: 'MAGJP could not find a current status for this tenant.',
            }[snapshot.status] ?? 'Workspace status is unavailable.';
        },

        formatRelative(milliseconds) {
            if (!Number.isFinite(milliseconds)) {
                return 'not yet';
            }

            const seconds = Math.max(0, Math.floor((this.now - milliseconds) / 1_000));

            if (seconds < 5) {
                return 'just now';
            }

            if (seconds < 60) {
                return `${seconds} seconds ago`;
            }

            const minutes = Math.floor(seconds / 60);

            if (minutes < 60) {
                return `${minutes} minute${minutes === 1 ? '' : 's'} ago`;
            }

            const hours = Math.floor(minutes / 60);

            return `${hours} hour${hours === 1 ? '' : 's'} ago`;
        },

        isStale() {
            return this.hasTransitionalTenant()
                && this.lastSuccessfulAt !== null
                && this.now - this.lastSuccessfulAt >= this.staleAfterMs;
        },

        secondsUntilRetry() {
            if (this.nextAttemptAt === null) {
                return null;
            }

            return Math.max(0, Math.ceil((this.nextAttemptAt - this.now) / 1_000));
        },

        freshnessText() {
            if (!this.online) {
                return 'Offline. On-screen status may be outdated.';
            }

            const lastUpdated = this.lastSuccessfulAt === null
                ? 'No automatic update has completed yet.'
                : `Last updated ${this.formatRelative(this.lastSuccessfulAt)}.`;

            if (this.updateError) {
                const retryIn = this.secondsUntilRetry();
                const retryText = retryIn === null ? '' : ` Retrying in ${retryIn} seconds.`;

                return `Update delayed. ${lastUpdated}${retryText}`;
            }

            if (this.isStale()) {
                return `Update delayed. ${lastUpdated}`;
            }

            if (this.inFlight) {
                return `Refreshing status. ${lastUpdated}`;
            }

            if (this.hasTransitionalTenant()) {
                return `Auto-refresh on. ${lastUpdated}`;
            }

            return `Automatic updates stopped. ${lastUpdated}`;
        },

        clearTimer() {
            if (this.timerId !== null) {
                window.clearTimeout(this.timerId);
                this.timerId = null;
            }

            this.nextAttemptAt = null;
        },

        pause() {
            this.clearTimer();

            if (this.controller) {
                this.controller.abort();
            }
        },

        schedule(delay = this.intervalMs, manual = false) {
            this.clearTimer();

            if (
                this.destroyed
                || !this.endpoint
                || this.tenantIds.length === 0
                || !this.online
                || document.hidden
                || !this.hasTransitionalTenant()
            ) {
                return;
            }

            this.nextAttemptAt = Date.now() + delay;
            this.timerId = window.setTimeout(() => {
                this.timerId = null;
                this.nextAttemptAt = null;
                this.fetchSnapshots(manual);
            }, delay);
        },

        requestNow(manual = true) {
            if (this.destroyed || this.tenantIds.length === 0 || !this.endpoint) {
                return;
            }

            if (document.hidden) {
                if (manual) {
                    this.announcement = 'Status refresh will resume when this page is visible.';
                }

                return;
            }

            if (!navigator.onLine) {
                this.online = false;
                this.updateError = 'offline';

                if (manual) {
                    this.announcement = 'You are offline. Reconnect before refreshing provisioning status.';
                }

                return;
            }

            if (this.inFlight) {
                this.refreshQueued = true;
                this.queuedManualRefresh = this.queuedManualRefresh || manual;

                return;
            }

            this.clearTimer();
            this.fetchSnapshots(manual);
        },

        snapshotUrl() {
            const url = new URL(this.endpoint, window.location.origin);

            if (url.origin !== window.location.origin) {
                throw new Error('Cross-origin provisioning snapshots are not allowed.');
            }

            url.searchParams.delete('ids');
            url.searchParams.delete('ids[]');

            for (const id of this.tenantIds.slice(0, MAX_TENANT_IDS)) {
                url.searchParams.append('ids[]', id);
            }

            return url.toString();
        },

        async fetchSnapshots(manual) {
            if (this.inFlight || this.destroyed) {
                return;
            }

            this.inFlight = true;
            this.online = navigator.onLine;
            const controller = new AbortController();
            this.controller = controller;

            try {
                const response = await fetch(this.snapshotUrl(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error(`Provisioning snapshot returned ${response.status}.`);
                }

                const payload = await response.json();

                if (!payload || !Array.isArray(payload.data)) {
                    throw new Error('Provisioning snapshot payload is invalid.');
                }

                const returnedIds = new Set();
                const meaningfulChanges = [];

                for (const candidate of payload.data) {
                    const candidateId = boundedString(candidate?.id, 64);
                    const previous = candidateId ? this.records[candidateId] : null;
                    const snapshot = normalizeProvisioningSnapshot(candidate, previous);

                    if (!snapshot || !Object.hasOwn(this.records, snapshot.id)) {
                        continue;
                    }

                    returnedIds.add(snapshot.id);

                    if (
                        previous
                        && (
                            previous.status !== snapshot.status
                            || previous.current_stage !== snapshot.current_stage
                            || previous.error?.message !== snapshot.error?.message
                        )
                    ) {
                        const detail = this.errorText(snapshot)
                            || this.stageText(snapshot)
                            || this.statusSummary(snapshot);

                        meaningfulChanges.push(
                            `${snapshot.name} is now ${this.statusLabel(snapshot.status)}. ${detail}`,
                        );
                    }

                    this.records[snapshot.id] = snapshot;
                }

                for (const id of this.tenantIds) {
                    if (!returnedIds.has(id)) {
                        const previous = this.records[id];

                        this.records[id] = {
                            ...previous,
                            status: 'unknown',
                            attempt_state: null,
                            current_stage: null,
                            error: null,
                            terminal: true,
                            unavailable: true,
                        };
                    }
                }

                this.lastSuccessfulAt = parsedTime(payload.meta?.snapshot_at) ?? Date.now();
                this.now = Date.now();
                this.failureCount = 0;
                this.updateError = null;

                if (meaningfulChanges.length > 0) {
                    this.announcement = meaningfulChanges.slice(0, 3).join(' ');
                } else if (manual) {
                    this.announcement = 'Provisioning status refreshed.';
                }
            } catch (error) {
                if (error?.name !== 'AbortError') {
                    this.failureCount += 1;
                    this.updateError = 'request_failed';

                    if (manual || this.failureCount === 1) {
                        this.announcement = 'Provisioning status update is delayed. Use Refresh status to try again.';
                    }
                }
            } finally {
                if (this.controller === controller) {
                    this.controller = null;
                }

                this.inFlight = false;
                this.now = Date.now();

                const queued = this.refreshQueued;
                const queuedManual = this.queuedManualRefresh;
                this.refreshQueued = false;
                this.queuedManualRefresh = false;

                if (
                    !this.destroyed
                    && this.online
                    && !document.hidden
                    && this.hasTransitionalTenant()
                ) {
                    if (queued) {
                        this.schedule(0, queuedManual);
                    } else {
                        const delay = this.failureCount === 0
                            ? this.intervalMs
                            : Math.min(
                                MAX_BACKOFF_MS,
                                this.intervalMs * (2 ** this.failureCount),
                            );

                        this.schedule(delay);
                    }
                }
            }
        },
    };
}
