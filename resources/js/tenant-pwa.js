import {
    forgetOfflineOwnerKey,
    invalidateOfflineWorkstationForAuthenticatedOwner,
    noteAuthenticatedOfflineOwner,
    noteOfflineOwnerSignedOut,
    offlinePosDatabaseOwnerMatches,
    purgeOfflinePosData,
    recalledOfflineOwnerKey,
    summarizeOfflineSales,
} from './offline-pos-db';

const CACHE_PREFIX = 'magjp-pos-';

function tenantPwaEnabled() {
    return document.querySelector('meta[name="magjp-pwa"][content="tenant"]') !== null;
}

function currentStaticAssets() {
    return [...document.querySelectorAll('link[rel="stylesheet"][href], script[src]')]
        .map((element) => element.href || element.src)
        .filter(Boolean)
        .filter((value) => {
            const url = new URL(value, window.location.href);
            return url.origin === window.location.origin
                && url.pathname.startsWith('/build/assets/');
        });
}

function pageOfflineOwnerKey() {
    return document.querySelector('[data-offline-owner-key]')
        ?.dataset.offlineOwnerKey
        ?.trim()
        || document.querySelector('meta[name="magjp-offline-owner-key"]')
            ?.content?.trim()
        || null;
}

function safeCentralLandingUrl(value) {
    const configured = document.querySelector('meta[name="magjp-central-landing-url"]')
        ?.content
        ?.trim();

    if (!configured || typeof value !== 'string') {
        throw new Error('The post-logout destination could not be verified.');
    }

    const expected = new URL(configured, window.location.href);
    const candidate = new URL(value, window.location.href);

    if (
        !['http:', 'https:'].includes(candidate.protocol)
        || candidate.username !== ''
        || candidate.password !== ''
        || candidate.href !== expected.href
    ) {
        throw new Error('The post-logout destination was not allowlisted.');
    }

    return candidate.href;
}

async function ownerKeyForLogout() {
    const ownerKey = pageOfflineOwnerKey() ?? recalledOfflineOwnerKey();

    if (ownerKey) {
        return await offlinePosDatabaseOwnerMatches(ownerKey) ? ownerKey : null;
    }

    return null;
}

export async function registerTenantPwa() {
    if (!tenantPwaEnabled() || !('serviceWorker' in navigator)) {
        return null;
    }

    try {
        const registration = await navigator.serviceWorker.register('/sw.js', {
            scope: '/',
            updateViaCache: 'none',
        });
        const ready = await navigator.serviceWorker.ready;
        const worker = ready.active || registration.active || navigator.serviceWorker.controller;

        worker?.postMessage({
            type: 'PRIME_STATIC_ASSETS',
            assets: currentStaticAssets(),
        });

        return registration;
    } catch (error) {
        console.warn('Multi Tenant Platform offline support could not be started.', error);
        return null;
    }
}

async function purgePwaCaches() {
    if (!('caches' in window)) {
        if ('serviceWorker' in navigator) {
            throw new Error('This browser cannot verify offline cache cleanup.');
        }

        return;
    }

    const names = await window.caches.keys();
    const targets = names.filter((name) => name.startsWith(CACHE_PREFIX));

    for (const name of targets) {
        await window.caches.delete(name);
    }

    const remaining = (await window.caches.keys())
        .filter((name) => name.startsWith(CACHE_PREFIX));

    if (remaining.length > 0) {
        throw new Error('Offline cache cleanup could not be verified.');
    }
}

export async function purgeTenantPwaData(ownerKey) {
    if (ownerKey) {
        await purgeOfflinePosData(ownerKey);
    }

    await purgePwaCaches();
    forgetOfflineOwnerKey();
}

function announceBlockedLogout(summary, opener) {
    const event = new CustomEvent('magjp:offline-logout-blocked', {
        cancelable: true,
        detail: {
            ...summary,
            opener,
        },
    });
    const unhandled = window.dispatchEvent(event);

    if (unhandled) {
        window.alert(
            `Log out is blocked because ${summary.total} sale${summary.total === 1 ? '' : 's'} `
            + 'remain in the offline queue. Return to the POS to sync or review them first.',
        );
    }
}

function announceUnverifiedLogout() {
    window.alert(
        'Log out is blocked because the offline sale queue could not be verified. '
        + 'Close other MTP tabs, return to the POS, and try again.',
    );
}

function showCleanupBlocked(ownerKey, redirectTo) {
    const existing = document.getElementById('offline-logout-cleanup-blocked');
    if (existing) {
        existing.showModal?.();
        existing.querySelector('button')?.focus();
        return;
    }

    const dialog = document.createElement('dialog');
    dialog.id = 'offline-logout-cleanup-blocked';
    dialog.className = 'w-[min(32rem,calc(100%-2rem))] rounded-overlay bg-surface p-0 text-ink shadow-overlay backdrop:bg-slate-950/60';
    dialog.setAttribute('aria-labelledby', 'offline-logout-cleanup-title');
    dialog.setAttribute('aria-describedby', 'offline-logout-cleanup-description');

    const content = document.createElement('div');
    content.className = 'p-5';

    const title = document.createElement('h2');
    title.id = 'offline-logout-cleanup-title';
    title.className = 'text-app-title';
    title.textContent = 'Signed out — device cleanup blocked';

    const description = document.createElement('p');
    description.id = 'offline-logout-cleanup-description';
    description.className = 'mt-2 text-app-body text-ink-muted';
    description.textContent = 'Your Multi Tenant Platform session is signed out, but this tab could not verify removal of offline sales and caches. Close other MTP tabs, then retry cleanup before leaving this page or signing in again.';

    const status = document.createElement('p');
    status.className = 'mt-3 text-app-body-sm text-danger';
    status.setAttribute('role', 'alert');

    const retry = document.createElement('button');
    retry.type = 'button';
    retry.className = 'btn-primary mt-5';
    retry.textContent = 'Retry device cleanup';
    retry.addEventListener('click', async () => {
        retry.disabled = true;
        retry.textContent = 'Cleaning up…';
        status.textContent = '';

        try {
            await purgeTenantPwaData(ownerKey);
            window.location.assign(redirectTo);
        } catch {
            retry.disabled = false;
            retry.textContent = 'Retry device cleanup';
            status.textContent = 'Cleanup is still blocked. Close other MTP tabs and try again.';
            retry.focus();
        }
    });

    content.append(title, description, status, retry);
    dialog.append(content);
    document.body.append(dialog);
    dialog.showModal();
    retry.focus();
}

export function installOfflineLogoutGuard() {
    if (!tenantPwaEnabled()) {
        return;
    }

    const authenticatedOwner = pageOfflineOwnerKey();
    if (authenticatedOwner) {
        try {
            noteAuthenticatedOfflineOwner(authenticatedOwner);
            invalidateOfflineWorkstationForAuthenticatedOwner(authenticatedOwner);
        } catch {
            noteOfflineOwnerSignedOut();
            forgetOfflineOwnerKey();
        }
        window.addEventListener('magjp:offline-owner-changed', (event) => {
            if (event.detail?.ownerKey && event.detail.ownerKey !== authenticatedOwner) {
                forgetOfflineOwnerKey();
            }
        });
    }

    document.addEventListener('submit', async (event) => {
        const form = event.target.closest?.('form[data-offline-logout]');

        if (!form || form.dataset.offlineLogoutSubmitting === 'true') {
            return;
        }

        event.preventDefault();

        const submitButton = event.submitter
            ?? form.querySelector('button[type="submit"], input[type="submit"]');
        let ownerKey;
        let summary;

        try {
            ownerKey = await ownerKeyForLogout();
            summary = ownerKey
                ? await summarizeOfflineSales(ownerKey)
                : { total: 0, pending: 0, review: 0 };
        } catch {
            announceUnverifiedLogout();
            submitButton?.focus();
            return;
        }

        if (summary.total > 0) {
            announceBlockedLogout(summary, submitButton ?? form);
            return;
        }

        const wasDisabled = submitButton?.disabled ?? false;
        if (submitButton) {
            submitButton.disabled = true;
        }

        let serverLoggedOut = false;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'manual',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-MAGJP-PWA-Logout': '1',
                },
                body: new FormData(form),
            });

            if (!response.ok) {
                if (response.status === 401 || response.status === 419) {
                    serverLoggedOut = true;
                }

                throw new Error(`Logout failed with HTTP ${response.status}.`);
            }

            serverLoggedOut = true;
            noteOfflineOwnerSignedOut();
            forgetOfflineOwnerKey();

            const contentType = response.headers.get('content-type') ?? '';
            if (!contentType.includes('application/json')) {
                throw new Error('Logout did not return the expected JSON contract.');
            }

            const payload = await response.json();
            const redirectTo = safeCentralLandingUrl(payload?.redirect_to);

            try {
                await purgeTenantPwaData(ownerKey);
            } catch {
                showCleanupBlocked(ownerKey, redirectTo);
                return;
            }

            window.location.assign(redirectTo);
        } catch {
            if (serverLoggedOut) {
                noteOfflineOwnerSignedOut();
                forgetOfflineOwnerKey();
                const configuredRedirect = document.querySelector(
                    'meta[name="magjp-central-landing-url"]',
                )?.content;

                try {
                    showCleanupBlocked(
                        ownerKey,
                        safeCentralLandingUrl(configuredRedirect),
                    );
                } catch {
                    window.alert(
                        'You are signed out, but device cleanup and the safe return destination could not be verified. Close every MTP tab before signing in again.',
                    );
                }

                return;
            }

            if (submitButton) {
                submitButton.disabled = wasDisabled;
                submitButton.focus();
            }

            window.alert('Log out could not be completed. Check the connection and try again.');
        }
    });
}
