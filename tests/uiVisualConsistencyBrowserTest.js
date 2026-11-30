const fs = require('node:fs');
const assert = require('node:assert/strict');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');
const read = file => fs.readFileSync(file, 'utf8');
const css = ['bootstrap.min.css', 'styles.css', 'dashboard.css', 'patient-dashboard.css', 'ui-refinements.css']
    .map(file => read(`public/css/${file}`)).join('\n');

for (const file of ['apps/views/shared/my-account-content.php', 'apps/views/patient/partials/my-account-content.php']) {
    assert(!read(file).includes('<span class="vd-welcome-greet">Account</span>'));
    assert(read(file).includes('id="myAccountTitle">My Account</h1>'));
}
assert(!read('apps/views/patient/partials/profile-content.php').includes('Your patient record'));
assert(!read('apps/views/patient/partials/dental-chart-content.php').includes('Your dental record'));
assert(!read('apps/views/admin/partials/analytics-content.php').includes('vd-analytics-section-kicker'));

(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        for (const width of [1365, 768, 390, 320]) {
            const page = await browser.newPage({ viewport: { width, height: 900 } });
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            const tables = ['Appointments', 'Patients', 'Deposits', 'Logbook', 'Profile requests'].map((title, index) => `
                <section class="vd-dash-card ${index === 0 ? 'vd-appointment-list' : ''}">
                <div class="vd-dash-card-header"><span class="vd-dash-card-title">${title}</span></div>
                <div class="vd-appt-table-wrap"><table class="vd-appt-table vd-responsive-table ${index === 4 ? 'vd-report-table' : ''} w-100">
                <thead><tr><th>Patient</th><th>Status</th><th class="vd-table-actions-column">Actions</th></tr></thead>
                <tbody><tr><td>Test fixture</td><td><span class="vd-status vd-status-confirmed">Confirmed</span></td>
                <td class="vd-table-actions-column"><button class="vd-appt-action-toggle" type="button" aria-expanded="false">Actions</button></td></tr></tbody>
                </table></div></section>`).join('');
            await page.setContent(`<style>${css}</style><style>body.vd-dash-body{display:block;padding:16px}main{max-width:1100px;margin:auto;display:grid;gap:16px}.vd-appt-table-wrap{max-width:100%}</style>
                <body class="vd-dash-body"><main>
                <div><span class="vd-nav-section">Account</span><a class="vd-nav-item"><span class="vd-nav-icon">A</span>Inactive</a>
                <a class="vd-nav-item active"><span class="vd-nav-icon">A</span>Selected</a><span class="vd-role-badge">Patient</span>
                <button class="btn vd-btn-gold">Save changes</button></div>${tables}</main></body>`);
            const styles = await page.locator('.vd-status').evaluateAll(elements => elements.map(el => {
                const s = getComputedStyle(el);
                return [s.fontSize, s.textTransform, s.letterSpacing, s.borderRadius];
            }));
            for (const style of styles) assert.deepEqual(style, ['13px', 'none', 'normal', '5px']);
            const actionStyles = await page.locator('.vd-appt-action-toggle').evaluateAll(elements => elements.map(el => {
                const s = getComputedStyle(el);
                return [s.fontSize, s.textTransform, s.color, s.backgroundColor, s.minHeight];
            }));
            for (const style of actionStyles) assert.deepEqual(style, ['13px', 'none', 'rgb(47, 41, 35)', 'rgb(255, 253, 249)', '44px']);
            for (const cell of await page.locator('td.vd-table-actions-column').all()) {
                assert.equal(await cell.evaluate(el => getComputedStyle(el).borderLeftWidth), '0px');
            }
            assert.equal(await page.locator('.vd-nav-section').evaluate(el => getComputedStyle(el).color), 'rgb(112, 102, 91)');
            const inactive = await page.locator('.vd-nav-item:not(.active) .vd-nav-icon').evaluate(el => getComputedStyle(el).backgroundColor);
            const selected = await page.locator('.vd-nav-item.active .vd-nav-icon').evaluate(el => getComputedStyle(el).backgroundColor);
            assert.notEqual(inactive, selected, 'Selected navigation must retain accent emphasis');
            await page.locator('.vd-appt-action-toggle').first().focus();
            assert.equal(await page.locator('.vd-appt-action-toggle').first().evaluate(el => getComputedStyle(el).outlineWidth), '2px');
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            await page.screenshot({ path: path.join(os.tmpdir(), `ventura-table-consistency-${width}.png`), fullPage: true });
            await page.emulateMedia({ media: 'print' });
            assert.equal(await page.locator('.vd-report-table .vd-status').evaluate(el => getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)');
            assert.deepEqual(errors, []);
            console.log(`PASS ${width}px: neutral hierarchy, consistent table controls/statuses, focus and print preservation`);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
