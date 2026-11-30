const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

const live = fs.readFileSync('public/js/staff-live-refresh.js', 'utf8');
const tables = fs.readFileSync('public/js/dashboard-tables.js', 'utf8');
const queueSource = fs.readFileSync('apps/views/admin/partials/dashboard-content.php', 'utf8');
const queueScript = queueSource.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/<\?= json_encode\(\$csrfToken\) \?>/, '"test-token"');
const depositScript = fs.readFileSync('apps/views/admin/partials/payment-review-content.php', 'utf8')
    .match(/<script>([\s\S]*?)<\/script>/)[1];

function queue(ids, changed = '', count = ids.length) {
    return `<div class="vd-dash-content"><div>
        <div data-live-region="queue-stats">${count}</div>
        <input id="checkinLookup"><button id="findCheckinAppointment">Find</button>
        <div data-live-region="queue-overview">Now treating: Test fixture</div>
        <div data-live-region="active-queue">${ids.length ? `<div class="vd-appt-table-wrap"><table id="todayLogbookTable" class="vd-appt-table vd-admin-queue-table"><thead><tr><th>Patient</th><th>Current state</th><th>Next step</th></tr></thead><tbody>${ids.map(id => `<tr data-live-key="appointment-${id}"><td>Test fixture ${id}</td><td>${id === changed ? 'In treatment' : 'Ready'}</td><td><button data-view-patient-details="${id}">View details</button></td></tr>`).join('')}</tbody></table></div>` : '<div class="vd-empty-state">Queue is empty</div>'}</div>
        <div data-live-region="finished-queue"><details><summary>Finished today</summary>Test fixture</details></div>
    </div></div>`;
}

function deposits(ids, reviewed = '') {
    return `<div class="vd-dash-content"><div class="vd-dash-card">
        <span id="depositRecordCount">${ids.length} records</span>
        <select id="depositStatusFilter" data-live-region="deposit-statuses"><option value="">All</option><option value="Pending">Pending</option><option value="Verified">Verified</option></select>
        <input id="depositDateFrom" type="date"><input id="depositDateTo" type="date"><button id="clearDepositFilters">Clear</button>
        <div data-live-region="deposit-records">${ids.length ? `<div class="vd-appt-table-wrap"><table id="depositRecordsTable" class="vd-appt-table"><thead><tr><th>Patient</th><th>Status</th><th>Receipt</th></tr></thead><tbody>${ids.map(id => `<tr data-live-key="deposit-${id}" data-status="${id === reviewed ? 'Verified' : 'Pending'}" data-date="2026-10-05"><td>Test fixture ${id}</td><td>${id === reviewed ? 'Verified' : 'Pending'}</td><td><button data-view-receipt data-receipt-url="/receipt.png" data-receipt-label="Test receipt ${id}">Receipt</button></td></tr>`).join('')}</tbody></table></div>` : '<div class="vd-empty-state">No records</div>'}</div>
        </div><div id="receiptPreviewModal"><span id="receiptPreviewTitle"></span><img id="receiptPreviewImage"><div id="receiptPreviewLoading"><span></span><span>Loading</span></div></div></div>`;
}

(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('http://staff.test/**', route => route.fulfill({ body: '<!doctype html><html><body></body></html>', contentType: 'text/html' }));
        await page.goto('http://staff.test/');
        const setup = async (html, script) => {
            await page.setContent('<span id="dashTitle">Staff test fixture</span>' + html);
            await page.evaluate(() => {
                window.vdDashboardPartialUrl = page => '/partial/' + page;
                window.vdAppUrl = path => '/' + path;
                window.LoadingUI = { showContent() {}, finishContent() {} };
                window.bootstrap = { Modal: { getOrCreateInstance() { return { show() { window.modalShown = true; } }; } } };
            });
            await page.addScriptTag({ content: live });
            await page.addScriptTag({ content: tables });
            await page.addScriptTag({ content: script });
        };
        const refresh = async html => page.evaluate(async html => {
            window.fetch = async () => ({ ok: true, text: async () => html });
            return StaffLiveRefresh.refresh(document.querySelector('.vd-dash-content'), 'dashboard-content.php', () => true);
        }, html);
        const ids = Array.from({ length: 12 }, (_, i) => String(i + 1));
        await setup(queue(ids), queueScript);
        await page.evaluate(() => {
            window.rowOne = document.querySelector('[data-live-key="appointment-1"]');
            window.tableBefore = document.querySelector('table');
            window.mutationCount = 0;
            window.observer = new MutationObserver(records => { window.mutationCount += records.length; });
            observer.observe(document.querySelector('.vd-dash-content'), { subtree: true, childList: true, attributes: true, characterData: true });
        });
        assert(await refresh(queue(ids)));
        assert.equal(await page.evaluate(() => mutationCount), 0, 'Unchanged response must not mutate the view');
        await page.locator('#checkinLookup').fill('Keep this search');
        await page.locator('details').evaluate(el => { el.open = true; });
        await page.evaluate(() => tableBefore.dispatchEvent(new CustomEvent('ventura:table-page', { detail: { page: 2 } })));
        assert(await refresh(queue([...ids, '13'], '2', 13)));
        assert(await page.evaluate(() => rowOne === document.querySelector('[data-live-key="appointment-1"]') && tableBefore === document.querySelector('table')));
        assert.equal(await page.locator('#checkinLookup').inputValue(), 'Keep this search');
        assert.equal(await page.locator('.vd-table-pagination').getAttribute('data-current-page'), '2');
        assert(await page.locator('details').evaluate(el => el.open));
        assert.equal(await page.locator('[data-live-key="appointment-2"] td').nth(1).textContent(), 'In treatment');
        assert.equal(await page.locator('[data-live-key="appointment-13"] td').first().getAttribute('data-label'), 'Patient');
        await page.locator('[data-live-key="appointment-13"] button').focus();
        assert.equal(await refresh(queue(ids)), false, 'Focused row action must not be removed');
        await page.locator('#checkinLookup').focus();
        await page.evaluate(async html => {
            window.fetch = async () => ({ ok: true, text: async () => html });
            window.staleResult = await StaffLiveRefresh.refresh(document.querySelector('.vd-dash-content'), 'dashboard-content.php', () => false);
        }, queue([]));
        assert.equal(await page.evaluate(() => staleResult), false);
        assert(await page.locator('table').count());
        await page.evaluate(() => { window.fetch = async () => ({ ok: true, text: async () => '<div id="profileFixture">Profile opened</div>' }); });
        await page.locator('[data-live-key="appointment-13"] button').click();
        await page.locator('#profileFixture').waitFor();
        console.log('PASS: changed/new rows, unchanged DOM, pagination, lookup, expanded sections, focus guard, navigation guard and new-row action.');

        await setup(queue([]), queueScript);
        assert(await refresh(queue(['1'])));
        assert.equal(await page.locator('.vd-table-pagination').count(), 1);
        assert(await refresh(queue([])));
        assert.equal(await page.locator('table').count(), 0);
        console.log('PASS: queue empty/populated transitions.');

        await setup(deposits(ids), depositScript);
        await page.locator('#depositStatusFilter').selectOption('Pending');
        await page.locator('#depositDateFrom').fill('2026-10-01');
        await page.evaluate(() => document.querySelector('table').dispatchEvent(new CustomEvent('ventura:table-page', { detail: { page: 2 } })));
        assert(await refresh(deposits([...ids, '13'], '2')));
        assert.equal(await page.locator('#depositStatusFilter').inputValue(), 'Pending');
        assert.equal(await page.locator('#depositDateFrom').inputValue(), '2026-10-01');
        assert.equal(await page.locator('#depositRecordCount').textContent(), '12 records');
        assert.equal(await page.locator('[data-live-key="deposit-2"]').evaluate(el => el.style.display), 'none');
        assert.equal(await page.locator('.vd-table-pagination').getAttribute('data-current-page'), '2');
        await page.locator('[data-live-key="deposit-13"] [data-view-receipt]').click();
        assert(await page.evaluate(() => modalShown));
        assert.equal(await page.locator('#receiptPreviewTitle').textContent(), 'Test receipt 13');
        await page.locator('#clearDepositFilters').click();
        assert.equal(await page.locator('#depositStatusFilter').inputValue(), '');
        assert.equal(await page.locator('#depositRecordCount').textContent(), '13 records');
        console.log('PASS: deposit filters/counts/page and new-row receipt action.');

        for (const role of ['admin', 'dental_asst']) {
            await setup(queue(['1', '2']), queueScript);
            const source = fs.readFileSync(`apps/views/${role}/dashboard.php`, 'utf8');
            const name = role === 'admin' ? 'checkForStaffOperationsChanges' : 'checkForNewAppointments';
            const start = source.indexOf(`async function ${name}()`);
            const end = source.indexOf(role === 'admin' ? 'window.setInterval(checkForStaffOperationsChanges' : 'checkForNewAppointments();', start);
            const fn = source.slice(start, end);
            await page.evaluate(({ fn, name }) => {
                document.body.insertAdjacentHTML('beforeend', '<a class="vd-nav-item active" data-page="dashboard-content.php">Queue</a>');
                const declarations = `let lastKnownAppointmentId=1, lastKnownDepositVersion='initial', lastKnownStaffOperationsVersion='initial', appointmentRefreshInFlight=false, staffOperationsRefreshInFlight=false; const appointmentNotificationCenter=null; function showAppointmentUpdateNotice() {}`;
                window.checkPoll = new Function('dashContent', `${declarations}\n${fn}\nreturn ${name};`)(document.querySelector('.vd-dash-content'));
                window.metadataCalls = 0;
                window.partialCalls = 0;
                window.version = 'initial';
                window.pollHtml = '';
                window.fetch = async url => {
                    if (url.includes('latestAppointment')) {
                        metadataCalls++;
                        await new Promise(resolve => setTimeout(resolve, 20));
                        return { ok: true, json: async () => ({ success: true, latest_appointment_id: 1, deposit_feed_version: 'initial', staff_operations_feed_version: version }) };
                    }
                    partialCalls++;
                    return { ok: true, text: async () => pollHtml };
                };
            }, { fn, name });
            await page.evaluate(() => Promise.all([checkPoll(), checkPoll()]));
            assert.equal(await page.evaluate(() => metadataCalls), 1, 'Overlapping polls must be suppressed');
            assert.equal(await page.evaluate(() => partialCalls), 0, 'Same feed version must not fetch a partial');
            await page.evaluate(html => { window.version = 'changed'; window.pollHtml = html; window.savedTable = document.querySelector('table'); }, queue(['1', '2'], '2'));
            await page.evaluate(() => checkPoll());
            assert.equal(await page.evaluate(() => partialCalls), 1);
            assert(await page.evaluate(() => savedTable === document.querySelector('table')));
            assert.equal(await page.locator('[data-live-key="appointment-2"] td').nth(1).textContent(), 'In treatment');
            await page.evaluate(() => checkPoll());
            assert.equal(await page.evaluate(() => partialCalls), 1);
            await page.evaluate(() => { window.version = 'dialog-change'; document.body.insertAdjacentHTML('beforeend', '<div id="testDialog" class="modal show"></div>'); });
            await page.evaluate(() => checkPoll());
            assert.equal(await page.evaluate(() => partialCalls), 1);
            await page.locator('#testDialog').evaluate(el => el.remove());
            await page.evaluate(() => checkPoll());
            assert.equal(await page.evaluate(() => partialCalls), 2, 'Deferred changes must be retried after dialog closes');
            await page.locator('.vd-nav-item').evaluate(el => el.remove());
            console.log(`PASS: ${role} actual polling function, version checks, overlap guard, targeted update and dialog deferral.`);
        }
        assert.deepEqual(errors, []);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
