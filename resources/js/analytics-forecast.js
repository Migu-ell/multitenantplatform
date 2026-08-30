const initializeAnalyticsForecast = () => {
    'use strict';

    const root = document.getElementById('analytics-page');

    if (!root || root.dataset.forecastEnabled !== 'true') {
        return;
    }

    const forecastUrl = root.dataset.forecastUrl || '';
    const productButtons = Array.from(root.querySelectorAll('.product-item'));
    const productSearch = document.getElementById('product-search');
    const productMatchCount = document.getElementById('product-match-count');
    const productNoMatches = document.getElementById('product-no-matches');
    const selectedProduct = document.getElementById('selected-product');
    const runButton = document.getElementById('run-forecast');
    const runButtonLabel = document.getElementById('run-forecast-label');
    const retryButton = document.getElementById('retry-forecast');
    const loadingState = document.getElementById('forecast-loading');
    const errorState = document.getElementById('forecast-error');
    const errorMessage = document.getElementById('forecast-error-message');
    const emptyState = document.getElementById('forecast-empty');
    const resultsState = document.getElementById('forecast-results');
    const resultHeading = document.getElementById('forecast-results-heading');
    const resultGeneratedAt = document.getElementById('forecast-generated-at');
    const resultStatus = document.getElementById('forecast-result-status');
    const staleState = document.getElementById('forecast-stale');
    const staleMessage = document.getElementById('forecast-stale-message');
    const forecastTable = document.getElementById('forecast-table');
    const chartCanvas = document.getElementById('forecast-chart');
    const chartUnavailable = document.getElementById('forecast-chart-unavailable');

    if (
        forecastUrl === '' ||
        productButtons.length === 0 ||
        !productSearch ||
        !productMatchCount ||
        !productNoMatches ||
        !selectedProduct ||
        !runButton ||
        !runButtonLabel ||
        !retryButton ||
        !loadingState ||
        !errorState ||
        !errorMessage ||
        !emptyState ||
        !resultsState ||
        !resultHeading ||
        !resultGeneratedAt ||
        !resultStatus ||
        !staleState ||
        !staleMessage ||
        !forecastTable ||
        !chartCanvas ||
        !chartUnavailable
    ) {
        return;
    }

    const state = {
        selectedProductId: null,
        selectedProductLabel: '',
        resultProductId: null,
        resultProductLabel: '',
        hasResult: false,
        isLoading: false,
        requestNumber: 0,
        requestController: null,
        chart: null,
        chartRequestNumber: 0,
    };

    const toFiniteNumber = (value) => {
        if (value === null || value === '' || typeof value === 'boolean') {
            return null;
        }

        const number = Number(value);

        return Number.isFinite(number) ? number : null;
    };

    const roundUnits = (value) => Math.max(0, Math.round(value));
    const formatModelName = (model) =>
        model === 'sarima' ? 'SARIMA' : 'Prophet';

    const setLoading = (isLoading) => {
        state.isLoading = isLoading;
        loadingState.hidden = !isLoading;
        runButton.disabled = isLoading || !state.selectedProductId;
        runButton.setAttribute('aria-busy', isLoading ? 'true' : 'false');
        runButtonLabel.textContent = isLoading
            ? 'Generating forecast...'
            : 'Generate forecast';
    };

    const clearError = () => {
        errorState.hidden = true;
        errorMessage.textContent = '';
    };

    const showError = (message) => {
        errorMessage.textContent = message;
        errorState.hidden = false;
        retryButton.hidden = !state.selectedProductId;
    };

    const clearStale = () => {
        staleState.hidden = true;
        staleMessage.textContent = '';
        resultStatus.textContent = 'Current result';
        resultStatus.className = 'status-badge status-success self-start';
    };

    const markStale = (message) => {
        if (!state.hasResult) {
            return;
        }

        staleMessage.textContent = message;
        staleState.hidden = false;
        resultStatus.textContent = 'Previous result';
        resultStatus.className = 'status-badge status-warning self-start';
    };

    const cancelActiveRequest = () => {
        if (!state.requestController) {
            return;
        }

        state.requestController.abort();
        state.requestController = null;
        state.requestNumber += 1;
        setLoading(false);
    };

    const updateSelection = (button) => {
        const productId = button.dataset.productId || '';
        const productLabel =
            button.dataset.productLabel || 'Selected product';

        if (!productId) {
            showError(
                'This product is missing an identifier and cannot be forecast.',
            );
            return;
        }

        const changed = productId !== state.selectedProductId;

        if (changed && state.isLoading) {
            cancelActiveRequest();
        }

        state.selectedProductId = productId;
        state.selectedProductLabel = productLabel;
        selectedProduct.textContent = `Selected product: ${productLabel}`;

        productButtons.forEach((productButton) => {
            const isSelected = productButton.dataset.productId === productId;
            productButton.setAttribute(
                'aria-pressed',
                isSelected ? 'true' : 'false',
            );
            productButton.classList.toggle(
                'service-product-selected',
                isSelected,
            );
        });

        clearError();
        setLoading(false);

        if (state.hasResult && state.resultProductId !== productId) {
            markStale(
                `Showing the most recent forecast for ${state.resultProductLabel}. Generate a new forecast for ${productLabel}.`,
            );
        } else if (state.hasResult) {
            clearStale();
        }
    };

    const updateProductFilter = () => {
        const query = productSearch.value.trim().toLocaleLowerCase();
        let visibleCount = 0;

        productButtons.forEach((button) => {
            const label = (
                button.dataset.productLabel || ''
            ).toLocaleLowerCase();
            const row = button.closest('.product-row');
            const matches = query === '' || label.includes(query);

            if (row) {
                row.hidden = !matches;
            }

            if (matches) {
                visibleCount += 1;
            }
        });

        productNoMatches.hidden = visibleCount !== 0;
        productMatchCount.textContent = `${visibleCount} ${
            visibleCount === 1 ? 'product' : 'products'
        } shown`;
    };

    const normalizeForecasts = (forecasts) => {
        if (!Array.isArray(forecasts)) {
            return [];
        }

        return forecasts
            .slice(0, 7)
            .map((point) => {
                if (!point || typeof point !== 'object') {
                    return null;
                }

                const date =
                    typeof point.date === 'string'
                        ? point.date.trim().slice(0, 40)
                        : '';
                const predicted = toFiniteNumber(point.predicted_qty);
                const lower = toFiniteNumber(point.lower_bound);
                const upper = toFiniteNumber(point.upper_bound);

                if (date === '' || predicted === null) {
                    return null;
                }

                return {
                    date,
                    predicted: roundUnits(predicted),
                    lower: lower === null ? null : roundUnits(lower),
                    upper: upper === null ? null : roundUnits(upper),
                };
            })
            .filter(Boolean);
    };

    const normalizeModel = (model, modelName) => {
        if (!model || typeof model !== 'object') {
            throw new Error(
                `${modelName} data is missing from the forecast response.`,
            );
        }

        const mae = toFiniteNumber(model.mae);
        const forecasts = normalizeForecasts(model.forecasts);

        if (mae === null || forecasts.length === 0) {
            throw new Error(`${modelName} returned incomplete forecast data.`);
        }

        return { mae, forecasts };
    };

    const normalizeResponse = (data) => {
        if (!data || typeof data !== 'object' || Array.isArray(data)) {
            throw new Error(
                'The forecasting service returned an invalid response.',
            );
        }

        const prophet = normalizeModel(data.models?.prophet, 'Prophet');
        const sarima = normalizeModel(data.models?.sarima, 'SARIMA');
        const declaredWinner =
            data.winner === 'prophet' || data.winner === 'sarima'
                ? data.winner
                : null;
        const winner =
            declaredWinner ||
            (prophet.mae <= sarima.mae ? 'prophet' : 'sarima');

        return { prophet, sarima, winner };
    };

    const renderForecastTable = (forecasts) => {
        const fragment = document.createDocumentFragment();

        forecasts.forEach((point) => {
            const row = document.createElement('tr');
            const dateCell = document.createElement('td');
            const expectedCell = document.createElement('td');
            const rangeCell = document.createElement('td');

            dateCell.textContent = point.date;
            expectedCell.textContent = String(point.predicted);
            rangeCell.textContent =
                point.lower !== null && point.upper !== null
                    ? `${point.lower} to ${point.upper}`
                    : 'Not available';

            expectedCell.className = 'numeric-cell';
            rangeCell.className = 'numeric-cell';

            row.append(dateCell, expectedCell, rangeCell);
            fragment.append(row);
        });

        forecastTable.replaceChildren(fragment);
    };

    const destroyChart = () => {
        if (state.chart && typeof state.chart.destroy === 'function') {
            state.chart.destroy();
        }

        state.chart = null;
    };

    const cssColor = (property, fallback, opacity = null) => {
        const value = getComputedStyle(document.documentElement)
            .getPropertyValue(property)
            .trim();
        const channels = value || fallback;

        return opacity === null
            ? `rgb(${channels})`
            : `rgb(${channels} / ${opacity})`;
    };

    const renderChart = async (
        winner,
        winnerForecasts,
        otherForecasts,
    ) => {
        const chartRequestNumber = state.chartRequestNumber + 1;
        state.chartRequestNumber = chartRequestNumber;
        destroyChart();

        const otherByDate = new Map(
            otherForecasts.map((point) => [point.date, point.predicted]),
        );
        const labels = winnerForecasts.map((point) => point.date);
        const winnerName = formatModelName(winner);
        const otherName = formatModelName(
            winner === 'prophet' ? 'sarima' : 'prophet',
        );
        const hasBounds = winnerForecasts.some(
            (point) => point.lower !== null && point.upper !== null,
        );
        const reducedMotion =
            window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ??
            false;
        const primary = cssColor(
            '--magjp-color-service-forest-mid',
            '33 80 68',
        );
        const comparison = cssColor(
            '--magjp-color-service-accent-hover',
            '164 68 32',
        );
        const grid = cssColor(
            '--magjp-color-service-line',
            '205 213 208',
        );
        const text = cssColor(
            '--magjp-color-service-muted',
            '82 98 90',
        );
        const datasets = [
            {
                label: `${winnerName} forecast`,
                data: winnerForecasts.map((point) => point.predicted),
                borderColor: primary,
                backgroundColor: cssColor(
                    '--magjp-color-service-forest-mid',
                    '33 80 68',
                    0.12,
                ),
                borderWidth: 2,
                pointRadius: 3,
                pointHoverRadius: 4,
                tension: 0.25,
            },
            {
                label: `${otherName} forecast`,
                data: labels.map((date) => otherByDate.get(date) ?? null),
                borderColor: comparison,
                backgroundColor: cssColor(
                    '--magjp-color-service-accent',
                    '188 81 41',
                    0.08,
                ),
                borderWidth: 2,
                borderDash: [6, 4],
                pointRadius: 2,
                pointHoverRadius: 4,
                tension: 0.25,
            },
        ];

        if (hasBounds) {
            datasets.push(
                {
                    label: `${winnerName} upper range`,
                    data: winnerForecasts.map((point) => point.upper),
                    borderColor: cssColor(
                        '--magjp-color-service-forest-mid',
                        '33 80 68',
                        0.42,
                    ),
                    borderWidth: 1,
                    borderDash: [4, 4],
                    pointRadius: 0,
                    tension: 0.2,
                },
                {
                    label: `${winnerName} lower range`,
                    data: winnerForecasts.map((point) => point.lower),
                    borderColor: cssColor(
                        '--magjp-color-service-forest-mid',
                        '33 80 68',
                        0.42,
                    ),
                    borderWidth: 1,
                    borderDash: [4, 4],
                    pointRadius: 0,
                    tension: 0.2,
                },
            );
        }

        try {
            const ChartConstructor = await window.MAGJP?.loadChart?.();

            if (
                typeof ChartConstructor !== 'function' ||
                chartRequestNumber !== state.chartRequestNumber
            ) {
                if (chartRequestNumber === state.chartRequestNumber) {
                    throw new Error('Chart module unavailable.');
                }

                return;
            }

            chartCanvas.hidden = false;
            chartUnavailable.hidden = true;
            state.chart = new ChartConstructor(
                chartCanvas.getContext('2d'),
                {
                    type: 'line',
                    data: { labels, datasets },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: reducedMotion ? false : { duration: 175 },
                        interaction: {
                            intersect: false,
                            mode: 'index',
                        },
                        plugins: {
                            legend: {
                                position: 'bottom',
                                labels: {
                                    color: text,
                                    padding: 16,
                                    usePointStyle: true,
                                },
                            },
                        },
                        scales: {
                            x: {
                                grid: { display: false },
                                ticks: { color: text },
                                title: {
                                    color: text,
                                    display: true,
                                    text: 'Date',
                                },
                            },
                            y: {
                                beginAtZero: true,
                                grid: { color: grid },
                                ticks: {
                                    color: text,
                                    precision: 0,
                                },
                                title: {
                                    color: text,
                                    display: true,
                                    text: 'Units',
                                },
                            },
                        },
                    },
                },
            );
        } catch (error) {
            if (chartRequestNumber !== state.chartRequestNumber) {
                return;
            }

            destroyChart();
            chartCanvas.hidden = true;
            chartUnavailable.hidden = false;
        }
    };

    const renderResults = (data, productId, productLabel) => {
        const winnerModel = data[data.winner];
        const otherModel =
            data[data.winner === 'prophet' ? 'sarima' : 'prophet'];
        const winnerName = formatModelName(data.winner);
        const otherName = formatModelName(
            data.winner === 'prophet' ? 'sarima' : 'prophet',
        );
        const tomorrow = winnerModel.forecasts[0];
        const totalUnits = winnerModel.forecasts.reduce(
            (total, point) => total + point.predicted,
            0,
        );
        const peak = winnerModel.forecasts.reduce((currentPeak, point) =>
            point.predicted > currentPeak.predicted ? point : currentPeak,
        );
        const generatedAt = new Intl.DateTimeFormat(undefined, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(new Date());

        state.resultProductId = productId;
        state.resultProductLabel = productLabel;
        state.hasResult = true;

        resultHeading.textContent = `Forecast for ${productLabel}`;
        resultGeneratedAt.textContent = `Generated ${generatedAt}`;
        document.getElementById('tomorrow-forecast').textContent =
            `${tomorrow.predicted} units`;
        document.getElementById('tomorrow-range').textContent =
            tomorrow.lower !== null && tomorrow.upper !== null
                ? `Prediction range: ${tomorrow.lower} to ${tomorrow.upper} units`
                : 'Prediction range is not available for this date.';
        document.getElementById('tomorrow-model').textContent =
            `Selected model: ${winnerName}`;
        document.getElementById('prophet-mae').textContent =
            data.prophet.mae.toFixed(2);
        document.getElementById('sarima-mae').textContent =
            data.sarima.mae.toFixed(2);
        document.getElementById('prophet-result').textContent =
            data.winner === 'prophet'
                ? 'Selected model'
                : 'Comparison model';
        document.getElementById('sarima-result').textContent =
            data.winner === 'sarima'
                ? 'Selected model'
                : 'Comparison model';
        document.getElementById('winner-summary').textContent =
            `${winnerName} was selected because its MAE was lower than or equal to ${otherName}.`;

        const dayCount = winnerModel.forecasts.length;
        const incompleteNote =
            dayCount < 7
                ? ` The service returned ${dayCount} of 7 requested days.`
                : '';
        document.getElementById('forecast-text-summary').textContent =
            `${winnerName} predicts ${totalUnits} units across ${dayCount} ${
                dayCount === 1 ? 'day' : 'days'
            }. ` +
            `Highest expected demand is ${peak.predicted} units on ${peak.date}.${incompleteNote}`;

        renderForecastTable(winnerModel.forecasts);
        renderChart(
            data.winner,
            winnerModel.forecasts,
            otherModel.forecasts,
        );
        clearStale();
        emptyState.hidden = true;
        resultsState.hidden = false;
    };

    const readJson = async (response) => {
        try {
            return await response.json();
        } catch (error) {
            throw new Error(
                'The forecasting service returned an unreadable response.',
            );
        }
    };

    const runForecast = async () => {
        if (!state.selectedProductId || state.isLoading) {
            return;
        }

        cancelActiveRequest();
        clearError();

        const productId = state.selectedProductId;
        const productLabel = state.selectedProductLabel;
        const requestNumber = state.requestNumber + 1;
        const controller = new AbortController();

        state.requestNumber = requestNumber;
        state.requestController = controller;
        setLoading(true);

        if (state.hasResult) {
            markStale(
                `Refreshing ${productLabel}. The previous result remains visible until this request finishes.`,
            );
        } else {
            emptyState.hidden = true;
        }

        try {
            const response = await fetch(
                `${forecastUrl}?product_id=${encodeURIComponent(productId)}`,
                {
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                    },
                    signal: controller.signal,
                },
            );
            const responseData = await readJson(response);

            if (!response.ok) {
                const responseMessage =
                    typeof responseData?.error === 'string'
                        ? responseData.error.trim()
                        : '';

                throw new Error(
                    responseMessage ||
                        'The forecast request failed. Please try again.',
                );
            }

            if (responseData?.error) {
                throw new Error(
                    'The forecasting service could not generate this forecast.',
                );
            }

            const normalized = normalizeResponse(responseData);

            if (
                controller.signal.aborted ||
                requestNumber !== state.requestNumber ||
                productId !== state.selectedProductId
            ) {
                return;
            }

            renderResults(normalized, productId, productLabel);
        } catch (error) {
            if (
                error?.name === 'AbortError' ||
                requestNumber !== state.requestNumber
            ) {
                return;
            }

            const message =
                error instanceof Error && error.message
                    ? error.message
                    : 'The forecast request failed. Please try again.';

            showError(message);

            if (state.hasResult) {
                markStale(
                    'The latest request failed. Values shown are from the previous successful forecast.',
                );
            } else {
                emptyState.hidden = true;
            }
        } finally {
            if (requestNumber === state.requestNumber) {
                state.requestController = null;
                setLoading(false);
            }
        }
    };

    productButtons.forEach((button) => {
        button.addEventListener('click', () => updateSelection(button));
    });

    productSearch.addEventListener('input', updateProductFilter);
    runButton.addEventListener('click', runForecast);
    retryButton.addEventListener('click', runForecast);

    window.addEventListener(
        'pagehide',
        () => {
            cancelActiveRequest();
            state.chartRequestNumber += 1;
            destroyChart();
        },
        { once: true },
    );

    updateProductFilter();
    setLoading(false);
};

initializeAnalyticsForecast();
