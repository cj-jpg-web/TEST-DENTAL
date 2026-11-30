(function () {
    const COLORS = ['#b5924c', '#375a67', '#7b8f6a', '#c47b63', '#86729b', '#5f7798', '#9a6b5c', '#6f7779', '#c3a35d', '#8b4e4e'];
    let charts = [];
    let requestController = null;
    let drillController = null;
    let drillState = null;
    let drillTrigger = null;

    const destroyCharts = () => {
        charts.forEach(chartInstance => chartInstance.destroy());
        charts = [];
    };

    const localDate = date => {
        const [year, month, day] = date.split('-').map(Number);
        return new Date(year, month - 1, day);
    };

    const number = value => Number(value || 0).toLocaleString('en-PH');
    const percent = value => `${Number(value || 0).toFixed(1)}%`;
    const share = (value, total) => total > 0 ? `${((Number(value) / Number(total)) * 100).toFixed(1)}%` : '0.0%';

    function commonOptions(overrides = {}) {
        const base = {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            animation: { duration: 420, easing: 'easeOutQuart' },
            onHover(event, elements) {
                if (event.native?.target) event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
            },
            plugins: {
                legend: { labels: { color: '#4a4035', boxWidth: 12, usePointStyle: true } },
                tooltip: { backgroundColor: '#241f1a', padding: 12, cornerRadius: 6 }
            },
            scales: {
                x: { ticks: { color: '#776b5e', maxRotation: 45, minRotation: 0 }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { color: '#776b5e', precision: 0 }, grid: { color: 'rgba(181,146,76,.14)' } }
            }
        };
        return {
            ...base,
            ...overrides,
            plugins: { ...base.plugins, ...(overrides.plugins || {}) },
            scales: overrides.scales === undefined ? base.scales : overrides.scales
        };
    }

    function createChart(canvasId, config) {
        const canvas = document.getElementById(canvasId);
        if (!canvas || typeof Chart === 'undefined') return null;
        const instance = new Chart(canvas, config);
        charts.push(instance);
        return instance;
    }

    function selectedIndex(elements) {
        return elements?.[0]?.index ?? -1;
    }

    function renderRecordSelector(root, canvasId, dimension, label, items) {
        const canvas = root.querySelector(`#${canvasId}`);
        if (!canvas) return;
        const card = canvas.closest('.vd-analytics-chart');
        card.querySelector('.vd-chart-record-selector')?.remove();
        const form = document.createElement('form');
        form.className = 'vd-chart-record-selector';
        const caption = document.createElement('label');
        caption.htmlFor = `${canvasId}Records`;
        caption.textContent = label;
        const select = document.createElement('select');
        select.id = caption.htmlFor;
        select.className = 'form-select vd-input';
        items.forEach(item => select.add(new Option(item.label, item.value)));
        if (!items.length) select.add(new Option('No records available', ''));
        const button = document.createElement('button');
        button.type = 'submit';
        button.className = 'btn vd-btn-outline';
        button.textContent = 'View records';
        select.disabled = button.disabled = !items.length;
        form.append(caption, select, button);
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (items.length) openDrilldown(root, dimension, select.value);
        });
        canvas.parentElement.insertAdjacentElement('afterend', form);
    }

    function renderCharts(root, data) {
        destroyCharts();

        createChart('appointmentTrendChart', {
            type: 'line',
            data: {
                labels: data.appointment_trend.map(item => item.label),
                datasets: [{ label: 'Appointments', data: data.appointment_trend.map(item => item.value), borderColor: COLORS[0], backgroundColor: 'rgba(181,146,76,.14)', fill: true, tension: .28, pointRadius: 3, pointHoverRadius: 6 }]
            },
            options: commonOptions({
                onClick(event, elements) {
                    const index = selectedIndex(elements);
                    if (index >= 0) openDrilldown(root, 'date', data.appointment_trend[index].bucket);
                },
                plugins: { legend: { display: false }, tooltip: { backgroundColor: '#241f1a', padding: 12, callbacks: {
                    title: items => data.appointment_trend[items[0].dataIndex]?.label || '',
                    label: item => `${number(item.raw)} appointment${Number(item.raw) === 1 ? '' : 's'} · click to view`
                } } }
            })
        });

        const statuses = data.status_distribution.filter(item => item.value > 0);
        const statusTotal = statuses.reduce((sum, item) => sum + item.value, 0);
        createChart('statusDistributionChart', {
            type: 'doughnut',
            data: {
                labels: statuses.map(item => item.label),
                datasets: [{ data: statuses.map(item => item.value), backgroundColor: COLORS, borderColor: '#fffdf9', borderWidth: 3 }]
            },
            options: commonOptions({
                cutout: '62%', scales: {},
                onClick(event, elements) {
                    const index = selectedIndex(elements);
                    if (index >= 0) openDrilldown(root, 'status', statuses[index].label);
                },
                plugins: {
                    legend: { position: 'bottom', labels: { color: '#4a4035', boxWidth: 10, usePointStyle: true } },
                    tooltip: { backgroundColor: '#241f1a', padding: 12, callbacks: {
                        label: item => `${item.label}: ${number(item.raw)} (${share(item.raw, statusTotal)}) · click to view`
                    } }
                }
            })
        });

        createChart('topServicesChart', {
            type: 'bar',
            data: {
                labels: data.top_services.map(item => item.label),
                datasets: [{ label: 'Appointments', data: data.top_services.map(item => item.value), backgroundColor: COLORS[1], borderRadius: 5 }]
            },
            options: commonOptions({
                indexAxis: 'y',
                interaction: { mode: 'nearest', intersect: true, axis: 'y' },
                onClick(event, elements) {
                    const index = selectedIndex(elements);
                    if (index >= 0) openDrilldown(root, 'service', String(data.top_services[index].id));
                },
                plugins: { legend: { display: false }, tooltip: { backgroundColor: '#241f1a', padding: 12, callbacks: {
                    title: items => data.top_services[items[0].dataIndex]?.label || '',
                    label: item => {
                        const count = Number(item.parsed.x || 0);
                        return [
                            `${number(count)} appointment${count === 1 ? '' : 's'}`,
                            `${share(count, data.kpis.appointments)} of ${number(data.kpis.appointments)} total requests`,
                            'Click to view matching records'
                        ];
                    }
                } }, legend: { display: false } }
            })
        });

        createChart('clinicComparisonChart', {
            type: 'bar',
            data: {
                labels: data.clinic_comparison.map(item => item.label),
                datasets: [
                    { label: 'Appointments', data: data.clinic_comparison.map(item => item.appointments), backgroundColor: COLORS[0], borderRadius: 5 },
                    { label: 'Completed', data: data.clinic_comparison.map(item => item.completed), backgroundColor: COLORS[2], borderRadius: 5 },
                    { type: 'line', label: 'Utilization %', data: data.clinic_comparison.map(item => item.utilization_rate), borderColor: COLORS[1], backgroundColor: COLORS[1], yAxisID: 'y1', tension: .2, pointRadius: 4, pointHoverRadius: 7 }
                ]
            },
            options: commonOptions({
                onClick(event, elements) {
                    const index = selectedIndex(elements);
                    if (index >= 0) openDrilldown(root, 'clinic', String(data.clinic_comparison[index].id));
                },
                plugins: { tooltip: { backgroundColor: '#241f1a', padding: 12, callbacks: {
                    label: item => item.dataset.label === 'Utilization %'
                        ? `Utilization: ${percent(item.raw)} · click to view clinic records`
                        : `${item.dataset.label}: ${number(item.raw)} · click to view clinic records`
                } } },
                scales: {
                    x: { ticks: { color: '#776b5e' }, grid: { display: false } },
                    y: { beginAtZero: true, ticks: { color: '#776b5e', precision: 0 }, grid: { color: 'rgba(181,146,76,.14)' }, title: { display: true, text: 'Appointments' } },
                    y1: { beginAtZero: true, max: 100, position: 'right', ticks: { color: '#375a67', callback: value => `${value}%` }, grid: { drawOnChartArea: false }, title: { display: true, text: 'Utilization' } }
                }
            })
        });

        createChart('patientGrowthChart', {
            type: 'line',
            data: {
                labels: data.patient_growth.map(item => item.label),
                datasets: [{ label: 'New patients', data: data.patient_growth.map(item => item.value), borderColor: COLORS[2], backgroundColor: 'rgba(123,143,106,.14)', fill: true, tension: .28, pointRadius: 3, pointHoverRadius: 6 }]
            },
            options: commonOptions({
                onClick(event, elements) {
                    const index = selectedIndex(elements);
                    if (index >= 0) openDrilldown(root, 'patient_bucket', data.patient_growth[index].bucket);
                },
                plugins: { legend: { display: false }, tooltip: { backgroundColor: '#241f1a', padding: 12, callbacks: {
                    title: items => data.patient_growth[items[0].dataIndex]?.label || '',
                    label: item => `${number(item.raw)} new patient${Number(item.raw) === 1 ? '' : 's'} · click to view`
                } } }
            })
        });
    }

    function renderRecordSelectors(root, data) {
        const dateItems = items => items.map(item => ({
            value: item.bucket,
            label: `${localDate(item.bucket).toLocaleDateString('en-PH', data.meta.granularity === 'month'
                ? { month: 'long', year: 'numeric' }
                : { month: 'short', day: 'numeric', year: 'numeric' })}: ${number(item.value)}`
        }));
        renderRecordSelector(root, 'appointmentTrendChart', 'date', 'Appointments by date', dateItems(data.appointment_trend));
        renderRecordSelector(root, 'patientGrowthChart', 'patient_bucket', 'New patients by date', dateItems(data.patient_growth));
        renderRecordSelector(root, 'statusDistributionChart', 'status', 'Appointment status',
            data.status_distribution.filter(item => item.value > 0).map(item => ({ value: item.label, label: `${item.label}: ${number(item.value)}` })));
        renderRecordSelector(root, 'topServicesChart', 'service', 'Service',
            data.top_services.map(item => ({ value: String(item.id), label: `${item.label}: ${number(item.value)}` })));
        renderRecordSelector(root, 'clinicComparisonChart', 'clinic', 'Clinic',
            data.clinic_comparison.map(item => ({ value: String(item.id), label: `${item.label}: ${number(item.appointments)} appointments, ${number(item.completed)} completed, ${percent(item.utilization_rate)} utilization` })));
    }

    function setGrouping(root, value, refresh = false) {
        root.querySelector('#analyticsGroupBy').value = value;
        root.querySelectorAll('[data-group-by]').forEach(button => {
            const active = button.dataset.groupBy === value;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        if (refresh) load(root);
    }

    function filterParams(root) {
        return new URLSearchParams(new FormData(root.querySelector('#analyticsFilterForm')));
    }

    function periodLabel(root) {
        const from = localDate(root.querySelector('#analyticsDateFrom').value).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
        const to = localDate(root.querySelector('#analyticsDateTo').value).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
        const clinicSelect = root.querySelector('#analyticsClinic');
        const clinic = clinicSelect.options[clinicSelect.selectedIndex]?.text || 'All clinics';
        return `${from} – ${to} · ${clinic}`;
    }

    function render(root, data) {
        const kpis = data.kpis;
        ['appointments', 'completed', 'new_patients'].forEach(key => {
            root.querySelector(`[data-kpi="${key}"]`).textContent = number(kpis[key]);
        });
        ['utilization_rate', 'cancellation_rate', 'no_show_rate'].forEach(key => {
            root.querySelector(`[data-kpi="${key}"]`).textContent = percent(kpis[key]);
        });
        root.querySelector('[data-kpi-sub="utilization"]').textContent = `${number(kpis.booked)} of ${number(kpis.capacity)} capacity used`;
        root.querySelector('.vd-analytics-period').textContent = `${periodLabel(root)} · ${{ day: 'Daily', week: 'Weekly', month: 'Monthly', year: 'Yearly' }[data.meta.granularity]} grouping`;
        setGrouping(root, data.meta.granularity);

        renderCharts(root, data);
        renderRecordSelectors(root, data);
        root.querySelector('#analyticsResults').classList.remove('d-none');
        root.dataset.hasData = 'true';
    }

    function renderDrilldown(data) {
        const table = document.getElementById('analyticsDrilldownTable');
        const wrap = document.getElementById('analyticsDrilldownTableWrap');
        const empty = document.getElementById('analyticsDrilldownEmpty');
        const headRow = document.createElement('tr');
        table.tHead.replaceChildren(headRow);
        table.tBodies[0].replaceChildren();

        data.columns.forEach(column => {
            const cell = document.createElement('th');
            cell.textContent = column;
            headRow.appendChild(cell);
        });
        data.rows.forEach(row => {
            const tableRow = document.createElement('tr');
            row.forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value;
                tableRow.appendChild(cell);
            });
            table.tBodies[0].appendChild(tableRow);
        });

        const pagination = data.pagination;
        const paginationNav = document.getElementById('analyticsPagination');
        document.getElementById('analyticsDrilldownTitle').textContent = data.title;
        document.getElementById('analyticsDrilldownCount').textContent = pagination.total > 0
            ? `Showing ${number(pagination.from)}–${number(pagination.to)} of ${number(pagination.total)} records`
            : '0 matching records';
        document.getElementById('analyticsPageLabel').textContent = `Page ${number(pagination.page)} of ${number(pagination.total_pages)}`;
        document.getElementById('analyticsPagePrevious').disabled = pagination.page <= 1;
        document.getElementById('analyticsPageNext').disabled = pagination.page >= pagination.total_pages;
        paginationNav.classList.toggle('d-none', pagination.total_pages <= 1);
        wrap.classList.toggle('d-none', data.rows.length === 0);
        empty.classList.toggle('d-none', data.rows.length !== 0);
    }

    async function openDrilldown(root, dimension, value = '', page = 1) {
        const modalElement = document.getElementById('analyticsDrilldownModal');
        const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
        if (!modalElement.classList.contains('show')) drillTrigger = document.activeElement;
        const loading = document.getElementById('analyticsDrilldownLoading');
        const error = document.getElementById('analyticsDrilldownError');
        document.getElementById('analyticsDrilldownTableWrap').classList.add('d-none');
        document.getElementById('analyticsDrilldownEmpty').classList.add('d-none');
        document.getElementById('analyticsPagination').classList.add('d-none');
        document.getElementById('analyticsDrilldownCount').textContent = '';
        document.getElementById('analyticsDrilldownPeriod').textContent = root.dataset.appliedLabel || periodLabel(root);
        document.getElementById('analyticsDrilldownTitle').textContent = 'Loading records...';
        error.classList.add('d-none');
        loading.classList.remove('d-none');
        modal.show();
        drillState = { root, dimension, value, page };

        if (drillController) drillController.abort();
        drillController = new AbortController();
        const params = new URLSearchParams(root.dataset.appliedParams || filterParams(root));
        params.set('action', 'drilldown');
        params.set('dimension', dimension);
        params.set('page', String(page));
        if (value !== '') params.set('value', value);

        try {
            const response = await fetch(`${root.dataset.endpoint}?${params}`, { signal: drillController.signal, headers: { Accept: 'application/json' } });
            const payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'The matching records could not be loaded.');
            renderDrilldown(payload.data);
        } catch (exception) {
            if (exception.name === 'AbortError') return;
            error.textContent = exception.message;
            error.classList.remove('d-none');
            document.getElementById('analyticsDrilldownTitle').textContent = 'Unable to load records';
        } finally {
            loading.classList.add('d-none');
        }
    }

    async function load(root) {
        const error = root.querySelector('#analyticsError');
        const loading = root.querySelector('#analyticsLoading');
        const apply = root.querySelector('#analyticsApply');
        const params = filterParams(root);
        const endpoint = root.dataset.endpoint;

        if (requestController) requestController.abort();
        requestController = new AbortController();
        error.classList.add('d-none');
        loading.classList.remove('d-none');
        root.querySelector('#analyticsResults').classList.remove('d-none');
        root.classList.add('is-loading');
        apply.disabled = true;

        try {
            if (typeof Chart === 'undefined') throw new Error('The chart library did not load. Check the internet connection and refresh the page.');
            const response = await fetch(`${endpoint}?${params}`, { signal: requestController.signal, headers: { Accept: 'application/json' } });
            const payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'Analytics could not be loaded.');
            root.dataset.appliedParams = params.toString();
            root.dataset.appliedLabel = periodLabel(root);
            root.querySelector('#analyticsExport').href = `${endpoint}?action=export_csv&${params}`;
            render(root, payload.data);
        } catch (exception) {
            if (exception.name === 'AbortError') return;
            error.textContent = exception.message;
            error.classList.remove('d-none');
            if (root.dataset.hasData !== 'true') root.querySelector('#analyticsResults').classList.add('d-none');
        } finally {
            root.classList.remove('is-loading');
            loading.classList.add('d-none');
            apply.disabled = false;
        }
    }

    window.AdminAnalytics = {
        init(root) {
            if (!root || root.dataset.initialized === 'true') return;
            root.dataset.initialized = 'true';
            destroyCharts();
            document.getElementById('analyticsDrilldownModal')?.addEventListener('hidden.bs.modal', () => {
                if (drillTrigger?.isConnected) drillTrigger.focus();
                drillTrigger = null;
            });

            const preset = root.querySelector('#analyticsPeriod');
            const periods = window.ReportPeriods.init(root.querySelector('#analyticsFilterForm'), 'analytics', value => {
                setGrouping(root, value === 'year' ? 'month' : 'day');
            });
            root.querySelectorAll('[data-group-by]').forEach(button => {
                button.addEventListener('click', () => setGrouping(root, button.dataset.groupBy, true));
            });
            root.querySelectorAll('[data-drilldown]').forEach(button => {
                button.addEventListener('click', () => openDrilldown(root, button.dataset.drilldown));
            });
            root.querySelector('#analyticsFilterForm').addEventListener('submit', event => {
                event.preventDefault();
                load(root);
            });
            root.querySelector('#analyticsReset').addEventListener('click', () => {
                preset.value = 'month';
                root.querySelector('#analyticsClinic').value = '';
                root.querySelector('#analyticsReferenceDate').value = root.dataset.today;
                periods.update();
                load(root);
            });
            document.getElementById('analyticsPagePrevious')?.addEventListener('click', () => {
                if (drillState && drillState.page > 1) openDrilldown(drillState.root, drillState.dimension, drillState.value, drillState.page - 1);
            });
            document.getElementById('analyticsPageNext')?.addEventListener('click', () => {
                if (drillState) openDrilldown(drillState.root, drillState.dimension, drillState.value, drillState.page + 1);
            });
            load(root);
        }
    };
})();
