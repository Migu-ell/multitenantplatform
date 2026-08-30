export default () => ({
    statusLabel: '',
    loading: false,
    delayed: false,
    offline: false,
    failures: 0,
    timer: null,
    controller: null,
    visibilityHandler: null,
    onlineHandler: null,
    offlineHandler: null,
    updatedAt: null,

    init() {
        this.statusLabel = this.$el.querySelector('.status-badge')?.textContent.trim() || 'Processing';
        this.offline = !navigator.onLine;
        this.updatedAt = this.$el.dataset.updatedAt || null;

        if (this.$el.dataset.poll !== 'true') {
            return;
        }

        this.visibilityHandler = () => {
            if (!document.hidden) {
                this.refresh();
            }
        };
        this.onlineHandler = () => {
            this.offline = false;
            this.refresh();
        };
        this.offlineHandler = () => {
            this.offline = true;
            window.clearTimeout(this.timer);
            this.controller?.abort();
        };

        document.addEventListener('visibilitychange', this.visibilityHandler);
        window.addEventListener('online', this.onlineHandler);
        window.addEventListener('offline', this.offlineHandler);

        if (!this.offline) {
            this.schedule(3000);
        }
    },

    destroy() {
        window.clearTimeout(this.timer);
        this.controller?.abort();
        if (this.visibilityHandler) {
            document.removeEventListener('visibilitychange', this.visibilityHandler);
        }
        if (this.onlineHandler) {
            window.removeEventListener('online', this.onlineHandler);
        }
        if (this.offlineHandler) {
            window.removeEventListener('offline', this.offlineHandler);
        }
    },

    schedule(delay) {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.refresh(), delay);
    },

    async refresh() {
        if (this.loading || document.hidden) {
            return;
        }
        if (!navigator.onLine) {
            this.offline = true;
            return;
        }

        this.loading = true;
        this.offline = false;
        this.controller = new AbortController();
        const timeout = window.setTimeout(() => this.controller?.abort(), 8000);
        try {
            const response = await fetch(this.$el.dataset.statusUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: this.controller.signal,
            });
            if (!response.ok) {
                throw new Error('Import status request failed.');
            }

            const payload = await response.json();
            this.statusLabel = payload.data.status_label;
            if (payload.data.status === 'uploaded' && payload.data.retry_url) {
                window.location.assign(payload.data.retry_url);

                return;
            }
            this.failures = 0;
            this.delayed = false;
            this.updatedAt = payload.data.updated_at || new Date().toISOString();

            if (payload.data.terminal) {
                window.location.reload();
                return;
            }

            this.schedule(3000);
        } catch (_error) {
            this.offline = !navigator.onLine;
            this.failures += 1;
            this.delayed = this.failures >= 3;
            if (!this.offline) {
                this.schedule(Math.min(60000, 3000 * (2 ** Math.min(this.failures, 4))));
            }
        } finally {
            window.clearTimeout(timeout);
            this.controller = null;
            this.loading = false;
        }
    },

    freshnessLabel() {
        if (this.offline) {
            return 'Offline. The last confirmed status may be outdated.';
        }
        if (this.delayed) {
            return 'Update delayed. The last confirmed status remains visible.';
        }
        if (!this.updatedAt) {
            return 'Auto-refresh on.';
        }

        return `Auto-refresh on. Updated ${new Date(this.updatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}.`;
    },
});
