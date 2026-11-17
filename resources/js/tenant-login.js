export default function tenantLogin({ enabled = false, promptVisible = false, termsVersion = '' } = {}) {
    return {
        enabled,
        termsAgreed: false,
        termsPromptVisible: promptVisible,
        reviewing: false,
        submitting: false,
        submitted: false,
        errors: [],

        async init() {
            if (!this.enabled) return;
            let acknowledged = false;
            try {
                acknowledged = window.localStorage.getItem('tenant-login:terms-version') === termsVersion;
            } catch {}
            if (this.termsPromptVisible || !acknowledged) await this.reviewTerms();
        },

        async reviewTerms() {
            this.termsPromptVisible = true;
            await this.$nextTick();
            this.$refs.policy.showModal();
        },

        accountChanged() {
            if (this.submitted) this.termsAgreed = false;
            this.errors = [];
        },

        async submit(event) {
            if (!this.enabled) return;
            event.preventDefault();
            if (this.submitting) return;

            this.submitting = true;
            this.submitted = true;
            this.errors = [];
            const form = event.currentTarget;
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 15000);
            let redirecting = false;

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: new FormData(form),
                    signal: controller.signal,
                });
                const data = await response.json().catch(() => ({}));

                if (response.ok && typeof data.redirect_to === 'string') {
                    const destination = new URL(data.redirect_to, window.location.href);
                    if (destination.origin !== window.location.origin) throw new Error('Unexpected login destination.');
                    try {
                        window.localStorage.setItem('tenant-login:terms-version', termsVersion);
                    } catch {}
                    window.location.assign(destination.href);
                    redirecting = true;
                    return;
                }

                if (response.status === 422 && data.errors) {
                    if (data.errors.terms_accepted && !data.errors.terms_version) {
                        this.termsPromptVisible = true;
                        this.submitting = false;
                        await this.$nextTick();
                        form.querySelector('button[type="submit"]').focus();
                        this.$refs.policy.showModal();
                        return;
                    }
                    this.errors = Object.values(data.errors).flat().filter(message => typeof message === 'string');
                    if (data.errors.email || data.errors.password) form.elements.namedItem('password').value = '';
                } else {
                    this.errors = [response.status === 419
                        ? 'Your sign-in page expired. Refresh the page and try again.'
                        : response.status === 429
                            ? 'Too many sign-in attempts. Wait a moment and try again.'
                            : 'Sign-in could not be completed. Please try again.'];
                }
            } catch {
                this.errors = ['Could not connect. Check your connection and try again.'];
            } finally {
                window.clearTimeout(timeout);
                this.submitting = redirecting;
                if (this.errors.length) {
                    await this.$nextTick();
                    this.$refs.loginErrors.focus();
                }
            }
        },
    };
}
