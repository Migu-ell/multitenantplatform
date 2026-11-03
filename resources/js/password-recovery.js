export function remainingRecoverySeconds(availableAt, now = Date.now() / 1000) {
    const deadline = Number(availableAt);
    return Number.isFinite(deadline) ? Math.max(0, Math.ceil(deadline - now)) : 0;
}

export function formatRecoveryCountdown(seconds) {
    const remaining = Math.max(0, Math.ceil(seconds));
    return `${Math.floor(remaining / 60).toString().padStart(2, '0')}:${(remaining % 60).toString().padStart(2, '0')}`;
}

export function installPasswordRecovery(root = document) {
    root.querySelectorAll('[data-password-recovery]').forEach(scope => {
        if (scope.dataset.passwordRecoveryEnhanced === 'true') return;
        scope.dataset.passwordRecoveryEnhanced = 'true';

        const reset = scope.querySelector('[data-password-recovery-reset]');
        const password = reset?.querySelector('input[name="password"]');
        const confirmation = reset?.querySelector('input[name="password_confirmation"]');
        const mismatch = scope.querySelector('[data-password-confirmation-error]');
        const lengthStatus = scope.querySelector('[data-password-length-status]');
        if (password && lengthStatus) {
            const cross = lengthStatus.querySelector('[data-password-length-cross]');
            const check = lengthStatus.querySelector('[data-password-length-check]');
            const feedback = lengthStatus.querySelector('[data-password-length-feedback]');
            const updateLength = () => {
                const count = Array.from(password.value).length;
                const met = count >= 12;
                lengthStatus.dataset.met = String(met);
                lengthStatus.classList.toggle('text-teal-700', met);
                lengthStatus.classList.toggle('text-red-700', !met && count > 0);
                lengthStatus.classList.toggle('text-slate-600', count === 0);
                if (cross) cross.toggleAttribute('hidden', met);
                if (check) check.toggleAttribute('hidden', !met);
                if (feedback) {
                    const message = met ? 'Minimum length met.' : 'Minimum length not met.';
                    if (feedback.textContent !== message) feedback.textContent = message;
                }
            };
            password.addEventListener('input', updateLength);
            password.addEventListener('change', updateLength);
            updateLength();
        }
        if (password && confirmation && mismatch) {
            let edited = false;
            let showMismatch = false;
            const validate = () => {
                const differs = confirmation.value !== '' && confirmation.value !== password.value;
                const message = differs ? 'Passwords do not match.' : '';
                confirmation.setCustomValidity(message);
                mismatch.textContent = message;
                mismatch.hidden = !differs || !showMismatch;
                if (differs && showMismatch) confirmation.setAttribute('aria-invalid', 'true');
                else if (edited) confirmation.removeAttribute('aria-invalid');
                return !differs;
            };
            const edit = () => {
                edited = true;
                scope.querySelector('[data-password-confirmation-server-error]')?.setAttribute('hidden', '');
                validate();
            };
            [password, confirmation].forEach(input => {
                input.addEventListener('input', edit);
                input.addEventListener('change', edit);
            });
            const revealMismatch = () => { showMismatch = true; validate(); };
            confirmation.addEventListener('blur', revealMismatch);
            confirmation.addEventListener('invalid', revealMismatch);
            reset.addEventListener('submit', event => {
                showMismatch = true;
                if (validate()) return;
                event.preventDefault();
                confirmation.focus();
                confirmation.reportValidity();
            });
        }

        const resend = scope.querySelector('[data-password-recovery-resend]');
        const button = resend?.querySelector('[data-resend-code]');
        const status = scope.querySelector('[data-resend-status]');
        const announcement = scope.querySelector('[data-resend-announcement]');
        if (!resend || !button || !status) return;

        const serverNow = Number(scope.dataset.serverNow);
        const clockOffset = Number.isFinite(serverNow) && serverNow > 0
            ? serverNow - Date.now() / 1000 : 0;
        let sending = false;
        let wasWaiting = false;
        const remaining = () => remainingRecoverySeconds(
            scope.dataset.resendAvailableAt, Date.now() / 1000 + clockOffset,
        );
        const refresh = () => {
            const seconds = remaining();
            button.disabled = sending || seconds > 0;
            button.textContent = sending ? 'Sending code…' : 'Send another code';
            status.textContent = seconds > 0
                ? `You can request another code in ${formatRecoveryCountdown(seconds)}.`
                : 'You can request another code now.';
            if (announcement && wasWaiting && seconds === 0) {
                announcement.textContent = 'You can request another code now.';
            }
            wasWaiting = seconds > 0;
        };
        refresh();
        window.setInterval(refresh, 1000);
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('pageshow', () => { sending = false; refresh(); });
        resend.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (sending || remaining() > 0) {
                event.preventDefault();
                refresh();
                return;
            }
            sending = true;
            refresh();
        });
    });
}
