const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { mkdirSync, readFileSync } = require('node:fs');
const { extname, resolve, sep } = require('node:path');
const { chromium, expect } = require('playwright/test');

const root = resolve(__dirname, '../..');
const origin = 'https://storefront.example.test';
const pageUrl = `${origin}/stage/customer/index.php`;
const browserApi = '/stage/customer/browser-api';
const output = process.env.YASB_IDENTITY_SCREENSHOTS;
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const telegramId = '710000000001';
const challenge = '0'.repeat(42) + 'ab12ef';
const link = { challenge, startParam: 'identity_' + challenge, matchCode: 'AB12EF', telegramId };
const launch = `https://t.me/FaoximaFixtureBot/customer_fixture?startapp=${link.startParam}`;

function renderShell(enabled, subject = 'fixture-browser') {
    return execFileSync(php, [
        '-r', `putenv('FAOXIMA_CUSTOMER_IDENTITY_STAGING=${enabled}');
        putenv('FAOXIMA_CUSTOMER_IDENTITY_TELEGRAM_APP=FaoximaFixtureBot/customer_fixture');
        putenv('FAOXIMA_CUSTOMER_IDENTITY_BROWSER_API=${browserApi}');
        $_SERVER['HTTPS'] = 'on'; $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = '${subject}'; require 'customer/index.php';`,
    ], { cwd: root, encoding: 'utf8' });
}

const html = renderShell('1');
assert.equal(renderShell('0'), '');
assert.equal(renderShell('1', ''), '');

const mime = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2' };

async function screenshot(page, name) {
    if (!output) return;
    mkdirSync(output, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: resolve(output, name), animations: 'disabled', fullPage: true });
}

async function setup(browser, width, colorScheme, scenario = {}) {
    const context = await browser.newContext({ viewport: { width, height: 800 }, reducedMotion: 'reduce', colorScheme });
    const calls = [];
    const errors = [];
    let state = 'new';
    let active = link;
    await context.addCookies([{ name: 'yasb_customer_web', value: 'server-session-fixture', url: origin, secure: true }]);
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.href === launch) return route.fulfill({ contentType: 'text/html', body: 'Telegram fixture' });
        if (url.origin !== origin) return route.abort();
        if (url.href === pageUrl) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
        if (url.pathname === browserApi) {
            const data = request.postDataJSON();
            assert.equal(request.method(), 'POST');
            assert.match((await request.allHeaders()).cookie, /yasb_customer_web=server-session-fixture/);
            calls.push(data.action);
            switch (data.action) {
                case 'browser-status':
                    return route.fulfill({ status: 200, json: ['pending', 'confirmed'].includes(state)
                        ? { state, ...active } : state === 'connected' ? { state, telegramId } : { state } });
                case 'begin':
                    assert.equal(data.telegramId, Number(telegramId));
                    state = 'pending';
                    return route.fulfill({ status: 201, json: { state, ...active } });
                case 'redeem':
                    assert.equal(data.challenge, active.challenge);
                    assert.equal(state, 'confirmed');
                    state = 'connected';
                    return scenario.lostResponse ? route.abort() : route.fulfill({ status: 204 });
                case 'cancel':
                    assert.equal(data.challenge, active.challenge);
                    state = 'new';
                    return route.fulfill({ status: 204 });
                case 'logout':
                    assert.equal(state, 'connected');
                    state = 'linked';
                    return route.fulfill({ status: 204 });
                case 'issue':
                    assert.equal(state, 'linked');
                    state = 'connected';
                    return route.fulfill({ status: 204 });
                default:
                    return route.fulfill({ status: 404 });
            }
        }
        const file = resolve(root, '.' + url.pathname.replace(/^\/stage\//, '/'));
        if (![resolve(root, 'customer') + sep, resolve(root, 'app') + sep].some(directory => file.startsWith(directory))) {
            return route.fulfill({ status: 404 });
        }
        try {
            return route.fulfill({ contentType: mime[extname(file)] || 'application/octet-stream', body: readFileSync(file) });
        } catch {
            return route.fulfill({ status: 404 });
        }
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(pageUrl);
    await expect(page.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' })).toBeVisible();
    return { context, page, calls, errors, setState: value => { state = value; }, setActive: value => { active = value; } };
}

async function begin(page) {
    const field = page.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' });
    await field.fill('۷۱۰۰۰۰۰۰۰۰۰۱');
    await field.press('Enter');
    await expect(page.getByText('AB12EF', { exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'باز کردن تلگرام' })).toHaveAttribute('href', launch);
}

(async () => {
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
    try {
        for (const mode of ['light', 'dark']) {
            for (const width of [320, 390, 768, 1440]) {
                const { context, page, calls, errors, setState } = await setup(browser, width, mode);
                if (width === 1440 && mode === 'light') await screenshot(page, 'begin-light-1440.png');
                await begin(page);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
                const telegram = page.getByRole('link', { name: 'باز کردن تلگرام' });
                assert.ok((await telegram.boundingBox()).height >= 44);
                await expect(telegram).toHaveAttribute('rel', 'noopener noreferrer');
                await expect(telegram).toHaveCSS('background-color', mode === 'dark' ? 'rgb(107, 71, 201)' : 'rgb(88, 54, 182)');
                if (width === 390) await screenshot(page, `pending-${mode}-390.png`);
                await page.keyboard.press('Tab');
                await expect(telegram).toBeFocused();
                await page.keyboard.press('Tab');
                const complete = page.getByRole('button', { name: 'بررسی تأیید تلگرام' });
                await expect(complete).toBeFocused();
                assert.ok((await complete.boundingBox()).height >= 44);
                await page.keyboard.press('Enter');
                await expect(page.getByRole('status')).toHaveText('تأیید تلگرام هنوز ثبت نشده است.');
                await expect(complete).toBeFocused();
                await expect(page.locator('#cancel')).toHaveCSS('text-decoration-line', 'none');
                if (width === 390 && mode === 'dark') await screenshot(page, 'pending-keyboard-dark-390.png');
                assert.ok(!calls.includes('redeem'));
                setState('confirmed');
                await complete.click();
                await expect(page.getByRole('heading', { name: 'به حساب وب وارد شدید' })).toBeVisible();
                if (width === 390 && mode === 'light') await screenshot(page, 'connected-light-390.png');
                await page.getByRole('button', { name: 'خروج از حساب وب' }).click();
                await expect(page.getByRole('heading', { name: 'ورود به حساب مشتری' })).toBeVisible();
                await page.getByRole('button', { name: 'ورود به حساب وب' }).click();
                await expect(page.getByRole('heading', { name: 'به حساب وب وارد شدید' })).toBeVisible();
                assert.deepEqual(errors, []);
                await context.close();
            }
        }

        const recovery = await setup(browser, 390, 'dark', { lostResponse: true });
        const field = recovery.page.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' });
        await field.fill('۱e۳');
        await field.press('Enter');
        await expect(field).toHaveAttribute('aria-invalid', 'true');
        await expect(field).toHaveAccessibleDescription(/شناسهٔ عددی معتبر تلگرام را وارد کنید/);
        await expect(field).toBeFocused();
        await screenshot(recovery.page, 'validation-dark-390.png');
        await field.fill('۷');
        await expect(field).not.toHaveAttribute('aria-invalid', 'true');
        assert.deepEqual(recovery.calls, ['browser-status']);
        await begin(recovery.page);
        await recovery.page.reload();
        await expect(recovery.page.getByText('AB12EF', { exact: true })).toBeVisible();
        await recovery.page.getByRole('button', { name: 'لغو درخواست' }).click();
        await expect(recovery.page.getByRole('status')).toHaveText('درخواست لغو شد.');
        await begin(recovery.page);
        recovery.setState('confirmed');
        recovery.setActive({ ...link, challenge: '1'.repeat(48), startParam: 'identity_' + '1'.repeat(48), matchCode: '111111' });
        await recovery.page.getByRole('button', { name: 'بررسی تأیید تلگرام' }).click();
        await expect(recovery.page.getByText('111111', { exact: true })).toBeVisible();
        assert.ok(!recovery.calls.includes('redeem'));
        await recovery.page.getByRole('button', { name: 'تکمیل ورود' }).click();
        await recovery.page.getByRole('button', { name: 'بررسی دوباره' }).click();
        await expect(recovery.page.getByRole('heading', { name: 'به حساب وب وارد شدید' })).toBeVisible();
        assert.equal(recovery.calls.filter(action => action === 'redeem').length, 1);
        assert.deepEqual(recovery.errors, []);
        await recovery.context.close();

        const expired = await setup(browser, 320, 'dark');
        await begin(expired.page);
        expired.setState('expired');
        await expired.page.getByRole('button', { name: 'بررسی تأیید تلگرام' }).click();
        await expect(expired.page.getByRole('status')).toContainText('مهلت درخواست قبلی تمام شد');
        assert.ok(!expired.calls.includes('redeem'));
        await expired.context.close();
        console.log(`Chromium ${browser.version()}: web account linking, reload, cancellation, recovery, redemption and logout passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
