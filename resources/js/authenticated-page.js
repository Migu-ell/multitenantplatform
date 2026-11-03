const LOGOUT_KEY = 'magjp:page-logout';

export function announcePageLogout() {
    try {
        localStorage.setItem(LOGOUT_KEY, `${Date.now()}:${Math.random()}`);
    } catch {
        // The server check still protects history restoration when storage is unavailable.
    }
}

export function installAuthenticatedPageGuard() {
    const meta = document.querySelector('meta[name="magjp-authenticated-page"]');
    if (!meta) return;

    const root = document.documentElement;
    let generation = 0;
    let signedOut = false;
    let logoutMarker;
    try { logoutMarker = localStorage.getItem(LOGOUT_KEY); } catch { /* Server check remains available. */ }
    const hide = () => root.setAttribute('data-auth-page-hidden', '');
    const reveal = () => root.removeAttribute('data-auth-page-hidden');
    const historyNavigation = () => {
        try { return performance.getEntriesByType('navigation')[0]?.type === 'back_forward'; } catch { return false; }
    };
    if (historyNavigation()) hide();
    const leave = () => {
        hide();
        window.location.replace(meta.dataset.loginUrl);
    };
    const logout = () => {
        signedOut = true;
        generation += 1;
        leave();
    };

    window.addEventListener('pagehide', () => {
        generation += 1;
        hide();
    });
    window.addEventListener('magjp:page-logout', logout);
    window.addEventListener('storage', (event) => {
        if (event.key === LOGOUT_KEY && event.newValue) logout();
    });
    document.addEventListener('submit', (event) => {
        const form = event.target.closest?.('form');
        if (form && !form.hasAttribute('data-offline-logout')
            && new URL(form.action, window.location.href).pathname === '/logout') {
            announcePageLogout();
        }
    });

    const preparedPos = () => {
        const element = document.querySelector('[x-data^="posSystem"]');
        const state = element && window.Alpine?.$data(element);
        return meta.dataset.offlinePos === 'true' && state?.storageReady && Boolean(state.catalogVersion);
    };

    window.addEventListener('pageshow', async (event) => {
        if (!event.persisted && !historyNavigation() && !root.hasAttribute('data-auth-page-hidden')) return;
        hide();
        try {
            if (localStorage.getItem(LOGOUT_KEY) !== logoutMarker) signedOut = true;
        } catch { /* Server check remains available. */ }
        if (signedOut) return leave();
        const current = ++generation;
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 8000);
        let response;
        try {
            response = await fetch(meta.dataset.verifyUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                },
            });
        } catch {
            if (current !== generation) return;
            // Only the existing prepared POS may resume during a genuine offline period.
            // Never delete its catalog or queued sales during revalidation.
            if (!signedOut && navigator.onLine === false && preparedPos()) {
                reveal();
            } else {
                leave();
            }
        } finally {
            clearTimeout(timer);
        }
        if (!response || current !== generation) return;
        if (!response.ok) return leave();
        try {
            const payload = await response.json();
            if (current !== generation) return;
            if (payload.identity !== meta.content) return leave();
            reveal();
        } catch {
            if (current === generation) leave();
        }
    });
}
