const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

(async () => {
    for (const role of ['patient', 'admin', 'dental_asst']) {
        const dashboard = fs.readFileSync(`apps/views/${role}/dashboard.php`, 'utf8');
        assert(dashboard.includes("loading.css?v=<?= filemtime(__DIR__ . '/../../../public/css/loading.css') ?>"), `${role} invalidates stale loading CSS`);
    }
    const version = execFileSync('C:/xampp/php/php.exe', ['-r', "echo filemtime('public/css/loading.css');"], { encoding: 'utf8' }).trim();
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        for (const width of [1365, 390]) {
            const page = await browser.newPage({ viewport: { width, height: 900 } });
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.setContent(`<body class="vd-dash-body"><div class="vd-my-account" data-csrf="test-token">
                <form id="myAccountForm">${['firstname', 'middlename', 'lastname', 'phone_number'].map(name => `<input name="${name}">`).join('')}<button id="myAccountSave">Save</button></form>
                <div id="myAccountMessage"></div><div id="myAccountChangeState"></div>
                <span id="myAccountCurrentEmail">current@example.invalid</span>
                <form id="myAccountEmailForm"><input name="email" type="email"><input name="current_password" type="password">
                    <div id="myAccountVerification" hidden><input name="code"><button id="myAccountVerify" type="button">Verify</button></div>
                    <div class="vd-my-account-actions"><button id="myAccountSendCode" class="btn vd-btn-gold" type="submit">Send verification code</button></div>
                </form><div id="myAccountEmailMessage"></div>
            </div></body>`);
            for (const file of ['bootstrap.min.css', 'styles.css', 'dashboard.css', 'patient-dashboard.css', 'ui-refinements.css']) {
                await page.addStyleTag({ content: fs.readFileSync('public/css/' + file, 'utf8') });
            }
            await page.addStyleTag({ url: `http://localhost/Capstone%20System/public/css/loading.css?v=${version}` });
            await page.evaluate(() => {
                window.vdAppUrl = path => path;
                window.posts = 0;
                window.fetch = () => {
                    posts++;
                    return new Promise((resolve, reject) => {
                        window.finishCode = result => resolve({ json: async () => result });
                        window.failCode = () => reject(new Error('Test network failure'));
                    });
                };
            });
            for (const file of ['loading.js', 'my-account.js']) {
                await page.addScriptTag({ content: fs.readFileSync('public/js/' + file, 'utf8') });
            }
            const button = page.locator('#myAccountSendCode');
            await page.locator('[name="email"]').fill('new@example.invalid');
            await page.locator('[name="current_password"]').fill('TestPassword9!');
            await button.click();
            assert.equal(await button.getAttribute('aria-busy'), 'true');
            assert(await button.isDisabled());
            assert(await button.locator('.vd-spinner').isVisible());
            const colors = await button.evaluate(el => ({
                label: getComputedStyle(el.querySelector('.vd-button-loading__content span:last-child')).color,
                spinner: getComputedStyle(el.querySelector('.vd-spinner')).color,
                background: getComputedStyle(el).backgroundColor,
                opacity: getComputedStyle(el).opacity
            }));
            assert.equal(colors.label, 'rgb(255, 255, 255)');
            assert.equal(colors.spinner, 'rgb(255, 255, 255)');
            assert.equal(colors.opacity, '1');
            const channels = colors.background.match(/\d+/g).slice(0, 3).map(value => {
                const channel = Number(value) / 255;
                return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
            });
            const luminance = channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
            assert(1.05 / (luminance + 0.05) >= 4.5, 'Loading text meets AA contrast');
            assert.equal(await button.textContent(), 'Sending…');
            await page.locator('#myAccountEmailForm').dispatchEvent('submit');
            await page.locator('[name="email"]').dispatchEvent('input');
            assert.equal(await page.evaluate(() => posts), 1, 'No duplicate send');
            assert.equal(await button.locator('.vd-spinner').count(), 1, 'Input sync does not remove loader');
            await page.evaluate(() => finishCode({ success: false, message: 'Unable to send verification code.' }));
            await page.waitForFunction(() => !document.querySelector('#myAccountSendCode').hasAttribute('aria-busy'));
            assert(await button.isEnabled());
            assert.equal(await button.textContent(), 'Send verification code');
            assert.equal(await button.locator('.vd-spinner').count(), 0);
            assert(!(await button.evaluate(el => el.classList.contains('vd-button-loading'))), 'Failure restores the normal enabled action styling');
            assert.equal(await page.locator('#myAccountEmailMessage').innerText(), 'Unable to send verification code.');
            await button.click();
            assert.equal(await button.locator('.vd-spinner').count(), 1);
            await page.evaluate(() => failCode());
            await page.waitForFunction(() => !document.querySelector('#myAccountSendCode').hasAttribute('aria-busy'));
            assert(await button.isEnabled());
            assert((await page.locator('#myAccountEmailMessage').innerText()).startsWith('Network error.'));
            await button.click();
            await page.evaluate(() => finishCode({ success: true, message: 'Verification code sent.', pending_email: 'new@example.invalid' }));
            await page.waitForFunction(() => !document.querySelector('#myAccountVerification').hidden);
            assert.equal(await button.getAttribute('aria-busy'), null);
            assert.equal(await button.locator('.vd-spinner').count(), 0);
            assert(await button.isDisabled(), 'Successful send retains resend cooldown');
            await page.waitForFunction(() => getComputedStyle(document.querySelector('#myAccountSendCode')).color === 'rgb(107, 88, 52)');
            assert((await button.textContent()).startsWith('Resend code in '));
            assert.deepEqual(errors, []);
            console.log(`PASS ${width}px: white loading label/spinner, AA contrast, duplicate prevention, failure retry and successful resend cooldown.`);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
