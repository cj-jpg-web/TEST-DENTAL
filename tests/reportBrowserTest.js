const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const php = 'C:/xampp/php/php.exe';
const root = 'http://localhost/Capstone%20System';
const render = (type, query) => execFileSync(php, ['tests/renderReportPrint.php', type, ...(query ? [query] : [])], { encoding: 'utf8' });
const endpoint = (query, kind = '', role = 'Admin') => execFileSync(php, ['tests/reportEndpointFixture.php', role, query, kind], { encoding: 'utf8' });
const styles = ['bootstrap.min.css', 'styles.css', 'dashboard.css', 'ui-refinements.css'].map(file => `<style>${fs.readFileSync(`public/css/${file}`, 'utf8')}</style>`).join('');
const script = file => `<script>${fs.readFileSync(`public/js/${file}`, 'utf8')}</script>`;
const wrapper = html => `<base href="${root}/apps/views/admin/dashboard.php">${styles}<body class="vd-dash-body"><main class="vd-dash-main"><div class="vd-dash-content">${html}</div></main></body>`;

(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    const errors = [];
    fs.mkdirSync('test-results', { recursive: true });
    try {
        const page = await browser.newPage({ viewport: { width: 1280, height: 950 } });
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/apps/controllers/analyticsController.php*', async route => {
            const url = new URL(route.request().url());
            const result = endpoint(url.searchParams.toString(), 'analytics');
            await route.fulfill({ status: 200, contentType: url.searchParams.get('action') === 'export_csv' ? 'text/csv' : 'application/json', body: result });
        });
        for (const type of ['appointments', 'collections', 'treatments', 'utilization']) {
            await page.setContent(wrapper(`${script('report-period.js')}<script>window.loadpage = value => window.lastTarget = value; window.print = () => window.didPrint = true;</script>${render(type)}`));
            assert.equal(await page.locator('#reportType').inputValue(), type);
            await page.locator('#reportPeriod').selectOption('week');
            await page.locator('#reportReferenceDate').fill('2024-02-29');
            await page.locator('#reportReferenceDate').dispatchEvent('change');
            assert.equal(await page.locator('#reportDateFrom').inputValue(), '2024-02-26');
            assert.equal(await page.locator('#reportDateTo').inputValue(), '2024-03-03');
            assert(await page.locator('#reportDateFrom').evaluate(el => el.readOnly));
            await page.locator('#reportPeriod').selectOption('year');
            assert.equal(await page.locator('#reportDateTo').inputValue(), '2024-12-31');
            await page.locator('#reportPeriod').selectOption('day');
            assert.equal(await page.locator('#reportDateFrom').inputValue(), '2024-02-29');
            await page.locator('#reportPeriod').selectOption('month');
            assert.equal(await page.locator('#reportDateTo').inputValue(), '2024-02-29');
            await page.locator('#reportPeriod').selectOption('custom');
            assert(!await page.locator('#reportDateFrom').evaluate(el => el.readOnly));
            assert(await page.locator('#reportReferenceDate').isHidden());
            await page.locator('#reportDateFrom').fill('2026-10-01');
            await page.locator('#reportDateTo').fill('2026-10-31');
            await page.locator('#reportType').selectOption('utilization');
            assert(await page.locator('#reportService').isDisabled());
            assert(await page.locator('#reportStatus').isDisabled());
            await page.locator('#reportType').selectOption('treatments');
            assert(await page.locator('#reportService').isEnabled());
            assert(await page.locator('#reportStatus').isDisabled());
            await page.locator('#reportType').selectOption('appointments');
            assert(await page.locator('#reportStatus').isEnabled());
            await page.locator('#reportType').selectOption(type);
            await page.locator('#reportFilterForm [type=submit]').focus();
            await page.keyboard.press('Enter');
            assert(await page.locator('#reportFilterForm [type=submit]').isVisible(), 'Loading button remains visible');
            const query = (await page.evaluate(() => window.lastTarget)).split('?')[1];
            assert(render(type, query).includes('Oct 31, 2026'), 'Submitted filters render a real report');
            const csv = endpoint(`${query}&action=export_csv`);
            assert(csv.includes('Summary metric') && csv.includes('2026-10-01 to 2026-10-31'), 'CSV matches rendered filters and contains totals');
            await page.locator('#printReportBtn').click();
            assert(await page.evaluate(() => window.didPrint));
            await page.locator('#clearReportFilters').click();
            assert.equal(await page.evaluate(() => window.lastTarget), 'reports-content.php');
            if (await page.locator('#reportPageSize').count()) {
                if (await page.locator('#reportNextPage').isEnabled()) {
                    await page.locator('#reportNextPage').click();
                    assert((await page.locator('#reportPageLabel').textContent()).includes('Page 2'));
                    await page.locator('#reportPreviousPage').click();
                }
                await page.locator('#reportPageSize').selectOption('25');
            }
            for (const width of [1280, 768, 390]) {
                await page.setViewportSize({ width, height: 950 });
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${type} has no page overflow at ${width}px`);
            }
            await page.screenshot({ path: path.resolve(`test-results/report-${type}-mobile.png`), fullPage: true });
            console.log(`PASS: ${type} periods, conditional filters, Generate, CSV, Print, Reset, pagination and responsive layout`);
        }
        assert(endpoint('action=export_csv', '', 'Patient').includes('Forbidden'));
        assert(endpoint('action=export_csv', '', 'Dental Assistant').includes('Forbidden'));
        assert(endpoint('period=invalid&action=export_csv').includes('valid reporting period'));
        await page.setContent(wrapper(`${script('report-period.js')}${render('treatments', 'report_type=treatments&period=custom&date_from=1990-01-01&date_to=1990-01-01')}`));
        assert(await page.locator('.vd-report-results .vd-empty-state').isVisible());
        await page.setContent(wrapper(`${script('report-period.js')}${render('appointments', 'date_from=2026-02-30')}`));
        assert(await page.locator('[role=alert]').isVisible());
        await page.setViewportSize({ width: 1280, height: 950 });
        await page.setContent(wrapper(`${script('bootstrap.bundle.min.js')}${script('report-period.js')}${script('admin-analytics.js')}${render('analytics').replace(/<script>[\s\S]*?<\/script>/g, '')}`));
        await page.addScriptTag({ url: 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js' });
        await page.evaluate(() => window.AdminAnalytics.init(document.getElementById('analyticsPage')));
        await page.waitForSelector('#analyticsPage[data-has-data=true]');
        for (const period of ['day', 'week', 'month', 'year', 'custom']) {
            await page.locator('#analyticsPeriod').selectOption(period);
            if (period !== 'custom') {
                await page.locator('#analyticsReferenceDate').fill('2026-10-05');
                await page.locator('#analyticsReferenceDate').dispatchEvent('change');
            } else {
                await page.locator('#analyticsDateFrom').fill('2026-10-01');
                await page.locator('#analyticsDateTo').fill('2026-10-31');
            }
            await page.locator('#analyticsApply').click();
            await page.waitForFunction(() => !document.getElementById('analyticsApply').disabled);
            assert(await page.locator('#analyticsError').isHidden());
        }
        for (const group of ['day', 'week', 'month', 'year']) {
            await page.locator(`[data-group-by=${group}]`).click();
            await page.waitForFunction(() => !document.getElementById('analyticsApply').disabled);
            assert(await page.locator(`[data-group-by=${group}]`).getAttribute('aria-pressed') === 'true');
            await page.locator('#appointmentTrendChartRecords').selectOption({ index: 0 });
            await page.locator('#appointmentTrendChartRecords').locator('..').getByRole('button').click();
            await page.waitForSelector('#analyticsDrilldownModal.show');
            await page.waitForSelector('#analyticsDrilldownLoading', { state: 'hidden' });
            assert(await page.locator('#analyticsDrilldownError').isHidden());
            await page.waitForFunction(() => document.activeElement === document.getElementById('analyticsDrilldownModal'));
            await page.keyboard.press('Escape');
            await page.waitForSelector('#analyticsDrilldownModal', { state: 'hidden' });
            await page.waitForFunction(() => document.querySelector('#appointmentTrendChartRecords').parentElement.querySelector('button') === document.activeElement);
        }
        const exportUrl = await page.locator('#analyticsExport').getAttribute('href');
        assert(endpoint(new URL(exportUrl, root).search.slice(1), 'analytics').includes('Appointment Trend'));
        await page.locator('#analyticsReset').click();
        await page.waitForFunction(() => !document.getElementById('analyticsApply').disabled);
        assert.equal(await page.locator('#analyticsPeriod').inputValue(), 'month');
        for (const width of [1280, 768, 390]) {
            await page.setViewportSize({ width, height: 950 });
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `Analytics has no overflow at ${width}px`);
        }
        await page.screenshot({ path: path.resolve('test-results/analytics-periods-mobile.png'), fullPage: true });
        assert.deepEqual(errors, [], 'No browser runtime errors');
        console.log('PASS: Analytics period presets, all groupings, chart drill-downs, Escape, Reset, CSV and mobile layout; no runtime errors');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
