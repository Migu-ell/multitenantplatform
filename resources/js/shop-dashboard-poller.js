const retryDelays = [10, 20, 40, 60];
const sessionFailureStatuses = new Set([401, 403, 419]);
const currencyFormatter = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const dateTimeFormatter = new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Manila',
});
const repairStatuses = Object.freeze({
    pending: Object.freeze({
        label: 'Pending',
        className: 'status-warning',
    }),
    in_progress: Object.freeze({
        label: 'In progress',
        className: 'status-info',
    }),
    released: Object.freeze({
        label: 'For release',
        className: 'status-neutral',
    }),
    completed: Object.freeze({
        label: 'Completed',
        className: 'status-success',
    }),
});

export default function shopDashboardPoller({
    endpoint = null,
    initialSnapshot = null,
    summaryEndpoint = null,
    initialSummary = [],
}) {
    return {
        endpoint,
        summaryEndpoint,
        snapshot: initialSnapshot ?? { meta: { poll_after_seconds: 30 } },
        pageSummary: initialSummary,
        summaryPollAfterSeconds: 30,
        ready: false,
        isFetching: false,
        stopped: false,
        failureCount: 0,
        lastSuccessAt: Date.now(),
        nextAttemptAt: null,
        now: Date.now(),
        visualState: 'healthy',
        announcement: '',
        pollTimer: null,
        clockTimer: null,
        visibilityHandler: null,
        onlineHandler: null,
        offlineHandler: null,

        init() {
            this.ready = true;
            this.lastSuccessAt = Date.now();
            this.clockTimer = window.setInterval(() => {
                this.now = Date.now();
            }, 1000);

            this.visibilityHandler = () => {
                if (document.hidden) {
                    this.pause('paused');

                    return;
                }

                this.resume();
            };
            this.onlineHandler = () => this.resume();
            this.offlineHandler = () => {
                this.pause('offline');
                this.announcement =
                    'You are offline. The on-screen dashboard data may be outdated.';
            };

            document.addEventListener(
                'visibilitychange',
                this.visibilityHandler,
            );
            window.addEventListener('online', this.onlineHandler);
            window.addEventListener('offline', this.offlineHandler);

            if (!navigator.onLine) {
                this.visualState = 'offline';
            } else if (document.hidden) {
                this.visualState = 'paused';
            } else {
                this.schedule(this.pollAfterSeconds);
            }
        },

        destroy() {
            this.stopped = true;
            this.clearPollTimer();
            window.clearInterval(this.clockTimer);
            document.removeEventListener(
                'visibilitychange',
                this.visibilityHandler,
            );
            window.removeEventListener('online', this.onlineHandler);
            window.removeEventListener('offline', this.offlineHandler);
        },

        get pollAfterSeconds() {
            const configured = Number(
                this.summaryEndpoint
                    ? this.summaryPollAfterSeconds
                    : this.snapshot?.meta?.poll_after_seconds,
            );

            return Number.isFinite(configured) &&
                configured >= 5 &&
                configured <= 60
                ? configured
                : 10;
        },

        get recentSales() {
            return Array.isArray(this.snapshot?.data?.recent_sales)
                ? this.snapshot.data.recent_sales
                : [];
        },

        get recentRepairs() {
            return Array.isArray(this.snapshot?.data?.recent_repairs)
                ? this.snapshot.data.recent_repairs
                : [];
        },

        get isStale() {
            return (
                this.now - this.lastSuccessAt >= this.pollAfterSeconds * 3000
            );
        },

        get retryInSeconds() {
            if (this.nextAttemptAt === null) {
                return 0;
            }

            return Math.max(
                0,
                Math.ceil((this.nextAttemptAt - this.now) / 1000),
            );
        },

        get freshnessText() {
            const seconds = Math.max(
                0,
                Math.floor((this.now - this.lastSuccessAt) / 1000),
            );

            if (seconds < 5) {
                return 'Updated just now';
            }

            if (seconds < 60) {
                return `Updated ${seconds} seconds ago`;
            }

            const minutes = Math.floor(seconds / 60);

            return `Updated ${minutes} ${minutes === 1 ? 'minute' : 'minutes'} ago`;
        },

        get statusText() {
            if (this.visualState === 'session-ended') {
                return 'Automatic updates stopped because your session ended.';
            }

            if (this.visualState === 'offline') {
                return `Offline · ${this.freshnessText}`;
            }

            if (this.visualState === 'paused') {
                return `Auto-refresh paused · ${this.freshnessText}`;
            }

            if (this.failureCount > 0) {
                const state = this.isStale
                    ? 'Update delayed'
                    : 'Retrying update';

                return `${state} · ${this.freshnessText} · retrying in ${this.retryInSeconds}s`;
            }

            return this.freshnessText;
        },

        get mobileStatusText() {
            return this.visualState === 'healthy' && this.failureCount === 0
                ? this.freshnessText
                : this.statusText;
        },

        async manualRefresh() {
            if (this.stopped || this.isFetching) {
                return;
            }

            this.clearPollTimer();
            this.nextAttemptAt = null;
            await this.refresh(true);
        },

        async refresh(manual = false) {
            if (this.stopped || this.isFetching) {
                return;
            }

            if (document.hidden) {
                this.pause('paused');

                return;
            }

            if (!navigator.onLine) {
                this.pause('offline');

                return;
            }

            this.isFetching = true;

            try {
                const requestOptions = {
                    headers: { Accept: 'application/json' },
                    timeout: 8000,
                };
                const [response, summaryResponse] = await Promise.all([
                    this.endpoint
                        ? window.axios.get(this.endpoint, requestOptions)
                        : null,
                    this.summaryEndpoint
                        ? window.axios.get(this.summaryEndpoint, requestOptions)
                        : null,
                ]);

                if (
                    summaryResponse &&
                    (!Array.isArray(summaryResponse.data?.data) ||
                        summaryResponse.data.data.some(
                            (stat) =>
                                typeof stat?.label !== 'string' ||
                                typeof stat?.value !== 'string' ||
                                typeof stat?.description !== 'string',
                        ))
                ) {
                    throw new Error('Page summary response is invalid.');
                }

                if (response) {
                    this.snapshot = response.data;
                } else if (summaryResponse) {
                    this.snapshot = { meta: summaryResponse.data.meta };
                }
                if (summaryResponse) {
                    this.pageSummary = summaryResponse.data.data;
                    this.summaryPollAfterSeconds =
                        summaryResponse.data.meta?.poll_after_seconds ?? 30;
                }
                this.failureCount = 0;
                this.lastSuccessAt = Date.now();
                this.now = this.lastSuccessAt;
                this.nextAttemptAt = null;
                this.visualState = 'healthy';

                if (manual) {
                    this.announcement = this.endpoint
                        ? 'Dashboard updated.'
                        : 'Summary updated.';
                }

                this.schedule(this.pollAfterSeconds);
            } catch (error) {
                const status = Number(error?.response?.status);

                if (sessionFailureStatuses.has(status)) {
                    this.stopForSession();

                    return;
                }

                this.failureCount += 1;
                this.visualState = navigator.onLine ? 'retrying' : 'offline';
                const delay =
                    retryDelays[
                        Math.min(this.failureCount - 1, retryDelays.length - 1)
                    ];
                this.announcement = navigator.onLine
                    ? 'Update failed. The last successful summary remains visible.'
                    : 'You are offline. The on-screen dashboard data may be outdated.';
                this.schedule(delay);
            } finally {
                this.isFetching = false;
            }
        },

        resume() {
            if (
                this.stopped ||
                this.isFetching ||
                document.hidden ||
                !navigator.onLine
            ) {
                return;
            }

            this.clearPollTimer();
            this.nextAttemptAt = null;
            this.visualState = this.failureCount > 0 ? 'retrying' : 'healthy';
            void this.refresh();
        },

        pause(state) {
            this.clearPollTimer();
            this.nextAttemptAt = null;
            this.visualState = state;
        },

        schedule(seconds) {
            this.clearPollTimer();

            if (this.stopped || document.hidden || !navigator.onLine) {
                this.visualState = navigator.onLine ? 'paused' : 'offline';

                return;
            }

            const delay = Math.max(1, Number(seconds)) * 1000;
            this.nextAttemptAt = Date.now() + delay;
            this.pollTimer = window.setTimeout(() => {
                this.nextAttemptAt = null;
                void this.refresh();
            }, delay);
        },

        clearPollTimer() {
            if (this.pollTimer !== null) {
                window.clearTimeout(this.pollTimer);
                this.pollTimer = null;
            }
        },

        stopForSession() {
            this.stopped = true;
            this.visualState = 'session-ended';
            this.nextAttemptAt = null;
            this.clearPollTimer();
            this.announcement =
                'Your session ended. Sign in again to resume updates.';
        },

        formatMoney(amount) {
            const numeric = Number(amount);

            return Number.isFinite(numeric)
                ? currencyFormatter.format(numeric)
                : '₱0.00';
        },

        summaryLabel(label) {
            return {
                'Sales This Month': 'Transactions this month',
                'Sales Today': 'Transactions today',
                'Sales Value Today': 'Revenue today',
                'Revenue Today': 'Revenue today',
            }[label] ?? label;
        },

        formatRecordedAt(value) {
            const date = new Date(value);

            return Number.isNaN(date.getTime())
                ? 'Time unavailable'
                : dateTimeFormatter.format(date);
        },

        paymentLabel(value) {
            return String(value || 'Not recorded')
                .replaceAll('_', ' ')
                .replace(/\b\w/g, (character) => character.toUpperCase());
        },

        repairStatusLabel(value) {
            return repairStatuses[value]?.label ?? 'Unknown';
        },

        repairStatusClass(value) {
            return repairStatuses[value]?.className ?? 'status-neutral';
        },
    };
}
