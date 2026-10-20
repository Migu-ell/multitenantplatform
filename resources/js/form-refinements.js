const eyeIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
const eyeOffIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18M10.6 6.1A11.5 11.5 0 0 1 12 6c6.5 0 10 6 10 6a13.4 13.4 0 0 1-3.2 3.7M6.2 6.8C3.5 8.6 2 12 2 12s3.5 6 10 6a10.7 10.7 0 0 0 4.2-.8"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

function enhancePassword(input) {
    if (input.dataset.passwordEnhanced === 'true') return;

    const wrapper = document.createElement('span');
    wrapper.className = 'password-field';
    const layoutClasses = [...input.classList].filter((name) => /^(?:(?:sm|md|lg|xl):)?(?:mt-|w-|max-w-)/.test(name));
    wrapper.classList.add(...layoutClasses);
    if (!layoutClasses.some((name) => name.startsWith('mt-'))) {
        wrapper.style.marginTop = getComputedStyle(input).marginTop;
    }
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);
    input.dataset.passwordEnhanced = 'true';

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'password-field-toggle';
    button.setAttribute('aria-label', 'Show password');
    button.setAttribute('aria-pressed', 'false');
    if (input.id) button.setAttribute('aria-controls', input.id);
    button.innerHTML = eyeIcon;
    button.addEventListener('click', () => {
        const showing = input.type === 'password';
        input.type = showing ? 'text' : 'password';
        button.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', String(showing));
        button.innerHTML = showing ? eyeOffIcon : eyeIcon;
    });
    wrapper.appendChild(button);
}

function enhancePasswords(root) {
    if (root instanceof HTMLInputElement && root.type === 'password') enhancePassword(root);
    if (root.querySelectorAll) root.querySelectorAll('input[type="password"]').forEach(enhancePassword);
}

function sanitizeMobile(input, event) {
    if (event?.isComposing) return;
    const original = input.value;
    const digits = original.replace(/[^0-9]/g, '').slice(0, 11);
    if (digits === original) return;

    const start = input.selectionStart ?? original.length;
    const end = input.selectionEnd ?? start;
    const countBefore = (position) => original.slice(0, position).replace(/[^0-9]/g, '').length;
    input.value = digits;
    input.setSelectionRange(Math.min(countBefore(start), 11), Math.min(countBefore(end), 11));
}

function normalizeStoredMobile(input) {
    const compact = input.value.replace(/[ ()-]/g, '');
    if (/^\+639[0-9]{9}$/.test(compact)) input.value = `0${compact.slice(3)}`;
    else if (/^09[0-9]{9}$/.test(compact)) input.value = compact;
}

export function installFormRefinements() {
    enhancePasswords(document);
    document.querySelectorAll('input[data-mobile-number]').forEach(normalizeStoredMobile);
    new MutationObserver((records) => {
        records.forEach(({ addedNodes }) => addedNodes.forEach((node) => {
            if (node.nodeType === Node.ELEMENT_NODE) enhancePasswords(node);
        }));
    }).observe(document.body, { childList: true, subtree: true });

    document.addEventListener('input', (event) => {
        if (event.target.matches?.('input[data-mobile-number]')) sanitizeMobile(event.target, event);
    }, true);
    document.addEventListener('paste', (event) => {
        const input = event.target;
        if (!input.matches?.('input[data-mobile-number]') || !event.clipboardData) return;
        event.preventDefault();
        const start = input.selectionStart ?? input.value.length;
        const end = input.selectionEnd ?? start;
        let pastedDigits = event.clipboardData.getData('text').replace(/[^0-9]/g, '');
        const before = input.value.slice(0, start);
        if (!before && end === input.value.length && /^639[0-9]{9}$/.test(pastedDigits)) {
            pastedDigits = `0${pastedDigits.slice(2)}`;
        }
        const after = input.value.slice(end);
        const inserted = pastedDigits.slice(0, Math.max(0, 11 - before.length - after.length));
        input.value = before + inserted + after;
        const caret = before.length + inserted.length;
        input.setSelectionRange(caret, caret);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }, true);
    document.addEventListener('compositionend', (event) => {
        if (!event.target.matches?.('input[data-mobile-number]')) return;
        sanitizeMobile(event.target);
        event.target.dispatchEvent(new Event('input', { bubbles: true }));
    }, true);
}
