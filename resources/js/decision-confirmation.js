let pending = null;

function confirmationDialog() {
    let dialog = document.getElementById('decision-confirmation');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = 'decision-confirmation';
    dialog.className = 'decision-confirmation';
    dialog.setAttribute('aria-labelledby', 'decision-confirmation-title');
    dialog.setAttribute('aria-describedby', 'decision-confirmation-message');
    dialog.innerHTML = `<div class="p-5 sm:p-6">
        <h2 id="decision-confirmation-title" class="text-xl font-semibold text-slate-900"></h2>
        <p id="decision-confirmation-message" class="mt-3 whitespace-pre-line text-base leading-6 text-slate-700"></p>
        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <button type="button" data-decision="no" class="btn-secondary" autofocus>No, go back</button>
            <button type="button" data-decision="yes" class="btn-primary">Yes, finalize</button>
        </div>
    </div>`;
    document.body.append(dialog);
    dialog.querySelector('[data-decision="no"]').addEventListener('click', () => dialog.close('no'));
    dialog.querySelector('[data-decision="yes"]').addEventListener('click', () => dialog.close('yes'));
    dialog.addEventListener('cancel', event => { event.preventDefault(); dialog.close('no'); });
    dialog.addEventListener('close', () => {
        const current = pending;
        pending = null;
        current?.resolve(dialog.returnValue === 'yes');
        if (current?.opener?.isConnected) current.opener.focus();
    });
    return dialog;
}

export function confirmDecision({ title = 'Finalize this decision?', message = 'Check the details before continuing.' } = {}) {
    if (pending) return Promise.resolve(false);
    const dialog = confirmationDialog();
    dialog.querySelector('#decision-confirmation-title').textContent = title;
    dialog.querySelector('#decision-confirmation-message').textContent = message;
    dialog.returnValue = '';
    return new Promise(resolve => {
        pending = { resolve, opener: document.activeElement };
        dialog.showModal();
        dialog.querySelector('[data-decision="no"]').focus();
    });
}

export function installDecisionConfirmations() {
    if (document.documentElement.dataset.confirmationsInstalled) return;
    document.documentElement.dataset.confirmationsInstalled = 'true';
    const approved = new WeakSet();
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirmTitle || event.defaultPrevented) return;
        if (form.dataset.confirmEnabled === 'false') return;
        if (approved.has(form)) { approved.delete(form); return; }
        event.preventDefault();
        const submitter = event.submitter;
        const fields = [];
        for (const name of ['decision', 'manufacturer_status', 'status', 'movement_type', 'quantity', 'refund_amount', 'amount_paid', 'replacement_product_id']) {
            const control = form.elements.namedItem(name);
            if (!(control instanceof HTMLInputElement || control instanceof HTMLSelectElement) || control.disabled || control.value === '') continue;
            const label = control.labels?.[0]?.textContent.replace(/\s+/g, ' ').replace('*', '').trim() || name.replaceAll('_', ' ');
            let value = control instanceof HTMLSelectElement ? control.selectedOptions[0]?.textContent.trim() : control.value;
            if (control instanceof HTMLInputElement && control.list) value = [...control.list.options].find(option => option.value === control.value)?.label || value;
            if (['refund_amount', 'amount_paid'].includes(name)) value = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(control.value));
            if (name === 'manufacturer_status' && value === 'awaiting_review') value = 'Awaiting manufacturer review';
            fields.push(`${label}: ${value}`);
        }
        const message = [form.dataset.confirmMessage, fields.length ? fields.join('\n') : null].filter(Boolean).join('\n\n');
        const accepted = await confirmDecision({ title: form.dataset.confirmTitle, message });
        if (!accepted || !form.isConnected) return;
        approved.add(form);
        form.requestSubmit(submitter instanceof HTMLElement ? submitter : undefined);
    });
}
