const config = document.getElementById('forecast-config');

if (config) {
    const el = id => document.getElementById(id);
    const button = el('run-forecast');
    const status = el('forecast-status');
    const chart = el('history-chart');
    const daySelect = el('forecast-day-select');
    const dayMs = 86400000;
    let data = null, selectedId = null, selectedDate = null, batchId = null;
    let timer = null, dayTimer = null, controller = null, busy = false, stopped = false, sessionEnded = false, polls = 0;
    let chartDays = [], chartPoint = null, chartGuide = null;
    const products = () => Array.isArray(data?.products) ? data.products.slice(0, 10) : [];
    const selected = () => products().find(item => String(item.id) === String(selectedId));
    const set = (id, value) => { el(id).textContent = value; };
    const isDate = value => {
        if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
        const parsed = new Date(`${value}T12:00:00Z`);
        return Number.isFinite(parsed.getTime()) && parsed.toISOString().slice(0, 10) === value;
    };
    const shift = (value, days) => new Date(Date.parse(`${value}T12:00:00Z`) + days * dayMs).toISOString().slice(0, 10);
    const date = (value, options = { day: 'numeric', month: 'short', year: 'numeric' }) =>
        isDate(value) ? new Intl.DateTimeFormat('en-GB', { ...options, timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`)) : value || '';
    const number = value => (typeof value === 'number' || (typeof value === 'string' && value.trim() !== '')) && Number.isFinite(Number(value)) ? Number(value) : null;
    const quantity = value => Math.max(0, Math.round(value));
    const units = value => `${value} ${value === 1 ? 'unit' : 'units'}`;
    const manilaToday = () => {
        const parts = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
        const value = name => parts.find(part => part.type === name)?.value;
        return `${value('year')}-${value('month')}-${value('day')}`;
    };
    const dayChanged = () => isDate(data?.target_date) && data.target_date !== manilaToday();
    function checkDay() {
        clearTimeout(dayTimer);
        if (stopped) return;
        if (dayChanged()) {
            batchId = null;
            clearTimeout(timer);
            button.disabled = false;
            button.textContent = 'Generate forecasts';
            status.textContent = 'A new day has started. Generate forecasts for today and the next six days.';
            renderDetail();
        }
        const nextMidnight = Date.parse(`${manilaToday()}T00:00:00+08:00`) + dayMs;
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
    function series(product) {
        if (!isDate(data?.target_date) || !isDate(data?.history_end) || shift(data.history_end, 1) !== data.target_date) return [];
        const start = shift(data.history_end, -29);
        const actuals = new Map();
        for (const item of Array.isArray(product.actuals) ? product.actuals : []) {
            const value = number(item?.quantity);
            if (isDate(item?.date) && value !== null && value >= 0) actuals.set(item.date, value);
        }
        const forecasts = new Map();
        if (product.status === 'complete') for (const item of Array.isArray(product.forecasts) ? product.forecasts : []) {
            const value = number(item?.predicted_qty), low = number(item?.lower_bound), high = number(item?.upper_bound);
            if (isDate(item?.date) && value !== null && value >= 0) forecasts.set(item.date, {
                value: quantity(value), low: low !== null && high !== null && low >= 0 && low <= value && high >= value ? Math.floor(low) : null,
                high: low !== null && high !== null && low >= 0 && low <= value && high >= value ? Math.ceil(high) : null,
            });
        }
        const days = [];
        for (let i = 0; i < 37; i++) {
            const key = shift(start, i);
            if (i < 30 && actuals.has(key)) days.push({ date: key, index: i, kind: 'actual', value: actuals.get(key) });
            if (i >= 30 && forecasts.has(key)) days.push({ date: key, index: i, kind: 'forecast', ...forecasts.get(key) });
        }
        return days;
    }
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
            add(name, 'span', 'mt-1 block break-words text-xs text-slate-600', `${product.sku || 'No SKU'} · ${units(number(product.units_sold_30d) ?? 0)} sold`);
            const today = series(product).find(day => day.index === 30);
            const estimate = today ? `≈${quantity(today.value)}` : product.status === 'unavailable' ? 'Unavailable' : 'Preparing';
            add(row, 'span', 'shrink-0 text-sm font-semibold tabular-nums text-teal-900', estimate);
            list.appendChild(li);
        });
        if (!matches.length) add(list, 'li', 'px-3 py-6 text-sm text-slate-600', all.length ? 'No top sellers match. Try another name or SKU.' : 'No eligible recent sellers.');
        set('forecast-list-footer', query ? `${matches.length} of ${all.length} recent top sellers match · Original ranking kept` : `${all.length} eligible recent top ${all.length === 1 ? 'seller' : 'sellers'} · Physical stock only`);
        if (focusedId) [...list.querySelectorAll('[data-product-id]')].find(row => row.dataset.productId === focusedId)?.focus({ preventScroll: true });
    }
    function inspectDay(index) {
        if (!chartDays.length) return;
        const day = chartDays[Math.max(0, Math.min(chartDays.length - 1, index))];
        selectedDate = day.date;
        daySelect.value = day.date;
        const prefix = day.kind === 'forecast' ? day.index === 30 ? 'Today · ' : day.index === 31 ? 'Tomorrow · ' : 'Estimate · ' : 'Actual · ';
        const label = date(day.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
        set('forecast-target-label', `${dayChanged() ? 'Previous forecast · ' : prefix}${label}`);
        set('tomorrow-forecast', day.kind === 'forecast' ? `≈${quantity(day.value)} units expected` : `${units(day.value)} sold`);
        set('tomorrow-range', day.kind === 'forecast' ? day.low !== null ? `Possible sales range: ${Math.floor(day.low)}–${Math.ceil(day.high)} units` : 'Range unavailable' : 'Completed day · recorded sales');
        set('chart-day', `${label} · ${day.kind === 'forecast' ? 'estimated' : 'actual'} ${units(day.value)}`);
        if (chartGuide && chartPoint) {
            const x = chart.dataset.left * 1 + day.index * chart.dataset.step;
            const y = chart.dataset.bottom * 1 - day.value / (chart.dataset.ceiling * 1) * chart.dataset.height;
            chartGuide.setAttribute('x1', x);
            chartGuide.setAttribute('x2', x);
            chartPoint.setAttribute('cx', x);
            chartPoint.setAttribute('cy', y);
            chartPoint.setAttribute('stroke', day.kind === 'actual' ? '#475569' : '#047857');
        }
    }
    function renderChart(days) {
        const width = Math.max(1, Math.round(el('forecast-chart-wrap').getBoundingClientRect().width || 600));
        const compact = width < 480, height = compact ? 290 : 320;
        const left = compact ? 48 : 60, right = width - 12, top = 32, bottom = height - 54;
        const step = (right - left) / 36;
        const maximum = Math.max(4, ...days.map(day => Math.max(day.value, day.high ?? day.value)));
        const ceiling = Math.ceil(maximum * 1.1 / 4) * 4;
        const x = day => left + day.index * step;
        const y = value => bottom - value / ceiling * (bottom - top);
        const boundary = left + 29.5 * step;
        chart.setAttribute('viewBox', `0 0 ${width} ${height}`);
        chart.dataset.left = String(left);
        chart.dataset.step = String(step);
        chart.dataset.bottom = String(bottom);
        chart.dataset.ceiling = String(ceiling);
        chart.dataset.height = String(bottom - top);
        chart.replaceChildren();
        svg('title', { id: 'history-chart-title' }, `${selected()?.name || 'Product'} — actual sales and seven-day forecast`);
        svg('desc', { id: 'history-chart-desc' }, 'Solid line: recorded sales through yesterday. Dashed line: estimates from today for seven days. The divider marks the future period; darker shaded bands show available model ranges. Use arrow keys or the day selector to inspect values; the table lists every available point.');
        svg('rect', { x: left, y: top, width: right - left, height: bottom - top, fill: '#f8fafc', stroke: '#e2e8f0' });
        svg('rect', { x: boundary, y: top, width: right - boundary, height: bottom - top, fill: '#f0fdfa' });
        for (let tick = 0; tick <= 4; tick++) {
            const value = ceiling * tick / 4, yy = y(value);
            svg('line', { x1: left, x2: right, y1: yy, y2: yy, stroke: '#cbd5e1', 'stroke-opacity': .7 });
            svg('text', { x: left - 7, y: yy + 4, 'text-anchor': 'end', fill: '#475569', 'font-size': 11 }, String(value));
        }
        svg('text', { x: left, y: 19, fill: '#334155', 'font-size': 11 }, compact ? 'Actual sales' : 'Actual sales · 30 complete days');
        svg('text', { x: boundary + 4, y: 19, fill: '#065f46', 'font-size': 11 }, 'Today');
        const tickIndexes = compact ? (right - left < 240 ? [0, 18, 36] : [0, 12, 24, 36]) : [0, 9, 18, 27, 30, 36];
        for (const index of tickIndexes) {
            const key = shift(shift(data.history_end, -29), index);
            const xx = left + index * step;
            svg('line', { x1: xx, x2: xx, y1: bottom, y2: bottom + 4, stroke: '#64748b' });
            svg('text', { x: xx, y: bottom + 19, 'text-anchor': index === 0 ? 'start' : index === 36 ? 'end' : 'middle', fill: '#475569', 'font-size': 11, 'data-date-tick': '' }, date(key, { day: 'numeric', month: 'short' }));
        }
        svg('text', { x: 14, y: (top + bottom) / 2, transform: `rotate(-90 14 ${(top + bottom) / 2})`, 'text-anchor': 'middle', fill: '#475569', 'font-size': 11 }, 'Quantity (units / day)');
        svg('text', { x: (left + right) / 2, y: height - 5, 'text-anchor': 'middle', fill: '#475569', 'font-size': 11 }, 'Date · Manila');
        if (!days.length) svg('text', { x: (left + right) / 2, y: (top + bottom) / 2, 'text-anchor': 'middle', fill: '#475569', 'font-size': 13 }, 'Daily sales data is unavailable.');
        const forecast = days.filter(day => day.kind === 'forecast');
        const rangeRuns = [];
        let run = [];
        for (const day of forecast) {
            if (day.low !== null && (!run.length || day.index === run.at(-1).index + 1)) run.push(day);
            else {
                if (run.length > 1) rangeRuns.push(run);
                run = day.low !== null ? [day] : [];
            }
        }
        if (run.length > 1) rangeRuns.push(run);
        rangeRuns.forEach(points => svg('polygon', {
            points: [...points.map(day => `${x(day)},${y(day.high)}`), ...points.slice().reverse().map(day => `${x(day)},${y(day.low)}`)].join(' '),
            fill: '#047857', 'fill-opacity': .17, 'data-range-band': '',
        }));
        for (const kind of ['actual', 'forecast']) {
            const items = days.filter(day => day.kind === kind);
            let segment = [];
            const drawSegment = () => {
                if (segment.length > 1) svg('polyline', {
                    points: segment.map(day => `${x(day)},${y(day.value)}`).join(' '), fill: 'none',
                    stroke: kind === 'actual' ? '#475569' : '#047857', 'stroke-width': kind === 'actual' ? 2 : 2.5,
                    ...(kind === 'forecast' ? { 'stroke-dasharray': '5 4' } : {}), 'data-series': kind,
                });
            };
            items.forEach(day => {
                if (segment.length && day.index !== segment.at(-1).index + 1) { drawSegment(); segment = []; }
                segment.push(day);
            });
            drawSegment();
            items.forEach(day => svg('circle', {
                cx: x(day), cy: y(day.value), r: kind === 'actual' ? (compact ? 1.7 : 2.3) : 3.5,
                fill: kind === 'actual' ? '#475569' : '#fff', stroke: kind === 'forecast' ? '#047857' : 'none',
                'stroke-width': 2, 'data-point-date': day.date,
            }));
        }
        svg('line', { x1: boundary, x2: boundary, y1: top, y2: bottom, stroke: '#64748b', 'stroke-dasharray': '3 4', 'data-forecast-divider': '' });
        chartGuide = svg('line', { x1: left, x2: left, y1: top, y2: bottom, stroke: '#64748b', 'stroke-opacity': .45 });
        chartPoint = svg('circle', { cx: left, cy: bottom, r: 6, fill: '#fff', stroke: '#047857', 'stroke-width': 2.5 });
        svg('rect', { x: left, y: top, width: right - left, height: bottom - top, fill: 'transparent', 'data-chart-hit': '' });
        el('range-legend').classList.toggle('hidden', !forecast.some(day => day.low !== null));
        el('range-legend').classList.toggle('inline-flex', forecast.some(day => day.low !== null));
    }
    function renderDetail() {
        const product = selected();
        el('forecast-detail').classList.toggle('hidden', !product);
        if (!product) return;
        set('selected-product', product.name || 'Unnamed product');
        set('selected-sku', product.sku || 'No SKU');
        set('selected-rank', `#${products().findIndex(item => String(item.id) === String(product.id)) + 1} recent seller`);
        const days = series(product);
        chartDays = days;
        const actual = days.filter(day => day.kind === 'actual');
        const forecast = days.filter(day => day.kind === 'forecast');
        const total = actual.reduce((sum, day) => sum + day.value, 0);
        set('history-summary', `${units(total)} sold · ${actual.filter(day => day.value > 0).length} of ${actual.length} days with sales`);
        const sameYear = data?.target_date?.slice(0, 4) === data?.forecast_end_date?.slice(0, 4);
        set('forecast-window', data?.target_date && data?.forecast_end_date ? `Next 7 days · ${date(data.target_date, { day: 'numeric', month: 'short', ...(sameYear ? {} : { year: 'numeric' }) })}–${date(data.forecast_end_date)}` : 'Next 7 days');
        set('history-note', dayChanged() ? 'These estimates are from a previous day. Generate forecasts for the current seven-day period.' : `Actual sales end ${date(data.history_end)}. Today is a full-day estimate; completed sales through yesterday are shown as actuals.`);
        const body = el('daily-table-body');
        body.replaceChildren();
        daySelect.replaceChildren();
        const actualGroup = document.createElement('optgroup'), forecastGroup = document.createElement('optgroup');
        actualGroup.label = 'Completed actual sales';
        forecastGroup.label = 'Next seven days · estimates';
        days.forEach(day => {
            const option = document.createElement('option');
            option.value = day.date;
            option.textContent = `${day.index === 30 ? 'Today · ' : day.index === 31 ? 'Tomorrow · ' : ''}${date(day.date, { weekday: 'short', day: 'numeric', month: 'short' })}`;
            (day.kind === 'actual' ? actualGroup : forecastGroup).appendChild(option);
            const row = body.insertRow();
            if (day.kind === 'forecast') row.className = 'bg-teal-50/50';
            add(row, 'th', 'text-left', date(day.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })).scope = 'row';
            add(row, 'td', '', day.kind === 'actual' ? 'Actual' : 'Estimate');
            add(row, 'td', 'numeric-cell tabular-nums', String(day.kind === 'actual' ? day.value : quantity(day.value)));
            add(row, 'td', 'numeric-cell tabular-nums', day.kind === 'actual' ? '—' : day.low !== null ? `${Math.floor(day.low)}–${Math.ceil(day.high)}` : 'Range unavailable');
        });
        if (actualGroup.children.length) daySelect.appendChild(actualGroup);
        if (forecastGroup.children.length) daySelect.appendChild(forecastGroup);
        renderChart(days);
        if (days.length) {
            const index = Math.max(0, days.findIndex(day => day.date === selectedDate));
            inspectDay(selectedDate && days[index]?.date === selectedDate ? index : Math.max(0, days.findIndex(day => day.kind === 'forecast')));
            if (!forecast.length && product.status === 'unavailable') {
                set('forecast-target-label', `Today · ${date(data.target_date, { weekday: 'short', day: 'numeric', month: 'short' })}`);
                set('tomorrow-forecast', 'Estimate unavailable');
                set('tomorrow-range', 'Range unavailable');
            } else if (!forecast.length && product.status !== 'complete') {
                set('forecast-target-label', `Today · ${date(data.target_date, { weekday: 'short', day: 'numeric', month: 'short' })}`);
                set('tomorrow-forecast', 'Preparing estimate…');
                set('tomorrow-range', 'Range unavailable');
            } else if (!forecast.length) {
                set('forecast-target-label', `Today · ${date(data.target_date, { weekday: 'short', day: 'numeric', month: 'short' })}`);
                set('tomorrow-forecast', 'Estimate unavailable');
                set('tomorrow-range', 'Range unavailable');
            }
        } else {
            set('forecast-target-label', '');
            set('tomorrow-forecast', product.status === 'unavailable' ? 'Estimate unavailable' : 'Preparing estimate…');
            set('tomorrow-range', 'Range unavailable');
            set('chart-day', 'Daily sales history is unavailable.');
        }
    }
    function render() {
        const items = products();
        const complete = items.filter(item => item.status === 'complete').length;
        const unavailable = items.filter(item => item.status === 'unavailable').length;
        status.textContent = !items.length
            ? data.status === 'complete' ? 'No eligible recent sellers were found.' : 'Finding eligible recent sellers…'
            : data.status === 'complete'
                ? `${complete} ${complete === 1 ? 'forecast' : 'forecasts'} ready${unavailable ? ` · ${unavailable} unavailable` : ''}.`
                : `Preparing ${items.length} recent top ${items.length === 1 ? 'seller' : 'sellers'} · ${complete} ready${unavailable ? ` · ${unavailable} unavailable` : ''}.`;
        el('forecast-results').classList.toggle('hidden', !items.length && data.status !== 'complete');
        if (isDate(data.history_end)) set('forecast-period', `${date(shift(data.history_end, -29))}–${date(data.history_end)} · Ranked by units sold`);
        if (!items.some(item => String(item.id) === String(selectedId))) {
            selectedId = items[0]?.id ?? null;
            selectedDate = null;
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
        if (stopped || !batchId || data?.status === 'complete' || dayChanged()) return;
        if (document.hidden || !navigator.onLine) {
            status.textContent = navigator.onLine ? 'Preparation paused while this tab is hidden.' : 'Offline. Preparation will resume when you reconnect.';
            return;
        }
        timer = setTimeout(poll, 3000);
    }
    async function poll() {
        if (busy || stopped || !batchId || document.hidden || !navigator.onLine || dayChanged()) return;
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
            if (batchId && data?.status !== 'complete' && !dayChanged()) polls = 0;
            else {
                data = await request(config.dataset.url, { method: 'POST', body: '{}' });
                if (!data.batch_id) throw new Error('Forecasting is currently unavailable.');
                batchId = data.batch_id;
                selectedId = null;
                selectedDate = null;
                el('forecast-product-search').value = '';
                polls = 0;
                render();
            }
            if (dayChanged()) checkDay();
            else if (data.status !== 'complete') {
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
        selectedDate = null;
        renderList();
        renderDetail();
        el('product-list').querySelector(`[data-product-id="${CSS.escape(String(selectedId))}"]`)?.focus({ preventScroll: true });
    });
    el('forecast-product-search').addEventListener('input', renderList);
    daySelect.addEventListener('change', () => inspectDay(chartDays.findIndex(day => day.date === daySelect.value)));
    chart.addEventListener('pointermove', event => {
        if (event.pointerType === 'touch' || !event.target.closest('[data-chart-hit]')) return;
        const box = chart.getBoundingClientRect();
        const x = (event.clientX - box.left) / box.width * Number(chart.viewBox.baseVal.width);
        const index = Math.round((x - Number(chart.dataset.left)) / Number(chart.dataset.step));
        const nearest = chartDays.reduce((best, day, i) => Math.abs(day.index - index) < Math.abs(chartDays[best]?.index - index) ? i : best, 0);
        inspectDay(nearest);
    });
    chart.addEventListener('keydown', event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key) || !chartDays.length) return;
        event.preventDefault();
        const current = chartDays.findIndex(day => day.date === selectedDate);
        inspectDay(event.key === 'Home' ? 0 : event.key === 'End' ? chartDays.length - 1 : Math.max(0, Math.min(chartDays.length - 1, current + (event.key === 'ArrowRight' ? 1 : -1))));
    });
    if ('ResizeObserver' in window) new ResizeObserver(() => { if (selected()) renderChart(chartDays); if (selectedDate) inspectDay(chartDays.findIndex(day => day.date === selectedDate)); }).observe(el('forecast-chart-wrap'));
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
