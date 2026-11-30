const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

(async () => {
    const styles = ['bootstrap.min.css', 'styles.css', 'dashboard.css', 'ui-refinements.css']
        .map(file => fs.readFileSync(`public/css/${file}`, 'utf8')).join('\n');
    for (const [name, options] of [
        ['Edge', { channel: 'msedge' }],
        ['Chrome', { channel: 'chrome' }],
        ['Brave', { executablePath: 'C:/Program Files/BraveSoftware/Brave-Browser/Application/brave.exe' }],
    ]) {
        const browser = await chromium.launch({ ...options, headless: true });
        try {
            for (const role of ['Patient', 'Admin', 'Dental Assistant']) {
                const html = execFileSync('C:/xampp/php/php.exe', ['-r',
                    `session_save_path(sys_get_temp_dir()); session_start(); $_SESSION=['user_id'=>1,'user_role'=>'${role}']; require 'apps/views/shared/change-password-content.php'; session_destroy();`
                ], { encoding: 'utf8' });
                for (const width of [1365, 390]) {
                    const page = await browser.newPage({ viewport: { width, height: 900 } });
                    const errors = [];
                    page.on('pageerror', error => errors.push(error.message));
                    await page.setContent(`<style>${styles}</style><body class="vd-dash-body">${html}</body>`);
                    assert.equal(await page.locator('input[type="password"]').count(), 3);
                    if (name === 'Edge') {
                        assert(await page.evaluate(() => [...document.styleSheets].some(sheet => [...sheet.cssRules].some(rule =>
                            rule.selectorText?.includes('::-ms-reveal') && rule.style.display === 'none'))));
                    }
                    for (const id of ['accountCurrentPw', 'accountNewPw', 'accountConfirmPw']) {
                        const input = page.locator(`#${id}`);
                        const toggle = page.locator(`[data-toggle-account-password="${id}"]`);
                        assert.equal(await input.locator('..').locator('.vd-pw-toggle').count(), 1);
                        await input.pressSequentially('Example9!');
                        await toggle.focus();
                        await page.keyboard.press('Enter');
                        assert.equal(await input.getAttribute('type'), 'text');
                        assert((await toggle.getAttribute('aria-label')).startsWith('Hide'));
                        assert.notEqual(await toggle.evaluate(el => getComputedStyle(el).outlineStyle), 'none');
                        await page.keyboard.press('Space');
                        assert.equal(await input.getAttribute('type'), 'password');
                        assert.equal(await input.inputValue(), 'Example9!');
                    }
                    assert.deepEqual(errors, []);
                    console.log(`PASS: ${name}, ${role}, ${width}px: one custom toggle per field, keyboard show/hide and unchanged values${name === 'Edge' ? ', native-reveal suppression rule' : ''}.`);
                    await page.close();
                }
            }
        } finally { await browser.close(); }
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
