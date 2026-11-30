const fs = require('node:fs');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const read = path => fs.readFileSync(path, 'utf8');
const css = ['bootstrap.min.css', 'styles.css', 'dashboard.css', 'ui-refinements.css']
    .map(file => read(`public/css/${file}`)).join('\n');
const bootstrap = read('public/js/bootstrap.bundle.min.js');

async function shell(page, html) {
    await page.setContent(`<style>${css}</style><body class="vd-dash-body" style="display:block"><main class="vd-dash-content">${html}</main></body>`);
    await page.addScriptTag({ content: bootstrap });
}

async function testRetry(page) {
    await page.addScriptTag({ content: read('public/js/loading.js') });
    for (const role of ['admin', 'dental_asst', 'patient']) {
        const source = read(`apps/views/${role}/dashboard.php`);
        const name = role === 'patient' ? 'loadPage' : 'loadpage';
        const start = source.indexOf(`async function ${name}(`);
        const end = source.indexOf('return loaded;', start) + 'return loaded;'.length;
        const loader = source.slice(start, source.indexOf('}', end) + 1);
        await page.evaluate(({ loader, name }) => {
            window.failed = true;
            window.requestedPages = [];
            window.vdDashboardPartialUrl = page => page;
            window.fetch = async url => {
                window.requestedPages.push(url);
                return { ok: !window.failed, text: async () => '<h2>Loaded successfully</h2>' };
            };
            window.retryLoader = new Function('dashContent', 'closeSidebar', `${loader}; return ${name};`)
                (document.querySelector('main'), () => {});
            return window.retryLoader('home-content.php');
        }, { loader, name });
        const retry = page.getByRole('button', { name: 'Retry', exact: true });
        assert(await retry.isVisible());
        await retry.focus();
        await page.keyboard.press('Enter');
        await retry.waitFor();
        await page.evaluate(() => { window.failed = false; });
        await retry.focus();
        await page.keyboard.press('Space');
        await page.getByRole('heading', { name: 'Loaded successfully' }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.requestedPages), Array(3).fill('home-content.php'));
        await page.evaluate(() => {
            document.querySelector('main').innerHTML = '<p id="existing">Existing content</p>';
            window.failed = true;
            return window.retryLoader('home-content.php', { silent: true });
        });
        assert(await page.locator('#existing').isVisible(), 'Silent refresh must preserve content');
        console.log(`PASS ${role}: failed retry, keyboard retry recovery, silent refresh preservation`);
    }
}

async function testPagination(page) {
    await shell(page, `<div class="vd-appt-table-wrap"><table class="vd-appt-table"><thead><tr><th>Patient</th><th>Actions</th></tr></thead><tbody>${Array.from({ length: 11 }, (_, i) => `<tr><td>Fixture ${i + 1}</td><td></td></tr>`).join('')}</tbody></table></div>`);
    await page.addScriptTag({ content: read('public/js/dashboard-tables.js') });
    const next = page.getByRole('button', { name: 'Next page', exact: true });
    const previous = page.getByRole('button', { name: 'Previous page', exact: true });
    assert(await previous.isDisabled());
    await next.focus();
    await page.keyboard.press('Enter');
    assert(await next.isDisabled());
    assert.equal(await page.locator('tbody tr:visible').count(), 1);
    await previous.focus();
    await page.keyboard.press('Space');
    assert.equal(await page.locator('tbody tr:visible').count(), 10);
    if (page.viewportSize().width < 576) assert(await next.locator('span').isHidden());
    console.log(`PASS ${page.viewportSize().width}px: named pagination, keyboard next/previous, disabled boundaries`);
}

async function testAnalytics(page) {
    const source = read('apps/views/admin/partials/analytics-content.php');
    const markup = source.slice(source.indexOf('<section'), source.lastIndexOf('<script>')).replace(/<\?[\s\S]*?\?>/g, '');
    await shell(page, markup);
    const data = {
        kpis: { appointments: 3, completed: 1, new_patients: 2, booked: 3, capacity: 10 },
        meta: { granularity: 'day' },
        appointment_trend: [{ label: 'Oct 1', bucket: '2026-10-01', value: 1 }, { label: 'Oct 2', bucket: '2026-10-02', value: 2 }],
        patient_growth: [{ label: 'Oct 1', bucket: '2026-10-01', value: 1 }, { label: 'Oct 2', bucket: '2026-10-02', value: 1 }],
        status_distribution: [{ label: 'Confirmed', value: 1 }, { label: 'Completed', value: 2 }],
        top_services: [{ label: 'Cleaning', id: 1, value: 1 }, { label: 'Extraction', id: 2, value: 2 }],
        clinic_comparison: [{ label: 'Clinic A', id: 1, appointments: 1, completed: 1, utilization_rate: 10 }, { label: 'Clinic B', id: 2, appointments: 2, completed: 0, utilization_rate: 20 }]
    };
    await page.evaluate(data => {
        window.fixtureData = data;
        window.chartConfigs = [];
        window.Chart = class { constructor(canvas, config) { window.chartConfigs.push(config); } destroy() {} };
        document.querySelector('#analyticsPage').dataset.endpoint = '/analytics';
        document.querySelector('#analyticsDateFrom').value = '2026-10-01';
        document.querySelector('#analyticsDateTo').value = '2026-10-31';
        window.drillRequests = [];
        window.fetch = async url => {
            const params = new URL(url, 'http://fixture.test').searchParams;
            if (params.get('action') === 'drilldown') {
                window.drillRequests.push({ dimension: params.get('dimension'), value: params.get('value') });
                return { ok: true, json: async () => ({ success: true, data: { title: 'Fixture records', columns: ['Record'], rows: [['Fixture']], pagination: { total: 1, from: 1, to: 1, page: 1, total_pages: 1 } } }) };
            }
            return { ok: true, json: async () => ({ success: true, data: window.fixtureData }) };
        };
    }, data);
    await page.addScriptTag({ content: read('public/js/admin-analytics.js') });
    await page.evaluate(() => AdminAnalytics.init(document.querySelector('#analyticsPage')));
    await page.locator('.vd-chart-record-selector').first().waitFor();
    const cases = [
        ['appointmentTrendChart', 'date', '2026-10-02'],
        ['patientGrowthChart', 'patient_bucket', '2026-10-02'],
        ['statusDistributionChart', 'status', 'Completed'],
        ['topServicesChart', 'service', '2'],
        ['clinicComparisonChart', 'clinic', '2']
    ];
    for (const [id, dimension, value] of cases) {
        const select = page.locator(`#${id}Records`);
        await select.focus();
        await page.keyboard.press('End');
        await page.keyboard.press('Tab');
        const button = select.locator('..').getByRole('button', { name: 'View records' });
        assert(await button.evaluate(el => el === document.activeElement));
        await page.keyboard.press('Enter');
        await page.getByRole('heading', { name: 'Fixture records' }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.drillRequests.at(-1)), { dimension, value });
        await page.keyboard.press('Escape');
        await page.locator('#analyticsDrilldownModal').waitFor({ state: 'hidden' });
        assert(await button.evaluate(el => el === document.activeElement));
    }
    await page.evaluate(() => {
        window.chartConfigs[0].options.onClick({}, [{ index: 1 }]);
    });
    await page.getByRole('heading', { name: 'Fixture records' }).waitFor();
    assert.deepEqual(await page.evaluate(() => window.drillRequests.at(-1)), { dimension: 'date', value: '2026-10-02' });
    await page.keyboard.press('Escape');
    await page.locator('#analyticsDrilldownModal').waitFor({ state: 'hidden' });
    await page.evaluate(() => {
        window.fixtureData.appointment_trend = [];
        window.fixtureData.patient_growth = [];
        window.fixtureData.status_distribution = [];
        window.fixtureData.top_services = [];
        window.fixtureData.clinic_comparison = [];
    });
    await page.locator('#analyticsApply').click();
    await page.waitForFunction(() => document.querySelectorAll('.vd-chart-record-selector select:disabled').length === 5);
    assert.equal(await page.locator('.vd-chart-record-selector').count(), 5);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    console.log(`PASS ${page.viewportSize().width}px: all five keyboard drilldowns, Escape/focus return, click mapping, refresh and empty controls`);
}

(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        for (const width of [1280, 390, 320]) {
            const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.route('**/fixture', route => route.fulfill({ body: '<html></html>' }));
            await page.goto('http://localhost/fixture');
            await shell(page, '');
            if (width === 1280) await testRetry(page);
            await testPagination(page);
            await testAnalytics(page);
            assert.deepEqual(errors, []);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
