const numericHeadings = new Set([
    'price', 'cost', 'stock', 'amount', 'total', 'total amount', 'quantity', 'qty',
    'items', 'unit price', 'line total', 'subtotal', 'discount', 'revenue', 'refund',
]);

function enhanceFields(root) {
    root.querySelectorAll('[data-input-error]').forEach(error => {
        const controls = error.parentElement?.querySelectorAll('input:not([type="hidden"]), select, textarea') || [];
        if (controls.length !== 1 || !controls[0].id) return;
        const control = controls[0];
        error.id ||= `${control.id}-error`;
        const describedBy = new Set((control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
        describedBy.add(error.id);
        control.setAttribute('aria-describedby', [...describedBy].join(' '));
        control.setAttribute('aria-invalid', 'true');
    });
    root.querySelectorAll('[data-describedby]').forEach(group => {
        group.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach(control => {
            const ids = new Set(`${control.getAttribute('aria-describedby') || ''} ${group.dataset.describedby}`.trim().split(/\s+/));
            control.setAttribute('aria-describedby', [...ids].join(' '));
            if (group.querySelector('.form-error')) control.setAttribute('aria-invalid', 'true');
        });
    });
    root.querySelectorAll('input[required], select[required], textarea[required]').forEach(control => {
        if (control.closest('[data-required-cues="false"]')) return;
        if (control.type === 'hidden' || ['checkbox', 'radio'].includes(control.type)) return;
        const label = control.labels?.[0];
        if (!label || label.querySelector('[data-required-cue]') || /\*|\(required\)/i.test(label.textContent)) return;
        const cue = document.createElement('span');
        cue.dataset.requiredCue = 'true';
        cue.className = 'required-cue';
        cue.setAttribute('aria-hidden', 'true');
        cue.textContent = ' (required)';
        label.append(cue);
    });
}

function enhanceTables(root) {
    root.querySelectorAll('table').forEach(table => {
        const headings = [...(table.tHead?.rows[table.tHead.rows.length - 1]?.cells || [])];
        headings.forEach((heading, index) => {
            if (numericHeadings.has(heading.textContent.trim().toLowerCase())) {
                heading.dataset.numeric = 'true';
                [...table.tBodies].forEach(body => [...body.rows].forEach(row => {
                    if (row.cells.length === headings.length) row.cells[index].dataset.numeric = 'true';
                }));
            }
        });
        if (!table.getAttribute('aria-label') && !table.caption) {
            const heading = table.closest('section')?.querySelector('h2, h3');
            if (heading) table.setAttribute('aria-label', heading.textContent.trim());
        }
    });
}

export function installWorkspaceUx() {
    if (document.documentElement.dataset.workspaceUxInstalled) return;
    document.documentElement.dataset.workspaceUxInstalled = 'true';
    const enhance = () => {
        enhanceFields(document);
        enhanceTables(document);
        document.querySelectorAll('button[aria-label], a[aria-label]').forEach(control => {
            if (!control.title) control.title = control.getAttribute('aria-label');
        });
        document.querySelectorAll('i.fas, i.far, i.fab').forEach(icon => icon.setAttribute('aria-hidden', 'true'));
    };
    enhance();
    let frame = null;
    new MutationObserver(() => {
        if (frame !== null) return;
        frame = requestAnimationFrame(() => { frame = null; enhance(); });
    }).observe(document.body, { childList: true, subtree: true });

    requestAnimationFrame(() => {
        const summary = [...document.querySelectorAll('[data-error-summary]')].find(element => element.getClientRects().length);
        summary?.focus({ preventScroll: false });
    });

    const pending = new Set();
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented
            || !['post', 'put', 'patch', 'delete'].includes(form.method.toLowerCase())
            || (form.target && form.target !== '_self') || form.hasAttribute('data-managed-submission')) return;
        if (pending.has(form)) {
            event.preventDefault();
            return;
        }
        // Alpine, offline checkout, and confirmation handlers own prevented submits.
        queueMicrotask(() => {
            if (event.defaultPrevented) return;
            pending.add(form);
            form.dataset.submitting = 'true';
            form.setAttribute('aria-busy', 'true');
            event.submitter?.setAttribute('aria-busy', 'true');
            const status = document.createElement('p');
            status.dataset.submissionStatus = 'true';
            status.className = 'submission-status';
            status.setAttribute('role', 'status');
            status.textContent = 'Submitting. Please wait...';
            form.append(status);
        });
    });
    window.addEventListener('pageshow', () => {
        pending.forEach(form => {
            delete form.dataset.submitting;
            form.removeAttribute('aria-busy');
            form.querySelectorAll('[aria-busy]').forEach(control => control.removeAttribute('aria-busy'));
            form.querySelector('[data-submission-status]')?.remove();
        });
        pending.clear();
    });
}
