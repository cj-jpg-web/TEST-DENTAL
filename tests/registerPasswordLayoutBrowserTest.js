const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require('playwright');

(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto('http://localhost/Capstone%20System/apps/views/register.php');
        await page.locator('#regFirstName').fill('Layout');
        await page.locator('#regLastName').fill('Test');
        await page.locator('#regBirthdate').fill('2000-01-01');
        await page.locator('#regGender').selectOption('Prefer not to say');
        await page.locator('#registerNextBtn').click();
        const hint = page.locator('#regPasswordHint');
        assert(await hint.isVisible());
        assert.equal(await hint.locator('li').count(), 6);
        assert.equal(await hint.locator('li.is-met').count(), 0);
        for (const width of [1440, 1024, 719, 390]) {
            await page.setViewportSize({ width, height: 1000 });
            const layout = await hint.evaluate(el => {
                const items = [...el.children].map(item => item.getBoundingClientRect());
                return { columns: new Set(items.map(item => Math.round(item.left))).size,
                    width: el.parentElement.parentElement.getBoundingClientRect().width,
                    box: { left: el.getBoundingClientRect().left, right: el.getBoundingClientRect().right },
                    overflow: document.documentElement.scrollWidth > innerWidth };
            });
            const wrapWidth = await page.locator('.vd-register-wrap').evaluate(el => el.clientWidth);
            assert.equal(layout.columns, wrapWidth <= 360 ? 1 : wrapWidth <= 500 ? 2 : 3);
            assert(!layout.overflow, `No overflow at ${width}px`);
            for (const id of ['regPassword', 'regConfirmPassword']) {
                const input = await page.locator(`#${id}`).boundingBox();
                assert(input.x >= layout.box.left - 1 && input.x + input.width <= layout.box.right + 1);
                assert.equal(await page.locator(`#${id}`).getAttribute('aria-describedby'), 'regPasswordHint');
            }
            await page.screenshot({ path: path.join(os.tmpdir(), `registration-password-${width}.png`), fullPage: true });
            console.log(`PASS: ${width}px, ${layout.columns} columns, full-width checklist, no overflow.`);
        }
        await page.locator('#regPassword').fill('Example9!');
        assert.equal(await hint.locator('li.is-met').count(), 5);
        await page.locator('#regConfirmPassword').fill('Example9!');
        assert.equal(await hint.locator('li.is-met').count(), 6);
        await page.locator('#regConfirmPassword').fill('Different9!');
        assert.equal(await hint.locator('[data-register-password-rule="match"].is-met').count(), 0);
        await page.locator('#toggleRegPw').focus();
        await page.keyboard.press('Enter');
        assert.equal(await page.locator('#regPassword').getAttribute('type'), 'text');
        await page.keyboard.press('Enter');
        assert.equal(await page.locator('#regPassword').getAttribute('type'), 'password');
        await page.locator('#toggleRegConfirmPw').click();
        assert.equal(await page.locator('#regConfirmPassword').getAttribute('type'), 'text');
        await page.locator('#openSystemTerms').click();
        await page.locator('#systemTermsModal').waitFor({ state: 'visible' });
        await page.keyboard.press('Escape');
        await page.locator('#systemTermsModal').waitFor({ state: 'hidden' });
        await page.locator('#registerBackBtn').click();
        assert(await page.locator('#registerPersonalStep').isVisible());
        await page.locator('#registerNextBtn').click();
        assert(await hint.isVisible());
        assert.deepEqual(errors, []);
        console.log('PASS: live rules, match and mismatch, keyboard toggle, confirmation toggle, Terms Escape and Back/Continue. No account submitted.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
