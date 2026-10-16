const config = document.getElementById('forecast-config');

if (config) {
    const el = id => document.getElementById(id);
    const button = el('run-forecast');
    const status = el('forecast-status');
    const chart = el('history-chart');
    let data = null, selectedId = null, batchId = null, timer = null, dayTimer = null, controller = null;
    let busy = false, stopped = false, sessionEnded = false, polls = 0, highlighted = -1;
    const products = () => Array.isArray(data?.products) ? data.products.slice(0, 10) : [];
    const selected = () => products().find(item => String(item.id) === String(selectedId));
    const set = (id, value) => { el(id).textContent = value; };
    const date = (value, options = { day: 'numeric', month: 'short', year: 'numeric' }) =>
        /^\d{4}-\d{2}-\d{2}$/.test(String(value))
            ? new Intl.DateTimeFormat('en-GB', { ...options, timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`))
            : value || '';
    const qty = value => Number.isFinite(Number(value)) ? Number(value) : 0;
    const units = value => `${value} ${value === 1 ? 'unit' : 'units'}`;
    const manilaToday = () => {
        const parts = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
        const value = name => parts.find(part => part.type === name)?.value;
        return `${value('year')}-${value('month')}-${value('day')}`;
    };
    const manilaTomorrow = () => new Date(Date.parse(`${manilaToday()}T00:00:00Z`) + 86400000).toISOString().slice(0, 10);
    const dayChanged = () => data?.target_date && data.target_date !== manilaTomorrow();
    function checkDay() {
        clearTimeout(dayTimer);
        if (stopped) return;
        if (dayChanged()) {
            batchId = null;
            button.disabled = false;
            button.textContent = 'Generate forecasts';
            status.textContent = 'A new day has started. Generate forecasts for tomorrow.';
            if (selected()) set('forecast-target-label', `Estimate · ${date(data.target_date, { weekday: 'short', day: 'numeric', month: 'short' })}`);
        }
        const nextMidnight = Date.parse(`${manilaToday()}T00:00:00+08:00`) + 86400000;
        dayTimer = setTimeout(checkDay, Math.max(1000, nextMidnight - Date.now() + 50));
    }
    const add = (parent, tag, className, text) => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        parent.appendChild(node);
        return node;
    };
    const svg = (tag, attrs, text = null) => {
        const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
        for (const [key, value] of Object.entries(attrs)) node.setAttribute(key, value);
        if (text !== null) node.textContent = text;
        chart.appendChild(node);
        return node;
    };
    const clearError = () => el('forecast-error').classList.add('hidden');
    const fail = message => {
        el('forecast-error').textContent = message;
        el('forecast-error').classList.remove('hidden');
    };
    function renderList() {
        const list = el('product-list');
        const focusedId = list.contains(document.activeElement) ? document.activeElement.closest('[data-product-id]')?.dataset.productId : null;
        list.replaceChildren();
        const all = products();
        const query = el('forecast-product-search').value.trim().toLocaleLowerCase();
        const matches = all.map((product, rank) => ({ product, rank }))
            .filter(({ product }) => `${product.name || ''} ${product.sku || ''}`.toLocaleLowerCase().includes(query));
        matches.forEach(({ product, rank }) => {
            const li = document.createElement('li');
            const row = add(li, 'button', 'flex min-h-16 w-full items-center justify-between gap-3 px-3 py-3 text-left hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-teal-700', '');
            row.type = 'button';
            row.dataset.productId = String(product.id);
            row.setAttribute('aria-pressed', String(String(product.id) === String(selectedId)));
            if (String(product.id) === String(selectedId)) row.classList.add('bg-teal-50');
            const name = add(row, 'span', 'min-w-0', '');
            add(name, 'span', 'block break-words font-medium text-slate-900', `${rank + 1}. ${product.name || 'Unnamed product'}`);
            add(name, 'span', 'mt-1 block break-words text-xs text-slate-600', `${product.sku || 'No SKU'} · ${units(qty(product.units_sold_30d))} sold`);
            const estimate = product.status === 'complete' && product.forecast?.date === data.target_date
                ? `≈${Math.round(qty(product.forecast.predicted_qty))}`
                : product.status === 'unavailable' ? 'Unavailable' : 'Preparing';
            add(row, 'span', 'shrink-0 text-sm font-semibold tabular-nums text-teal-900', estimate);
            list.appendChild(li);
        });
        if (!matches.length) add(list, 'li', 'px-3 py-6 text-sm text-slate-600', all.length ? 'No top sellers match. Try another name or SKU.' : 'No eligible recent sellers.');
        set('forecast-list-footer', query ? `${matches.length} of ${all.length} recent top sellers match · Original ranking kept` : `${all.length} eligible recent top ${all.length === 1 ? 'seller' : 'sellers'} · Physical stock only`);
        if (focusedId) [...list.querySelectorAll('[data-product-id]')].find(row => row.dataset.productId === focusedId)?.focus({ preventScroll: true });
    }
    function inspectDay(index) {
        const days = selected()?.actuals || [];
        if (!days.length) return;
        highlighted = Math.max(0, Math.min(days.length - 1, index));
        const day = days[highlighted];
        set('chart-day', `${date(day.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })} · ${units(qty(day.quantity))} sold`);
        chart.querySelectorAll('[data-day]').forEach(node => node.setAttribute('fill', Number(node.dataset.day) === highlighted ? '#115e59' : '#0d9488'));
    }
    function renderHistory(product) {
        const days = Array.isArray(product.actuals) ? product.actuals.slice(-30) : [];
        const total = days.reduce((sum, day) => sum + qty(day.quantity), 0);
        set('history-summary', `${units(total)} sold · ${days.filter(day => qty(day.quantity) > 0).length} of ${days.length} days with sales`);
        set('history-note', data.history_end ? `Actuals end on ${date(data.history_end)}. Today’s incomplete sales are excluded; tomorrow’s estimate is separate.` : 'Only complete days of recorded sales are shown.');
        const body = el('daily-table-body');
        body.replaceChildren();
        days.forEach(day => {
            const row = body.insertRow();
            add(row, 'th', 'text-left', date(day.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })).scope = 'row';
            add(row, 'td', 'numeric-cell tabular-nums', String(qty(day.quantity)));
        });
        chart.replaceChildren();
        svg('title', { id: 'history-chart-title' }, `${product.name || 'Product'} — actual daily sales`);
        svg('desc', { id: 'history-chart-desc' }, `${units(total)} sold in ${days.length} complete days. Use arrow keys to inspect daily quantities, or open the daily sales table.`);
        if (!days.length) {
            svg('text', { x: 300, y: 110, 'text-anchor': 'middle', fill: '#475569', 'font-size': 14 }, 'Daily sales history is unavailable.');
            set('chart-day', 'Daily sales history is unavailable.');
            return;
        }
        const left = 40, width = 546, top = 16, height = 170;
        const step = Math.max(1, Math.ceil(Math.max(4, ...days.map(day => qty(day.quantity))) / 4));
        for (let tick = 0; tick <= 4; tick++) {
            const y = top + height - tick * height / 4;
            svg('line', { x1: left, x2: 586, y1: y, y2: y, stroke: '#cbd5e1' });
            svg('text', { x: left - 8, y: y + 4, 'text-anchor': 'end', fill: '#475569', 'font-size': 11 }, String(tick * step));
        }
        days.forEach((day, index) => {
            const slot = width / days.length;
            const amount = qty(day.quantity);
            const barHeight = amount / (step * 4) * height;
            const bar = svg('rect', { x: left + index * slot + slot * .18, y: top + height - barHeight, width: slot * .64, height: Math.max(1, barHeight), rx: 2, fill: '#0d9488', 'data-day': index });
            bar.appendChild(document.createElementNS('http://www.w3.org/2000/svg', 'title')).textContent = `${date(day.date)}: ${units(amount)}`;
            if ([0, Math.floor((days.length - 1) / 2), days.length - 1].includes(index))
                svg('text', { x: left + (index + .5) * slot, y: 209, 'text-anchor': 'middle', fill: '#475569', 'font-size': 11 }, date(day.date, { day: 'numeric', month: 'short' }));
        });
        if (highlighted >= 0) inspectDay(highlighted);
        else set('chart-day', 'Use arrow keys or point at the chart to inspect a day.');
    }
    function renderDetail() {
        const product = selected();
        el('forecast-detail').classList.toggle('hidden', !product);
        if (!product) return;
        set('selected-product', product.name || 'Unnamed product');
        set('selected-sku', product.sku || 'No SKU');
        set('selected-rank', `#${products().findIndex(item => String(item.id) === String(product.id)) + 1} recent seller`);
        set('forecast-target-label', `${dayChanged() ? 'Estimate' : 'Tomorrow'} · ${date(data.target_date, { weekday: 'short', day: 'numeric', month: 'short' })}`);
        const forecast = product.status === 'complete' && product.forecast?.date === data.target_date ? product.forecast : null;
        set('tomorrow-forecast', forecast ? `≈${Math.round(qty(forecast.predicted_qty))} units expected` : product.status === 'unavailable' ? 'Estimate unavailable' : 'Preparing estimate…');
        const bounded = forecast && forecast.lower_bound != null && forecast.upper_bound != null
            && Number.isFinite(Number(forecast.lower_bound)) && Number.isFinite(Number(forecast.upper_bound));
        set('tomorrow-range', bounded ? `${Math.max(0, Math.floor(Number(forecast.lower_bound)))}–${Math.ceil(Number(forecast.upper_bound))} units` : 'Range unavailable');
        renderHistory(product);
    }
    function render() {
        const items = products();
        const complete = items.filter(item => item.status === 'complete').length;
        const unavailable = items.filter(item => item.status === 'unavailable').length;
        status.textContent = !items.length
            ? data.status === 'complete' ? 'No eligible recent sellers were found.' : 'Finding eligible recent sellers…'
            : data.status === 'complete'
                ? `${complete} ${complete === 1 ? 'estimate' : 'estimates'} ready${unavailable ? ` · ${unavailable} unavailable` : ''}.`
                : `Preparing ${items.length} recent top ${items.length === 1 ? 'seller' : 'sellers'} · ${complete} ready${unavailable ? ` · ${unavailable} unavailable` : ''}.`;
        el('forecast-results').classList.toggle('hidden', !items.length && data.status !== 'complete');
        if (data.history_end) {
            const start = new Date(new Date(`${data.history_end}T12:00:00Z`).getTime() - 29 * 86400000).toISOString().slice(0, 10);
            set('forecast-period', `${date(start)}–${date(data.history_end)} · Ranked by units sold`);
        }
        if (!items.some(item => String(item.id) === String(selectedId))) {
            selectedId = items[0]?.id ?? null;
            highlighted = -1;
        }
        renderList();
        renderDetail();
        checkDay();
    }
    async function request(url, options = {}) {
        controller = new AbortController();
        const timeout = setTimeout(() => controller?.abort(), 15000);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', ...(options.method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' } : {}) },
                signal: controller.signal, ...options,
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok && response.status !== 202) {
                if ([401, 403, 419].includes(response.status)) {
                    stopped = true;
                    sessionEnded = true;
                    throw new Error('Your session ended. Sign in again to generate forecasts.');
                }
                if (response.status === 404) {
                    batchId = null;
                    throw new Error('This forecast batch expired or the sales day changed. Generate forecasts again.');
                }
                if (response.status === 503) batchId = null;
                throw new Error(typeof body.error === 'string' ? body.error : 'Forecasting is currently unavailable.');
            }
            return body;
        } finally {
            clearTimeout(timeout);
            controller = null;
        }
    }
    const statusUrl = () => config.dataset.statusUrl.replace('__BATCH_ID__', encodeURIComponent(batchId));
    function schedule() {
        clearTimeout(timer);
        if (stopped || !batchId || data?.status === 'complete') return;
        if (document.hidden || !navigator.onLine) {
            status.textContent = navigator.onLine ? 'Preparation paused while this tab is hidden.' : 'Offline. Preparation will resume when you reconnect.';
            return;
        }
        timer = setTimeout(poll, 3000);
    }
    async function poll() {
        if (busy || stopped || !batchId || document.hidden || !navigator.onLine) return;
        if (polls >= 400) {
            button.disabled = false;
            button.textContent = 'Generate forecasts';
            status.textContent = 'Preparation is taking longer than expected. Select Generate forecasts to check this batch again.';
            return;
        }
        busy = true;
        try {
            data = await request(statusUrl());
            polls++;
            render();
            if (data.status === 'complete') {
                button.disabled = false;
                button.textContent = 'Generate forecasts';
            }
        } catch (exception) {
            if (!stopped || sessionEnded) {
                fail(exception.message || 'Forecasting is currently unavailable.');
                button.disabled = sessionEnded;
                button.textContent = sessionEnded ? 'Sign in again' : 'Generate forecasts';
                status.textContent = sessionEnded ? 'Your session ended.' : 'Preparation could not be checked. Generate forecasts to retry.';
            }
        } finally {
            busy = false;
            if (data?.status !== 'complete' && el('forecast-error').classList.contains('hidden')) schedule();
        }
    }
    button.addEventListener('click', async () => {
        if (busy || stopped) return;
        busy = true;
        button.disabled = true;
        clearError();
        status.textContent = batchId && data?.status !== 'complete' ? 'Checking your forecast batch…' : 'Finding recent top sellers and preparing forecasts…';
        try {
            if (batchId && data?.status !== 'complete') {
                polls = 0;
            } else {
                data = await request(config.dataset.url, { method: 'POST', body: '{}' });
                if (!data.batch_id) throw new Error('Forecasting is currently unavailable.');
                batchId = data.batch_id;
                selectedId = null;
                el('forecast-product-search').value = '';
                polls = 0;
                render();
            }
            if (data.status !== 'complete') {
                button.textContent = 'Preparing forecasts…';
                schedule();
            } else button.disabled = false;
        } catch (exception) {
            if (!stopped || sessionEnded) {
                fail(exception.message || 'Forecasting is currently unavailable.');
                button.disabled = sessionEnded;
                button.textContent = sessionEnded ? 'Sign in again' : 'Generate forecasts';
                status.textContent = sessionEnded ? 'Your session ended.' : 'Forecasts could not be prepared.';
            }
        } finally { busy = false; }
    });
    el('product-list').addEventListener('click', event => {
        const row = event.target.closest('[data-product-id]');
        if (!row) return;
        selectedId = row.dataset.productId;
        highlighted = -1;
        renderList();
        renderDetail();
        el('product-list').querySelector(`[data-product-id="${CSS.escape(String(selectedId))}"]`)?.focus({ preventScroll: true });
    });
    el('forecast-product-search').addEventListener('input', renderList);
    chart.addEventListener('pointermove', event => {
        const bar = event.target.closest('[data-day]');
        if (bar) inspectDay(Number(bar.dataset.day));
    });
    chart.addEventListener('keydown', event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const count = selected()?.actuals?.length || 0;
        if (!count) return;
        inspectDay(event.key === 'Home' ? 0 : event.key === 'End' ? count - 1 : highlighted < 0 ? 0 : highlighted + (event.key === 'ArrowRight' ? 1 : -1));
    });
    const resume = () => {
        if (!document.hidden) checkDay();
        if (batchId && data?.status !== 'complete' && !busy && !stopped) schedule();
    };
    document.addEventListener('visibilitychange', resume);
    window.addEventListener('online', resume);
    window.addEventListener('pagehide', () => {
        stopped = true;
        clearTimeout(timer);
        clearTimeout(dayTimer);
        controller?.abort();
    }, { once: true });
}
